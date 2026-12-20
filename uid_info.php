<?php
declare(strict_types=1);

/**
 * HTML-Fragment mit den Firmendaten zu einer UID (Popup im Explorer/Inspect).
 *
 * GET uid_info.php?uid=<UID, mit oder ohne CHE-/Punkte>&env=<ENV>
 *
 * Liest ausschliesslich die vom nächtlichen collect.php gespeicherte
 * BFS-Antwort (Tabelle map_uid in der History-Datenbank): es gibt keine
 * Live-Abfrage beim BFS, also kein Abfragelimit-Problem und keine Verbindung
 * des Browsers zum BFS. Die UID wird streng validiert (Prüfziffer).
 */

require __DIR__ . '/i18n.php';
require __DIR__ . '/functions.php';
require_once __DIR__ . '/map_data.php';
$config = require __DIR__ . '/config.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$digits = mapNormalizeUid(requestString($_GET, 'uid'));
$envKey = requestString($_GET, 'env');
if ($digits === null) {
    http_response_code(400);
    echo '<p class="uid-note">' . htmlspecialchars(t('uid.error')) . '</p>';
    exit;
}
if (!isset($config['environments'][$envKey])) {
    $envKey = (string) array_key_first($config['environments']);
}

$row = null;
$located = false;
try {
    $dbPath = $config['history']['db_path'] ?? __DIR__ . '/storage/history.sqlite';
    if (is_string($dbPath) && is_file($dbPath)) {
        $pdo = historyDbConnect($dbPath);
        mapEnsureSchema($pdo);
        $row = mapLoadUidRow($pdo, $digits);
        $set = mapLocatedUids($config, $envKey);
        $located = $set !== null && isset($set[$digits]);
    }
} catch (Throwable) {
    $row = null;
}

echo mapUidInfoHtml($digits, $row, $envKey, $located);
