<?php
declare(strict_types=1);

require __DIR__ . '/i18n.php';
require __DIR__ . '/functions.php';
require_once __DIR__ . '/map_data.php';
require_once __DIR__ . '/ai_client.php';
require __DIR__ . '/result_view.php';
$config = require __DIR__ . '/config.php';

// ---- Alte DID-Links (index.php?did=…&did_env=…) leben in inspect.php weiter ----
$legacyDid = trim(requestString($_GET, 'did'));
if ($legacyDid !== '') {
    $redirect = ['did' => $legacyDid];
    $legacyEnv = requestString($_GET, 'did_env', requestString($_GET, 'env'));
    if ($legacyEnv !== '') {
        $redirect['env'] = $legacyEnv;
    }
    header('Location: inspect.php?' . http_build_query($redirect), true, 302);
    exit;
}

// ---- Parameter aus der URL lesen ----

// env/api werden nicht aus der Eingabe übernommen, sondern per Allowlist aus den
// Konfigurationsschlüsseln gewählt: so ist der Wert garantiert einer der bekannten
// Schlüssel (und für die statische Analyse nicht mehr "tainted").
$requestedEnv = requestString($_GET, 'env');
$requestedApi = requestString($_GET, 'api');
$environments = is_array($config['environments']) ? $config['environments'] : [];
$envKey = (string) array_key_first($environments);
foreach ($environments as $knownEnv => $_) {
    if ((string) $knownEnv === $requestedEnv) {
        $envKey = (string) $knownEnv;
        break;
    }
}

$apiKey = null;
foreach ($config['apis'] as $knownApi => $_) {
    if ((string) $knownApi === $requestedApi) {
        $apiKey = (string) $knownApi;
        break;
    }
}

$query = trim(requestString($_GET, 'q'));
$page  = max(0, requestInt($_GET, 'p'));
$forceRefresh = isset($_GET['refresh']);

// Seitengrösse: wählbar (20/50/100/200), fällt aber bei jeder Navigation, die
// diesen Wert nicht explizit mitgibt (z.B. Umgebungs-/API-Wechsel), auf den
// Standardwert aus config.php zurück — kein dauerhaftes Merken gewünscht.
$pageSizeOptions = $config['page_size_options'] ?? [$config['page_size']];
$defaultPerPage = is_int($config['page_size']) ? $config['page_size'] : 20;
$perPage = requestInt($_GET, 'per_page', $defaultPerPage);
if (!in_array($perPage, $pageSizeOptions, true)) {
    $perPage = $defaultPerPage;
}

// Spalten-Sortierung: welche Spalte (per key) + Richtung. Fällt wie per_page
// beim Umgebungs-/API-Wechsel automatisch weg (nicht in den Default-Params
// von buildUrl), bleibt aber bei Suche/Pagination/Seitengrösse erhalten.
$sortKey = isset($_GET['sort']) && is_string($_GET['sort']) ? $_GET['sort'] : null;
$sortDir = ($_GET['dir'] ?? 'asc') === 'desc' ? 'desc' : 'asc';

/**
 * Holt die Einträge der gewählten API (Session-Cache, sonst Registry), wendet
 * Status-Filter, Textsuche und Sortierung an und schneidet die aktuelle Seite
 * aus. Liegt als Funktion vor, weil die Abfrage je nach Fall direkt (Seite) oder
 * erst im Fragment-Request (?fragment=1, siehe result-loader.js) läuft.
 *
 * @return array{
 *     errorMessage: string|null, fetchedCount: int, hasStatusFilter: bool, statusCounts: array<string, int>|null,
 *     entries: array<array-key, mixed>, listMeta: array|null, pageSize: int, totalFiltered: int,
 *     showPagination: bool, totalPages: int, page: int, pageEntries: array<array-key, mixed>
 * }
 */
