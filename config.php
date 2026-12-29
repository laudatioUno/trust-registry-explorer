<?php
/**
 * Zentrale Konfiguration für den swiyu Trust Registry Explorer.
 * Neue Umgebung: einfach in 'environments' ergänzen.
 * Neue API: einfach in 'apis' ergänzen (siehe bestehende Einträge als Vorlage).
 *
 * mode:
 *   'single_jwt_list'  -> Endpoint liefert EIN JWT, das eine Liste im Payload enthält
 *                         (z.B. ncTLS: non_compliant_actors, piTLS: vct_values)
 *   'paginated_jwt'     -> Endpoint liefert {"content":[JWT,...],"page":{...}} und
 *                         unterstützt ?page=&size= (vqPS, piaTS, pvaTS)
 *
 * columns: Liste von ['key' => <Punkt-Pfad im Payload>, 'label' => <Spaltentitel>, 'type' => text|unix|iso|list]
 *   - 'unix'  = Unix-Timestamp (int), wird in Europe/Zurich lesbar formatiert
 *   - 'iso'   = ISO-8601 Zeitstring, wird in Europe/Zurich lesbar formatiert
 *   - 'list'  = Array von Strings, wird kommagetrennt dargestellt
 *   - 'text'  = Default, wird als String dargestellt
 *
 * Spaltentitel/Beschreibungen, die bereits rein englisch/technisch sind
 * (z.B. "Status", "DID", API-Beschreibungen), stehen hier direkt als Literal
 * — identisch in beiden Sprachen, kein Übersetzungs-Key nötig. Nur die
 * tatsächlich deutschen Originaltexte laufen über t() (siehe lang.php).
 * Setzt voraus, dass i18n.php VOR dieser Datei geladen wurde (index.php/
 * history.php tun das bereits als allerersten Require).
 */

