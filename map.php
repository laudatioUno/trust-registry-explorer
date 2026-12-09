<?php
declare(strict_types=1);

require __DIR__ . '/i18n.php';
require __DIR__ . '/functions.php';
require __DIR__ . '/map_data.php';
$config = require __DIR__ . '/config.php';

$mapCfg  = is_array($config['map'] ?? null) ? $config['map'] : [];
$enabled = !empty($mapCfg['enabled']);
/** @var list<string> $mapEnvs */
$mapEnvs = [];
foreach ((array) ($mapCfg['environments'] ?? []) as $candidate) {
    if (is_string($candidate) && isset($config['environments'][$candidate])) {
        $mapEnvs[] = $candidate;
    }
}

$envKey = requestString($_GET, 'env');
if (!in_array($envKey, $mapEnvs, true)) {
    $envKey = $mapEnvs === [] ? '' : $mapEnvs[0];
}

$dbPath    = $config['history']['db_path'] ?? __DIR__ . '/storage/history.sqlite';
$precision = (string) ($mapCfg['precision'] ?? 'exact');
$located   = [];
$unlocated = [];
$updated   = null;
$dbError   = null;

if ($enabled && $envKey !== '') {
    try {
        $pdo = historyDbConnect($dbPath);
        mapEnsureSchema($pdo);
        $res = mapLoadForEnv($pdo, $envKey, $precision);
        $located   = $res['located'];
        $unlocated = $res['unlocated'];
        $ts = $pdo->query('SELECT MAX(seen_ts) FROM map_entries')->fetchColumn();
        $updated = is_numeric($ts) && (int) $ts > 0 ? (int) $ts : null;
    } catch (Throwable $e) {
        $dbError = $e->getMessage();
    }
}

$totalEntries = array_sum(array_map(static fn (array $p) => count($p['names']), $located)) + count($unlocated);
$localeUrl = 'index.php?' . http_build_query(['env' => $envKey, 'api' => 'idTS', 'q' => '']);