function loadExplorerData(array $config, string $envKey, ?string $apiKey, string $query, bool $forceRefresh, string $statusFilter, ?string $sortKey, string $sortDir, int $page, int $perPage): array
{
    $errorMessage = null;
    $hasStatusFilter = false;   // Umschalter "Alle | Nur gültige" sichtbar (API mit row_status)
    $statusCounts = null;       // ['valid'=>, 'revoked'=>, 'suspended'=>, 'unknown'=>]
    $entries = [];
    $fetchedCount = 0;          // alle Einträge der API (vor Filter/Suche)
    $listMeta = null;

    if ($apiKey !== null) {
        $apiCfg = $config['apis'][$apiKey];
        $baseUrl = $config['environments'][$envKey]['base_url'];

        try {
            $fetched = getEntriesCached($envKey, $apiKey, $baseUrl, $apiCfg, $forceRefresh, $config['cache_ttl'], $config['apis']);
            $entries = $fetched['entries'];
            $listMeta = $fetched['list_meta'];
            $fetchedCount = count($entries);

            // Status-Filter "nur gültige": nur bei APIs mit Statuslist pro Eintrag
            // (row_status). Zählung über ALLE Einträge (vor der Textsuche), damit
            // die Zahlen am Umschalter stabil bleiben; nur Statuslist-Wert 0 gilt.
            if (!empty($apiCfg['row_status'])) {
                $hasStatusFilter = true;
                $statusCounts = statusBucketCounts($entries);
                if ($statusFilter === 'valid') {
                    $entries = array_values(array_filter($entries, static fn (array $e): bool => statusBucket($e) === 'valid'));
                }
            }

            $entries = filterEntries($entries, $query);

            if ($sortKey !== null) {
                $sortCol = null;
                foreach ($apiCfg['columns'] as $c) {
                    if ($c['key'] === $sortKey) {
                        $sortCol = $c;
                        break;
                    }
                }
                if ($sortCol !== null) {
                    $entries = sortEntries($entries, $sortCol, $sortDir);
                }
            }
        } catch (Throwable $e) {
            $errorMessage = $e->getMessage();
        }
    }

    $pageSize = is_int($config['page_size']) ? $config['page_size'] : 20; // fixer Schwellwert: bis 20 Treffer keine Pagination
    $totalFiltered = count($entries);
    $showPagination = $totalFiltered > $pageSize;

    if ($showPagination) {
        $totalPages = max(1, (int) ceil($totalFiltered / $perPage));
        $page = min($page, $totalPages - 1);
        $pageEntries = array_slice($entries, $page * $perPage, $perPage);
    } else {
        $totalPages = 1;
        $page = 0;
        $pageEntries = $entries; // alles auf einer Seite
    }

    return [
        'errorMessage' => $errorMessage, 'fetchedCount' => $fetchedCount, 'hasStatusFilter' => $hasStatusFilter, 'statusCounts' => $statusCounts,
        'entries' => $entries, 'listMeta' => $listMeta, 'pageSize' => $pageSize, 'totalFiltered' => $totalFiltered,
        'showPagination' => $showPagination, 'totalPages' => $totalPages, 'page' => $page, 'pageEntries' => $pageEntries,
    ];
}

$apis = is_array($config['apis']) ? $config['apis'] : [];
$statusFilter = (($_GET['status'] ?? '') === 'valid' && !empty($apis[$apiKey ?? '']['row_status'])) ? 'valid' : '';
$statusParam = $statusFilter !== '' ? $statusFilter : null; // für buildUrl (null = Parameter weglassen)
$apiCfg = $apiKey !== null ? $apis[$apiKey] : [];