$config = [

    // Anwendungsversion (Semantic Versioning). Wird in der Fusszeile angezeigt
    // und von der GitHub-Action .github/workflows/release.yml gelesen: ändert
    // sich dieser Wert auf main, entsteht automatisch Tag + Release (+ ZIP).
    // Nur im Release-PR anpassen.
    'version'  => '1.2.25',
    'repo_url' => 'https://github.com/laudatioUno/trust-registry-explorer',

    // base_url:          Trust Registry (idTS, ncTLS, ... Trust Statements)
    // base_registry_url: Base Registry derselben Umgebung (did.jsonl pro DID,
    //                    siehe 'base_registry' unten)
    // 'label' ist der angezeigte Name: "Production" und "Sandbox" (so heissen die
    // beiden Umgebungen auch in der swiyu-Dokumentation). Die Array-Schlüssel
    // PROD und INT-PROD sind die internen Codenamen und bleiben unverändert,
    // damit bestehende URLs (?env=PROD), die gesammelte History und die
    // lokale Konfiguration weiter funktionieren.
    // Hier stehen nur die öffentlichen Umgebungen. Weitere (z.B. interne
    // Vorsysteme) gehören NICHT ins Repository, sondern pro Installation in
    // storage/config.local.php (siehe Ende dieser Datei und README).
    'environments' => [
        'PROD'     => ['label' => 'Production', 'base_url' => 'https://trust-reg.trust-infra.swiyu.admin.ch', 'base_registry_url' => 'https://identifier-reg.trust-infra.swiyu.admin.ch'],
        'INT-PROD' => ['label' => 'Sandbox',    'base_url' => 'https://trust-reg.trust-infra.swiyu-int.admin.ch', 'base_registry_url' => 'https://identifier-reg.trust-infra.swiyu-int.admin.ch'],
    ],

    // Base Registry: pro DID wird das did.jsonl (did:tdw 0.3 und did:webvh 1.0)
    // über die UUID aus dem letzten DID-Segment abgerufen:
    //   did:tdw:<scid>:<host>:api:v1:did:<UUID>  ->  <base_registry_url>/api/v1/did/<UUID>/did.jsonl
    // Nur DIDs, deren Host zu base_registry_url der Umgebung passt, werden
    // abgefragt (alle anderen gelten als "External DID").
    'base_registry' => [
        'path_template'  => '/api/v1/did/%s/did.jsonl',
    ],

    'apis' => [

        'idTS' => [
            'label'       => 'idTS',
            'description' => 'Identity Trust Statement',
            'path'        => '/api/v2/identity-trust-statement',
            'mode'        => 'paginated_jwt',
            // Zeilen sind aufklappbar und zeigen dann alle im JWT vorhandenen
            // Felder inkl. aller Sprachvarianten von entity_name.
            'expandable'  => true,
            // Hier hat JEDE Zeile ihre eigene Status-List-Referenz (anders als
            // list_meta bei ncTLS/piTLS, wo es nur eine für die ganze Liste gibt).
            'row_status'  => true,
            // Zusätzliche Spalte "Base Registry" (Anzahl Versionen im DID-Log, per
            // AJAX nachgeladen) + Tab "Base Registry" in der aufgeklappten Zeile.
            // Wert = Feld im Eintrag, das die DID trägt.
            'base_registry_did_field' => 'sub',
            // Steht die DID (Feld 'sub') auf dieser Liste, zeigt die Zeile ein Badge
            // und im aufgeklappten Detail Meldedatum und Grund (siehe result_view.php).
            'flag_from'   => 'ncTLS',
            'columns'     => [
                ['key' => 'entity_name',    'label' => 'Entity Name',      'type' => 'text'],
                ['key' => 'is_state_actor', 'label' => 'is_state_actor',   'type' => 'raw_bool'],
                ['key' => 'registry_ids',   'label' => 'Registry IDs',     'type' => 'registry_ids'],
                ['key' => 'iat',            'label' => t('col.issued_at'), 'type' => 'unix'],
                ['key' => '_jwt', 'label' => t('col.size'), 'type' => 'jwt_size', 'class' => 'cell-num'],
                ['key' => '_status_value',  'label' => t('common.status'),           'type' => 'status_badge'],
                ['key' => 'validity',       'label' => t('common.validity'),         'type' => 'validity_badge'],
            ],
            'doc_url'     => 'https://swiyu-admin-ch.github.io/specifications/trust-protocol-v2-0/#identity-trust-statement-idts',
        ],

        'ncTLS' => [
            'label'             => 'ncTLS',
            'description'       => 'Non-Compliance Trust List',
            'path'              => '/api/v2/non-compliance-trust-list',
            'mode'              => 'single_jwt_list',
            'list_field'        => 'non_compliant_actors',
            // nbf/exp/iat + aufgelöster Status gelten hier für die GESAMTE Liste
            // (ein JWT, eine Statusliste) — werden oberhalb der Tabelle angezeigt.
            'list_meta'         => true,
            // DID-Feld heisst hier 'actor' (nicht 'sub' wie bei den meisten
            // anderen APIs) — Name wird trotzdem über idTS nachgeschlagen.
            'enrich_name_from'  => 'idTS',
            'enrich_did_field'  => 'actor',
            'columns'           => [
                ['key' => 'actor',        'label' => 'Actor (DID)',      'type' => 'text', 'class' => 'cell-did'],
                ['key' => '_entity_name', 'label' => 'Name (from idTS)', 'type' => 'text'],
                ['key' => 'flagged_at',   'label' => t('col.flagged_at'), 'type' => 'iso'],
                ['key' => 'reason#de-CH', 'label' => t('col.reason_de'), 'type' => 'text'],
                ['key' => 'reason#en-CH', 'label' => t('col.reason_en'), 'type' => 'text'],
                ['key' => 'reason#fr-CH', 'label' => t('col.reason_fr'), 'type' => 'text'],
                ['key' => 'reason#it-CH', 'label' => t('col.reason_it'), 'type' => 'text'],
                ['key' => 'reason#rm-CH', 'label' => t('col.reason_rm'), 'type' => 'text'],
            ],
            'doc_url'           => 'https://swiyu-admin-ch.github.io/specifications/trust-protocol-v2-0/#non-compliance-trust-list-statement-nctls',
        ],

        'piTLS' => [
            'label'       => 'piTLS',
            'description' => 'Protected Issuance Trust List',
            'path'        => '/api/v2/protected-issuance-trust-list',
            'mode'        => 'single_jwt_list',
            'list_field'  => 'vct_values',
            // nbf/exp/iat + aufgelöster Status gelten für die GESAMTE Liste,
            // gleiches Panel-Design wie bei ncTLS.
            'list_meta'   => true,
            'scalar_list' => true,
            // Verknüpfung mit piaTS: jedes VCT hier wird gegen piaTS'
            // can_issue-Felder gezählt (siehe attachIssuerCounts()). Zeile
            // aufklappbar (Klick auf Zeile) zeigt die gefundenen Issuer inline;
            // Klick auf die Zahl selbst springt stattdessen zu piaTS (vorgefiltert).
            'expandable'        => true,
            'issuer_count_from' => 'piaTS',
            'columns'     => [
                ['key' => 'value',         'label' => t('col.vct_value'),           'type' => 'text'],
                ['key' => '_issuer_count', 'label' => t('col.issuer_count'), 'type' => 'issuer_count'],
            ],
            'doc_url'           => 'https://swiyu-admin-ch.github.io/specifications/trust-protocol-v2-0/#protected-issuance-trust-list-statement-pitls',
        ],

        'vqPS' => [
            'label'             => 'vqPS',
            'description'       => 'Verification Query Public Statement',
            'path'              => '/api/v2/verification-query-public-statement',
            'mode'              => 'paginated_jwt',
            // Zeilen sind aufklappbar (siehe index.php) und zeigen dann alle JWT-Felder.
            'expandable'        => true,
            // Der JWT-Header ist bei jedem Eintrag identisch (derselbe Issuer-Key) —
            // bietet keinen Mehrwert pro Zeile, daher in der Detailansicht ausgeblendet.
            'show_header'       => false,
            'enrich_name_from'  => 'idTS',
            'columns'           => [
                ['key' => '_entity_name', 'label' => 'Name (from idTS)', 'type' => 'text'],
                ['key' => 'vct_values',   'label' => 'VCT Values',       'type' => 'vct_values'],
                ['key' => 'request.query.credentials.0.format', 'label' => 'Format', 'type' => 'text'],
                ['key' => 'iat',          'label' => t('col.issued_at'), 'type' => 'unix'],
                ['key' => '_jwt', 'label' => t('col.size'), 'type' => 'jwt_size', 'class' => 'cell-num'],
                ['key' => 'validity',     'label' => t('common.validity'),         'type' => 'validity_badge'],
            ],
            'doc_url'           => 'https://swiyu-admin-ch.github.io/specifications/trust-protocol-v2-0/#verification-query-public-statement-vqps',
        ],

        'piaTS' => [
            'label'             => 'piaTS',
            'description'       => 'Protected Issuance Authorization Trust Statement',
            'path'              => '/api/v2/protected-issuance-authorization-trust-statement',
            'mode'              => 'paginated_jwt',
            'expandable'        => true,
            'row_status'        => true,
            'enrich_name_from'  => 'idTS',
            // Header ist bei jedem Eintrag identisch (gleicher Issuer-Key) —
            // kein Mehrwert pro Zeile, daher in der Detailansicht ausgeblendet.
            'show_header'       => false,
            'columns'           => [
                ['key' => '_entity_name', 'label' => 'Name (from idTS)',      'type' => 'text'],
                ['key' => 'can_issue',    'label' => 'Can Issue',             'type' => 'can_issue'],
                ['key' => 'iat',          'label' => t('col.issued_at'),      'type' => 'unix'],
                ['key' => '_jwt', 'label' => t('col.size'), 'type' => 'jwt_size', 'class' => 'cell-num'],
                ['key' => '_status_value','label' => t('common.status'), 'type' => 'status_badge'],
                ['key' => 'validity',     'label' => t('common.validity'),              'type' => 'validity_badge'],
            ],
            'doc_url'           => 'https://swiyu-admin-ch.github.io/specifications/trust-protocol-v2-0/#protected-issuance-authorization-trust-statement-piats',
        ],

        'pvaTS' => [
            'label'             => 'pvaTS',
            'description'       => 'Protected Verification Authorization Trust Statement',
            'path'              => '/api/v2/protected-verification-authorization-trust-statement',
            'mode'              => 'paginated_jwt',
            // Jede Zeile ist ein eigenständiges JWT mit eigenem Status (wie idTS) —
            // daher row_status statt list_meta. Zusätzlich wird der Name über die
            // DID aus den idTS-Einträgen derselben Umgebung nachgeschlagen.
            'expandable'        => true,
            'row_status'        => true,
            'enrich_name_from'  => 'idTS',
            'columns'           => [
                ['key' => 'sub',               'label' => 'DID',                'type' => 'text', 'class' => 'cell-did'],
                ['key' => '_entity_name',      'label' => 'Name (from idTS)',    'type' => 'text'],
                ['key' => 'authorized_fields', 'label' => 'Authorized Fields',   'type' => 'list'],
                ['key' => 'iat',               'label' => t('col.issued_at'),    'type' => 'unix'],
                ['key' => '_jwt', 'label' => t('col.size'), 'type' => 'jwt_size', 'class' => 'cell-num'],
                ['key' => '_status_value',     'label' => t('common.status'),              'type' => 'status_badge'],
                ['key' => 'validity',          'label' => t('common.validity'),            'type' => 'validity_badge'],
            ],
            'doc_url'           => 'https://swiyu-admin-ch.github.io/specifications/trust-protocol-v2-0/#protected-verification-authorization-trust-statement-pvats',
        ],

    ],

    // Anzahl Einträge pro angezeigter Seite (nach Suche/Filterung) — Startwert,
    // wird bei jedem Umgebungs-/API-Wechsel wieder auf diesen Wert zurückgesetzt.
    'page_size' => 20,

    // Zur Auswahl stehende Seitengrössen (Dropdown in der Pagination-Leiste)
    'page_size_options' => [20, 50, 100, 200],

    // Wie lange der Session-Cache pro Umgebung+API gültig ist, bevor
    // ohne expliziten "Refresh"-Klick automatisch neu geladen wird (Sekunden)
    'cache_ttl' => 300,

    // Dokumentations-Links: generischer Overview-Link (im Seitenkopf, API-
    // unabhängig) sowie pro API ein 'doc_url' (siehe oben bei den APIs),
    // der als "Spec"-Button in der Toolbar neben "Refresh" erscheint.
    'docs' => [
        'overview_url' => 'https://swiyu-admin-ch.github.io/introduction/#trust-in-the-swiyu-ecosystem',
    ],

    // Karte (Tab "Karte"): Orte der idTS-Einträge, ermittelt über die UID
    // (registry_ids, type=UID) aus dem öffentlichen UID-Register des BFS und
    // swisstopo-Geocoding. Befüllt vom nächtlichen collect.php.
    'map' => [
        'enabled'      => true,
        // Nur diese Umgebungen (Schlüssel aus 'environments').
        'environments' => ['PROD', 'INT-PROD'],
        // 'exact'        = Pin an der Adresse aus dem UID-Register (Strasse + Nr.)
        // 'municipality' = nur Ortsmittelpunkt (PLZ/Ort), keine Strassenadresse
        // Fehlt die Strasse, gilt immer der Ortsmittelpunkt.
        'precision'    => 'exact',
        // Eine UID wird nur einmal abgefragt und erst nach so vielen Tagen erneut
        // (Adressänderungen); nicht gefundene UIDs nach 'retry_not_found_days'.
        'refresh_days'         => 90,
        'retry_not_found_days' => 7,
        // Pause zwischen zwei BFS-Abfragen (Millisekunden), schont das Abfragelimit.
        'pause_ms'     => 250,
        // BFS UID PublicServices (SOAP). Test-System: https://www.uid-wse-a.admin.ch/V5.0/PublicServices.svc
        'bfs_endpoint'      => 'https://www.uid-wse.admin.ch/V5.0/PublicServices.svc',
        // swisstopo Geocoding (kostenlos, kein Schlüssel).
        'geocoder_endpoint' => 'https://api3.geo.admin.ch/rest/services/ech/SearchServer',
        // Kartenkacheln (OpenStreetMap) und Attribution.
        'tile_url'          => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
        'tile_attribution'  => '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
    ],

    // Saisonales Gimmick im Seitenkopf (Neujahr): 'auto' | 'off' | 'newyear' (immer, zum Testen).
    'seasonal' => 'auto',

    // KI-Unterstützung (Cloudflare Workers AI). Standardmässig AUS. Aktivieren
    // und Zugangsdaten gehören in storage/config.local.php (nicht ins
    // Repository), z.B.:
    //   'ai' => ['enabled' => true, 'account_id' => '…', 'api_token' => '…', 'model' => '@cf/…']
    // Die KI formuliert nur Text und übersetzt Suchanfragen in bestehende
    // Filter; Status und Prüfungen bleiben normaler Code. Ohne Konto-ID und
    // Token bleibt die Funktion aus.
    'ai' => [
        'enabled'      => false,
        'account_id'   => '',
        'api_token'    => '',
        'model'        => '@cf/zai-org/glm-4.7-flash',    // Modell-ID aus dem Cloudflare-Katalog; für die Suche muss das Modell den JSON-Modus unterstützen
        'api_base'     => 'https://api.cloudflare.com',
        'timeout'      => 30,
        'daily_limit'  => 200,   // KI-Aufrufe pro Tag insgesamt (Cache-Treffer zählen nicht)
        'per_ip_limit' => 20,    // KI-Aufrufe pro Besucher und Stunde
        'cache_days'   => 30,    // Aufbewahrung gecachter Antworten
    ],

    // History-Feature: Ablage der nächtlich per Cronjob (collect.php)
    // gesammelten Trust-Statement-Zählungen (SQLite, filebasiert).
    'history' => [
        // Pfad zur SQLite-Datenbank. Verzeichnis muss für den Cron-User
        // (collect.php) und den Webserver-User (history.php) beschreibbar
        // bzw. lesbar sein.
        'db_path' => __DIR__ . '/storage/history.sqlite',

        // Zeitraum-Presets für die History-Ansicht (Dropdown), Schlüssel
        // 'custom' schaltet die Von/Bis-Datumsfelder frei.
        'range_options' => [
            '7d'     => t('range.7d'),
            '30d'    => t('range.30d'),
            '90d'    => t('range.90d'),
            '1y'     => t('range.1y'),
            'all'    => t('range.all'),
            'custom' => t('range.custom'),
        ],
    ],
];

