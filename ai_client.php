<?php
declare(strict_types=1);

/**
 * KI-Anbindung (Cloudflare Workers AI) – Grundlage.
 *
 * Die KI formuliert nur Text und übersetzt Suchanfragen in bestehende Filter;
 * Status, Gültigkeit und Prüfungen bleiben normaler Code. Aktiviert wird sie
 * ausschliesslich über die Konfiguration ('ai' in storage/config.local.php).
 * Der API-Token verlässt den Server nie.
 *
 * aiComplete() ist der einzige Einstiegspunkt: Cache (SQLite, Hash der
 * Eingabe) -> Limits (pro Tag und pro Besucher/Stunde) -> Aufruf -> Cache.
 */

require_once __DIR__ . '/functions.php';

/**
 * @psalm-type AiCfg = array{account_id: string, api_token: string, model: string, api_base: string, timeout: int, daily_limit: int, per_ip_limit: int, cache_days: int}
 */

/**
 * Normalisierte KI-Konfiguration; null, wenn die Funktion aus oder unvollständig ist.
 *
 * @return AiCfg|null
 */
function aiConfig(array $config): ?array
{
    $ai = $config['ai'] ?? null;
    if (!is_array($ai) || empty($ai['enabled'])) {
        return null;
    }
    $account = trim((string) ($ai['account_id'] ?? ''));
    $token = trim((string) ($ai['api_token'] ?? ''));
    $model = trim((string) ($ai['model'] ?? ''));
    $base = rtrim(trim((string) ($ai['api_base'] ?? 'https://api.cloudflare.com')), '/');
    // Konto-ID und Modell gehen in den URL-Pfad: nur unproblematische Zeichen zulassen.
    if ($account === '' || $token === '' || $model === ''
        || !preg_match('/^[A-Za-z0-9_-]+$/', $account)
        || !preg_match('#^[A-Za-z0-9@._/-]+$#', $model)
        || !preg_match('#^https?://[^\s/]#i', $base)) {
        return null;
    }
    return [
        'account_id'   => $account,
        'api_token'    => $token,
        'model'        => $model,
        'api_base'     => $base,
        'timeout'      => max(5, min(120, (int) ($ai['timeout'] ?? 30))),
        'daily_limit'  => max(1, (int) ($ai['daily_limit'] ?? 200)),
        'per_ip_limit' => max(1, (int) ($ai['per_ip_limit'] ?? 20)),
        'cache_days'   => max(1, (int) ($ai['cache_days'] ?? 30)),
    ];
}

function aiEnabled(array $config): bool
{
    return aiConfig($config) !== null;
}

/** Tabellen für Cache und Aufruf-Zähler (in der History-Datenbank). */
function aiEnsureSchema(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS ai_cache (
        cache_key TEXT PRIMARY KEY,
        fn        TEXT NOT NULL,
        response  TEXT NOT NULL,
        ts        INTEGER NOT NULL
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS ai_calls (
        ts      INTEGER NOT NULL,
        ip_hash TEXT NOT NULL
    )');
    $pdo->exec('CREATE INDEX IF NOT EXISTS ai_calls_ts ON ai_calls (ts)');
}

/** Anonymisierter Besucher-Schlüssel (kein Klartext-IP in der Datenbank). */
function aiVisitorHash(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
    return substr(hash('sha256', 'ai|' . $ip . '|' . date('Y-m-d')), 0, 16);
}

/**
 * Prüft die Limits. Gibt null zurück, wenn ein Aufruf erlaubt ist, sonst
 * 'daily' oder 'visitor'.
 *
 * @param AiCfg $ai
 */
function aiLimitReached(PDO $pdo, array $ai, string $visitor, int $now): ?string
{
    $st = $pdo->prepare('SELECT COUNT(*) FROM ai_calls WHERE ts >= ?');
    $st->execute([$now - 86400]);
    if ((int) $st->fetchColumn() >= $ai['daily_limit']) {
        return 'daily';
    }
    $st = $pdo->prepare('SELECT COUNT(*) FROM ai_calls WHERE ts >= ? AND ip_hash = ?');
    $st->execute([$now - 3600, $visitor]);
    if ((int) $st->fetchColumn() >= $ai['per_ip_limit']) {
        return 'visitor';
    }
    return null;
}

/**
 * Ein Aufruf an Workers AI (`POST …/ai/run/<Modell>`).
 *
 * @param AiCfg $ai
 * @param list<array{role: string, content: string}> $messages
 * @param array<string, mixed>|null $jsonSchema JSON-Schema für strukturierte Antworten
 * @return array{ok: bool, text: string|null, data: mixed, error: string|null}
 */
function aiHttpRun(array $ai, array $messages, ?array $jsonSchema, int $maxTokens): array
{
    $payload = ['messages' => $messages, 'max_tokens' => $maxTokens];
    if ($jsonSchema !== null) {
        $payload['response_format'] = ['type' => 'json_schema', 'json_schema' => $jsonSchema];
    }
    $url = $ai['api_base'] . '/client/v4/accounts/' . rawurlencode($ai['account_id']) . '/ai/run/' . $ai['model'];

    $ch = curl_init(assertHttpUrl($url));
    if ($ch === false) {
        return ['ok' => false, 'text' => null, 'data' => null, 'error' => 'curl_init'];
    }
    curl_setopt_array($ch, curlProtocolOptions() + [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        CURLOPT_TIMEOUT        => $ai['timeout'],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . $ai['api_token'],
            'Content-Type: application/json',
            'Accept: application/json',
        ],
    ]);
    $body = curl_exec($ch);
    $errNo = curl_errno($ch);
    $err = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    if ($errNo !== 0 || !is_string($body)) {
        return ['ok' => false, 'text' => null, 'data' => null, 'error' => 'curl ' . $errNo . ': ' . $err];
    }
    $json = json_decode($body, true);
    if (!is_array($json)) {
        return ['ok' => false, 'text' => null, 'data' => null, 'error' => 'HTTP ' . $code . ': ungültige Antwort'];
    }
    if ($code !== 200 || empty($json['success'])) {
        $msg = '';
        if (isset($json['errors'][0]['message']) && is_string($json['errors'][0]['message'])) {
            $msg = $json['errors'][0]['message'];
        }
        return ['ok' => false, 'text' => null, 'data' => null, 'error' => 'HTTP ' . $code . ($msg !== '' ? ': ' . $msg : '')];
    }

    // Ältere Modelle liefern result.response (String, im JSON-Modus je nach Modell auch Objekt),
    // neuere (z.B. GLM) im OpenAI-Stil result.choices[0].message.content.
    $resp = $json['result']['response'] ?? ($json['result']['choices'][0]['message']['content'] ?? null);
    if (is_array($resp)) {
        return ['ok' => true, 'text' => null, 'data' => $resp, 'error' => null];
    }
    if (!is_string($resp) || trim($resp) === '') {
        // Denkende Modelle können das Token-Budget für interne Überlegungen aufbrauchen.
        return ['ok' => false, 'text' => null, 'data' => null, 'error' => 'leere Antwort (max_tokens evtl. zu klein)'];
    }
    $data = null;
    if ($jsonSchema !== null) {
        // Manche Modelle verpacken das JSON in einen Markdown-Codeblock.
        $raw = trim((string) preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($resp)));
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return ['ok' => false, 'text' => null, 'data' => null, 'error' => 'Antwort ist kein gültiges JSON'];
        }
    }
    return ['ok' => true, 'text' => trim($resp), 'data' => $data, 'error' => null];
}

