<?php
declare(strict_types=1);

/**
 * Datenschicht der Karte (Tab "Karte", map.php) — Issue #173.
 *
 * Ablauf (nur idTS, nur die in config.php 'map.environments' genannten
 * Umgebungen, nächtlich aus collect.php):
 *   1. Einträge laden, pro DID den Namen und die UID (registry_ids, type=UID) lesen.
 *   2. Pro UID EINMAL beim öffentlichen UID-Register des BFS (UID PublicServices,
 *      SOAP) die Adresse abfragen — das Ergebnis wird in der SQLite-DB gespeichert
 *      (inkl. Roh-XML), die Abfrage wiederholt sich nur nach 'refresh_days'.
 *   3. Adresse bei swisstopo (geo.admin.ch SearchServer) in Koordinaten umwandeln;
 *      fehlt die Strasse oder wird die Adresse nicht gefunden, gilt der
 *      Ortsmittelpunkt (PLZ/Ort).
 *
 * Die Adapter (mapBfsLookup / mapGeocode) sind bewusst klein und austauschbar:
 * der BFS stellt die SOAP-Schnittstelle langfristig auf eine neue REST-Plattform um.
 */

require_once __DIR__ . '/functions.php';

/** Grobe Bounding Box der Schweiz inkl. Liechtenstein (WGS84), Plausibilitätsprüfung. */
const MAP_CH_BBOX = ['lat_min' => 45.7, 'lat_max' => 47.9, 'lon_min' => 5.8, 'lon_max' => 10.6];

// ---------------------------------------------------------------------------
// UID
// ---------------------------------------------------------------------------

/**
 * Normalisiert eine UID auf die 9 Ziffern ("CHE-123.456.789", "CHE123456789",
 * "123456789", "CHE-123.456.789 MWST" …) und prüft die Prüfziffer (Modulo 11).
 * Gibt null zurück, wenn der Wert keine gültige UID ist.
 *
 * Das Ergebnis besteht nur aus 9 Ziffern (validiert), ist also für HTML, URLs
 * und Attribute unbedenklich.
 *
 * @psalm-taint-escape html
 * @psalm-taint-escape has_quotes
 * @psalm-taint-escape url_scheme
 */
function mapNormalizeUid(mixed $value): ?string
{
    if (!is_string($value) && !is_int($value)) {
        return null;
    }
    $s = strtoupper(trim((string) $value));
    if (preg_match('/^(?:CHE)?[\s.\-]*(\d{3})[\s.\-]*(\d{3})[\s.\-]*(\d{3})(?:\s*(?:MWST|TVA|IVA|HR))?$/', $s, $m) !== 1) {
        return null;
    }
    $digits = $m[1] . $m[2] . $m[3];

    $weights = [5, 4, 3, 2, 7, 6, 5, 4];
    $sum = 0;
    foreach ($weights as $i => $w) {
        $sum += $w * (int) $digits[$i];
    }
    $check = 11 - ($sum % 11);
    if ($check === 11) {
        $check = 0;
    }
    if ($check === 10 || $check !== (int) $digits[8]) {
        return null;
    }
    return $digits;
}

/** Darstellung "CHE-123.456.789". */
function mapFormatUid(string $digits): string
{
    return 'CHE-' . substr($digits, 0, 3) . '.' . substr($digits, 3, 3) . '.' . substr($digits, 6, 3);
}

/**
 * Liest aus einem idTS-Eintrag die erste UID aus registry_ids (type=UID).
 *
 * @return array{raw: ?string, uid: ?string} raw = Originalwert, uid = normalisiert (9 Ziffern) oder null
 */
function mapExtractUid(array $entry): array
{
    $ids = $entry['registry_ids'] ?? null;
    if (!is_array($ids)) {
        return ['raw' => null, 'uid' => null];
    }
    $firstRaw = null;
    foreach ($ids as $id) {
        if (!is_array($id) || strtoupper((string) ($id['type'] ?? '')) !== 'UID') {
            continue;
        }
        $value = $id['value'] ?? null;
        if (!is_string($value) && !is_int($value)) {
            continue;
        }
        $raw = trim((string) $value);
        $firstRaw ??= $raw;
        $uid = mapNormalizeUid($raw);
        if ($uid !== null) {
            return ['raw' => $raw, 'uid' => $uid];
        }
    }
    return ['raw' => $firstRaw, 'uid' => null];
}

/** Anzeigename eines idTS-Eintrags: entity_name, sonst die erste Sprachvariante entity_name#xx. */
function mapEntityName(array $entry): string
{
    $name = $entry['entity_name'] ?? null;
    if (is_string($name) && trim($name) !== '') {
        return trim($name);
    }
    foreach ($entry as $key => $value) {
        if (is_string($key) && str_starts_with($key, 'entity_name#') && is_string($value) && trim($value) !== '') {
            return trim($value);
        }
    }
    return '';
}

// ---------------------------------------------------------------------------
// Datenbank
// ---------------------------------------------------------------------------

function mapEnsureSchema(PDO $pdo): void
{
    // Pro Registry-Eintrag (Umgebung + DID): Name und UID. Bewusst getrennt
    // von map_uid, damit eine UID nur einmal abgefragt wird, auch wenn sie in
    // beiden Umgebungen oder bei mehreren DIDs vorkommt.
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS map_entries (
            env      TEXT NOT NULL,
            did      TEXT NOT NULL,
            name     TEXT NOT NULL,
            uid_raw  TEXT,
            uid      TEXT,
            seen_ts  INTEGER NOT NULL,
            PRIMARY KEY (env, did)
        )
    ');
    // Pro UID: Ergebnis der BFS-Abfrage + Geocoding.
    // status: ok | not_found | no_address | error
    // precision: address (exakte Adresse) | place (Ortsmittelpunkt)
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS map_uid (
            uid        TEXT PRIMARY KEY,
            status     TEXT NOT NULL,
            legal_name TEXT,
            street     TEXT,
            house_no   TEXT,
            zip        TEXT,
            town       TEXT,
            lat        REAL,
            lon        REAL,
            precision  TEXT,
            raw_xml    TEXT,
            error      TEXT,
            ts_utc     INTEGER NOT NULL
        )
    ');
}

// ---------------------------------------------------------------------------
// HTTP
// ---------------------------------------------------------------------------

/**
 * Kleiner HTTP-Client für die Karten-Adapter.
 *
 * @param list<string> $headers
 * @return array{code: int, body: string}
 */