// ---------------------------------------------------------------------------
// Lokale Konfiguration (optional, nicht im Repository)
//
// Existiert storage/config.local.php, wird sie über die obige Konfiguration
// gelegt. Sie liefert ein Array in derselben Struktur, z.B. zusätzliche
// Umgebungen:
//
//   <?php
//   return [
//       'environments' => [
//           'MY-ENV' => ['label' => 'MY-ENV', 'base_url' => 'https://...', 'base_registry_url' => 'https://...'],
//       ],
//       // optional: Reihenfolge der Tabs (die erste ist die Standard-Umgebung)
//       'environment_order' => ['MY-ENV', 'PROD', 'INT-PROD'],
//   ];
//
// Verschachtelte Schlüssel (z.B. 'environments', 'history') werden pro Eintrag
// zusammengeführt, Listen und einfache Werte ersetzt. Die Datei ist per
// .gitignore ausgeschlossen und wird von Deployments nicht überschrieben.
// Ein Fehler darin legt die Anwendung nicht lahm: er wird protokolliert und
// die Basis-Konfiguration bleibt aktiv.
// ---------------------------------------------------------------------------
$localFile = __DIR__ . '/storage/config.local.php';
if (is_file($localFile)) {
    try {
        $local = (static function (string $file): mixed {
            /** @psalm-suppress UnresolvableInclude */
            return require $file;
        })($localFile);
        if (is_array($local)) {
            $order = $local['environment_order'] ?? null;
            unset($local['environment_order']);
            foreach ($local as $key => $value) {
                $isMap = static fn(mixed $v): bool => is_array($v) && ($v === [] || array_keys($v) !== range(0, count($v) - 1));
                $config[$key] = (is_array($value) && $isMap($value) && isset($config[$key]) && is_array($config[$key]) && $isMap($config[$key]))
                    ? array_replace_recursive($config[$key], $value)
                    : $value;
            }
            if (is_array($order)) {
                $sorted = [];
                foreach ($order as $envKey) {
                    if (isset($config['environments'][$envKey])) {
                        $sorted[$envKey] = $config['environments'][$envKey];
                    }
                }
                $config['environments'] = $sorted + $config['environments'];
            }
        }
    } catch (\Throwable $e) {
        error_log('config.local.php ignored: ' . $e->getMessage());
    }
}

return $config;