// Ergebnisbereich (Toolbar, Tabelle, Pagination): Liegt die Tabelle im
// Session-Cache, wird sie direkt in die Seite gerendert. Sonst (erster Aufruf,
// abgelaufen oder Refresh) liefert die Seite nur Rahmen + Skeleton und
// assets/result-loader.js holt den Bereich danach per fetch() als Fragment
// (?fragment=1). Das funktioniert in jedem Browser, unabhängig davon, ob der
// Server die Antwort stückweise ausliefert. Ausgenommen sind der CSV-Export
// (braucht die Daten vor dem ersten Byte) und ?sync=1 (Fallback ohne JavaScript).
$wantsCsv  = ($_GET['export'] ?? '') === 'csv';
$fragment  = ($_GET['fragment'] ?? '') === '1';
$syncLoad  = ($_GET['sync'] ?? '') === '1';
$cacheTtl  = is_int($config['cache_ttl']) ? $config['cache_ttl'] : 300;
$defer     = $apiKey !== null && !$wantsCsv && !$fragment && !$syncLoad 
    && ($forceRefresh || !entriesCacheIsFresh($envKey, $apiKey, $cacheTtl));

if ($fragment) {
    // Nur der Ergebnisbereich, ohne Seitenrahmen (wird von result-loader.js geholt).
    if ($apiKey === null) {
        http_response_code(400);
        exit;
    }
    $data = loadExplorerData($config, $envKey, $apiKey, $query, $forceRefresh, $statusFilter, $sortKey, $sortDir, $page, $perPage);
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    renderResultArea($config, $envKey, $apiKey, $query, $perPage, $sortKey, $sortDir, $statusFilter, $statusParam, $pageSizeOptions, $data);
    exit;
}

$data = null;
if (!$defer) {
    $data = loadExplorerData($config, $envKey, $apiKey, $query, $forceRefresh, $statusFilter, $sortKey, $sortDir, $page, $perPage);
    if ($wantsCsv && $apiKey !== null && $data['errorMessage'] === null) {
        $entries = $data['entries'];
        $safeName = static fn (string $v): string => (string) preg_replace('/[^A-Za-z0-9_-]/', '', $v);
        $filename = sprintf('trust-registry-%s-%s-%s.csv', $safeName($envKey), $safeName($apiKey), date('Ymd-His'));
        header('Content-Type: text/csv; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Cache-Control: no-store');

        $out = fopen('php://output', 'wb');
        if ($out === false) {
            exit;
        }
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8-BOM: Excel erkennt Umlaute korrekt
        $issuerApi = $apiCfg['issuer_count_from'] ?? 'piaTS';
        fwrite($out, implode(';', array_map(static fn (array $c): string => csvCell((string) $c['label']), $apiCfg['columns'])) . "\r\n");
        foreach ($entries as $entry) {
            fwrite($out, implode(';', array_map(static fn (array $c): string => csvCell(exportCellText($entry, $c, $envKey, $issuerApi)), $apiCfg['columns'])) . "\r\n");
        }
        fclose($out);
        exit;
    }
}

?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(currentLang()) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?= renderHeadMeta(' – ' . t('nav.explorer')) ?>
<link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('theme.css')) ?>">
<script src="<?= htmlspecialchars(assetUrl('theme.js')) ?>"></script>
<link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('base-registry.css')) ?>">
<link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('app.css')) ?>">
</head>
<body<?= isPreview() ? ' class="is-preview"' : '' ?>>

<?= renderPageHeader($config, 'explorer') ?>
<div class="tabs" data-tour="env">
    <?php foreach ($config['environments'] as $key => $env): ?>
        <a href="<?= htmlspecialchars(buildUrl($key, $apiKey, '', 0)) ?>"
           class="<?= $key === $envKey ? 'active' : '' ?>"><?= htmlspecialchars($env['label']) ?></a>
    <?php endforeach; ?>
</div>

<div class="api-chips" data-tour="apis">
    <?php foreach ($config['apis'] as $key => $api): ?>
        <a href="<?= htmlspecialchars(buildUrl($envKey, $key, '', 0)) ?>" data-api="<?= htmlspecialchars($key) ?>"
           class="<?= $key === $apiKey ? 'active' : '' ?>">
            <?= htmlspecialchars($api['label']) ?>
            <small><?= htmlspecialchars($api['description']) ?></small>
        </a>
    <?php endforeach; ?>
</div>

<?= renderAiSearch($config, $envKey, $apiKey) ?>