function mapHttp(string $url, ?string $postBody, array $headers, int $timeout = 20): array
{
    $ch = curl_init(assertHttpUrl($url));
    if ($ch === false) {
        throw new RuntimeException('curl_init failed');
    }
    $opts = curlProtocolOptions() + [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_HTTPHEADER     => $headers,
    ];
    if ($postBody !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = $postBody;
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $errNo = curl_errno($ch);
    $err = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($errNo !== 0) {
        throw new RuntimeException("curl error $errNo: $err");
    }
    return ['code' => $code, 'body' => is_string($body) ? $body : ''];
}

// ---------------------------------------------------------------------------
// BFS UID PublicServices (SOAP)
// ---------------------------------------------------------------------------

/**
 * Fragt die Organisation zu einer UID beim BFS ab und gibt das Roh-XML zurück.
 * Wirft eine RuntimeException mit Präfix "not_found:" / "rate_limit:", wenn die
 * UID unbekannt ist bzw. das Abfragelimit erreicht wurde.
 */
function mapBfsLookup(string $digits, string $endpoint): string
{
    $envelope = '<?xml version="1.0" encoding="utf-8"?>'
        . '<s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/"><s:Body>'
        . '<GetByUID xmlns="http://www.uid.admin.ch/xmlns/uid-wse"><uid>'
        . '<uidOrganisationIdCategorie xmlns="http://www.ech.ch/xmlns/eCH-0097/5">CHE</uidOrganisationIdCategorie>'
        . '<uidOrganisationId xmlns="http://www.ech.ch/xmlns/eCH-0097/5">' . $digits . '</uidOrganisationId>'
        . '</uid></GetByUID></s:Body></s:Envelope>';

    $res = mapHttp($endpoint, $envelope, [
        'Content-Type: text/xml; charset=utf-8',
        'SOAPAction: "http://www.uid.admin.ch/xmlns/uid-wse/IPublicServices/GetByUID"',
        'Accept: text/xml',
    ]);

    $body = $res['body'];
    if ($res['code'] !== 200) {
        if (stripos($body, 'Request_limit_exceeded') !== false || $res['code'] === 429) {
            throw new RuntimeException('rate_limit: ' . $res['code']);
        }
        if (stripos($body, 'not found') !== false || stripos($body, 'No data') !== false || stripos($body, 'Data_not_found') !== false) {
            throw new RuntimeException('not_found: ' . $res['code']);
        }
        throw new RuntimeException('BFS HTTP ' . $res['code'] . ': ' . mb_substr(trim(strip_tags($body)), 0, 200));
    }
    if (trim($body) === '') {
        throw new RuntimeException('not_found: empty response');
    }
    return $body;
}

/**
 * Liest Name und Adresse aus der BFS-Antwort — namespace-unabhängig über
 * local-name(), damit kleine Schema-Versionsunterschiede (eCH-0097/0108 v4/v5)
 * nichts kaputt machen.
 *
 * @return array{legal_name: ?string, street: ?string, house_no: ?string, zip: ?string, town: ?string}|null
 *         null, wenn die Antwort kein lesbares XML ist
 */
function mapBfsParse(string $xml): ?array
{
    if ($xml === '') {
        return null;
    }
    $prev = libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    // LIBXML_NONET: keine externen Entities/DTDs nachladen.
    $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if ($ok === false) {
        return null;
    }
    $xp = new DOMXPath($doc);

    $first = static function (string $localName) use ($xp): ?string {
        $nodes = $xp->query("(//*[local-name()='" . $localName . "'])[1]");
        if ($nodes === false || $nodes->length === 0) {
            return null;
        }
        $node = $nodes->item(0);
        $v = $node instanceof DOMNode ? trim($node->textContent) : '';
        return $v === '' ? null : $v;
    };

    // Mehrere Adressen möglich (LEGAL, POBOX, …): bevorzugt die LEGAL-Adresse,
    // sonst die erste mit Strasse, sonst die erste.
    $fieldIn = static function (DOMNode $ctx, string $localName) use ($xp): ?string {
        $nodes = $xp->query("(.//*[local-name()='" . $localName . "'])[1]", $ctx);
        if ($nodes === false || $nodes->length === 0) {
            return null;
        }
        $node = $nodes->item(0);
        $v = $node instanceof DOMNode ? trim($node->textContent) : '';
        return $v === '' ? null : $v;
    };
    $best = null;
    $bestScore = -1;
    $addressNodes = $xp->query("//*[local-name()='address']");
    if ($addressNodes !== false) {
        foreach ($addressNodes as $node) {
            if (!$node instanceof DOMNode) {
                continue;
            }
            $score = ($fieldIn($node, 'street') !== null ? 1 : 0)
                + (strtoupper((string) $fieldIn($node, 'addressCategory')) === 'LEGAL' ? 2 : 0);
            if ($score > $bestScore) {
                $best = $node;
                $bestScore = $score;
            }
        }
    }
    if ($best !== null) {
        $zip = $fieldIn($best, 'swissZipCode');
        $town = $fieldIn($best, 'town');
        $street = $fieldIn($best, 'street');
        $house = $fieldIn($best, 'houseNumber');
    } else {
        $zip = $first('swissZipCode');
        $town = $first('town');
        $street = $first('street');
        $house = $first('houseNumber');
    }
    $legal = $first('organisationLegalName') ?? $first('legalName') ?? $first('organisationName');

    return [
        'legal_name' => $legal,
        'street'     => $street,
        'house_no'   => $house,
        'zip'        => $zip !== null ? preg_replace('/\D/', '', $zip) : null,
        'town'       => $town,
    ];
}

// ---------------------------------------------------------------------------
// UID-Details (Popup im Explorer/Inspect)
// ---------------------------------------------------------------------------

/**
 * Codetabellen aus eCH-0097 (legalForm) und eCH-0108 (Status-Felder), je
 * [de, en, fr]. Unbekannte Codes werden als Zahl angezeigt.
 */
const MAP_LEGAL_FORMS = [
    '0101' => ['Einzelunternehmen', 'Sole proprietorship', 'Entreprise individuelle'],
    '0103' => ['Kollektivgesellschaft', 'General partnership', 'Société en nom collectif'],
    '0104' => ['Kommanditgesellschaft', 'Limited partnership', 'Société en commandite'],
    '0105' => ['Kommanditaktiengesellschaft', 'Partnership limited by shares', 'Société en commandite par actions'],
    '0106' => ['Aktiengesellschaft', 'Corporation (AG)', 'Société anonyme'],
    '0107' => ['Gesellschaft mit beschränkter Haftung', 'Limited liability company (GmbH)', 'Société à responsabilité limitée (Sàrl)'],
    '0108' => ['Genossenschaft', 'Cooperative', 'Société coopérative'],
    '0109' => ['Verein', 'Association', 'Association'],
    '0110' => ['Stiftung', 'Foundation', 'Fondation'],
    '0111' => ['Ausländische Niederlassung (im Handelsregister eingetragen)', 'Foreign branch (in the commercial register)', 'Succursale étrangère (inscrite au registre du commerce)'],
    '0113' => ['Besondere Rechtsform', 'Special legal form', 'Forme juridique particulière'],
    '0114' => ['Kommanditgesellschaft für kollektive Kapitalanlagen', 'Limited partnership for collective investment', 'Société en commandite de placements collectifs'],
    '0115' => ['Investmentgesellschaft mit variablem Kapital (SICAV)', 'Investment company with variable capital (SICAV)', 'Société d\'investissement à capital variable (SICAV)'],
    '0116' => ['Investmentgesellschaft mit festem Kapital (SICAF)', 'Investment company with fixed capital (SICAF)', 'Société d\'investissement à capital fixe (SICAF)'],
    '0117' => ['Institut des öffentlichen Rechts', 'Public-law institution', 'Établissement de droit public'],
    '0118' => ['Nichtkaufmännische Prokuren', 'Non-commercial procuration', 'Procurations non commerciales'],
    '0119' => ['Haupt von Gemeinderschaften', 'Head of a joint ownership community', 'Chef de communauté héréditaire'],
    '0151' => ['Schweizerische Zweigniederlassung (im Handelsregister eingetragen)', 'Swiss branch (in the commercial register)', 'Succursale suisse (inscrite au registre du commerce)'],
    '0220' => ['Verwaltung des Bundes', 'Federal administration', 'Administration de la Confédération'],
    '0221' => ['Verwaltung des Kantons', 'Cantonal administration', 'Administration du canton'],
    '0222' => ['Verwaltung des Bezirks', 'District administration', 'Administration du district'],
    '0223' => ['Verwaltung der Gemeinde', 'Municipal administration', 'Administration de la commune'],
    '0224' => ['Öffentlich-rechtliche Körperschaft (Verwaltung)', 'Public-law corporation (administration)', 'Corporation de droit public (administration)'],
    '0230' => ['Unternehmen des Bundes', 'Federal enterprise', 'Entreprise de la Confédération'],
    '0231' => ['Unternehmen des Kantons', 'Cantonal enterprise', 'Entreprise du canton'],
    '0232' => ['Unternehmen des Bezirks', 'District enterprise', 'Entreprise du district'],
    '0233' => ['Unternehmen der Gemeinde', 'Municipal enterprise', 'Entreprise de la commune'],
    '0234' => ['Öffentlich-rechtliche Körperschaft (Unternehmen)', 'Public-law corporation (enterprise)', 'Corporation de droit public (entreprise)'],
    '0302' => ['Einfache Gesellschaft', 'Simple partnership', 'Société simple'],
    '0312' => ['Ausländische Niederlassung (nicht im Handelsregister eingetragen)', 'Foreign branch (not in the commercial register)', 'Succursale étrangère (non inscrite au registre du commerce)'],
    '0327' => ['Ausländisches öffentliches Unternehmen', 'Foreign public enterprise', 'Entreprise publique étrangère'],
    '0328' => ['Ausländische öffentliche Verwaltung', 'Foreign public administration', 'Administration publique étrangère'],
    '0329' => ['Internationale Organisation', 'International organisation', 'Organisation internationale'],
    '0355' => ['Übrige Genossenschaften', 'Other cooperatives', 'Autres sociétés coopératives'],
    '0361' => ['Trust', 'Trust', 'Trust'],
    '0362' => ['Fonds', 'Fund', 'Fonds'],
    '0441' => ['Ausländisches Unternehmen', 'Foreign enterprise', 'Entreprise étrangère'],
    '0551' => ['Rechtsform unbestimmt oder unbekannt', 'Legal form undetermined or unknown', 'Forme juridique indéterminée ou inconnue'],
];
const MAP_UID_STATUS = [
    '1' => ['provisorisch', 'provisional', 'provisoire'],
    '2' => ['in Reaktivierung', 'being reactivated', 'en réactivation'],
    '3' => ['definitiv', 'definitive', 'définitif'],
    '4' => ['in Mutation', 'being amended', 'en mutation'],
    '5' => ['gelöscht', 'deleted', 'radié'],
    '6' => ['definitiv gelöscht', 'definitively deleted', 'définitivement radié'],
    '7' => ['annulliert', 'annulled', 'annulé'],
];
const MAP_PUBLIC_STATUS = [
    '0' => ['gesperrt', 'blocked', 'bloqué'],
    '1' => ['öffentlich', 'public', 'public'],
];
const MAP_REGISTER_STATUS = [
    '1' => ['unbekannt', 'unknown', 'inconnu'],
    '2' => ['eingetragen', 'registered', 'inscrit'],
    '3' => ['nicht eingetragen', 'not registered', 'non inscrit'],
];
const MAP_ENTRY_STATUS = [
    '1' => ['aktiv', 'active', 'actif'],
    '2' => ['gelöscht', 'deleted', 'radié'],
    '3' => ['provisorisch', 'provisional', 'provisoire'],
];

/**
 * Text zu einem Code in der aktuellen Sprache; unbekannte Codes bleiben als Zahl stehen.
 *
 * @param array<array-key, array{0: string, 1: string, 2: string}> $table
 */
function mapCodeLabel(array $table, ?string $code): ?string
{
    if ($code === null || $code === '') {
        return null;
    }
    $i = ['de' => 0, 'en' => 1, 'fr' => 2][currentLang()] ?? 1;
    return isset($table[$code]) ? $table[$code][$i] : $code;
}

/** Link auf den Eintrag im öffentlichen UID-Register des BFS. */
function mapUidRegisterUrl(string $digits): string
{
    // Das UID-Register kennt lang=de|fr|en; ohne Angabe öffnet es deutsch.
    $lang = in_array(currentLang(), ['de', 'fr', 'en'], true) ? currentLang() : 'en';
    return 'https://www.uid.admin.ch/Detail.aspx?uid_id=' . rawurlencode(mapFormatUid($digits)) . '&lang=' . $lang;
}

/** CH-Handelsregisternummer "CH03640502728" lesbar als "CH-036.4.050.272-8". */
function mapFormatChid(string $chid): string
{
    return preg_match('/^CH(\d{3})(\d)(\d{3})(\d{3})(\d)$/', $chid, $m) === 1
        ? 'CH-' . $m[1] . '.' . $m[2] . '.' . $m[3] . '.' . $m[4] . '-' . $m[5]
        : $chid;
}

/**
 * Liest die für das Popup relevanten Angaben aus der gespeicherten BFS-Antwort
 * (namespace-unabhängig, wie mapBfsParse). Fehlende Felder bleiben null.
 *
 * @return array<string, mixed>|null null, wenn die Antwort kein lesbares XML ist
 */
function mapBfsDetails(string $xml): ?array
{
    if ($xml === '') {
        return null;
    }
    $prev = libxml_use_internal_errors(true);
    $doc = new DOMDocument();
    $ok = $doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);
    if ($ok === false) {
        return null;
    }
    $xp = new DOMXPath($doc);
    $val = static function (string $name, ?DOMNode $ctx = null) use ($xp): ?string {
        $nodes = $xp->query("(" . ($ctx === null ? '//' : './/') . "*[local-name()='" . $name . "'])[1]", $ctx);
        $node = ($nodes !== false && $nodes->length > 0) ? $nodes->item(0) : null;
        $v = $node instanceof DOMNode ? trim($node->textContent) : '';
        return $v === '' ? null : $v;
    };

    $addresses = [];
    $addressNodes = $xp->query("//*[local-name()='address']");
    if ($addressNodes !== false) {
        foreach ($addressNodes as $node) {
            if (!$node instanceof DOMNode) {
                continue;
            }
            $addresses[] = [
                'category'     => strtoupper((string) $val('addressCategory', $node)),
                'street'       => $val('street', $node),
                'house_no'     => $val('houseNumber', $node),
                'zip'          => $val('swissZipCode', $node),
                'town'         => $val('town', $node),
                'canton'       => $val('cantonAbbreviation', $node),
                'municipality' => $val('municipalityId', $node),
                'egid'         => $val('EGID', $node),
                'last_check'   => $val('dateOfLastCheck', $node),
            ];
        }
    }
    // LEGAL zuerst (wie beim Geocoding), dann nach Vorhandensein einer Strasse.
    usort($addresses, static fn(array $a, array $b): int =>
        [$b['category'] === 'LEGAL', $b['street'] !== null] <=> [$a['category'] === 'LEGAL', $a['street'] !== null]);

    $hrId = null;
    $others = $xp->query("//*[local-name()='OtherOrganisationId']");
    if ($others !== false) {
        foreach ($others as $node) {
            if ($node instanceof DOMNode && $val('organisationIdCategory', $node) === 'CH.HR') {
                $hrId = $val('organisationId', $node);
                break;
            }
        }
    }
    $vatNodes = $xp->query("//*[local-name()='uidVat']");
    $vatNode = ($vatNodes !== false && $vatNodes->length > 0) ? $vatNodes->item(0) : null;
    $vatUid = $vatNode instanceof DOMNode ? $val('uidOrganisationId', $vatNode) : null;

    return [
        'name'            => $val('organisationLegalName') ?? $val('organisationName'),
        'additional_name' => $val('organisationAdditionalName'),
        'legal_form'      => $val('legalForm'),
        'hr_id'           => $hrId,
        'uid_status'      => $val('uidregStatusEnterpriseDetail'),
        'public_status'   => $val('uidregPublicStatus'),
        'addresses'       => $addresses,
        'hr_status'       => $val('commercialRegisterStatus'),
        'hr_entry_status' => $val('commercialRegisterEntryStatus'),
        'vat_status'      => $val('vatStatus'),
        'vat_entry_status' => $val('vatEntryStatus'),
        'vat_entry_date'  => $val('vatEntryDate'),
        'vat_uid'         => $vatUid,
    ];
}

