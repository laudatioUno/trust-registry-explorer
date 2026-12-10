<?php
declare(strict_types=1);

require __DIR__ . '/i18n.php';
require __DIR__ . '/functions.php';
$config = require __DIR__ . '/config.php';

/*
 * Inspect (Startseite): "Was weiss ich über diese DID?" — eine DID, ein
 * Dossier (Verdikt, Base Registry, Belege je API). Die Listenansicht
 * (Filter, Sortierung, Pagination, CSV) liegt in explorer.php.
 */

// ---- Alte Listen-Links (index.php?api=…&q=…) leben in explorer.php weiter ----
$listParams = ['api', 'q', 'p', 'sort', 'dir', 'status', 'per_page', 'export', 'fragment', 'sync', 'refresh'];
$legacyList = false;
foreach ($listParams as $lp) {
    if (isset($_GET[$lp])) {
        $legacyList = true;
        break;
    }
}
if ($legacyList && trim(requestString($_GET, 'did')) === '') {
    $redirect = [];
    foreach (array_merge(['env'], $listParams) as $lp) {
        $v = requestString($_GET, $lp);
        if ($v !== '') {
            $redirect[$lp] = $v;
        }
    }
    header('Location: explorer.php' . ($redirect !== [] ? '?' . http_build_query($redirect) : ''), true, 302);
    exit;
}

// ---- Parameter ----

// env wird per Allowlist aus den Konfigurationsschlüsseln gewählt (nie direkt
// aus der Eingabe). did_env ist der Name aus älteren Links.
$requestedEnv = requestString($_GET, 'env', requestString($_GET, 'did_env'));
$environments = is_array($config['environments']) ? $config['environments'] : [];
$envKey = (string) array_key_first($environments);
foreach ($environments as $knownEnv => $_) {
    if ((string) $knownEnv === $requestedEnv) {
        $envKey = (string) $knownEnv;
        break;
    }
}
$didEnv = $envKey;

$didQuery = trim(requestString($_GET, 'did'));
$isDid = str_starts_with($didQuery, 'did:') && !preg_match('/\s/', $didQuery);
$didSearch = null;   // ['results' => [...], 'entity_name' => ...]
$baseResults = [];   // [did => Base-Registry-Ergebnis]

if ($isDid) {
    $didBaseUrl = $config['environments'][$didEnv]['base_url'];
    $cacheTtl   = is_int($config['cache_ttl']) ? $config['cache_ttl'] : 300;
    $didSearch  = searchAcrossApis($didEnv, $didBaseUrl, $config['apis'], $didQuery, $cacheTtl);

    // Base Registry: genau die gesuchte DID nachschlagen (kein Limit nötig).
    $baseRegUrl  = $config['environments'][$didEnv]['base_registry_url'] ?? null;
    $baseRegPath = $config['base_registry']['path_template'] ?? '/api/v1/did/%s/did.jsonl';
    if (is_string($baseRegUrl) && $baseRegUrl !== '') {
        $baseResults[$didQuery] = fetchBaseRegistryEntry($baseRegUrl, $didQuery, $baseRegPath);
    }
}

?>
<!DOCTYPE html>
<html lang="<?= htmlspecialchars(currentLang()) ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?= renderHeadMeta(' – ' . t('nav.inspect')) ?>
<link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('theme.css')) ?>">
<script src="<?= htmlspecialchars(assetUrl('theme.js')) ?>"></script>
<link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('base-registry.css')) ?>">
<link rel="stylesheet" href="<?= htmlspecialchars(assetUrl('app.css')) ?>">
</head>
<body<?= isPreview() ? ' class="is-preview"' : '' ?>>

<?= renderPageHeader($config, 'inspect') ?>

<p class="inspect-intro"><?= htmlspecialchars(t('inspect.intro')) ?></p>