<?php /* Ergebnisbereich. Liegt die Tabelle im Session-Cache, wird sie direkt
         gerendert. Sonst liefert die Seite nur das Skeleton; assets/result-loader.js
         holt den Bereich per fetch() (?fragment=1) und ersetzt es. So hängt das
         Skeleton nicht an Server-Streaming/Pufferung. */ ?>
<div id="treResult"<?= $defer ? ' data-pending="1" data-err="' . htmlspecialchars(t('error.load_failed')) . '" data-retry="' . htmlspecialchars(t('error.retry')) . '"' : '' ?>>
<?php if ($apiKey === null): ?>

    <p style="color:var(--text-3);"><?= htmlspecialchars(t('explorer.select_prompt')) ?></p>

<?php elseif ($defer): ?>

    <noscript>
        <p class="error"><?= htmlspecialchars(t('explorer.no_js')) ?>
            <a href="<?= htmlspecialchars(buildUrl($envKey, $apiKey, $query, $page, array_filter(['sync' => 1, 'per_page' => $perPage !== $defaultPerPage ? $perPage : null, 'sort' => $sortKey, 'dir' => $sortKey !== null ? $sortDir : null, 'status' => $statusParam]))) ?>"><?= htmlspecialchars(t('explorer.no_js_link')) ?></a>
        </p>
    </noscript>
    <?= renderResultSkeleton($apiCfg, 10, !empty($apiCfg['base_registry_did_field']) && !empty($config['environments'][$envKey]['base_registry_url'])) ?>

<?php elseif ($data !== null): ?>

    <?php renderResultArea($config, $envKey, $apiKey, $query, $perPage, $sortKey, $sortDir, $statusFilter, $statusParam, $pageSizeOptions, $data); ?>

<?php endif; ?>
</div>

<?= renderFooter($config) ?>
<?= renderTourAssets() ?>
<?= renderUidAssets() ?>

<script>
window.BR_CONFIG = <?= json_encode([
    'endpoint' => 'base_registry.php',
    'env'      => $envKey,
    'i18n'     => [
        'loading'     => t('base.status.loading'),
        'unavailable' => t('base.status.unavailable'),
        'copied'      => t('base.copied'),
        'copyFailed'  => t('base.copy_failed'),
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
</script>
<script src="<?= htmlspecialchars(assetUrl('base-registry.js')) ?>"></script>
<script src="<?= htmlspecialchars(assetUrl('raw-view.js')) ?>"></script>
<script src="<?= htmlspecialchars(assetUrl('result-loader.js')) ?>"></script>
<script>
// Delegierte Handler: gelten auch für Zeilen/Icons, die erst später per
// result-loader.js nachgeladen werden.
document.addEventListener('click', function (e) {
    var target = e.target instanceof Element ? e.target : null;
    if (!target) return;

    // Info-Icons (Status/Validity-Erklärung): Klick/Tap toggelt die Tooltip-
    // Sichtbarkeit (nötig für Touch-Geräte ohne Hover), Klick ausserhalb
    // schliesst alle offenen Tooltips wieder.
    var icon = target.closest('.info-icon');
    var wasOpen = icon ? icon.classList.contains('open') : false;
    document.querySelectorAll('.info-icon.open').forEach(function (i) { i.classList.remove('open'); });
    if (icon) {
        if (!wasOpen) icon.classList.add('open');
        return;
    }

    // UID-Aktionen (Details-Popup, Kartenlink) öffnen/schliessen nicht die Zeile.
    if (target.closest('.uid-actions')) return;

    // Aufklappbare Zeilen
    var row = target.closest('tr.entry-row.expandable');
    if (!row) return;
    var detail = row.nextElementSibling;
    if (!detail || !detail.classList.contains('detail-row')) return;
    var isOpen = detail.classList.toggle('open');
    var caret = row.querySelector('.caret');
    if (caret) caret.innerHTML = isOpen ? '&#9662;' : '&#9656;';
});
</script>

</body>
</html>