/**
 * Gespeicherte BFS-Antwort zu einer UID (Tabelle map_uid) oder null.
 *
 * @return array<string, mixed>|null
 */
function mapLoadUidRow(PDO $pdo, string $digits): ?array
{
    $stmt = $pdo->prepare('SELECT uid, status, legal_name, lat, lon, precision, raw_xml, error, ts_utc FROM map_uid WHERE uid = :uid');
    $stmt->execute([':uid' => $digits]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

/**
 * Menge der UIDs (9 Ziffern => true), die für diese Umgebung auf der Karte
 * stehen. null, wenn die Karte aus ist, die Umgebung nicht dazugehört oder die
 * Datenbank nicht lesbar ist: dann gibt es keine Kartenlinks.
 *
 * @param array<string, mixed> $config
 * @return array<string, true>|null
 */
function mapLocatedUids(array $config, string $envKey): ?array
{
    $mapCfg = is_array($config['map'] ?? null) ? $config['map'] : [];
    if (empty($mapCfg['enabled']) || !in_array($envKey, (array) ($mapCfg['environments'] ?? []), true)) {
        return null;
    }
    try {
        $dbPath = $config['history']['db_path'] ?? __DIR__ . '/storage/history.sqlite';
        if (!is_string($dbPath) || !is_file($dbPath)) {
            return null;
        }
        $pdo = historyDbConnect($dbPath);
        mapEnsureSchema($pdo);
        $stmt = $pdo->prepare("
            SELECT DISTINCT e.uid FROM map_entries e
            JOIN map_uid u ON u.uid = e.uid
            WHERE e.env = :env AND u.status = 'ok' AND u.lat IS NOT NULL AND u.lon IS NOT NULL
        ");
        $stmt->execute([':env' => $envKey]);
        $set = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            if (is_string($uid)) {
                $set[$uid] = true;
            }
        }
        return $set;
    } catch (Throwable) {
        return null;
    }
}

/**
 * Kleine Aktionen hinter einer UID in der Tabelle: Details-Popup (ⓘ) und, wenn
 * die UID auf der Karte steht, ein Link dorthin. Leer, wenn die UID ungültig ist.
 *
 * @param array<string, true>|null $located siehe mapLocatedUids()
 */
function mapUidActionsHtml(string $rawUid, string $envKey, ?array $located): string
{
    $digits = mapNormalizeUid($rawUid);
    if ($digits === null) {
        return '';
    }
    $html = ' <span class="uid-actions">'
        . '<button type="button" class="uid-btn" data-uid-info="' . htmlspecialchars($digits) . '" data-uid-env="' . htmlspecialchars($envKey) . '"'
        . ' title="' . htmlspecialchars(t('uid.details_title')) . '" aria-label="' . htmlspecialchars(t('uid.details_title')) . '">&#9432;</button>';
    if ($located !== null && isset($located[$digits])) {
        $html .= '<a class="uid-btn" href="' . htmlspecialchars('map.php?' . http_build_query(['env' => $envKey, 'focus' => $digits])) . '"'
            . ' title="' . htmlspecialchars(t('uid.show_on_map')) . '" aria-label="' . htmlspecialchars(t('uid.show_on_map')) . '">&#128205;</a>';
    }
    return $html . '</span>';
}

/**
 * Inhalt des UID-Popups (HTML-Fragment, alles escaped). Liest nur die
 * gespeicherte BFS-Antwort, es gibt keine Live-Abfrage.
 *
 * @param array<string, mixed>|null $row Zeile aus map_uid oder null
 */
function mapUidInfoHtml(string $digits, ?array $row, string $envKey, bool $located): string
{
    $e = static fn(?string $v): string => htmlspecialchars((string) $v);
    $uid = mapFormatUid($digits);
    $html = '<div class="uid-info">';
    $dl = static function (array $rows) use ($e): string {
        $out = '<dl class="uid-dl">';
        foreach ($rows as [$label, $value]) {
            if ($value !== null && $value !== '') {
                $out .= '<dt>' . $e($label) . '</dt><dd>' . $value . '</dd>';
            }
        }
        return $out . '</dl>';
    };

    $status = is_array($row) ? (string) ($row['status'] ?? '') : '';
    $details = ($row !== null && is_string($row['raw_xml'] ?? null)) ? mapBfsDetails($row['raw_xml']) : null;

    if ($row === null) {
        $html .= '<p class="uid-note">' . $e(t('uid.not_loaded')) . '</p>';
    } elseif ($status === 'not_found') {
        $html .= '<p class="uid-note">' . $e(t('uid.not_found')) . '</p>';
    } elseif ($details === null) {
        $html .= '<p class="uid-note">' . $e(t('uid.unavailable')) . '</p>';
    } else {
        $addr = $details['addresses'][0] ?? null;
        $street = is_array($addr) ? trim(((string) $addr['street']) . ' ' . ((string) $addr['house_no'])) : '';
        $place = is_array($addr) ? trim(((string) $addr['zip']) . ' ' . ((string) $addr['town'])) : '';
        $addrHtml = $street !== '' || $place !== ''
            ? $e($street) . ($street !== '' && $place !== '' ? '<br>' : '') . $e($place)
              . (is_array($addr) && $addr['canton'] !== null ? ' (' . $e($addr['canton']) . ')' : '')
            : null;
        $others = [];
        foreach (array_slice((array) $details['addresses'], 1) as $a) {
            if (is_array($a)) {
                $line = trim(implode(' ', array_filter([(string) $a['street'], (string) $a['house_no'], ',', (string) $a['zip'], (string) $a['town']])));
                $others[] = $e(trim(($a['category'] !== '' ? $a['category'] . ': ' : '') . str_replace(' ,', ',', $line)));
            }
        }
        $html .= '<h4 class="uid-name">' . $e($details['name'] ?? '') . '</h4>';
        if ($details['additional_name'] !== null) {
            $html .= '<p class="uid-sub">' . $e($details['additional_name']) . '</p>';
        }
        $html .= $dl([
            [t('uid.uid'), $e($uid)],
            [t('uid.legal_form'), $e(mapCodeLabel(MAP_LEGAL_FORMS, $details['legal_form']))],
            [t('uid.address'), $addrHtml],
            [t('uid.other_addresses'), $others === [] ? null : implode('<br>', $others)],
            [t('uid.municipality'), is_array($addr) ? $e($addr['municipality']) : null],
            [t('uid.egid'), is_array($addr) ? $e($addr['egid']) : null],
            [t('uid.address_checked'), is_array($addr) ? $e($addr['last_check']) : null],
            [t('uid.uid_status'), $e(mapCodeLabel(MAP_UID_STATUS, $details['uid_status'])) . ($details['public_status'] !== null ? ' &middot; ' . $e(mapCodeLabel(MAP_PUBLIC_STATUS, $details['public_status'])) : '')],
            [t('uid.commercial_register'), $details['hr_status'] !== null
                ? $e(mapCodeLabel(MAP_REGISTER_STATUS, $details['hr_status']))
                  . ($details['hr_entry_status'] !== null ? ' (' . $e(mapCodeLabel(MAP_ENTRY_STATUS, $details['hr_entry_status'])) . ')' : '')
                  . ($details['hr_id'] !== null ? '<br>' . $e(mapFormatChid($details['hr_id'])) : '')
                : ($details['hr_id'] !== null ? $e(mapFormatChid($details['hr_id'])) : null)],
            [t('uid.vat'), $details['vat_status'] !== null
                ? $e(mapCodeLabel(MAP_REGISTER_STATUS, $details['vat_status']))
                  . ($details['vat_entry_status'] !== null ? ' (' . $e(mapCodeLabel(MAP_ENTRY_STATUS, $details['vat_entry_status'])) . ')' : '')
                  . ($details['vat_entry_date'] !== null ? '<br>' . $e(t('uid.since', [$details['vat_entry_date']])) : '')
                  . ($details['vat_uid'] !== null ? '<br>' . $e(mapFormatUid((string) $details['vat_uid']) . ' MWST/TVA/IVA') : '')
                : null],
        ]);
    }

    if ($row !== null && is_numeric($row['ts_utc'] ?? null)) {
        $html .= '<p class="uid-meta">' . $e(t('uid.fetched', [gmdate('d.m.Y', (int) $row['ts_utc'])])) . '</p>';
    }
    $html .= '<div class="uid-links">'
        . '<a class="uid-link" href="' . $e(mapUidRegisterUrl($digits)) . '" target="_blank" rel="noopener noreferrer">' . $e(t('uid.open_register')) . ' &#8599;</a>';
    if ($located) {
        $html .= ' <a class="uid-link" href="' . $e('map.php?' . http_build_query(['env' => $envKey, 'focus' => $digits])) . '">' . $e(t('uid.show_on_map')) . '</a>';
    }
    return $html . '</div></div>';
}

// ---------------------------------------------------------------------------
// swisstopo Geocoding
// ---------------------------------------------------------------------------

/** @return array{lat: float, lon: float}|null */
function mapInSwitzerland(mixed $lat, mixed $lon): ?array
{
    if (!is_numeric($lat) || !is_numeric($lon)) {
        return null;
    }
    $la = (float) $lat;
    $lo = (float) $lon;
    $b = MAP_CH_BBOX;
    if ($la < $b['lat_min'] || $la > $b['lat_max'] || $lo < $b['lon_min'] || $lo > $b['lon_max']) {
        return null;
    }
    return ['lat' => $la, 'lon' => $lo];
}

/**
 * Eine Suche beim swisstopo SearchServer. Liefert die Treffer (max. $limit) mit
 * plausiblen Koordinaten, jeweils mit Label (HTML entfernt).
 *
 * @return list<array{lat: float, lon: float, label: string}>
 */
function mapGeoSearch(string $endpoint, string $text, string $origins, int $limit = 1): array
{
    $url = $endpoint . '?' . http_build_query([
        'searchText' => $text,
        'type'       => 'locations',
        'origins'    => $origins,
        'limit'      => $limit,
        'sr'         => 4326,
    ]);
    $res = mapHttp($url, null, ['Accept: application/json']);
    if ($res['code'] !== 200) {
        throw new RuntimeException('Geocoder HTTP ' . $res['code']);
    }
    $json = json_decode($res['body'], true);
    if (!is_array($json) || !isset($json['results']) || !is_array($json['results'])) {
        return [];
    }
    $out = [];
    foreach ($json['results'] as $result) {
        if (!is_array($result) || !isset($result['attrs']) || !is_array($result['attrs'])) {
            continue;
        }
        $attrs = $result['attrs'];
        $pos = mapInSwitzerland($attrs['lat'] ?? null, $attrs['lon'] ?? null);
        if ($pos === null) {
            continue;
        }
        $label = isset($attrs['label']) && is_string($attrs['label']) ? trim(strip_tags($attrs['label'])) : '';
        $out[] = $pos + ['label' => $label];
    }
    return $out;
}

/**
 * Passt ein Treffer-Label zum Ort der Adresse? PLZ ODER Ortsname genügt: bei
 * Adressen mit mehreren PLZ im selben Ort (z.B. Chur 7000/7001) unterscheidet
 * sich die PLZ des Treffers sonst von der im UID-Register.
 */
function mapLabelMatchesPlace(string $label, ?string $zip, ?string $town): bool
{
    if ($zip === null && $town === null) {
        return true;
    }
    if ($zip !== null && str_contains($label, $zip)) {
        return true;
    }
    return $town !== null && $town !== '' && mb_stripos($label, $town) !== false;
}

/**
 * Koordinaten zu einer Adresse. Mit Strasse: exakte Adresse (der erste Treffer,
 * dessen Label zum Ort passt, sonst Verdacht auf falschen Ort). Sonst/als
 * Rückfall: der Ortsmittelpunkt (PLZ, dann Gemeinde).
 *
 * @param array{street: ?string, house_no: ?string, zip: ?string, town: ?string, legal_name?: ?string} $addr
 * @param list<string>|null $trace Wenn gesetzt: Zeilen für die Diagnose (--uid-test)
 * @return array{lat: float, lon: float, precision: string}|null
 */
function mapGeocode(array $addr, string $endpoint, string $precision, ?array &$trace = null): ?array
{
    $zip = $addr['zip'] ?? null;
    $town = $addr['town'] ?? null;
    $street = $addr['street'] ?? null;

    if ($precision !== 'municipality' && $street !== null && ($zip !== null || $town !== null)) {
        $text = trim($street . ' ' . ($addr['house_no'] ?? '') . ' ' . ($zip ?? '') . ' ' . ($town ?? ''));
        $hits = mapGeoSearch($endpoint, $text, 'address', 5);
        if ($trace !== null) {
            $trace[] = 'address search "' . $text . '": ' . ($hits === [] ? 'no results' : implode(' | ', array_column($hits, 'label')));
        }
        foreach ($hits as $hit) {
            if (mapLabelMatchesPlace($hit['label'], $zip, $town)) {
                return ['lat' => $hit['lat'], 'lon' => $hit['lon'], 'precision' => 'address'];
            }
        }
    }

    if ($zip !== null) {
        $hits = mapGeoSearch($endpoint, $zip . ($town !== null ? ' ' . $town : ''), 'zipcode');
        if ($trace !== null) {
            $trace[] = 'zipcode search: ' . ($hits === [] ? 'no results' : $hits[0]['label']);
        }
        if ($hits !== []) {
            return ['lat' => $hits[0]['lat'], 'lon' => $hits[0]['lon'], 'precision' => 'place'];
        }
    }
    if ($town !== null) {
        $hits = mapGeoSearch($endpoint, $town, 'gg25');
        if ($trace !== null) {
            $trace[] = 'municipality search: ' . ($hits === [] ? 'no results' : $hits[0]['label']);
        }
        if ($hits !== []) {
            return ['lat' => $hits[0]['lat'], 'lon' => $hits[0]['lon'], 'precision' => 'place'];
        }
    }
    return null;
}

// ---------------------------------------------------------------------------
// Persistenz
// ---------------------------------------------------------------------------

/**
 * Fragt eine UID ab (BFS + Geocoding) und speichert das Ergebnis in map_uid.
 * Gibt den gespeicherten Status zurück. Wirft nur bei rate_limit, damit der
 * Aufrufer die restlichen UIDs auf die nächste Nacht verschieben kann.
 *
 * @param array<string, mixed> $mapCfg Konfiguration 'map'
 */
function mapResolveUid(PDO $pdo, string $digits, array $mapCfg, int $now): string
{
    $record = [
        'status' => 'error', 'legal_name' => null, 'street' => null, 'house_no' => null,
        'zip' => null, 'town' => null, 'lat' => null, 'lon' => null, 'precision' => null,
        'raw_xml' => null, 'error' => null,
    ];

    try {
        $xml = mapBfsLookup($digits, (string) ($mapCfg['bfs_endpoint'] ?? ''));
        $record['raw_xml'] = $xml;
        $parsed = mapBfsParse($xml);
        if ($parsed === null) {
            $record['error'] = 'BFS response is not valid XML';
        } else {
            $record = array_merge($record, $parsed);
            if ($parsed['zip'] === null && $parsed['town'] === null) {
                $record['status'] = 'no_address';
            } else {
                $geo = mapGeocode($parsed, (string) ($mapCfg['geocoder_endpoint'] ?? ''), (string) ($mapCfg['precision'] ?? 'exact'));
                if ($geo === null) {
                    $record['status'] = 'no_address';
                    $record['error'] = 'address not found by geocoder';
                } else {
                    $record['status'] = 'ok';
                    $record['lat'] = $geo['lat'];
                    $record['lon'] = $geo['lon'];
                    $record['precision'] = $geo['precision'];
                }
            }
        }
    } catch (RuntimeException $e) {
        $msg = $e->getMessage();
        if (str_starts_with($msg, 'rate_limit:')) {
            throw $e;
        }
        $record['status'] = str_starts_with($msg, 'not_found:') ? 'not_found' : 'error';
        $record['error'] = $msg;
    }

    $stmt = $pdo->prepare('
        INSERT OR REPLACE INTO map_uid
            (uid, status, legal_name, street, house_no, zip, town, lat, lon, precision, raw_xml, error, ts_utc)
        VALUES
            (:uid, :status, :legal_name, :street, :house_no, :zip, :town, :lat, :lon, :precision, :raw_xml, :error, :ts)
    ');
    $stmt->execute([
        ':uid'        => $digits,
        ':status'     => $record['status'],
        ':legal_name' => $record['legal_name'],
        ':street'     => $record['street'],
        ':house_no'   => $record['house_no'],
        ':zip'        => $record['zip'],
        ':town'       => $record['town'],
        ':lat'        => $record['lat'],
        ':lon'        => $record['lon'],
        ':precision'  => $record['precision'],
        ':raw_xml'    => $record['raw_xml'],
        ':error'      => $record['error'],
        ':ts'         => $now,
    ]);
    return $record['status'];
}

/**
 * Versucht für bereits gespeicherte UIDs, die nur auf den Ortsmittelpunkt
 * kommen, obwohl eine Strasse bekannt ist, erneut die exakte Adresse zu finden
 * (nur Geocoder, KEINE neue BFS-Abfrage) — z.B. nach einer Verbesserung der
 * Zuordnung. Gibt die Anzahl verbesserter UIDs zurück.
 *
 * @param array<string, mixed> $mapCfg
 */
function mapRegeocode(PDO $pdo, array $mapCfg): int
{
    if ((string) ($mapCfg['precision'] ?? 'exact') === 'municipality') {
        return 0;
    }
    $rows = $pdo->query("SELECT uid, street, house_no, zip, town FROM map_uid WHERE status = 'ok' AND precision = 'place' AND street IS NOT NULL");
    if ($rows === false) {
        return 0;
    }
    $upd = $pdo->prepare("UPDATE map_uid SET lat = :lat, lon = :lon, precision = 'address' WHERE uid = :uid");
    $improved = 0;
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
        try {
            $geo = mapGeocode([
                'street'   => (string) $r['street'],
                'house_no' => $r['house_no'] !== null ? (string) $r['house_no'] : null,
                'zip'      => $r['zip'] !== null ? (string) $r['zip'] : null,
                'town'     => $r['town'] !== null ? (string) $r['town'] : null,
            ], (string) ($mapCfg['geocoder_endpoint'] ?? ''), 'exact');
        } catch (RuntimeException) {
            continue;
        }
        if ($geo !== null && $geo['precision'] === 'address') {
            $upd->execute([':lat' => $geo['lat'], ':lon' => $geo['lon'], ':uid' => (string) $r['uid']]);
            $improved++;
        }
    }
    return $improved;
}

/**
 * Welche UIDs müssen (neu) abgefragt werden? Unbekannte immer; bekannte erst
 * nach 'refresh_days' (ok/no_address) bzw. 'retry_not_found_days' (not_found);
 * Fehler jede Nacht erneut.
 *
 * @param list<string> $uids
 * @param array<string, mixed> $mapCfg
 * @return list<string>
 */
function mapUidsDue(PDO $pdo, array $uids, array $mapCfg, int $now): array
{
    $refresh = max(1, (int) ($mapCfg['refresh_days'] ?? 90)) * 86400;
    $retryNf = max(1, (int) ($mapCfg['retry_not_found_days'] ?? 7)) * 86400;

    $known = [];
    foreach ($pdo->query('SELECT uid, status, ts_utc FROM map_uid') ?: [] as $row) {
        $known[(string) $row['uid']] = ['status' => (string) $row['status'], 'ts' => (int) $row['ts_utc']];
    }

    $due = [];
    foreach ($uids as $uid) {
        $k = $known[$uid] ?? null;
        if ($k === null || $k['status'] === 'error') {
            $due[] = $uid;
        } elseif ($k['status'] === 'not_found') {
            if ($now - $k['ts'] >= $retryNf) {
                $due[] = $uid;
            }
        } elseif ($now - $k['ts'] >= $refresh) {
            $due[] = $uid;
        }
    }
    return $due;
}

/**
 * Ersetzt die map_entries einer Umgebung durch die aktuelle Registry-Liste
 * (verschwundene Einträge verschwinden damit auch von der Karte).
 *
 * @param list<array{did: string, name: string, uid_raw: ?string, uid: ?string}> $rows
 */
function mapReplaceEntries(PDO $pdo, string $env, array $rows, int $now): void
{
    $pdo->beginTransaction();
    try {
        $del = $pdo->prepare('DELETE FROM map_entries WHERE env = :env');
        $del->execute([':env' => $env]);
        $ins = $pdo->prepare('
            INSERT OR REPLACE INTO map_entries (env, did, name, uid_raw, uid, seen_ts)
            VALUES (:env, :did, :name, :uid_raw, :uid, :ts)
        ');
        foreach ($rows as $r) {
            $ins->execute([':env' => $env, ':did' => $r['did'], ':name' => $r['name'], ':uid_raw' => $r['uid_raw'], ':uid' => $r['uid'], ':ts' => $now]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

/**
 * Reduziert idTS-Einträge auf eine Zeile pro DID. Gibt es mehrere Statements
 * zur selben DID, gewinnt eines mit gültiger UID.
 *
 * @param list<array<string, mixed>> $entries
 * @return list<array{did: string, name: string, uid_raw: ?string, uid: ?string}>
 */
function mapRowsFromEntries(array $entries): array
{
    $byDid = [];
    foreach ($entries as $entry) {
        $did = $entry['sub'] ?? null;
        if (!is_string($did) || $did === '') {
            continue;
        }
        $u = mapExtractUid($entry);
        $row = ['did' => $did, 'name' => mapEntityName($entry), 'uid_raw' => $u['raw'], 'uid' => $u['uid']];
        $prev = $byDid[$did] ?? null;
        if ($prev === null || ($prev['uid'] === null && $row['uid'] !== null)) {
            $byDid[$did] = $row;
        }
    }
    return array_values($byDid);
}

/**
 * Daten für die Kartenseite: Einträge einer Umgebung samt Ergebnis der UID-Abfrage.
 * Gruppiert pro UID (mehrere DIDs derselben Firma → ein Pin, mehrere Namen).
 *
 * @return array{located: list<array<string, mixed>>, unlocated: list<array<string, mixed>>}
 */
function mapLoadForEnv(PDO $pdo, string $env, string $precision): array
{
    $stmt = $pdo->prepare('
        SELECT e.did, e.name, e.uid_raw, e.uid,
               u.status, u.legal_name, u.street, u.house_no, u.zip, u.town, u.lat, u.lon, u.precision
        FROM map_entries e
        LEFT JOIN map_uid u ON u.uid = e.uid
        WHERE e.env = :env
        ORDER BY e.name COLLATE NOCASE
    ');
    $stmt->execute([':env' => $env]);

    $located = [];
    $unlocated = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $name = (string) $r['name'] !== '' ? (string) $r['name'] : (string) ($r['legal_name'] ?? $r['did']);
        if ($r['status'] === 'ok' && $r['lat'] !== null && $r['lon'] !== null) {
            $uid = (string) $r['uid'];
            // Bei "municipality" wird nie eine Strasse ausgeliefert, auch wenn eine
            // frühere Abfrage mit exakten Koordinaten gespeichert wurde.
            $exact = $precision !== 'municipality';
            $located[$uid]['uid'] = mapFormatUid($uid);
            $located[$uid]['lat'] = (float) $r['lat'];
            $located[$uid]['lon'] = (float) $r['lon'];
            $located[$uid]['address'] = mapAddressLabel($r, $exact);
            $located[$uid]['approx'] = !$exact || $r['precision'] !== 'address';
            $located[$uid]['names'][] = ['name' => $name, 'did' => (string) $r['did']];
            continue;
        }
        if ($r['uid'] === null) {
            $reason = $r['uid_raw'] === null ? 'no_uid' : 'invalid_uid';
        } elseif ($r['status'] === null) {
            $reason = 'pending';
        } else {
            $reason = (string) $r['status'];
        }
        $unlocated[] = [
            'name'   => $name,
            'did'    => (string) $r['did'],
            'uid'    => $r['uid'] !== null ? mapFormatUid((string) $r['uid']) : ($r['uid_raw'] ?? null),
            'reason' => $reason,
        ];
    }
    return ['located' => array_values($located), 'unlocated' => $unlocated];
}

/** @param array<string, mixed> $r */
function mapAddressLabel(array $r, bool $exact): string
{
    $place = trim(((string) ($r['zip'] ?? '')) . ' ' . ((string) ($r['town'] ?? '')));
    if (!$exact || ($r['street'] ?? null) === null || $r['precision'] !== 'address') {
        return $place;
    }
    $line = trim(((string) $r['street']) . ' ' . ((string) ($r['house_no'] ?? '')));
    return $line . ($place !== '' ? ', ' . $place : '');
}

// ---------------------------------------------------------------------------
// Cron-Schritt
// ---------------------------------------------------------------------------

/**
 * Nächtlicher Schritt für collect.php. Gibt die Anzahl Fehler zurück.
 *
 * @param array<string, mixed> $config
 * @param callable(string): void $log
 */
function mapCollect(PDO $pdo, array $config, callable $log): int
{
    $mapCfg = $config['map'] ?? [];
    if (!is_array($mapCfg) || empty($mapCfg['enabled'])) {
        $log('[map] disabled');
        return 0;
    }
    $envs = (array) ($mapCfg['environments'] ?? []);
    $apiCfg = $config['apis']['idTS'] ?? null;
    if (!is_array($apiCfg)) {
        $log('[map] ERROR: idTS API not configured');
        return 1;
    }
    // Keine Zeilen-Status-Abfragen (Statuslisten) nötig — nur Name + UID.
    unset($apiCfg['row_status']);

    mapEnsureSchema($pdo);
    $now = time();
    $errors = 0;
    $uidSet = [];

    foreach ($envs as $envKey) {
        $envCfg = $config['environments'][$envKey] ?? null;
        if (!is_array($envCfg)) {
            continue;
        }
        try {
            $res = fetchAllEntries((string) $envKey, (string) $envCfg['base_url'], $apiCfg, $config['apis'], 0);
            $rows = mapRowsFromEntries(array_values(array_filter($res['entries'], 'is_array')));
            mapReplaceEntries($pdo, (string) $envKey, $rows, $now);
            $withUid = 0;
            foreach ($rows as $r) {
                if ($r['uid'] !== null) {
                    $uidSet[$r['uid']] = true;
                    $withUid++;
                }
            }
            $log("[map/$envKey] " . count($rows) . " entries, $withUid with valid UID");
        } catch (Throwable $e) {
            $errors++;
            $log("[map/$envKey] ERROR: " . $e->getMessage());
        }
    }

    $improved = mapRegeocode($pdo, $mapCfg);
    if ($improved > 0) {
        $log("[map] $improved UID(s) upgraded from place centre to exact address");
    }

    $due = mapUidsDue($pdo, array_map('strval', array_keys($uidSet)), $mapCfg, $now);
    $log('[map] ' . count($due) . ' UID(s) to look up');

    $pauseUs = max(0, (int) ($mapCfg['pause_ms'] ?? 250)) * 1000;
    $counts = [];
    foreach ($due as $uid) {
        try {
            $status = mapResolveUid($pdo, $uid, $mapCfg, time());
        } catch (RuntimeException $e) {
            // Abfragelimit des BFS: Rest in der nächsten Nacht.
            $errors++;
            $log('[map] BFS rate limit reached, remaining UIDs are retried tomorrow (' . $e->getMessage() . ')');
            break;
        }
        $counts[$status] = ($counts[$status] ?? 0) + 1;
        if ($status === 'error') {
            $errors++;
        }
        if ($pauseUs > 0) {
            usleep($pauseUs);
        }
    }
    $summary = [];
    foreach ($counts as $s => $n) {
        $summary[] = "$s=$n";
    }
    $log('[map] done: ' . ($summary === [] ? 'nothing to do' : implode(', ', $summary)));
    return $errors;
}
