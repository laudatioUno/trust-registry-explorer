<?php
declare(strict_types=1);

/**
 * Verbindungstest für die KI-Anbindung (Cloudflare Workers AI).
 *
 * GET ai_check.php  ->  JSON {"enabled": bool, "ok": bool, "model": …, "answer": …, "error": …}
 *
 * Zeigt weder Konto-ID noch Token. Der Testaufruf läuft über aiComplete()
 * (also mit Cache und Limits); bei ausgeschalteter KI passiert nichts.
 */

require __DIR__ . '/i18n.php';
require_once __DIR__ . '/ai_client.php';
$config = require __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

$ai = aiConfig($config);
if ($ai === null) {
    echo json_encode(['enabled' => false], JSON_THROW_ON_ERROR);
    exit;
}

$res = aiComplete($config, 'check', [
    ['role' => 'system', 'content' => 'Antworte nur mit dem Wort OK.'],
    ['role' => 'user', 'content' => 'Verbindungstest'],
], null, 1024);

echo json_encode([
    'enabled' => true,
    'ok'      => $res['ok'],
    'model'   => $ai['model'],
    'answer_ok' => $res['text'] !== null && stripos($res['text'], 'ok') !== false,
    'cached'  => $res['cached'],
    'error'   => $res['error'] === null ? null : aiSafeMessage($res['error']),
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR);
