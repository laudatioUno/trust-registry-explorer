<?php
declare(strict_types=1);

/**
 * Suche in Alltagssprache (KI): übersetzt einen Satz in die bestehenden
 * Filter des Explorers und liefert die fertige Explorer-URL.
 *
 * POST ai_search.php  (text, env, api)  ->  JSON {"ok": bool, "url": "?env=…", "error": "…"}
 *
 * Es gehen nur der eingegebene Satz und die Namen der Filter an die KI, keine
 * Registrydaten. Die Antwort der KI wird NIE unbesehen verwendet: env, api und
 * Sortierung müssen aus der Konfiguration stammen, der Suchtext wird bereinigt.
 */

require __DIR__ . '/i18n.php';
require_once __DIR__ . '/ai_client.php';
$config = require __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

/** Fehlerantwort; $code ist ein fester Schlüssel, die Oberfläche übersetzt ihn. */
function aiSearchReply(array $payload): never
{
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
    exit;
}

if (!aiEnabled($config)) {
    aiSearchReply(['ok' => false, 'error' => 'disabled']);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    aiSearchReply(['ok' => false, 'error' => 'method']);
}

$text = trim((string) preg_replace('/\s+/u', ' ', requestString($_POST, 'text')));
if ($text === '' || mb_strlen($text) > AI_SEARCH_MAX_CHARS) {
    aiSearchReply(['ok' => false, 'error' => 'text']);
}

$envKey = aiSearchPick($config['environments'] ?? [], requestString($_POST, 'env'));
$apiKey = aiSearchPick($config['apis'] ?? [], requestString($_POST, 'api'));
if ($envKey === null) {
    aiSearchReply(['ok' => false, 'error' => 'env']);
}

$res = aiComplete($config, 'search', aiSearchMessages($config, $text, $envKey, $apiKey), aiSearchSchema($config), 1500);
if (!$res['ok']) {
    $err = (string) $res['error'];
    if (in_array($err, ['daily', 'visitor', 'disabled', 'db'], true)) {
        aiSearchReply(['ok' => false, 'error' => $err]);
    }
    // Technischer Fehler: Grund ins Server-Log und (bereinigt) in die Antwort,
    // damit er im Browser sichtbar ist (z.B. "HTTP 400: JSON Mode couldn't be met").
    error_log('ai_search: ' . $err);
    aiSearchReply(['ok' => false, 'error' => 'upstream', 'detail' => aiSafeMessage($err)]);
}

$data = is_array($res['data']) ? $res['data'] : null;
$built = $data !== null ? aiSearchBuildUrl($config, $data, $envKey, $apiKey) : null;
if ($built === null) {
    aiSearchReply(['ok' => false, 'error' => 'not_understood']);
}

aiSearchReply(['ok' => true, 'url' => $built]);