$mapJson = json_encode([
    'points'      => $located,
    'tileUrl'     => (string) ($mapCfg['tile_url'] ?? 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'),
    'attribution' => (string) ($mapCfg['tile_attribution'] ?? ''),
    'explorerUrl' => $localeUrl,
    'labels'      => ['uid' => t('map.uid'), 'open' => t('map.open_explorer'), 'approx' => t('map.approx')],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(currentLang()) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?= renderHeadMeta(' – ' . t('nav.map')) ?>
<link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('theme.css')) ?>">
<script src="<?= htmlspecialchars(assetUrl('theme.js')) ?>"></script>
<link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('leaflet/leaflet.css')) ?>">
<link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('leaflet/MarkerCluster.css')) ?>">
<link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('leaflet/MarkerCluster.Default.css')) ?>">
<style>
    body { font-family: Arial, sans-serif; margin: 2em; color: var(--text); background: var(--bg); display: flex; flex-direction: column; min-height: calc(100vh - 4em); min-height: calc(100dvh - 4em); }
    h1 { font-size: 1.3em; margin-bottom: 1em; }
    .page-header { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 1em; flex-wrap: wrap; }
    .page-header h1 { margin: 0; }
    .page-header .brand { display: flex; align-items: center; gap: 10px; color: inherit; text-decoration: none; }
    .top-nav { display: flex; gap: 6px; align-items: stretch; }
    .top-nav a { display: inline-flex; align-items: center; justify-content: center; line-height: 1; padding: 6px 16px; font-size: 13px; border: 1px solid var(--border); border-radius: 20px; text-decoration: none; color: var(--text-2); background: var(--surface); box-sizing: border-box; }
    .top-nav a.active { background: var(--accent-fill); border-color: var(--accent-fill); color: var(--on-accent); font-weight: bold; }
    .top-nav a.docs-link { color: var(--accent); border-color: var(--accent-soft); }
    .top-nav a.docs-link:hover { background: var(--accent-soft-2); }

    .map-intro { color: var(--text-2); font-size: 13px; margin: 0 0 14px; max-width: 70ch; }
    .env-tabs { display: flex; gap: 6px; margin-bottom: 12px; flex-wrap: wrap; }
    .env-tabs a { padding: 6px 16px; font-size: 13px; border: 1px solid var(--border); border-radius: 20px; text-decoration: none; color: var(--text-2); background: var(--surface); }
    .env-tabs a.active { background: var(--accent-fill); border-color: var(--accent-fill); color: var(--on-accent); font-weight: bold; }
    #registryMap { height: 62vh; min-height: 360px; border: 1px solid var(--border); border-radius: 10px; background: var(--surface); z-index: 0; }
    .meta { font-size: 12px; color: var(--text-3); margin-top: 8px; }
    .error { background: var(--error-bg); border: 1px solid var(--error-border); color: var(--error-text); padding: 12px; border-radius: 6px; }
    .map-popup { font-size: 13px; line-height: 1.4; color: #222; }
    .map-popup-name { font-weight: bold; }
    .map-popup-approx { color: #8a5a00; font-size: 12px; margin-top: 4px; }

    details.unlocated { margin-top: 18px; background: var(--surface); border: 1px solid var(--border); border-radius: 10px; padding: 10px 14px; }
    details.unlocated summary { cursor: pointer; font-size: 13px; color: var(--text-2); }
    table.unlocated-table { border-collapse: collapse; margin-top: 10px; width: 100%; }
    table.unlocated-table th, table.unlocated-table td { border: 1px solid var(--border-soft); padding: 6px 10px; font-size: 12px; text-align: left; }
    table.unlocated-table thead th { background: var(--table-head); }

    @media (max-width: 640px) {
        body { margin: 0.75em; min-height: calc(100vh - 1.5em); min-height: calc(100dvh - 1.5em); }
        .page-header { flex-direction: column; align-items: stretch; gap: 8px; }
        .top-nav { justify-content: center; flex-wrap: wrap; }
        .top-nav a { flex: 1; text-align: center; }
        #registryMap { height: 55vh; }
    }
</style>
</head>
<body<?= isPreview() ? ' class="is-preview"' : '' ?>>

<div class="page-header">
    <a class="brand" href="index.php" aria-label="Swiyu Trust Registry Explorer">
        <svg class="tre-logo" width="28" height="28" viewBox="0 0 100 100" aria-hidden="true">
            <rect class="tre-bar" x="12" y="14" width="76" height="16" rx="6"></rect>
            <rect class="tre-bar" x="12" y="40" width="76" height="16" rx="6"></rect>
            <rect class="tre-bar" x="12" y="66" width="48" height="16" rx="6"></rect>
            <circle class="tre-seal" cx="76" cy="74" r="20"></circle>
            <path class="tre-check" d="M67 74 L74 81 L87 66" fill="none" stroke-width="7" stroke-linecap="round" stroke-linejoin="round"></path>
        </svg>
        <h1>Swiyu Trust Registry Explorer</h1>
        <?= renderPreviewBadge() ?>
    </a>
    <div class="top-nav">
        <a href="index.php">Explorer</a>
        <a href="history.php">History</a>
        <a href="map.php" class="active"><?= htmlspecialchars(t('nav.map')) ?></a>
        <a href="<?= htmlspecialchars($config['docs']['overview_url']) ?>" class="docs-link" target="_blank" rel="noopener">📖 Docs</a>
        <div class="lang-switch" role="group" aria-label="<?= htmlspecialchars(t('nav.lang_toggle_aria')) ?>">
            <a href="<?= htmlspecialchars(langSwitchUrl('de')) ?>" class="lang-btn<?= currentLang() === 'de' ? ' active' : '' ?>">DE</a>
            <a href="<?= htmlspecialchars(langSwitchUrl('en')) ?>" class="lang-btn<?= currentLang() === 'en' ? ' active' : '' ?>">EN</a>
            <a href="<?= htmlspecialchars(langSwitchUrl('fr')) ?>" class="lang-btn<?= currentLang() === 'fr' ? ' active' : '' ?>">FR</a>
        </div>
        <button type="button" class="theme-toggle" id="themeToggle" aria-label="<?= htmlspecialchars(t('nav.theme_toggle_aria')) ?>">🌙</button>
        <?= renderTourHelpButton() ?>
    </div>
</div>

<?php if (!$enabled || $envKey === ''): ?>

    <p style="color:var(--text-3);"><?= htmlspecialchars(t('map.disabled')) ?></p>

<?php elseif ($dbError !== null): ?>

    <div class="error"><?= htmlspecialchars(t('map.db_error', [$dbError])) ?></div>

<?php else: ?>

    <p class="map-intro"><?= htmlspecialchars(t('map.intro')) ?></p>

    <div class="env-tabs">
        <?php foreach ($mapEnvs as $k): ?>
            <a href="?env=<?= htmlspecialchars(rawurlencode($k)) ?>" class="<?= $k === $envKey ? 'active' : '' ?>"><?= htmlspecialchars((string) (((array) $config['environments'][$k])['label'] ?? $k)) ?></a>
        <?php endforeach; ?>
    </div>

    <?php if ($totalEntries === 0): ?>
        <p style="color:var(--text-3);"><?= htmlspecialchars(t('map.empty')) ?></p>
    <?php else: ?>
        <div id="registryMap"></div>
        <script type="application/json" id="mapData"><?= $mapJson ?></script>
        <p class="meta">
            <?= htmlspecialchars(t('map.count', [array_sum(array_map(static fn (array $p) => count($p['names']), $located))])) ?>
            &middot; <?= htmlspecialchars(t('map.unlocated_count', [count($unlocated)])) ?>
            <?php if ($updated !== null): ?>
                &middot; <?= htmlspecialchars(t('map.updated', [formatUnixTimestamp($updated)])) ?>
            <?php endif; ?>
            &middot; <?= htmlspecialchars(t('map.data_attribution')) ?>: OpenStreetMap, swisstopo, BFS
        </p>

        <?php if ($unlocated !== []): ?>
            <details class="unlocated">
                <summary><?= htmlspecialchars(t('map.unlocated_title', [count($unlocated)])) ?></summary>
                <table class="unlocated-table">
                    <thead><tr>
                        <th><?= htmlspecialchars(t('map.entry')) ?></th>
                        <th><?= htmlspecialchars(t('map.uid')) ?></th>
                        <th><?= htmlspecialchars(t('map.reason')) ?></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($unlocated as $u): ?>
                        <tr>
                            <td><a href="<?= htmlspecialchars($localeUrl . rawurlencode($u['name'] !== '' ? $u['name'] : $u['did'])) ?>"><?= htmlspecialchars($u['name'] !== '' ? $u['name'] : $u['did']) ?></a></td>
                            <td><?= htmlspecialchars((string) ($u['uid'] ?? '–')) ?></td>
                            <td><?= htmlspecialchars(t('map.reason.' . $u['reason'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </details>
        <?php endif; ?>
    <?php endif; ?>

<?php endif; ?>

<?= renderFooter($config) ?>

<script src="<?= htmlspecialchars(assetUrl('leaflet/leaflet.js')) ?>"></script>
<script src="<?= htmlspecialchars(assetUrl('leaflet/leaflet.markercluster.js')) ?>"></script>
<script src="<?= htmlspecialchars(assetUrl('map.js')) ?>"></script>
</body>
</html>