/**
 * Reduziert eine (externe) Fehlermeldung auf harmlose Zeichen und kürzt sie,
 * damit sie ohne Bedenken in einer Diagnose-Ausgabe erscheinen darf.
 *
 * @psalm-taint-escape html
 * @psalm-taint-escape has_quotes
 */
function aiSafeMessage(?string $msg): string
{
    return substr((string) preg_replace('/[^A-Za-z0-9 .:,_()-]/', '', (string) $msg), 0, 200);
}

/**
 * Einstiegspunkt: Cache -> Limits -> Aufruf -> Cache.
 *
 * $fn benennt die Funktion (z.B. 'search', 'summary') und trennt die Cache-Einträge.
 * Fehlerschlüssel in 'error': 'disabled', 'daily', 'visitor', 'db' oder eine
 * technische Meldung des Aufrufs. Nur erfolgreiche Antworten werden gecacht.
 *
 * @param list<array{role: string, content: string}> $messages
 * @param array<string, mixed>|null $jsonSchema
 * @return array{ok: bool, text: string|null, data: mixed, error: string|null, cached: bool}
 */
function aiComplete(array $config, string $fn, array $messages, ?array $jsonSchema = null, int $maxTokens = 400): array
{
    $fail = static fn(string $e): array => ['ok' => false, 'text' => null, 'data' => null, 'error' => $e, 'cached' => false];

    $ai = aiConfig($config);
    if ($ai === null) {
        return $fail('disabled');
    }

    try {
        $dbPath = (string) ($config['history']['db_path'] ?? (__DIR__ . '/storage/history.sqlite'));
        $pdo = historyDbConnect($dbPath);
        aiEnsureSchema($pdo);
    } catch (Throwable) {
        return $fail('db');
    }

    $now = time();
    $key = hash('sha256', json_encode([$fn, $ai['model'], $messages, $jsonSchema, $maxTokens], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

    $st = $pdo->prepare('SELECT response FROM ai_cache WHERE cache_key = ? AND ts >= ?');
    $st->execute([$key, $now - $ai['cache_days'] * 86400]);
    $hit = $st->fetchColumn();
    if (is_string($hit)) {
        $stored = json_decode($hit, true);
        if (is_array($stored) && array_key_exists('text', $stored)) {
            return [
                'ok'     => true,
                'text'   => is_string($stored['text']) ? $stored['text'] : null,
                'data'   => $stored['data'] ?? null,
                'error'  => null,
                'cached' => true,
            ];
        }
    }

    $visitor = aiVisitorHash();
    $limit = aiLimitReached($pdo, $ai, $visitor, $now);
    if ($limit !== null) {
        return $fail($limit);
    }

    // Aufruf vorab zählen: auch fehlgeschlagene Aufrufe belasten das Kontingent.
    $pdo->prepare('INSERT INTO ai_calls (ts, ip_hash) VALUES (?, ?)')->execute([$now, $visitor]);

    $res = aiHttpRun($ai, $messages, $jsonSchema, $maxTokens);
    if (!$res['ok']) {
        return $fail($res['error'] ?? 'unbekannter Fehler');
    }

    $pdo->prepare('INSERT OR REPLACE INTO ai_cache (cache_key, fn, response, ts) VALUES (?, ?, ?, ?)')
        ->execute([$key, $fn, json_encode(['text' => $res['text'], 'data' => $res['data']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $now]);

    // Aufräumen (selten, billig): alte Zähler und abgelaufene Cache-Einträge.
    if (random_int(1, 50) === 1) {
        $pdo->prepare('DELETE FROM ai_calls WHERE ts < ?')->execute([$now - 2 * 86400]);
        $pdo->prepare('DELETE FROM ai_cache WHERE ts < ?')->execute([$now - $ai['cache_days'] * 86400]);
    }

    return ['ok' => true, 'text' => $res['text'], 'data' => $res['data'], 'error' => null, 'cached' => false];
}