<div class="did-search" data-tour="search">
    <form method="get">
        <input type="text" name="did" placeholder="<?= htmlspecialchars(t('inspect.placeholder')) ?>" value="<?= htmlspecialchars($didQuery) ?>" autocomplete="off" spellcheck="false">
        <select name="env" aria-label="<?= htmlspecialchars(t('inspect.env_label')) ?>">
            <?php foreach ($config['environments'] as $key => $env): ?>
                <option value="<?= htmlspecialchars((string) $key) ?>" <?= (string) $key === $didEnv ? 'selected' : '' ?>><?= htmlspecialchars($env['label']) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit"><?= htmlspecialchars(t('inspect.button')) ?></button>
    </form>
    <p class="hint"><?= htmlspecialchars(t('inspect.hint')) ?></p>

    <?php if ($didQuery !== '' && !$isDid): ?>
        <div class="inspect-keyword">
            <?= htmlspecialchars(t('inspect.not_a_did')) ?>
            <br><a href="<?= htmlspecialchars(explorerUrl($didEnv, 'idTS', $didQuery)) ?>"><?= htmlspecialchars(t('inspect.search_in_explorer', [$didQuery])) ?> &rarr;</a>
        </div>
    <?php endif; ?>

    <?php if ($didSearch !== null): ?>
        <?php
        $hitApis = 0;
        foreach ($didSearch['results'] as $r) {
            if (count($r['entries']) > 0) {
                $hitApis++;
            }
        }
        $statusRaw  = $baseResults[$didQuery]['status'] ?? null;
        $baseStatus = is_string($statusRaw) ? $statusRaw : null;
        ?>
        <p class="did-entity" style="margin-top:14px;">
            <span class="lbl"><?= htmlspecialchars(t('inspect.verdict_label')) ?></span>
            <span class="val"><?= htmlspecialchars(t('inspect.verdict', [$hitApis, count($didSearch['results'])])) ?><?= $baseStatus !== null ? ' · ' . htmlspecialchars(t('base.title')) . ': ' . htmlspecialchars(baseRegistryStatusLabel($baseStatus)) : '' ?></span>
        </p>
        <?php
        $idtsHits  = $didSearch['results']['idTS']['entries'] ?? [];
        $idtsError = $didSearch['results']['idTS']['error'] ?? null;
        ?>
        <div class="br-top">
            <section class="br-panel" aria-label="<?= htmlspecialchars(t('base.trust_registry')) ?>">
                <div class="br-panel-head">
                    <h3><?= htmlspecialchars(t('base.trust_registry')) ?></h3>
                    <span class="did-badge"><?= count($idtsHits) ?> <?= htmlspecialchars(t(count($idtsHits) === 1 ? 'search.hit_singular' : 'search.hit_plural')) ?></span>
                </div>
                <div class="br-panel-body">
                    <?php if ($idtsError !== null): ?>
                        <p class="did-error"><?= htmlspecialchars($idtsError) ?></p>
                    <?php elseif ($idtsHits === []): ?>
                        <p class="br-msg">0 <?= htmlspecialchars(t('search.hit_plural')) ?></p>
                    <?php endif; ?>
                    <?php foreach ($idtsHits as $i => $hit): ?>
                        <div class="tr-hit">
                            <?php if (count($idtsHits) > 1): ?><p class="did-hit-label"><?= htmlspecialchars(t('search.hit_n', [$i + 1])) ?></p><?php endif; ?>
                            <?php if ($didSearch['entity_name'] !== null && $i === 0): ?>
                                <div class="tr-entity">
                                    <span class="lbl"><?= htmlspecialchars(t('search.entity_label')) ?></span>
                                    <span class="val"><?= htmlspecialchars($didSearch['entity_name']) ?></span>
                                </div>
                            <?php endif; ?>
                            <dl class="br-dl">
                                <?php foreach ($config['apis']['idTS']['columns'] as $col):
                                    if (!in_array($col['type'], ['registry_ids', 'status_badge', 'validity_badge'], true)) { continue; }
                                ?>
                                    <dt><?= htmlspecialchars($col['label']) ?></dt>
                                    <dd>
                                        <?php if ($col['type'] === 'registry_ids'): ?><?= formatRegistryIdsCell(getPath($hit, $col['key'])) ?>
                                        <?php elseif ($col['type'] === 'status_badge'): ?><?= formatStatusBadgeCell($hit) ?>
                                        <?php else: ?><?= formatValidityBadgeCell($hit) ?>
                                        <?php endif; ?>
                                    </dd>
                                <?php endforeach; ?>
                            </dl>
                            <details class="tr-full">
                                <summary><?= htmlspecialchars(t('base.show_statement')) ?></summary>
                                <?= renderEntryDetail($hit, $config['apis']['idTS']['show_header'] ?? true) ?>
                            </details>
                            <?php if (isset($hit['sub']) && is_string($hit['sub'])): ?>
                                <div class="br-actions">
                                    <a class="br-link" href="<?= htmlspecialchars(explorerUrl($didEnv, 'idTS', $hit['sub'])) ?>"><?= htmlspecialchars(t('base.open_in_explorer')) ?> &rarr;</a>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </section>
            <?= renderBaseRegistrySearchPanel($baseResults, $didSearch['entity_name']) ?>
        </div>

        <?php
        $otherApis = array_diff_key($config['apis'], ['idTS' => true]);
        $noHitLabels = [];
        foreach ($otherApis as $apiKeyIter => $apiCfgIter) {
            $r = $didSearch['results'][$apiKeyIter] ?? ['entries' => [], 'error' => null];
            if (count($r['entries']) === 0 && $r['error'] === null) {
                $noHitLabels[] = $apiCfgIter['label'];
            }
        }
        ?>
        <?php if ($otherApis !== []): ?>
        <h3 class="br-others-title"><?= htmlspecialchars(t('base.other_apis')) ?></h3>
        <div class="did-results">
            <?php foreach ($otherApis as $apiKeyIter => $apiCfgIter):
                $r = $didSearch['results'][$apiKeyIter] ?? ['entries' => [], 'error' => null];
                $hitCount = count($r['entries']);
            ?>
                <?php if ($hitCount > 0 || $r['error'] !== null): ?>
                    <div class="did-card">
                        <div class="did-card-head" onclick="this.nextElementSibling.classList.toggle('open')">
                            <span class="name"><?= htmlspecialchars($apiCfgIter['label']) ?> <small><?= htmlspecialchars($apiCfgIter['description']) ?></small></span>
                            <?php if ($r['error'] !== null): ?>
                                <span class="did-error"><?= htmlspecialchars(t('common.error')) ?></span>
                            <?php else: ?>
                                <span class="did-badge"><?= $hitCount ?> <?= htmlspecialchars(t($hitCount === 1 ? 'search.hit_singular' : 'search.hit_plural')) ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="did-card-body">
                            <?php if ($r['error'] !== null): ?>
                                <p class="did-error"><?= htmlspecialchars($r['error']) ?></p>
                            <?php else: ?>
                                <?php foreach ($r['entries'] as $i => $hit): ?>
                                    <?php if ($hitCount > 1): ?><p class="did-hit-label"><?= htmlspecialchars(t('search.hit_n', [$i + 1])) ?></p><?php endif; ?>
                                    <?= renderEntryDetail($hit, $apiCfgIter['show_header'] ?? true) ?>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            <?php if ($hitCount > 0): ?>
                                <a class="inspect-open-list" href="<?= htmlspecialchars(explorerUrl($didEnv, $apiKeyIter, $didQuery)) ?>"><?= htmlspecialchars(t('inspect.open_in_list')) ?> &rarr;</a>
                            <?php endif; ?>
                        </div>
                    </div>
                <?php endif; ?>
            <?php endforeach; ?>

            <?php if ($noHitLabels !== []): ?>
                <div class="did-card no-hit">
                    <div class="did-card-head">
                        <span class="name"><?= htmlspecialchars(implode(', ', $noHitLabels)) ?></span>
                        <span class="did-badge" style="background:transparent;color:var(--text-3);">0 <?= htmlspecialchars(t('search.hit_plural')) ?></span>
                    </div>
                </div>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    <?php endif; ?>
</div>

<?= renderFooter($config) ?>
<?= renderTourAssets() ?>

<script>
window.BR_CONFIG = <?= json_encode([
    'endpoint' => 'base_registry.php',
    'env'      => $envKey,
    'i18n'     => [
        'loading'     => t('base.status.loading'),
        'unavailable' => t('base.status.unavailable'),
        'copied'      => t('base.copied'),
    ],
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
</script>
<script src="<?= htmlspecialchars(assetUrl('base-registry.js')) ?>"></script>
<script src="<?= htmlspecialchars(assetUrl('raw-view.js')) ?>"></script>
<script>
// Info-Icons (Status/Validity-Erklärung): Klick/Tap toggelt den Tooltip (Touch-Geräte).
document.addEventListener('click', function (e) {
    var target = e.target instanceof Element ? e.target : null;
    if (!target) return;
    var icon = target.closest('.info-icon');
    var wasOpen = icon ? icon.classList.contains('open') : false;
    document.querySelectorAll('.info-icon.open').forEach(function (i) { i.classList.remove('open'); });
    if (icon && !wasOpen) icon.classList.add('open');
});
</script>

</body>
</html>
