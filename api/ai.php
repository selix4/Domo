<?php
declare(strict_types=1);

/**
 * Domo - Adapter Backend Unico per Assistente AI Opzionale (BYOK).
 *
 * - Protetto da autenticazione e token CSRF.
 * - API key cifrate a riposo con OpenSSL AES-256-CBC + HMAC-SHA256 (mai esposte al frontend).
 * - Supporta Google Gemini, OpenAI, Anthropic Claude e provider OpenAI-compatible (endpoint custom).
 * - Forza risposte in JSON strutturato pronto per l'importazione 1-click nei moduli di Domo.
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$currentUser = domo_require_auth(true);
$pdo = domo_db();
domo_ensure_schedule_schema($pdo);
$userId = (int) $currentUser['id'];
$isAdmin = domo_is_admin($currentUser);

/**
 * Catalogo provider e modelli suggeriti.
 *
 * @return array<string, array{label: string, default_model: string, models: list<string>}>
 */
function domo_ai_providers_catalog(): array
{
    return [
        'none' => [
            'label' => 'Disattivato (nessun provider)',
            'default_model' => '',
            'models' => [],
        ],
        'gemini' => [
            'label' => 'Google Gemini',
            'default_model' => 'gemini-3.5-flash-lite',
            'models' => ['gemini-3.5-flash-lite', 'gemini-3.5-flash', 'gemini-2.5-flash-lite', 'gemini-2.5-pro'],
        ],
        'openai' => [
            'label' => 'OpenAI',
            'default_model' => 'gpt-4o-mini',
            'models' => ['gpt-4o-mini', 'gpt-4.1-mini', 'gpt-4o'],
        ],
        'anthropic' => [
            'label' => 'Anthropic Claude',
            'default_model' => 'claude-3-5-haiku-latest',
            'models' => ['claude-3-5-haiku-latest', 'claude-sonnet-4-20250514', 'claude-3-5-sonnet-latest'],
        ],
        'openai_compatible' => [
            'label' => 'OpenAI-Compatible (Endpoint custom / Groq / OpenRouter / Ollama)',
            'default_model' => 'llama-3.3-70b-versatile',
            'models' => ['llama-3.3-70b-versatile', 'mistral-small-latest', 'qwen2.5:7b'],
        ],
    ];
}

/**
 * Restituisce le due chiavi derivate (32 byte enc + 32 byte mac) dalla chiave dedicata in config.php.
 *
 * @return array{enc: string, mac: string, has_dedicated_key: bool}
 */
function domo_ai_crypto_keys(): array
{
    $secret = trim((string) domo_config('security.ai_encryption_key', ''));
    $hasDedicated = $secret !== '' && $secret !== 'SOSTITUISCI_CON_CHIAVE_CIFRATURA_AI_CASUALE_64_CHAR';

    if (!$hasDedicated) {
        // Fallback deterministico per ambiente locale quando la chiave dedicata non e ancora stata aggiunta
        $secret = (string) domo_config('security.cron_secret', '') . '|' . DOMO_ROOT . '|domo-ai-v1';
    }

    return [
        'enc' => hash('sha256', 'domo-enc|' . $secret, true),
        'mac' => hash('sha256', 'domo-mac|' . $secret, true),
        'has_dedicated_key' => $hasDedicated,
    ];
}

/**
 * Cifra una API key con AES-256-CBC + HMAC-SHA256 (Encrypt-then-MAC).
 */
function domo_ai_encrypt_key(string $plainKey): string
{
    if (!function_exists('openssl_encrypt')) {
        domo_json_error('Estensione PHP OpenSSL non disponibile sul server: impossibile cifrare la chiave API.', 500);
    }

    $keys = domo_ai_crypto_keys();
    $iv = random_bytes(16);
    $cipher = openssl_encrypt($plainKey, 'AES-256-CBC', $keys['enc'], OPENSSL_RAW_DATA, $iv);
    if ($cipher === false) {
        domo_json_error('Errore interno nella cifratura della chiave API.', 500);
    }
    $hmac = hash_hmac('sha256', $iv . $cipher, $keys['mac'], true);
    return base64_encode($iv . $hmac . $cipher);
}

/**
 * Decifra una API key salvata in ai_settings.
 */
function domo_ai_decrypt_key(?string $stored): string
{
    if ($stored === null || trim($stored) === '') {
        return '';
    }
    if (!function_exists('openssl_decrypt')) {
        return '';
    }

    $raw = base64_decode($stored, true);
    if ($raw === false || strlen($raw) <= 48) {
        return '';
    }

    $keys = domo_ai_crypto_keys();
    $iv = substr($raw, 0, 16);
    $hmac = substr($raw, 16, 32);
    $cipher = substr($raw, 48);

    $calcMac = hash_hmac('sha256', $iv . $cipher, $keys['mac'], true);
    if (!hash_equals($hmac, $calcMac)) {
        return '';
    }

    $plain = openssl_decrypt($cipher, 'AES-256-CBC', $keys['enc'], OPENSSL_RAW_DATA, $iv);
    return is_string($plain) ? $plain : '';
}

/**
 * Genera suggerimento mascherato (ultimi 4 caratteri) per l'UI.
 */
function domo_ai_mask_hint(string $plainKey): string
{
    $len = strlen($plainKey);
    if ($len <= 4) {
        return '••••';
    }
    return '••••••' . substr($plainKey, -4);
}

/**
 * Protezione anti-SSRF rigorosa per endpoint custom OpenAI-compatible:
 * - Impone obbligatoriamente schema https:// (senza user/pass embedded).
 * - Risolve l'hostname (IPv4/IPv6) e blocca qualsiasi IP privato, loopback,
 *   link-local (es. 169.254.169.254) o riservato.
 *
 * @return array{ok: bool, error: string}
 */
function domo_ai_validate_custom_endpoint(string $url): array
{
    $url = trim($url);
    if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
        return ['ok' => false, 'error' => 'URL endpoint custom non valido.'];
    }

    $parts = parse_url($url);
    if (!is_array($parts)) {
        return ['ok' => false, 'error' => 'Impossibile analizzare l\'URL dell\'endpoint custom.'];
    }

    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    if ($scheme !== 'https') {
        return ['ok' => false, 'error' => 'Per sicurezza SSRF, l\'endpoint custom deve usare esclusivamente HTTPS (https://).'];
    }

    if (!empty($parts['user']) || !empty($parts['pass'])) {
        return ['ok' => false, 'error' => 'L\'URL dell\'endpoint non puo contenere credenziali incorporate.'];
    }

    $host = strtolower(trim((string) ($parts['host'] ?? ''), '.'));
    if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
        return ['ok' => false, 'error' => 'Hostname locale o interno non consentito per l\'endpoint custom.'];
    }

    $ips = [];
    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
        $ips[] = $host;
    } else {
        $ipv4List = @gethostbynamel($host);
        if (is_array($ipv4List)) {
            $ips = array_merge($ips, $ipv4List);
        } else {
            $resolved = @gethostbyname($host);
            if ($resolved !== $host && filter_var($resolved, FILTER_VALIDATE_IP) !== false) {
                $ips[] = $resolved;
            }
        }
        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($host, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $rec) {
                    if (!empty($rec['ipv6'])) {
                        $ips[] = (string) $rec['ipv6'];
                    }
                }
            }
        }
    }

    $ips = array_values(array_unique($ips));
    if (empty($ips)) {
        return ['ok' => false, 'error' => 'Impossibile risolvere l\'hostname dell\'endpoint custom.'];
    }

    foreach ($ips as $ip) {
        $validPublic = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        if ($validPublic === false) {
            return ['ok' => false, 'error' => 'Endpoint bloccato (protezione SSRF): l\'hostname risolve verso un indirizzo IP privato, loopback o riservato.'];
        }
    }

    return ['ok' => true, 'error' => ''];
}

/**
 * Esegue una HTTP POST JSON via PHP cURL verso il provider AI (redirect disabilitati anti-SSRF).
 *
 * @param array<string, mixed> $body
 * @param list<string> $headers
 * @return array{ok: bool, status: int, data: array<string, mixed>|null, raw: string, error: string}
 */
function domo_ai_curl_post(string $url, array $body, array $headers, int $timeout = 35): array
{
    $jsonBody = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($jsonBody === false) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'raw' => '', 'error' => 'Impossibile serializzare il payload JSON.'];
    }

    $res = domo_curl_exec([
        CURLOPT_URL => $url,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $jsonBody,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => $timeout,
    ]);

    if ($res['status'] === 0 && !$res['ok']) {
        return ['ok' => false, 'status' => 0, 'data' => null, 'raw' => '', 'error' => $res['error']];
    }

    $decoded = json_decode($res['body'], true);
    $ok = $res['ok'];
    $errMsg = '';
    if (!$ok) {
        if (is_array($decoded)) {
            $errMsg = (string) (
                $decoded['error']['message']
                ?? $decoded['message']
                ?? $decoded['error']
                ?? "Errore HTTP {$res['status']}"
            );
        } else {
            $errMsg = $res['error'] ?: "Errore HTTP {$res['status']}";
        }
    }

    return [
        'ok' => $ok,
        'status' => $res['status'],
        'data' => is_array($decoded) ? $decoded : null,
        'raw' => $res['body'],
        'error' => $errMsg,
    ];
}

/**
 * Estrae e valida il JSON strutturato restituito dal modello AI.
 *
 * @return array<string, mixed>|null
 */
function domo_ai_parse_structured_json(string $text): ?array
{
    $clean = trim($text);
    // Rimuove eventuali markdown code fence ```json ... ```
    if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $clean, $m)) {
        $clean = trim($m[1]);
    }

    $decoded = json_decode($clean, true);
    if (is_array($decoded)) {
        return $decoded;
    }

    // Fallback: estrae il primo oggetto JSON racchiuso tra { ... }
    $start = strpos($clean, '{');
    $end = strrpos($clean, '}');
    if ($start !== false && $end !== false && $end > $start) {
        $sub = substr($clean, $start, $end - $start + 1);
        $decoded = json_decode($sub, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }

    return null;
}

/**
 * Invoca il provider AI configurato forzando output JSON strutturato.
 *
 * @param array{provider: string, api_key: string, model: string, custom_endpoint: string} $cfg
 * @return array{ok: bool, json: array<string, mixed>|null, error: string, latency_ms: int}
 */
function domo_ai_call_json(array $cfg, string $systemPrompt, string $userPrompt): array
{
    $t0 = microtime(true);
    $provider = $cfg['provider'];
    $apiKey = $cfg['api_key'];
    $model = trim($cfg['model']);
    $catalog = domo_ai_providers_catalog();

    if ($model === '' && isset($catalog[$provider])) {
        $model = $catalog[$provider]['default_model'];
    }

    $strictSystem = trim($systemPrompt) . "\n\nREGOLA ASSOLUTA: Rispondi ESCLUSIVAMENTE con un singolo oggetto JSON valido UTF-8, in italiano, senza testo fuori dal JSON e senza commenti.";
    $textResponse = '';

    if ($provider === 'gemini') {
        $geminiModel = preg_replace('#^models/#i', '', $model) ?: $model;
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($geminiModel) . ':generateContent?key=' . rawurlencode($apiKey);
        $payload = [
            'systemInstruction' => [
                'parts' => [['text' => $strictSystem]],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [['text' => $userPrompt]],
                ],
            ],
            'generationConfig' => [
                'temperature' => 0.25,
                'responseMimeType' => 'application/json',
            ],
        ];
        $res = domo_ai_curl_post($url, $payload, []);
        if (!$res['ok']) {
            return ['ok' => false, 'json' => null, 'error' => 'Gemini: ' . $res['error'], 'latency_ms' => (int) round((microtime(true) - $t0) * 1000)];
        }
        $textResponse = (string) ($res['data']['candidates'][0]['content']['parts'][0]['text'] ?? '');
    } elseif ($provider === 'openai' || $provider === 'openai_compatible') {
        $url = $provider === 'openai'
            ? 'https://api.openai.com/v1/chat/completions'
            : trim($cfg['custom_endpoint']);

        if ($provider === 'openai_compatible') {
            $ssrfCheck = domo_ai_validate_custom_endpoint($url);
            if (!$ssrfCheck['ok']) {
                return ['ok' => false, 'json' => null, 'error' => $ssrfCheck['error'], 'latency_ms' => 0];
            }
        }

        $payload = [
            'model' => $model,
            'temperature' => 0.25,
            'messages' => [
                ['role' => 'system', 'content' => $strictSystem],
                ['role' => 'user', 'content' => $userPrompt],
            ],
        ];
        if ($provider === 'openai') {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $headers = [];
        if ($apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }
        $res = domo_ai_curl_post($url, $payload, $headers);
        if (!$res['ok']) {
            return ['ok' => false, 'json' => null, 'error' => 'OpenAI/Endpoint: ' . $res['error'], 'latency_ms' => (int) round((microtime(true) - $t0) * 1000)];
        }
        $textResponse = (string) ($res['data']['choices'][0]['message']['content'] ?? '');
    } elseif ($provider === 'anthropic') {
        $url = 'https://api.anthropic.com/v1/messages';
        $payload = [
            'model' => $model,
            'max_tokens' => 2400,
            'temperature' => 0.25,
            'system' => $strictSystem,
            'messages' => [
                ['role' => 'user', 'content' => $userPrompt],
            ],
        ];
        $res = domo_ai_curl_post($url, $payload, [
            'x-api-key: ' . $apiKey,
            'anthropic-version: 2023-06-01',
        ]);
        if (!$res['ok']) {
            return ['ok' => false, 'json' => null, 'error' => 'Anthropic: ' . $res['error'], 'latency_ms' => (int) round((microtime(true) - $t0) * 1000)];
        }
        $textResponse = (string) ($res['data']['content'][0]['text'] ?? '');
    } else {
        return ['ok' => false, 'json' => null, 'error' => 'Provider AI non supportato.', 'latency_ms' => 0];
    }

    $latency = (int) round((microtime(true) - $t0) * 1000);
    $parsed = domo_ai_parse_structured_json($textResponse);
    if ($parsed === null) {
        return ['ok' => false, 'json' => null, 'error' => 'Il modello AI non ha restituito un JSON valido. Riprova.', 'latency_ms' => $latency];
    }

    return ['ok' => true, 'json' => $parsed, 'error' => '', 'latency_ms' => $latency];
}

/**
 * Risolve le credenziali decifrate per eseguire un'azione AI per l'utente corrente.
 *
 * @return array{provider: string, api_key: string, model: string, custom_endpoint: string}
 */
function domo_ai_require_runtime_config(array $currentUser): array
{
    $eff = domo_ai_effective_config($currentUser);
    if ($eff === null) {
        domo_json_error('Assistente AI non configurato o disattivato. Configura la tua API key in Impostazioni.', 400);
    }

    $plainKey = domo_ai_decrypt_key((string) ($eff['api_key_encrypted'] ?? ''));
    if ($plainKey === '' && $eff['provider'] !== 'openai_compatible') {
        domo_json_error('Impossibile decifrare la API key salvata. Reinseriscila in Impostazioni -> Assistente AI.', 422);
    }

    return [
        'provider' => (string) $eff['provider'],
        'api_key' => $plainKey,
        'model' => (string) ($eff['model_name'] ?? ''),
        'custom_endpoint' => (string) ($eff['custom_endpoint'] ?? ''),
    ];
}

/**
 * Restituisce mese e stagione correnti in italiano.
 *
 * @return array{month_num: int, month_name: string, season_it: string, season_key: string}
 */
function domo_ai_italian_season(?int $month = null): array
{
    $m = $month ?? (int) date('n');
    $months = [
        1 => 'Gennaio', 2 => 'Febbraio', 3 => 'Marzo', 4 => 'Aprile',
        5 => 'Maggio', 6 => 'Giugno', 7 => 'Luglio', 8 => 'Agosto',
        9 => 'Settembre', 10 => 'Ottobre', 11 => 'Novembre', 12 => 'Dicembre',
    ];
    if (in_array($m, [12, 1, 2], true)) {
        $seasonIt = 'Inverno';
        $seasonKey = 'winter';
    } elseif (in_array($m, [3, 4, 5], true)) {
        $seasonIt = 'Primavera';
        $seasonKey = 'spring';
    } elseif (in_array($m, [6, 7, 8], true)) {
        $seasonIt = 'Estate';
        $seasonKey = 'summer';
    } else {
        $seasonIt = 'Autunno';
        $seasonKey = 'autumn';
    }

    return [
        'month_num' => $m,
        'month_name' => $months[$m] ?? (string) $m,
        'season_it' => $seasonIt,
        'season_key' => $seasonKey,
    ];
}

/**
 * Pluralizzazione naturale in italiano per le specie di animali domestici.
 */
function domo_ai_pluralize_species(string $species, int $count): string
{
    $clean = trim($species);
    if ($clean === '') {
        return $count === 1 ? '1 animale' : "{$count} animali";
    }
    $lower = mb_strtolower($clean);
    if ($count === 1) {
        return "1 {$lower}";
    }

    $map = [
        'cane' => 'cani',
        'gatto' => 'gatti',
        'gatta' => 'gatte',
        'coniglio' => 'conigli',
        'coniglietto' => 'coniglietti',
        'criceto' => 'criceti',
        'pappagallo' => 'pappagalli',
        'canarino' => 'canarini',
        'uccellino' => 'uccellini',
        'cocorita' => 'cocorite',
        'tartaruga' => 'tartarughe',
        'pesce' => 'pesci',
        'furetto' => 'furetti',
        'cavia' => 'cavie',
        "porcellino d'india" => "porcellini d'india",
        'cavallo' => 'cavalli',
        'gallina' => 'galline',
        'oca' => 'oche',
        'anatra' => 'anatre',
        'capra' => 'capre',
        'pecora' => 'pecore',
        'riccio' => 'ricci',
        'geco' => 'gechi',
        'serpente' => 'serpenti',
        'lucertola' => 'lucertole',
        'iguana' => 'iguane',
    ];
    if (isset($map[$lower])) {
        return "{$count} " . $map[$lower];
    }

    // Regola generale leggera italiana
    if (str_ends_with($lower, 'o') || str_ends_with($lower, 'e')) {
        return "{$count} " . mb_substr($lower, 0, -1) . 'i';
    }
    if (str_ends_with($lower, 'a')) {
        return "{$count} " . mb_substr($lower, 0, -1) . 'e';
    }
    return "{$count} {$lower}";
}

/**
 * Unisce una lista italiana con virgole e "e" finale (es. "1 cane, 5 gatti e 1 coniglio").
 *
 * @param list<string> $parts
 */
function domo_ai_join_italian(array $parts): string
{
    $parts = array_values(array_filter($parts, static fn (string $s): bool => $s !== ''));
    $n = count($parts);
    if ($n === 0) {
        return '';
    }
    if ($n === 1) {
        return $parts[0];
    }
    $last = array_pop($parts);
    return implode(', ', $parts) . ' e ' . $last;
}

/**
 * Raccoglie gli animali domestici attivi e genera un riepilogo leggibile per specie.
 *
 * @return array{count: int, text: string, by_species: list<array{species: string, count: int, label: string}>, list: list<array<string, mixed>>}
 */
function domo_ai_collect_pets_info(PDO $pdo): array
{
    $rows = $pdo->query(
        'SELECT id, name, species, breed, birth_date, weight_kg, notes
         FROM pets
         WHERE is_active = 1
         ORDER BY species ASC, name ASC'
    )->fetchAll();

    $grouped = [];
    foreach ($rows as $row) {
        $sp = trim((string) ($row['species'] ?? ''));
        $key = mb_strtolower($sp !== '' ? $sp : 'animale');
        if (!isset($grouped[$key])) {
            $grouped[$key] = ['species' => $sp !== '' ? $sp : 'animale', 'count' => 0];
        }
        $grouped[$key]['count']++;
    }

    $bySpecies = [];
    $labels = [];
    foreach ($grouped as $g) {
        $lbl = domo_ai_pluralize_species($g['species'], $g['count']);
        $bySpecies[] = ['species' => $g['species'], 'count' => $g['count'], 'label' => $lbl];
        $labels[] = $lbl;
    }

    return [
        'count' => count($rows),
        'text' => domo_ai_join_italian($labels),
        'by_species' => $bySpecies,
        'list' => $rows,
    ];
}

/**
 * Raccoglie le stanze attive da lookup_options ('house_room') e individua eventuali spazi esterni.
 *
 * @return array{count: int, rooms: list<array{id: int, label: string}>, labels: list<string>, outdoor_rooms: list<string>}
 */
function domo_ai_collect_house_rooms(): array
{
    $raw = domo_get_lookups('house_room', true);
    $rooms = [];
    $labels = [];
    $outdoor = [];
    $outdoorKeywords = ['giardino', 'terrazz', 'balcon', 'cortil', 'verand', 'portic', 'patio', 'orto', 'estern', 'loggia', 'giardinett'];

    foreach ($raw as $row) {
        $label = trim((string) ($row['label'] ?? ''));
        if ($label === '') {
            continue;
        }
        $rooms[] = [
            'id' => (int) $row['id'],
            'label' => $label,
        ];
        $labels[] = $label;

        $low = mb_strtolower($label);
        foreach ($outdoorKeywords as $kw) {
            if (str_contains($low, $kw)) {
                $outdoor[] = $label;
                break;
            }
        }
    }

    return [
        'count' => count($rooms),
        'rooms' => $rooms,
        'labels' => $labels,
        'outdoor_rooms' => $outdoor,
    ];
}

/**
 * Associa sempre una stanza proposta dall'AI all'ID e al nome esatto presente in lookup_options (house_room).
 *
 * @param list<array{id: int, label: string}> $rooms
 * @return array{room_id: int|null, room: string}
 */
function domo_ai_match_house_room(mixed $proposedId, string $proposedLabel, array $rooms, bool $allowEmpty = false): array
{
    $cleanLabel = trim($proposedLabel);
    if (empty($rooms)) {
        return ['room_id' => null, 'room' => $cleanLabel !== '' ? $cleanLabel : ($allowEmpty ? '' : 'Generale')];
    }

    // 1. Corrispondenza esatta su ID lookup_options
    if ($proposedId !== null && is_numeric($proposedId)) {
        $pid = (int) $proposedId;
        foreach ($rooms as $r) {
            if ($r['id'] === $pid) {
                return ['room_id' => $r['id'], 'room' => $r['label']];
            }
        }
    }

    if ($cleanLabel === '') {
        if ($allowEmpty) {
            return ['room_id' => null, 'room' => ''];
        }
        return ['room_id' => $rooms[0]['id'], 'room' => $rooms[0]['label']];
    }

    // 2. Corrispondenza esatta case-insensitive
    $lowProposed = mb_strtolower($cleanLabel);
    foreach ($rooms as $r) {
        if (mb_strtolower($r['label']) === $lowProposed) {
            return ['room_id' => $r['id'], 'room' => $r['label']];
        }
    }

    // 3. Corrispondenza parziale / inclusione (es. "Cucina (piano cottura)" -> "Cucina")
    foreach ($rooms as $r) {
        $lowRoom = mb_strtolower($r['label']);
        if (str_contains($lowProposed, $lowRoom) || str_contains($lowRoom, $lowProposed)) {
            return ['room_id' => $r['id'], 'room' => $r['label']];
        }
    }

    // 4. Fallback sicuro: prima stanza configurata (o vuoto se consentito in manutenzioni)
    if ($allowEmpty) {
        return ['room_id' => null, 'room' => ''];
    }
    return ['room_id' => $rooms[0]['id'], 'room' => $rooms[0]['label']];
}

/**
 * Associa una categoria proposta dall'AI a una delle categorie attive in lookup_options.
 *
 * @param list<string> $validLabels
 */
function domo_ai_match_lookup_label(string $proposed, array $validLabels, string $fallback = 'Altro'): string
{
    $clean = trim($proposed);
    if (empty($validLabels)) {
        return $clean !== '' ? $clean : $fallback;
    }
    $low = mb_strtolower($clean);
    foreach ($validLabels as $lbl) {
        if (mb_strtolower($lbl) === $low) {
            return $lbl;
        }
    }
    foreach ($validLabels as $lbl) {
        $lowLbl = mb_strtolower($lbl);
        if ($low !== '' && (str_contains($low, $lowLbl) || str_contains($lowLbl, $low))) {
            return $lbl;
        }
    }
    return in_array($fallback, $validLabels, true) ? $fallback : $validLabels[0];
}

/**
 * Costruisce il contesto reale dal DB e il riepilogo leggibile per qualsiasi modulo AI di Domo.
 *
 * @return array{
 *     module: string,
 *     summary_text: string,
 *     chips: list<array{label: string, tone: string}>,
 *     counts: array<string, int>,
 *     data: array<string, mixed>
 * }
 */
function domo_ai_collect_module_context(PDO $pdo, string $module, array $currentUser): array
{
    $today = date('Y-m-d');
    $in5Days = date('Y-m-d', strtotime('+5 days'));
    $season = domo_ai_italian_season();

    if ($module === 'cleaning') {
        $house = domo_ai_collect_house_rooms();
        $pets = domo_is_house_module_enabled('pets')
            ? domo_ai_collect_pets_info($pdo)
            : ['list' => [], 'count' => 0, 'text' => ''];
        $gardenRows = domo_is_house_module_enabled('garden')
            ? $pdo->query(
                'SELECT title, zone_or_plant, activity_type FROM garden_tasks WHERE is_active = 1 ORDER BY zone_or_plant ASC LIMIT 50'
            )->fetchAll()
            : [];
        $gardenZones = array_values(array_unique(array_filter(array_map(
            static fn (array $r): string => trim((string) ($r['zone_or_plant'] ?? '')),
            $gardenRows
        ))));
        $existingClean = $pdo->query(
            'SELECT title, room, frequency_type, interval_days FROM cleaning_tasks WHERE is_active = 1 ORDER BY room ASC, title ASC LIMIT 100'
        )->fetchAll();

        $outdoorSummary = array_values(array_unique(array_merge($house['outdoor_rooms'], $gardenZones)));

        $parts = [];
        $parts[] = $house['count'] === 1 ? '1 stanza configurata' : "{$house['count']} stanze configurate";
        if ($pets['count'] > 0 && $pets['text'] !== '') {
            $parts[] = $pets['text'];
        }
        $summaryText = 'Rilevate ' . implode(', ', $parts);
        if (!empty($outdoorSummary)) {
            $nOut = count($outdoorSummary);
            $summaryText .= $nOut === 1 ? ' · 1 area esterna/giardino' : " · {$nOut} aree esterne/giardino";
        }
        if (!empty($existingClean)) {
            $nEx = count($existingClean);
            $summaryText .= $nEx === 1 ? ' · 1 attivita gia presente' : " · {$nEx} attivita gia presenti";
        }

        $chips = [
            ['label' => $house['count'] . ' stanze ("La Mia Casa")', 'tone' => 'primary'],
        ];
        if ($pets['count'] > 0) {
            $chips[] = ['label' => $pets['text'], 'tone' => 'info'];
        }
        if (!empty($outdoorSummary)) {
            $chips[] = ['label' => count($outdoorSummary) . ' zone esterne/giardino', 'tone' => 'success'];
        }
        if (!empty($existingClean)) {
            $chips[] = ['label' => count($existingClean) . ' pulizie gia attive (evita duplicati)', 'tone' => 'neutral'];
        }

        return [
            'module' => 'cleaning',
            'summary_text' => $summaryText,
            'chips' => $chips,
            'counts' => [
                'rooms' => $house['count'],
                'pets' => $pets['count'],
                'outdoor_zones' => count($outdoorSummary),
                'existing_tasks' => count($existingClean),
            ],
            'data' => [
                'today' => $today,
                'season' => $season,
                'house_rooms' => $house['rooms'],
                'outdoor_rooms' => $house['outdoor_rooms'],
                'pets' => $pets['list'],
                'pets_summary' => $pets['text'],
                'garden_zones' => $gardenZones,
                'garden_tasks' => $gardenRows,
                'existing_cleaning_tasks' => $existingClean,
            ],
        ];
    }

    if ($module === 'maintenance') {
        $house = domo_ai_collect_house_rooms();
        $pending = $pdo->query(
            "SELECT title, category, room, due_date, is_recurring, recurrence_unit, recurrence_value
             FROM maintenance_items
             WHERE status = 'pending'
             ORDER BY due_date ASC
             LIMIT 60"
        )->fetchAll();
        $historySystems = $pdo->query(
            "SELECT title, category, room, MAX(last_completed_at) AS last_done
             FROM maintenance_items
             WHERE status = 'completed'
             GROUP BY title, category, room
             ORDER BY last_done DESC
             LIMIT 40"
        )->fetchAll();
        $gardenZones = domo_is_house_module_enabled('garden')
            ? array_values(array_unique(array_filter(array_map(
                static fn (array $r): string => trim((string) ($r['zone_or_plant'] ?? '')),
                $pdo->query('SELECT DISTINCT zone_or_plant FROM garden_tasks WHERE is_active = 1 LIMIT 30')->fetchAll()
            ))))
            : [];
        $pets = domo_is_house_module_enabled('pets')
            ? domo_ai_collect_pets_info($pdo)
            : ['list' => [], 'count' => 0, 'text' => ''];

        $allCategories = array_values(array_unique(array_filter(array_map(
            static fn (array $r): string => trim((string) ($r['category'] ?? '')),
            array_merge($pending, $historySystems)
        ))));

        $summaryText = "Rilevate {$house['count']} stanze configurate, " . count($pending) . ' manutenzioni attive'
            . (!empty($allCategories) ? ' (' . count($allCategories) . ' categorie/impianti censiti)' : '')
            . (!empty($gardenZones) ? ', ' . count($gardenZones) . ' aree giardino' : '')
            . " · {$season['month_name']} ({$season['season_it']})";

        $chips = [
            ['label' => "{$season['month_name']} · {$season['season_it']}", 'tone' => 'warning'],
            ['label' => $house['count'] . ' stanze configurate', 'tone' => 'primary'],
            ['label' => count($pending) . ' scadenze gia attive', 'tone' => 'neutral'],
        ];
        if (!empty($historySystems)) {
            $chips[] = ['label' => count($historySystems) . ' impianti nello storico', 'tone' => 'info'];
        }
        if (!empty($gardenZones)) {
            $chips[] = ['label' => count($gardenZones) . ' aree esterne', 'tone' => 'success'];
        }

        return [
            'module' => 'maintenance',
            'summary_text' => $summaryText,
            'chips' => $chips,
            'counts' => [
                'rooms' => $house['count'],
                'pending' => count($pending),
                'censused_systems' => count($historySystems),
                'garden_zones' => count($gardenZones),
            ],
            'data' => [
                'today' => $today,
                'season' => $season,
                'house_rooms' => $house['rooms'],
                'outdoor_rooms' => $house['outdoor_rooms'],
                'garden_zones' => $gardenZones,
                'pets_summary' => $pets['text'],
                'pending_maintenance' => $pending,
                'censused_history_systems' => $historySystems,
                'known_categories' => $allCategories,
            ],
        ];
    }

    if ($module === 'garden') {
        $existing = $pdo->query(
            'SELECT title, zone_or_plant, activity_type, schedule_mode, interval_days, active_seasons, next_due_at
             FROM garden_tasks
             WHERE is_active = 1
             ORDER BY zone_or_plant ASC, next_due_at ASC
             LIMIT 70'
        )->fetchAll();
        $zones = array_values(array_unique(array_filter(array_map(
            static fn (array $r): string => trim((string) ($r['zone_or_plant'] ?? '')),
            $existing
        ))));
        $house = domo_ai_collect_house_rooms();
        $pets = domo_is_house_module_enabled('pets')
            ? domo_ai_collect_pets_info($pdo)
            : ['list' => [], 'count' => 0, 'text' => ''];

        $summaryText = 'Rilevate ' . count($zones) . ' zone/piante registrate (' . count($existing) . ' lavori attivi)'
            . (!empty($house['outdoor_rooms']) ? ', ' . count($house['outdoor_rooms']) . ' spazi esterni in Casa' : '')
            . ($pets['count'] > 0 ? ', ' . $pets['text'] . ' (trattamenti pet-safe)' : '')
            . " · {$season['month_name']} ({$season['season_it']})";

        $chips = [
            ['label' => "{$season['month_name']} · {$season['season_it']}", 'tone' => 'success'],
            ['label' => count($zones) . ' zone/piante', 'tone' => 'primary'],
            ['label' => count($existing) . ' lavori gia attivi', 'tone' => 'neutral'],
        ];
        if ($pets['count'] > 0) {
            $chips[] = ['label' => 'Pet-safe: ' . $pets['text'], 'tone' => 'info'];
        }

        return [
            'module' => 'garden',
            'summary_text' => $summaryText,
            'chips' => $chips,
            'counts' => [
                'zones' => count($zones),
                'existing_tasks' => count($existing),
                'outdoor_rooms' => count($house['outdoor_rooms']),
                'pets' => $pets['count'],
            ],
            'data' => [
                'today' => $today,
                'season' => $season,
                'zones_and_plants' => $zones,
                'outdoor_house_rooms' => $house['outdoor_rooms'],
                'existing_garden_tasks' => $existing,
                'pets' => $pets['list'],
                'pets_summary' => $pets['text'],
            ],
        ];
    }

    if ($module === 'pets') {
        $pets = domo_ai_collect_pets_info($pdo);
        $schedules = $pdo->query(
            'SELECT s.id, p.name AS pet_name, p.species, s.care_type, s.title, s.dosage_or_notes,
                    s.is_recurring, s.recurrence_unit, s.recurrence_value, s.next_due_at,
                    s.product_id, pr.name AS product_name
             FROM pet_care_schedules s
             INNER JOIN pets p ON p.id = s.pet_id
             LEFT JOIN products pr ON pr.id = s.product_id
             WHERE s.is_active = 1 AND p.is_active = 1
             ORDER BY s.next_due_at ASC'
        )->fetchAll();
        $pantry = $pdo->query(
            'SELECT pi.id, pi.product_id, pi.custom_name, pi.location, pi.quantity, pi.unit,
                    pi.min_threshold, pi.expiry_date, pr.category, pr.name AS catalog_name
             FROM pantry_items pi
             LEFT JOIN products pr ON pr.id = pi.product_id
             ORDER BY CASE WHEN pi.min_threshold > 0 AND pi.quantity <= pi.min_threshold THEN 0 ELSE 1 END,
                      CASE WHEN pi.expiry_date IS NULL THEN 1 ELSE 0 END,
                      pi.expiry_date ASC
             LIMIT 120'
        )->fetchAll();
        $pendingShopping = $pdo->query(
            "SELECT item_name, category, quantity, unit, source_type
             FROM shopping_items
             WHERE status = 'pending'
             ORDER BY created_at DESC
             LIMIT 80"
        )->fetchAll();

        $summaryText = ($pets['count'] > 0 ? 'Rilevati ' . $pets['text'] : 'Nessun animale attivo registrato')
            . ' · ' . count($schedules) . ' terapie/scadenze attive'
            . ' · ' . count($pantry) . ' voci in dispensa'
            . ' · ' . count($pendingShopping) . ' articoli gia in lista spesa';

        $chips = [
            ['label' => $pets['count'] > 0 ? $pets['text'] : '0 animali', 'tone' => 'primary'],
            ['label' => count($schedules) . ' piani cura attivi', 'tone' => 'info'],
            ['label' => count($pantry) . ' giacenze dispensa', 'tone' => 'neutral'],
            ['label' => count($pendingShopping) . ' gia in lista spesa', 'tone' => 'warning'],
        ];

        return [
            'module' => 'pets',
            'summary_text' => $summaryText,
            'chips' => $chips,
            'counts' => [
                'pets' => $pets['count'],
                'schedules' => count($schedules),
                'pantry_items' => count($pantry),
                'pending_shopping' => count($pendingShopping),
            ],
            'data' => [
                'today' => $today,
                'pets' => $pets['list'],
                'pets_summary' => $pets['text'],
                'schedules' => $schedules,
                'pantry_items' => $pantry,
                'pending_shopping' => $pendingShopping,
            ],
        ];
    }

    // Default: 'pantry' (menu anti-spreco) o 'shopping' (spesa intelligente)
    $pantryAll = $pdo->query(
        'SELECT pi.id, pi.product_id, pi.custom_name, pi.location, pi.quantity, pi.unit,
                pi.min_threshold, pi.expiry_date, pr.category, pr.is_food
         FROM pantry_items pi
         LEFT JOIN products pr ON pr.id = pi.product_id
         WHERE pi.quantity > 0
         ORDER BY CASE WHEN pi.expiry_date IS NULL THEN 1 ELSE 0 END, pi.expiry_date ASC
         LIMIT 100'
    )->fetchAll();

    $expiringCount = 0;
    $lowStockItems = [];
    foreach ($pantryAll as $item) {
        if (!empty($item['expiry_date']) && (string) $item['expiry_date'] <= $in5Days) {
            $expiringCount++;
        }
        if ((float) ($item['min_threshold'] ?? 0) > 0 && (float) $item['quantity'] <= (float) $item['min_threshold']) {
            $lowStockItems[] = [
                'name' => $item['custom_name'],
                'quantity' => $item['quantity'],
                'min_threshold' => $item['min_threshold'],
                'unit' => $item['unit'],
            ];
        }
    }

    $pendingShopping = $pdo->query(
        "SELECT item_name, category, quantity, unit, priority
         FROM shopping_items
         WHERE status = 'pending'
         ORDER BY category ASC, item_name ASC
         LIMIT 100"
    )->fetchAll();

    $categories = domo_lookup_labels('shopping_category', true);
    $activeUsersCount = max(1, (int) $pdo->query('SELECT COUNT(*) FROM users WHERE is_active = 1')->fetchColumn());

    if ($module === 'shopping') {
        $products = $pdo->query(
            'SELECT id, name, brand, category, default_unit FROM products WHERE is_archived = 0 ORDER BY name ASC LIMIT 180'
        )->fetchAll();

        $summaryText = 'Rilevati ' . count($pendingShopping) . ' articoli gia in lista spesa, '
            . count($pantryAll) . ' prodotti presenti in dispensa'
            . (!empty($lowStockItems) ? ' (' . count($lowStockItems) . ' sotto soglia)' : '')
            . ' e ' . count($products) . ' prodotti nel catalogo locale';

        $chips = [
            ['label' => count($pendingShopping) . ' gia in lista spesa', 'tone' => 'warning'],
            ['label' => count($pantryAll) . ' in dispensa', 'tone' => 'info'],
            ['label' => count($products) . ' nel catalogo', 'tone' => 'primary'],
        ];
        if (!empty($lowStockItems)) {
            $chips[] = ['label' => count($lowStockItems) . ' sotto soglia', 'tone' => 'danger'];
        }

        return [
            'module' => 'shopping',
            'summary_text' => $summaryText,
            'chips' => $chips,
            'counts' => [
                'pending_shopping' => count($pendingShopping),
                'pantry_items' => count($pantryAll),
                'low_stock' => count($lowStockItems),
                'products' => count($products),
            ],
            'data' => [
                'today' => $today,
                'categories' => $categories,
                'products' => $products,
                'pantry_items' => $pantryAll,
                'low_stock_items' => $lowStockItems,
                'pending_shopping' => $pendingShopping,
            ],
        ];
    }

    // 'pantry' / weekly_menu
    $summaryText = 'Rilevati ' . count($pantryAll) . ' prodotti in dispensa'
        . ($expiringCount > 0 ? " ({$expiringCount} in scadenza entro 5 gg)" : '')
        . (!empty($lowStockItems) ? ', ' . count($lowStockItems) . ' sotto soglia' : '')
        . ' e ' . count($pendingShopping) . ' articoli gia in lista spesa (no doppioni)';

    $chips = [
        ['label' => count($pantryAll) . ' prodotti in dispensa', 'tone' => 'primary'],
        ['label' => $expiringCount . ' in scadenza', 'tone' => $expiringCount > 0 ? 'danger' : 'success'],
        ['label' => count($pendingShopping) . ' gia in lista spesa', 'tone' => 'warning'],
    ];

    return [
        'module' => 'pantry',
        'summary_text' => $summaryText,
        'chips' => $chips,
        'counts' => [
            'pantry_items' => count($pantryAll),
            'expiring' => $expiringCount,
            'low_stock' => count($lowStockItems),
            'pending_shopping' => count($pendingShopping),
            'default_people' => min(12, $activeUsersCount),
        ],
        'data' => [
            'today' => $today,
            'season' => $season,
            'categories' => $categories,
            'pantry_items' => $pantryAll,
            'low_stock_items' => $lowStockItems,
            'pending_shopping' => $pendingShopping,
        ],
    ];
}

// ============================================================================
// GET: Stato configurazione AI utente oppure riepilogo contesto DB per modulo
// ============================================================================
if ($method === 'GET') {
    $getAction = trim((string) ($_GET['action'] ?? ''));
    if ($getAction === 'context_summary') {
        $mod = trim((string) ($_GET['module'] ?? 'cleaning'));
        $allowedMods = ['cleaning', 'maintenance', 'garden', 'pets', 'pantry', 'shopping'];
        if (!in_array($mod, $allowedMods, true)) {
            domo_json_error('Modulo contesto non valido.', 422);
        }
        $permMod = $mod === 'pantry' ? 'pantry' : $mod;
        domo_require_permission($permMod, 'view', true);

        $ctx = domo_ai_collect_module_context($pdo, $mod, $currentUser);
        $extra = [];
        if ($mod === 'cleaning' || $mod === 'maintenance') {
            $extra['house_rooms'] = $ctx['data']['house_rooms'] ?? [];
        }
        domo_json_ok(array_merge([
            'module' => $ctx['module'],
            'summary_text' => $ctx['summary_text'],
            'chips' => $ctx['chips'],
            'counts' => $ctx['counts'],
        ], $extra));
    }
    $stmtOwn = $pdo->prepare(
        'SELECT provider, api_key_hint, model_name, custom_endpoint, is_shared_with_family, is_enabled,
                CASE WHEN api_key_encrypted IS NOT NULL AND api_key_encrypted <> \'\' THEN 1 ELSE 0 END AS has_api_key
         FROM ai_settings
         WHERE user_id = :uid
         LIMIT 1'
    );
    $stmtOwn->execute([':uid' => $userId]);
    $own = $stmtOwn->fetch() ?: [
        'provider' => 'none',
        'api_key_hint' => null,
        'model_name' => '',
        'custom_endpoint' => '',
        'is_shared_with_family' => 0,
        'is_enabled' => 0,
        'has_api_key' => 0,
    ];

    $eff = domo_ai_effective_config($currentUser);
    $keysInfo = domo_ai_crypto_keys();

    domo_json_ok([
        'settings' => [
            'provider' => (string) $own['provider'],
            'has_api_key' => (int) $own['has_api_key'] === 1,
            'api_key_hint' => $own['api_key_hint'],
            'model_name' => (string) ($own['model_name'] ?? ''),
            'custom_endpoint' => (string) ($own['custom_endpoint'] ?? ''),
            'is_shared_with_family' => (int) $own['is_shared_with_family'] === 1,
            'is_enabled' => (int) $own['is_enabled'] === 1,
        ],
        'effective' => [
            'available' => $eff !== null,
            'source' => $eff['source'] ?? 'none',
            'provider' => $eff['provider'] ?? 'none',
            'model_name' => $eff['model_name'] ?? '',
        ],
        'providers' => domo_ai_providers_catalog(),
        'has_dedicated_encryption_key' => $keysInfo['has_dedicated_key'],
    ]);
}

// ============================================================================
// POST: Salvataggio configurazione, Test connessione e Azioni AI Smart
// ============================================================================
if ($method === 'POST') {
    domo_require_csrf(true);
    $data = domo_request_data();
    $action = (string) ($data['action'] ?? '');
    $catalog = domo_ai_providers_catalog();

    // ------------------------------------------------------------------------
    // 1. Salva impostazioni AI BYOK (cifratura AES-256-CBC lato server)
    // ------------------------------------------------------------------------
    if ($action === 'save_settings') {
        domo_block_in_demo_mode('Nella Modalita Demo Pubblica la modifica delle impostazioni AI e delle chiavi API e disabilitata.');
        $provider = trim((string) ($data['provider'] ?? 'none'));
        if (!array_key_exists($provider, $catalog)) {
            domo_json_error('Provider AI non valido.', 422);
        }

        $modelName = trim((string) ($data['model_name'] ?? ''));
        if ($modelName === '' && $provider !== 'none') {
            $modelName = $catalog[$provider]['default_model'];
        }
        $customEndpoint = trim((string) ($data['custom_endpoint'] ?? ''));
        if ($provider === 'openai_compatible' && $customEndpoint !== '') {
            $ssrfCheck = domo_ai_validate_custom_endpoint($customEndpoint);
            if (!$ssrfCheck['ok']) {
                domo_json_error($ssrfCheck['error'], 422);
            }
        }

        $isEnabled = ((int) ($data['is_enabled'] ?? 0) === 1 && $provider !== 'none') ? 1 : 0;
        $isShared = ($isAdmin && (int) ($data['is_shared_with_family'] ?? 0) === 1) ? 1 : 0;
        $plainKey = trim((string) ($data['api_key'] ?? ''));
        $clearKey = (int) ($data['clear_key'] ?? 0) === 1;

        $existingStmt = $pdo->prepare('SELECT * FROM ai_settings WHERE user_id = :uid LIMIT 1');
        $existingStmt->execute([':uid' => $userId]);
        $existing = $existingStmt->fetch();

        $encryptedKey = $existing ? ($existing['api_key_encrypted'] ?? null) : null;
        $keyHint = $existing ? ($existing['api_key_hint'] ?? null) : null;

        if ($clearKey) {
            $encryptedKey = null;
            $keyHint = null;
            $isEnabled = 0;
        } elseif ($plainKey !== '') {
            $encryptedKey = domo_ai_encrypt_key($plainKey);
            $keyHint = domo_ai_mask_hint($plainKey);
        }

        if ($isEnabled === 1 && empty($encryptedKey)) {
            domo_json_error('Inserisci una API key valida per attivare l\'Assistente AI.', 422);
        }

        $now = domo_now();
        if ($existing) {
            $upd = $pdo->prepare(
                'UPDATE ai_settings
                 SET provider = :provider,
                     api_key_encrypted = :enc_key,
                     api_key_hint = :hint,
                     model_name = :model,
                     custom_endpoint = :endpoint,
                     is_shared_with_family = :shared,
                     is_enabled = :enabled,
                     updated_at = :now
                 WHERE user_id = :uid'
            );
            $upd->execute([
                ':provider' => $provider,
                ':enc_key' => $encryptedKey,
                ':hint' => $keyHint,
                ':model' => $modelName !== '' ? mb_substr($modelName, 0, 120) : null,
                ':endpoint' => $customEndpoint !== '' ? mb_substr($customEndpoint, 0, 500) : null,
                ':shared' => $isShared,
                ':enabled' => $isEnabled,
                ':now' => $now,
                ':uid' => $userId,
            ]);
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO ai_settings
                    (user_id, provider, api_key_encrypted, api_key_hint, model_name, custom_endpoint,
                     is_shared_with_family, is_enabled, created_at, updated_at)
                 VALUES
                    (:uid, :provider, :enc_key, :hint, :model, :endpoint, :shared, :enabled, :c, :u)'
            );
            $ins->execute([
                ':uid' => $userId,
                ':provider' => $provider,
                ':enc_key' => $encryptedKey,
                ':hint' => $keyHint,
                ':model' => $modelName !== '' ? mb_substr($modelName, 0, 120) : null,
                ':endpoint' => $customEndpoint !== '' ? mb_substr($customEndpoint, 0, 500) : null,
                ':shared' => $isShared,
                ':enabled' => $isEnabled,
                ':c' => $now,
                ':u' => $now,
            ]);
        }

        domo_json_ok([
            'saved' => true,
            'has_api_key' => !empty($encryptedKey),
            'api_key_hint' => $keyHint,
            'is_enabled' => $isEnabled === 1,
        ]);
    }

    // ------------------------------------------------------------------------
    // 2. Testa connessione API (con la chiave nel form oppure quella gia salvata)
    // ------------------------------------------------------------------------
    if ($action === 'test_connection') {
        $provider = trim((string) ($data['provider'] ?? ''));
        $model = trim((string) ($data['model_name'] ?? ''));
        $endpoint = trim((string) ($data['custom_endpoint'] ?? ''));
        $plainKey = trim((string) ($data['api_key'] ?? ''));

        if ($plainKey === '') {
            $stmt = $pdo->prepare('SELECT * FROM ai_settings WHERE user_id = :uid LIMIT 1');
            $stmt->execute([':uid' => $userId]);
            $row = $stmt->fetch();
            if ($row) {
                $plainKey = domo_ai_decrypt_key((string) ($row['api_key_encrypted'] ?? ''));
                if ($provider === '') {
                    $provider = (string) $row['provider'];
                }
                if ($model === '') {
                    $model = (string) ($row['model_name'] ?? '');
                }
                if ($endpoint === '') {
                    $endpoint = (string) ($row['custom_endpoint'] ?? '');
                }
            }
        }

        if ($provider === '' || $provider === 'none' || !array_key_exists($provider, $catalog)) {
            domo_json_error('Seleziona un provider AI valido prima di testare la connessione.', 422);
        }
        if ($plainKey === '' && $provider !== 'openai_compatible') {
            domo_json_error('Inserisci una API key (o salvala prima) per eseguire il test.', 422);
        }

        $res = domo_ai_call_json(
            ['provider' => $provider, 'api_key' => $plainKey, 'model' => $model, 'custom_endpoint' => $endpoint],
            'Sei un test di connettivita per l\'app Domo. Rispondi solo con il JSON richiesto.',
            'Restituisci ESATTAMENTE questo schema JSON: {"status":"ok","reply":"Connessione Domo AI operativa"}'
        );

        if (!$res['ok']) {
            domo_json_error('Test connessione fallito: ' . $res['error'], 422);
        }

        domo_json_ok([
            'reply' => (string) ($res['json']['reply'] ?? 'Connessione riuscita'),
            'latency_ms' => $res['latency_ms'],
        ]);
    }

    // Da qui in poi richiediamo una configurazione AI attiva (personale o condivisa)
    $runtimeCfg = domo_ai_require_runtime_config($currentUser);

    // ------------------------------------------------------------------------
    // AZIONE 1: Menu settimanale anti-spreco (Spesa + Dispensa, context-aware)
    // ------------------------------------------------------------------------
    if ($action === 'weekly_menu') {
        domo_require_permission('pantry', 'view', true);
        $ctx = domo_ai_collect_module_context($pdo, 'pantry', $currentUser);
        $d = $ctx['data'];
        $people = max(1, min(12, (int) ($data['people'] ?? ($ctx['counts']['default_people'] ?? 2))));
        $days = max(2, min(7, (int) ($data['days'] ?? 5)));
        $prefs = trim((string) ($data['preferences'] ?? ''));

        $sys = 'Sei uno chef domestico anti-spreco per Domo. Dai massima priorita agli ingredienti con data di scadenza piu vicina e tieni conto delle scorte gia in casa e della stagione corrente. Usa ESCLUSIVAMENTE reparti presenti nella lista categorie fornita. NON proporre in missing_ingredients articoli che risultano gia nella lista della spesa attiva (o gia presenti in abbondanza in dispensa).';
        $prompt = "Oggi e {$d['today']} ({$d['season']['month_name']} · {$d['season']['season_it']}). Persone: {$people}. Giorni menu: {$days}."
            . ($prefs !== '' ? " Preferenze/vincoli extra: {$prefs}." : '')
            . "\nGiacenze attuali in casa con scadenze e soglie (JSON): " . json_encode($d['pantry_items'], JSON_UNESCAPED_UNICODE)
            . "\nProdotti sotto soglia minima: " . json_encode($d['low_stock_items'], JSON_UNESCAPED_UNICODE)
            . "\nArticoli GIA presenti nella Lista della Spesa (NON duplicare in missing_ingredients): " . json_encode($d['pending_shopping'], JSON_UNESCAPED_UNICODE)
            . "\nCategorie spesa valide: " . json_encode($d['categories'], JSON_UNESCAPED_UNICODE)
            . "\nRestituisci JSON con schema esatto:\n"
            . '{"summary":"breve sintesi anti-spreco","meals":[{"day":"Giorno 1","meal_slot":"lunch|dinner","meal_name":"Nome piatto","course":"Primo|Secondo|Contorno|Piatto unico|Dolce / Colazione|Snack","prep_minutes":25,"servings":' . $people . ',"uses_expiring":["ingrediente in scadenza"],"ingredients":[{"name":"Nome ingrediente","quantity":200,"unit":"g","category":"una delle categorie valide"}],"notes":"breve nota/procedimento"}],"missing_ingredients":[{"item_name":"Nome ingrediente mancante","category":"una delle categorie valide","quantity":1,"unit":"pz","notes":"per quale piatto"}]}';

        $res = domo_ai_call_json($runtimeCfg, $sys, $prompt);
        if (!$res['ok']) {
            domo_json_error($res['error'], 502);
        }

        // Normalizza categorie e segnala/filtra eventuali doppioni gia in lista spesa
        $result = $res['json'];
        if (!empty($result['missing_ingredients']) && is_array($result['missing_ingredients'])) {
            $pendingNames = array_map(
                static fn (array $s): string => mb_strtolower(trim((string) ($s['item_name'] ?? ''))),
                $d['pending_shopping']
            );
            foreach ($result['missing_ingredients'] as &$mi) {
                $mi['category'] = domo_ai_match_lookup_label((string) ($mi['category'] ?? ''), $d['categories'], 'Altro');
                $lowName = mb_strtolower(trim((string) ($mi['item_name'] ?? '')));
                $mi['already_in_shopping'] = ($lowName !== '' && in_array($lowName, $pendingNames, true));
            }
            unset($mi);
        }

        domo_json_ok([
            'result' => $result,
            'context_summary' => $ctx['summary_text'],
            'latency_ms' => $res['latency_ms'],
        ]);
    }

    // ------------------------------------------------------------------------
    // AZIONE 2: Inserimento rapido lista spesa da testo naturale (context-aware)
    // ------------------------------------------------------------------------
    if ($action === 'parse_shopping_text') {
        domo_require_permission('shopping', 'operate', true);
        $text = trim((string) ($data['text'] ?? ''));
        if ($text === '') {
            domo_json_error('Scrivi una frase con i prodotti da comprare.', 422);
        }

        $ctx = domo_ai_collect_module_context($pdo, 'shopping', $currentUser);
        $d = $ctx['data'];

        $sys = 'Sei un assistente per la Lista della Spesa di Domo. Estrai ogni articolo dalla frase utente, associalo al product_id del catalogo se c\'e corrispondenza chiara (altrimenti null) e scegli sempre una categoria dalla lista valida. Controlla inoltre la Lista della Spesa gia attiva e le giacenze in dispensa: imposta already_in_shopping=true se l\'articolo e gia in lista spesa, e inserisci un breve avviso in notes se e gia presente in dispensa o in scadenza.';
        $prompt = "Frase utente: \"{$text}\"\n"
            . "Reparti/categorie validi: " . json_encode($d['categories'], JSON_UNESCAPED_UNICODE) . "\n"
            . "Catalogo prodotti locale: " . json_encode($d['products'], JSON_UNESCAPED_UNICODE) . "\n"
            . "Articoli GIA in Lista della Spesa (evita doppioni): " . json_encode($d['pending_shopping'], JSON_UNESCAPED_UNICODE) . "\n"
            . "Giacenze gia presenti in dispensa: " . json_encode($d['pantry_items'], JSON_UNESCAPED_UNICODE) . "\n"
            . 'Restituisci JSON con schema esatto: {"items":[{"item_name":"Nome pulito","product_id":null,"category":"categoria valida","quantity":1,"unit":"pz","priority":"normal","already_in_shopping":false,"notes":""}]}';

        $res = domo_ai_call_json($runtimeCfg, $sys, $prompt);
        if (!$res['ok']) {
            domo_json_error($res['error'], 502);
        }

        $result = $res['json'];
        if (!empty($result['items']) && is_array($result['items'])) {
            $pendingNames = array_map(
                static fn (array $s): string => mb_strtolower(trim((string) ($s['item_name'] ?? ''))),
                $d['pending_shopping']
            );
            foreach ($result['items'] as &$it) {
                $it['category'] = domo_ai_match_lookup_label((string) ($it['category'] ?? ''), $d['categories'], 'Altro');
                $lowName = mb_strtolower(trim((string) ($it['item_name'] ?? '')));
                if (empty($it['already_in_shopping']) && $lowName !== '' && in_array($lowName, $pendingNames, true)) {
                    $it['already_in_shopping'] = true;
                }
            }
            unset($it);
        }

        domo_json_ok([
            'result' => $result,
            'context_summary' => $ctx['summary_text'],
            'latency_ms' => $res['latency_ms'],
        ]);
    }

    // ------------------------------------------------------------------------
    // AZIONE 3: Normalizzazione prodotto barcode / catalogo
    // ------------------------------------------------------------------------
    if ($action === 'normalize_product') {
        domo_require_permission('products', 'operate', true);
        $rawName = trim((string) ($data['name'] ?? ''));
        $rawBrand = trim((string) ($data['brand'] ?? ''));
        $rawNotes = trim((string) ($data['notes'] ?? ''));
        $ean = trim((string) ($data['ean'] ?? ''));

        if ($rawName === '') {
            domo_json_error('Inserisci almeno il nome grezzo del prodotto da normalizzare.', 422);
        }

        $categories = domo_lookup_labels('shopping_category', true);
        $locations = domo_lookup_labels('pantry_location', true);

        $sys = 'Sei un curatore di catalogo prodotti domestico in italiano. Ripulisci nomi disordinati o in inglese importati da database barcode in un nome chiaro e conciso in italiano, scegliendo categoria e ubicazione solo tra quelle valide.';
        $prompt = "Prodotto grezzo: " . json_encode(['ean' => $ean, 'name' => $rawName, 'brand' => $rawBrand, 'notes' => $rawNotes], JSON_UNESCAPED_UNICODE) . "\n"
            . "Categorie valide: " . json_encode($categories, JSON_UNESCAPED_UNICODE) . "\n"
            . "Ubicazioni valide: " . json_encode($locations, JSON_UNESCAPED_UNICODE) . "\n"
            . 'Restituisci JSON con schema esatto: {"name":"Nome pulito in italiano","brand":"Marca pulita o stringa vuota","category":"categoria valida","is_food":1,"default_unit":"pz","default_min_threshold":1,"default_location":"ubicazione valida","notes":"eventuale formato pulito"}';

        $res = domo_ai_call_json($runtimeCfg, $sys, $prompt);
        if (!$res['ok']) {
            domo_json_error($res['error'], 502);
        }
        $norm = $res['json'];
        if (is_array($norm)) {
            $norm['category'] = domo_ai_match_lookup_label((string) ($norm['category'] ?? ''), $categories, 'Altro');
            $norm['default_location'] = domo_ai_match_lookup_label((string) ($norm['default_location'] ?? ''), $locations, 'Dispensa cucina');
        }
        domo_json_ok(['result' => $norm, 'latency_ms' => $res['latency_ms']]);
    }

    // ------------------------------------------------------------------------
    // AZIONE 4: Generatore piano pulizie & attivita casa basato sui dati reali
    // ------------------------------------------------------------------------
    if ($action === 'generate_cleaning_plan') {
        domo_require_permission('cleaning', 'operate', true);
        $extraNotes = trim((string) ($data['description'] ?? ''));
        $ctx = domo_ai_collect_module_context($pdo, 'cleaning', $currentUser);
        $d = $ctx['data'];
        $householdTypes = domo_household_task_types();
        if (empty($householdTypes)) {
            $householdTypes = ['Pulizia stanza', 'Bucato & Lavatrice', 'Stendere / Asciugatrice', 'Stiratura', 'Raccolta differenziata / Rifiuti', 'Gestione casa generica'];
        }

        $sys = 'Sei un esperto di organizzazione domestica per Domo. Crea un piano realistico e completo di pulizie e faccende quotidiane/ricorrenti (pulizie per stanza, bucato & lavatrice, stendere/asciugatrice, stiratura, raccolta differenziata, cambio lenzuola) basato ESCLUSIVAMENTE sui dati reali della casa gia configurati nel database (stanze reali, animali domestici presenti, eventuali aree esterne/giardino e stagione). '
            . 'REGOLE RIGIDE: '
            . '1) Assegna ad ogni attivita un task_type ESATTAMENTE presente nella lista household_task_types. '
            . '2) Per le attivita di tipo "Pulizia stanza", scegli obbligatoriamente room_id e room ESATTAMENTE dalla lista house_rooms. Per faccende domestiche trasversali (es. Bucato & Lavatrice, Stendere / Asciugatrice, Raccolta differenziata), room puo essere stringa vuota "" e room_id null. '
            . '3) Se utile (es. avviare lavatrice, stendere bucato, portare fuori la differenziata la sera), suggerisci un due_time realistico in formato HH:MM, altrimenti null. '
            . '4) Se sono presenti animali domestici, adatta frequenze e compiti specifici. '
            . '5) NON duplicare nessuna delle attivita gia presenti in existing_cleaning_tasks.';

        $prompt = "Riepilogo contesto reale rilevato da Domo: {$ctx['summary_text']}.\n"
            . "Data odierna: {$d['today']} ({$d['season']['month_name']} · {$d['season']['season_it']}).\n"
            . ($extraNotes !== '' ? "Note/preferenze extra dell'utente: \"{$extraNotes}\"\n" : "Note extra utente: nessuna (basati integralmente sui dati reali della casa qui sotto).\n")
            . "Tipi attivita domestiche validi (household_task_types — usa ESATTAMENTE questi label): " . json_encode($householdTypes, JSON_UNESCAPED_UNICODE) . "\n"
            . "Stanze reali configurate in lookup_options (house_room — usa ESATTAMENTE questi id e label): " . json_encode($d['house_rooms'], JSON_UNESCAPED_UNICODE) . "\n"
            . "Animali domestici attivi in casa: " . json_encode($d['pets'], JSON_UNESCAPED_UNICODE) . "\n"
            . "Aree esterne/giardino rilevate: " . json_encode(['outdoor_rooms' => $d['outdoor_rooms'], 'garden_zones' => $d['garden_zones']], JSON_UNESCAPED_UNICODE) . "\n"
            . "Attivita GIA presenti (NON duplicare): " . json_encode($d['existing_cleaning_tasks'], JSON_UNESCAPED_UNICODE) . "\n"
            . 'Restituisci JSON con schema esatto (max 15 attivita concrete): {"summary":"breve sintesi del piano calibrato su stanze, faccende e animali","tasks":[{"title":"Titolo attivita","task_type":"label da household_task_types","room_id":1,"room":"label esatto da house_rooms oppure stringa vuota","frequency_type":"daily|weekly|monthly|seasonal|custom_days","interval_days":7,"due_time":"HH:MM oppure null","description":"breve nota operativa"}]}';

        $res = domo_ai_call_json($runtimeCfg, $sys, $prompt);
        if (!$res['ok']) {
            domo_json_error($res['error'], 502);
        }

        // Validazione e normalizzazione rigorosa di task_type, room_id/room e due_time
        $result = $res['json'];
        $validFreqs = ['daily', 'weekly', 'monthly', 'seasonal', 'custom_days'];
        if (!empty($result['tasks']) && is_array($result['tasks'])) {
            foreach ($result['tasks'] as &$t) {
                $tType = domo_ai_match_lookup_label((string) ($t['task_type'] ?? ''), $householdTypes, 'Pulizia stanza');
                $t['task_type'] = $tType;
                $allowEmptyRoom = (mb_strtolower($tType) !== 'pulizia stanza');
                $matched = domo_ai_match_house_room($t['room_id'] ?? null, (string) ($t['room'] ?? ''), $d['house_rooms'], $allowEmptyRoom);
                $t['room_id'] = $matched['room_id'];
                $t['room'] = $matched['room'];
                $t['due_time'] = domo_normalize_time(isset($t['due_time']) ? (string) $t['due_time'] : null);
                $ft = (string) ($t['frequency_type'] ?? 'weekly');
                if (!in_array($ft, $validFreqs, true)) {
                    $ft = 'weekly';
                }
                $t['frequency_type'] = $ft;
                $t['interval_days'] = max(1, (int) ($t['interval_days'] ?? match ($ft) {
                    'daily' => 1,
                    'weekly' => 7,
                    'monthly' => 30,
                    'seasonal' => 90,
                    default => 7,
                }));
            }
            unset($t);
        }

        domo_json_ok([
            'result' => $result,
            'context_summary' => $ctx['summary_text'],
            'house_rooms' => $d['house_rooms'],
            'household_task_types' => $householdTypes,
            'latency_ms' => $res['latency_ms'],
        ]);
    }

    // ------------------------------------------------------------------------
    // AZIONE 5: Ottimizzatore tempo ("Ho N minuti oggi", con tempi storici reali)
    // ------------------------------------------------------------------------
    if ($action === 'optimize_cleaning_time') {
        domo_require_permission('cleaning', 'view', true);
        $minutes = max(5, min(240, (int) ($data['minutes'] ?? 30)));
        $includeOther = !empty($data['include_other']);
        $today = date('Y-m-d');
        $pets = domo_is_house_module_enabled('pets')
            ? domo_ai_collect_pets_info($pdo)
            : ['list' => [], 'count' => 0, 'text' => ''];

        $cleanStats = domo_get_task_time_stats($pdo, 'cleaning');
        $cleanRows = $pdo->query(
            'SELECT id, title, task_type, room, frequency_type, next_due_at, due_time, estimated_minutes, auto_estimate_from_timer, description
             FROM cleaning_tasks
             WHERE is_active = 1
             ORDER BY next_due_at ASC, CASE WHEN due_time IS NULL OR due_time = \'\' THEN 1 ELSE 0 END ASC, due_time ASC
             LIMIT 40'
        )->fetchAll();

        $candidates = [];
        $candByKey = [];

        foreach ($cleanRows as $r) {
            $tid = (int) $r['id'];
            $st = $cleanStats[$tid] ?? null;
            $hasHist = $st !== null && (int) $st['runs_count'] > 0;
            $savedEst = isset($r['estimated_minutes']) && (int) $r['estimated_minutes'] > 0 ? (int) $r['estimated_minutes'] : 0;
            $autoEst = !isset($r['auto_estimate_from_timer']) || (int) $r['auto_estimate_from_timer'] === 1;
            if (!$autoEst && $savedEst > 0) {
                $estMin = $savedEst;
                $timeSrc = 'manual';
            } elseif ($hasHist) {
                $estMin = (int) $st['avg_minutes'];
                $timeSrc = 'historical';
            } elseif ($savedEst > 0) {
                $estMin = $savedEst;
                $timeSrc = 'estimated';
            } else {
                $estMin = domo_estimate_fallback_minutes('cleaning', (string) $r['title'], (string) ($r['frequency_type'] ?? ''));
                $timeSrc = 'estimated';
            }
            $days = domo_days_until((string) $r['next_due_at']);
            $tType = trim((string) ($r['task_type'] ?? '')) ?: 'Pulizia stanza';
            $tRoom = trim((string) ($r['room'] ?? ''));
            $tTime = domo_normalize_time($r['due_time'] !== null ? (string) $r['due_time'] : null);

            $entry = [
                'task_id' => $tid,
                'domain' => 'cleaning',
                'domain_label' => $tType !== 'Pulizia stanza' ? $tType : 'Pulizie',
                'task_type' => $tType,
                'title' => (string) $r['title'],
                'room' => $tRoom !== '' ? $tRoom : 'Casa',
                'next_due_at' => (string) $r['next_due_at'],
                'due_time' => $tTime,
                'days_until' => $days,
                'estimated_minutes' => $estMin,
                'time_source' => $timeSrc,
                'runs_count' => $hasHist ? (int) $st['runs_count'] : 0,
                'last_minutes' => $hasHist ? (int) $st['last_minutes'] : null,
                'description' => (string) ($r['description'] ?? ''),
            ];
            $candidates[] = $entry;
            $candByKey['cleaning:' . $tid] = $entry;
        }

        if ($includeOther && domo_can_view('maintenance', $currentUser)) {
            $maintStats = domo_get_task_time_stats($pdo, 'maintenance');
            $mStmt = $pdo->prepare(
                "SELECT id, title, category, room, due_date, due_time, estimated_minutes, auto_estimate_from_timer, description
                 FROM maintenance_items
                 WHERE status = 'pending' AND due_date <= :lim
                 ORDER BY due_date ASC, CASE WHEN due_time IS NULL OR due_time = '' THEN 1 ELSE 0 END ASC, due_time ASC
                 LIMIT 15"
            );
            $mStmt->execute([':lim' => date('Y-m-d', strtotime('+14 days'))]);
            foreach ($mStmt->fetchAll() as $r) {
                $tid = (int) $r['id'];
                $st = $maintStats[$tid] ?? null;
                $hasHist = $st !== null && (int) $st['runs_count'] > 0;
                $savedEst = isset($r['estimated_minutes']) && (int) $r['estimated_minutes'] > 0 ? (int) $r['estimated_minutes'] : 0;
                $autoEst = !isset($r['auto_estimate_from_timer']) || (int) $r['auto_estimate_from_timer'] === 1;
                if (!$autoEst && $savedEst > 0) {
                    $estMin = $savedEst;
                    $timeSrc = 'manual';
                } elseif ($hasHist) {
                    $estMin = (int) $st['avg_minutes'];
                    $timeSrc = 'historical';
                } elseif ($savedEst > 0) {
                    $estMin = $savedEst;
                    $timeSrc = 'estimated';
                } else {
                    $estMin = domo_estimate_fallback_minutes('maintenance', (string) $r['title']);
                    $timeSrc = 'estimated';
                }
                $entry = [
                    'task_id' => $tid,
                    'domain' => 'maintenance',
                    'domain_label' => 'Manutenzioni',
                    'task_type' => (string) ($r['category'] ?: 'Manutenzione'),
                    'title' => (string) $r['title'],
                    'room' => (string) ($r['room'] ?: ($r['category'] ?: 'Casa')),
                    'next_due_at' => (string) $r['due_date'],
                    'due_time' => domo_normalize_time($r['due_time'] !== null ? (string) $r['due_time'] : null),
                    'days_until' => domo_days_until((string) $r['due_date']),
                    'estimated_minutes' => $estMin,
                    'time_source' => $timeSrc,
                    'runs_count' => $hasHist ? (int) $st['runs_count'] : 0,
                    'last_minutes' => $hasHist ? (int) $st['last_minutes'] : null,
                    'description' => (string) ($r['description'] ?? ''),
                ];
                $candidates[] = $entry;
                $candByKey['maintenance:' . $tid] = $entry;
            }
        }

        if ($includeOther && domo_can_view('garden', $currentUser)) {
            $gardenStats = domo_get_task_time_stats($pdo, 'garden');
            $gStmt = $pdo->prepare(
                'SELECT id, title, zone_or_plant, activity_type, next_due_at, due_time, estimated_minutes, auto_estimate_from_timer, description
                 FROM garden_tasks
                 WHERE is_active = 1 AND next_due_at <= :lim
                 ORDER BY next_due_at ASC, CASE WHEN due_time IS NULL OR due_time = \'\' THEN 1 ELSE 0 END ASC, due_time ASC
                 LIMIT 15'
            );
            $gStmt->execute([':lim' => date('Y-m-d', strtotime('+7 days'))]);
            foreach ($gStmt->fetchAll() as $r) {
                $tid = (int) $r['id'];
                $st = $gardenStats[$tid] ?? null;
                $hasHist = $st !== null && (int) $st['runs_count'] > 0;
                $savedEst = isset($r['estimated_minutes']) && (int) $r['estimated_minutes'] > 0 ? (int) $r['estimated_minutes'] : 0;
                $autoEst = !isset($r['auto_estimate_from_timer']) || (int) $r['auto_estimate_from_timer'] === 1;
                if (!$autoEst && $savedEst > 0) {
                    $estMin = $savedEst;
                    $timeSrc = 'manual';
                } elseif ($hasHist) {
                    $estMin = (int) $st['avg_minutes'];
                    $timeSrc = 'historical';
                } elseif ($savedEst > 0) {
                    $estMin = $savedEst;
                    $timeSrc = 'estimated';
                } else {
                    $estMin = domo_estimate_fallback_minutes('garden', (string) $r['title'], (string) ($r['activity_type'] ?? ''));
                    $timeSrc = 'estimated';
                }
                $entry = [
                    'task_id' => $tid,
                    'domain' => 'garden',
                    'domain_label' => 'Giardino',
                    'task_type' => 'Giardino',
                    'title' => (string) $r['title'],
                    'room' => (string) ($r['zone_or_plant'] ?: 'Giardino'),
                    'next_due_at' => (string) $r['next_due_at'],
                    'due_time' => domo_normalize_time($r['due_time'] !== null ? (string) $r['due_time'] : null),
                    'days_until' => domo_days_until((string) $r['next_due_at']),
                    'estimated_minutes' => $estMin,
                    'time_source' => $timeSrc,
                    'runs_count' => $hasHist ? (int) $st['runs_count'] : 0,
                    'last_minutes' => $hasHist ? (int) $st['last_minutes'] : null,
                    'description' => (string) ($r['description'] ?? ''),
                ];
                $candidates[] = $entry;
                $candByKey['garden:' . $tid] = $entry;
            }
        }

        if (empty($candidates)) {
            domo_json_error('Non ci sono attivita attive da ottimizzare.', 422);
        }

        $histCountTotal = count(array_filter($candidates, static fn (array $c): bool => $c['time_source'] === 'historical'));
        $nowHm = date('H:i');

        $sys = 'Sei un coach di efficienza domestica per Domo. Devi selezionare e ordinare una sequenza concreta di attivita reali dal database (pulizie stanze, bucato/lavatrice/stendere, differenziata, manutenzioni e giardino) la cui SOMMA delle durate (campo estimated_minutes, gia calcolato dai tempi medi storici reali dell\'utente o dalla stima di fallback) rientri RIGOROSAMENTE entro i minuti disponibili dichiarati (total_estimated_minutes <= minuti disponibili). '
            . 'REGOLE RIGIDE: '
            . '1) Usa ESCLUSIVAMENTE attivita presenti nell\'elenco con i loro task_id e domain reali, mantenendo il valore estimated_minutes fornito. '
            . '2) Tieni conto dell\'ora attuale e di eventuali attivita gia fissate a un orario preciso (due_time), dando priorita a quelle in scadenza ravvicinata o arretrate (days_until <= 0) e all\'igiene legata agli animali presenti. '
            . '3) Raggruppa le attivita consecutive per stanza/zona (room) per ridurre al minimo gli spostamenti in casa.';

        $prompt = "Oggi e {$today}, ora attuale {$nowHm}. Tempo disponibile massimo: {$minutes} minuti.\n"
            . "Attivita con tempi medi storici reali disponibili: {$histCountTotal} su " . count($candidates) . ".\n"
            . ($pets['count'] > 0 ? "Animali in casa: {$pets['text']}.\n" : '')
            . "Elenco attivita candidate con tipo, orario fissato e durata reale/stimata (JSON): " . json_encode($candidates, JSON_UNESCAPED_UNICODE) . "\n"
            . 'Restituisci JSON con schema esatto: {"summary":"strategia rapida con raggruppamento stanze e rispetto orari","total_estimated_minutes":25,"steps":[{"task_id":1,"domain":"cleaning","title":"Titolo","room":"Stanza","estimated_minutes":18,"time_source":"historical","reason":"perche farla subito e in questo ordine"}]}';

        $res = domo_ai_call_json($runtimeCfg, $sys, $prompt);
        if (!$res['ok']) {
            domo_json_error($res['error'], 502);
        }

        // Validazione autorevole lato server su id, durate storiche reali e tetto minuti
        $result = is_array($res['json']) ? $res['json'] : [];
        $rawSteps = is_array($result['steps'] ?? null) ? $result['steps'] : [];
        $cleanSteps = [];
        $sumMin = 0;
        $usedHistorical = 0;

        foreach ($rawSteps as $st) {
            $dom = (string) ($st['domain'] ?? 'cleaning');
            $tid = (int) ($st['task_id'] ?? 0);
            $key = $dom . ':' . $tid;
            $ref = $candByKey[$key] ?? ($candByKey['cleaning:' . $tid] ?? null);

            $stepMin = $ref !== null ? (int) $ref['estimated_minutes'] : max(1, (int) ($st['estimated_minutes'] ?? 10));
            if (!empty($cleanSteps) && ($sumMin + $stepMin) > $minutes) {
                continue;
            }

            $src = $ref !== null ? $ref['time_source'] : 'estimated';
            if ($src === 'historical') {
                $usedHistorical++;
            }

            $cleanSteps[] = [
                'task_id' => $ref !== null ? $ref['task_id'] : $tid,
                'domain' => $ref !== null ? $ref['domain'] : $dom,
                'domain_label' => $ref !== null ? $ref['domain_label'] : domo_domain_label($dom),
                'task_type' => $ref !== null ? ($ref['task_type'] ?? '') : '',
                'due_time' => $ref !== null ? ($ref['due_time'] ?? null) : null,
                'title' => $ref !== null ? $ref['title'] : (string) ($st['title'] ?? ''),
                'room' => $ref !== null ? $ref['room'] : (string) ($st['room'] ?? ''),
                'estimated_minutes' => $stepMin,
                'time_source' => $src,
                'runs_count' => $ref !== null ? (int) $ref['runs_count'] : 0,
                'reason' => (string) ($st['reason'] ?? ''),
            ];
            $sumMin += $stepMin;
        }

        $result['steps'] = $cleanSteps;
        $result['total_estimated_minutes'] = $sumMin;
        $result['available_minutes'] = $minutes;
        $result['historical_steps_count'] = $usedHistorical;

        domo_json_ok([
            'result' => $result,
            'historical_tasks_available' => $histCountTotal,
            'latency_ms' => $res['latency_ms'],
        ]);
    }

    // ------------------------------------------------------------------------
    // AZIONE 6: Suggerimenti manutenzione stagionale (context-aware)
    // ------------------------------------------------------------------------
    if ($action === 'seasonal_maintenance') {
        domo_require_permission('maintenance', 'operate', true);
        $extraContext = trim((string) ($data['context'] ?? ''));
        $ctx = domo_ai_collect_module_context($pdo, 'maintenance', $currentUser);
        $d = $ctx['data'];

        $sys = 'Sei un tecnico manutentore domestico in Italia. Proponi controlli e manutenzioni stagionali mirati per il mese e la stagione correnti, basandoti sulle stanze reali, sugli impianti/categorie gia censiti in Domo e sulle eventuali aree esterne, evitando duplicati con le manutenzioni gia attive. Quando associ una stanza, usa ESATTAMENTE un label presente in house_rooms (o stringa vuota se riguarda tutta la casa).';
        $prompt = "Data odierna: {$d['today']} ({$d['season']['month_name']} · {$d['season']['season_it']}).\n"
            . "Contesto rilevato da Domo: {$ctx['summary_text']}.\n"
            . ($extraContext !== '' ? "Note/impianti extra indicati dall'utente: {$extraContext}.\n" : '')
            . "Stanze configurate in lookup_options (house_room): " . json_encode($d['house_rooms'], JSON_UNESCAPED_UNICODE) . "\n"
            . "Aree esterne/giardino rilevate: " . json_encode(['outdoor_rooms' => $d['outdoor_rooms'], 'garden_zones' => $d['garden_zones']], JSON_UNESCAPED_UNICODE) . "\n"
            . "Manutenzioni GIA attive (NON duplicare): " . json_encode($d['pending_maintenance'], JSON_UNESCAPED_UNICODE) . "\n"
            . "Impianti/manutenzioni gia censiti nello storico: " . json_encode($d['censused_history_systems'], JSON_UNESCAPED_UNICODE) . "\n"
            . "Restituisci JSON con schema esatto (max 8 suggerimenti): "
            . '{"season_note":"nota sul periodo","suggestions":[{"title":"Titolo controllo","category":"Impianti e Caldaia","room_id":null,"room":"label esatto da house_rooms o stringa vuota","due_date":"YYYY-MM-DD","remind_days_before":14,"is_recurring":1,"recurrence_unit":"months","recurrence_value":12,"description":"perche farlo"}]}';

        $res = domo_ai_call_json($runtimeCfg, $sys, $prompt);
        if (!$res['ok']) {
            domo_json_error($res['error'], 502);
        }

        $result = $res['json'];
        if (!empty($result['suggestions']) && is_array($result['suggestions'])) {
            foreach ($result['suggestions'] as &$s) {
                $matched = domo_ai_match_house_room($s['room_id'] ?? null, (string) ($s['room'] ?? ''), $d['house_rooms'], true);
                $s['room_id'] = $matched['room_id'];
                $s['room'] = $matched['room'];
            }
            unset($s);
        }

        domo_json_ok([
            'result' => $result,
            'context_summary' => $ctx['summary_text'],
            'latency_ms' => $res['latency_ms'],
        ]);
    }

    // ------------------------------------------------------------------------
    // AZIONE 7: Verifica autonomia scorte animali (context-aware)
    // ------------------------------------------------------------------------
    if ($action === 'pet_stock_audit') {
        domo_require_permission('pets', 'view', true);
        $ctx = domo_ai_collect_module_context($pdo, 'pets', $currentUser);
        $d = $ctx['data'];

        $sys = 'Sei un assistente per la cura degli animali domestici di Domo. Incrocia anagrafica pets, terapie/scadenze attive e giacenze reali in dispensa (quantita, soglie minime, scadenze) per stimare se cibo, lettiere, fieno o farmaci stanno per esaurirsi. Controlla anche pending_shopping: se un articolo e GIA in lista della spesa, segnala already_in_shopping=true e suggest_shopping=false per evitare doppioni.';
        $prompt = "Oggi e {$d['today']}. Riepilogo contesto: {$ctx['summary_text']}.\n"
            . "Animali attivi: " . json_encode($d['pets'], JSON_UNESCAPED_UNICODE)
            . "\nTerapie/cure/scorte pianificate: " . json_encode($d['schedules'], JSON_UNESCAPED_UNICODE)
            . "\nGiacenze in dispensa (con soglie e scadenze): " . json_encode($d['pantry_items'], JSON_UNESCAPED_UNICODE)
            . "\nArticoli GIA nella Lista della Spesa (NON duplicare): " . json_encode($d['pending_shopping'], JSON_UNESCAPED_UNICODE)
            . "\nRestituisci JSON con schema esatto: "
            . '{"summary":"valutazione generale","alerts":[{"pet_name":"Nome animale","item_name":"Nome cibo/farmaco/scorta","status":"ok|warning|urgent","estimated_days_left":10,"recommendation":"azione consigliata","already_in_shopping":false,"suggest_shopping":true,"quantity":1,"unit":"pz"}]}';

        $res = domo_ai_call_json($runtimeCfg, $sys, $prompt);
        if (!$res['ok']) {
            domo_json_error($res['error'], 502);
        }

        $result = $res['json'];
        if (!empty($result['alerts']) && is_array($result['alerts'])) {
            $pendingNames = array_map(
                static fn (array $s): string => mb_strtolower(trim((string) ($s['item_name'] ?? ''))),
                $d['pending_shopping']
            );
            foreach ($result['alerts'] as &$al) {
                $lowName = mb_strtolower(trim((string) ($al['item_name'] ?? '')));
                if ($lowName !== '' && in_array($lowName, $pendingNames, true)) {
                    $al['already_in_shopping'] = true;
                    $al['suggest_shopping'] = false;
                }
            }
            unset($al);
        }

        domo_json_ok([
            'result' => $result,
            'context_summary' => $ctx['summary_text'],
            'latency_ms' => $res['latency_ms'],
        ]);
    }

    // ------------------------------------------------------------------------
    // AZIONE 8: Riepilogo pre-visita veterinaria (context-aware)
    // ------------------------------------------------------------------------
    if ($action === 'pet_vet_summary') {
        domo_require_permission('pets', 'view', true);
        $petId = (int) ($data['pet_id'] ?? 0);
        if ($petId <= 0) {
            domo_json_error('Seleziona un animale per generare la scheda pre-visita.', 422);
        }

        $pStmt = $pdo->prepare('SELECT * FROM pets WHERE id = :id LIMIT 1');
        $pStmt->execute([':id' => $petId]);
        $pet = $pStmt->fetch();
        if (!$pet) {
            domo_json_error('Animale non trovato.', 404);
        }

        $sStmt = $pdo->prepare(
            'SELECT s.*, pr.name AS product_name
             FROM pet_care_schedules s
             LEFT JOIN products pr ON pr.id = s.product_id
             WHERE s.pet_id = :pid
             ORDER BY s.next_due_at ASC'
        );
        $sStmt->execute([':pid' => $petId]);
        $scheds = $sStmt->fetchAll();

        $hStmt = $pdo->prepare(
            "SELECT performed_at, title, details, performed_by_name
             FROM operational_history
             WHERE domain = 'pets' AND (title LIKE :like1 OR COALESCE(details, '') LIKE :like2)
             ORDER BY performed_at DESC
             LIMIT 40"
        );
        $like = '%' . $pet['name'] . '%';
        $hStmt->execute([':like1' => $like, ':like2' => $like]);
        $history = $hStmt->fetchAll();

        $petPantry = $pdo->query(
            "SELECT pi.custom_name, pi.quantity, pi.unit, pi.expiry_date, pr.category
             FROM pantry_items pi
             LEFT JOIN products pr ON pr.id = pi.product_id
             WHERE LOWER(COALESCE(pr.category, '')) LIKE '%animal%'
                OR LOWER(pi.custom_name) LIKE '%croccant%'
                OR LOWER(pi.custom_name) LIKE '%mangim%'
                OR LOWER(pi.custom_name) LIKE '%fieno%'
                OR LOWER(pi.custom_name) LIKE '%antiparass%'
             LIMIT 30"
        )->fetchAll();

        $sys = 'Sei un assistente veterinario amministrativo. Sintetizza in modo chiaro, clinico e ordinato i dati registrati dal proprietario per prepararli alla visita veterinaria. Non inventare dati assenti.';
        $prompt = "Oggi e " . date('Y-m-d') . ".\nScheda animale: " . json_encode($pet, JSON_UNESCAPED_UNICODE)
            . "\nPiani cure/vaccini: " . json_encode($scheds, JSON_UNESCAPED_UNICODE)
            . "\nStorico operativo recente: " . json_encode($history, JSON_UNESCAPED_UNICODE)
            . "\nAlimenti/scorte animali attualmente in casa: " . json_encode($petPantry, JSON_UNESCAPED_UNICODE)
            . "\nRestituisci JSON con schema esatto: "
            . '{"header":"Intestazione sintetica (nome, specie, eta/peso, chip)","vaccines_summary":["stato vaccino"],"therapies_summary":["terapia o antiparassitario attivo"],"recent_events":["data - evento rilevante"],"questions_for_vet":["domanda utile da fare al veterinario"],"notes":"note finali"}';

        $res = domo_ai_call_json($runtimeCfg, $sys, $prompt);
        if (!$res['ok']) {
            domo_json_error($res['error'], 502);
        }
        domo_json_ok(['result' => $res['json'], 'latency_ms' => $res['latency_ms']]);
    }

    // ------------------------------------------------------------------------
    // AZIONE 9: Consigli lavori del mese — Giardino e Piante (context-aware)
    // ------------------------------------------------------------------------
    if ($action === 'garden_month_tips') {
        domo_require_permission('garden', 'operate', true);
        $climate = trim((string) ($data['climate'] ?? ''));
        $ctx = domo_ai_collect_module_context($pdo, 'garden', $currentUser);
        $d = $ctx['data'];

        $sys = 'Sei un agronomo e giardiniere esperto in Italia. Suggerisci lavori pratici per il mese e la stagione correnti basandoti sulle zone/piante gia registrate in Domo e sugli eventuali spazi esterni in Casa, evitando duplicati con le attivita gia attive. Se sono presenti animali domestici, raccomanda SOLO trattamenti e concimi sicuri (pet-safe) segnalando eventuali cautele.';
        $prompt = "Data odierna: {$d['today']} ({$d['season']['month_name']} · {$d['season']['season_it']}).\n"
            . "Contesto rilevato da Domo: {$ctx['summary_text']}.\n"
            . ($climate !== '' ? "Zona climatica/note extra utente: {$climate}.\n" : "Zona climatica: Italia (default).\n")
            . "Zone e piante gia registrate: " . json_encode($d['zones_and_plants'], JSON_UNESCAPED_UNICODE) . "\n"
            . "Spazi esterni presenti in La Mia Casa: " . json_encode($d['outdoor_house_rooms'], JSON_UNESCAPED_UNICODE) . "\n"
            . "Attivita giardino GIA attive (evita duplicati): " . json_encode($d['existing_garden_tasks'], JSON_UNESCAPED_UNICODE) . "\n"
            . "Animali domestici presenti in casa (attenzione tossicita prodotti/piante): " . json_encode($d['pets'], JSON_UNESCAPED_UNICODE) . "\n"
            . 'Restituisci JSON con schema esatto (max 8 lavori concreti): {"month_overview":"panoramica del mese","tasks":[{"title":"Lavoro consigliato","zone_or_plant":"Zona o pianta","activity_type":"watering|pruning|fertilizing|treatment|seeding|general","schedule_mode":"seasonal","interval_days":14,"active_seasons":["' . $d['season']['season_key'] . '"],"next_due_at":"YYYY-MM-DD","description":"consiglio pratico"}]}';

        $res = domo_ai_call_json($runtimeCfg, $sys, $prompt);
        if (!$res['ok']) {
            domo_json_error($res['error'], 502);
        }
        domo_json_ok([
            'result' => $res['json'],
            'context_summary' => $ctx['summary_text'],
            'latency_ms' => $res['latency_ms'],
        ]);
    }

    // ------------------------------------------------------------------------
    // AZIONE 10: Dashboard Briefing Domestico
    // ------------------------------------------------------------------------
    if ($action === 'dashboard_briefing') {
        domo_require_permission('dashboard', 'view', true);
        $today = date('Y-m-d');
        $in5Days = date('Y-m-d', strtotime('+5 days'));
        $in5DaysDt = date('Y-m-d 23:59:59', strtotime('+5 days'));

        $season = domo_ai_italian_season();
        $snapshot = [
            'today' => $today,
            'current_time' => date('H:i'),
            'season' => $season['month_name'] . ' (' . $season['season_it'] . ')',
            'user' => $currentUser['display_name'] ?: $currentUser['username'],
        ];

        if (domo_can_view('pantry', $currentUser)) {
            $s = $pdo->prepare('SELECT custom_name, location, quantity, unit, min_threshold, expiry_date FROM pantry_items WHERE (quantity > 0 AND expiry_date IS NOT NULL AND expiry_date <= :d) OR (min_threshold > 0 AND quantity <= min_threshold) LIMIT 20');
            $s->execute([':d' => $in5Days]);
            $snapshot['pantry_alerts'] = $s->fetchAll();
        }
        if (domo_can_view('cleaning', $currentUser)) {
            $s = $pdo->prepare('SELECT title, task_type, room, next_due_at, due_time FROM cleaning_tasks WHERE is_active = 1 AND next_due_at <= :d ORDER BY next_due_at ASC, CASE WHEN due_time IS NULL OR due_time = \'\' THEN 1 ELSE 0 END ASC, due_time ASC LIMIT 15');
            $s->execute([':d' => $in5Days]);
            $snapshot['cleaning_due'] = $s->fetchAll();
        }
        if (domo_can_view('maintenance', $currentUser)) {
            $s = $pdo->prepare("SELECT title, category, due_date, due_time FROM maintenance_items WHERE status = 'pending' AND due_date <= :d ORDER BY due_date ASC, CASE WHEN due_time IS NULL OR due_time = '' THEN 1 ELSE 0 END ASC, due_time ASC LIMIT 10");
            $s->execute([':d' => date('Y-m-d', strtotime('+14 days'))]);
            $snapshot['maintenance_due'] = $s->fetchAll();
        }
        if (domo_can_view('pets', $currentUser)) {
            $s = $pdo->prepare('SELECT p.name AS pet_name, s.title, s.care_type, s.next_due_at FROM pet_care_schedules s INNER JOIN pets p ON p.id = s.pet_id WHERE s.is_active = 1 AND p.is_active = 1 AND s.next_due_at <= :d ORDER BY s.next_due_at ASC LIMIT 12');
            $s->execute([':d' => $in5DaysDt]);
            $snapshot['pets_due'] = $s->fetchAll();
        }
        if (domo_can_view('personal_care', $currentUser)) {
            domo_ensure_personal_care_schema($pdo);
            $visSqlPc = domo_personal_care_visibility_sql('s', ':pc_uid');
            $s = $pdo->prepare(
                "SELECT s.title, s.care_type, s.next_due_at, s.due_time, s.is_private, COALESCE(u.display_name, u.username) AS owner_name
                 FROM personal_care_schedules s
                 INNER JOIN users u ON u.id = s.owner_user_id
                 WHERE s.is_active = 1 AND u.is_active = 1 AND {$visSqlPc} AND s.next_due_at <= :d
                 ORDER BY s.next_due_at ASC
                 LIMIT 12"
            );
            $s->execute([':pc_uid' => $userId, ':d' => $in5DaysDt]);
            $snapshot['personal_care_due'] = $s->fetchAll();
        }
        if (domo_can_view('garden', $currentUser)) {
            $s = $pdo->prepare('SELECT title, zone_or_plant, next_due_at, due_time FROM garden_tasks WHERE is_active = 1 AND next_due_at <= :d ORDER BY next_due_at ASC, CASE WHEN due_time IS NULL OR due_time = \'\' THEN 1 ELSE 0 END ASC, due_time ASC LIMIT 10');
            $s->execute([':d' => $in5Days]);
            $snapshot['garden_due'] = $s->fetchAll();
        }
        if (domo_can_view('shopping', $currentUser)) {
            $snapshot['shopping_pending_count'] = (int) $pdo->query("SELECT COUNT(*) FROM shopping_items WHERE status = 'pending'")->fetchColumn();
            $snapshot['shopping_urgent'] = $pdo->query("SELECT item_name, category FROM shopping_items WHERE status = 'pending' AND priority = 'high' LIMIT 10")->fetchAll();
        }

        $briefingDomains = [];
        foreach (['pantry', 'cleaning', 'maintenance', 'pets', 'personal_care', 'garden', 'shopping'] as $bDom) {
            if (domo_can_view($bDom, $currentUser)) {
                $briefingDomains[] = $bDom;
            }
        }
        $briefingDomainsStr = !empty($briefingDomains) ? implode('|', $briefingDomains) : 'pantry|cleaning|shopping';

        $sys = 'Sei il maggiordomo digitale di Domo. Sintetizza le 3 o 4 priorita REALI piu urgenti di oggi in modo conciso e pratico, basandoti esclusivamente sui dati forniti e SOLO sui moduli attivi.';
        $prompt = "Dati casa di oggi: " . json_encode($snapshot, JSON_UNESCAPED_UNICODE) . "\n"
            . 'Restituisci JSON con schema esatto (max 4 priorita, usando SOLO domain/page tra ' . $briefingDomainsStr . '): {"greeting":"breve frase sintetica","priorities":[{"domain":"' . $briefingDomainsStr . '","urgency":"high|medium|low","title":"Priorita concreta","action_hint":"cosa fare oggi","page":"' . $briefingDomainsStr . '"}],"quick_tip":"un breve consiglio pratico per la giornata"}';

        $res = domo_ai_call_json($runtimeCfg, $sys, $prompt);
        if (!$res['ok']) {
            domo_json_error($res['error'], 502);
        }
        domo_json_ok(['result' => $res['json'], 'latency_ms' => $res['latency_ms']]);
    }

    // ------------------------------------------------------------------------
    // AZIONE 11: Cura Persona — Verifica autonomia scorte farmaci/integratori (privacy-strict)
    // ------------------------------------------------------------------------
    if ($action === 'personal_care_stock_audit') {
        domo_require_permission('personal_care', 'view', true);
        domo_ensure_personal_care_schema($pdo);

        $visSqlPc = domo_personal_care_visibility_sql('s', ':pc_uid');
        $st = $pdo->prepare(
            "SELECT s.id, s.owner_user_id, s.title, s.care_type, s.dosage_or_notes, s.is_recurring,
                    s.recurrence_unit, s.recurrence_value, s.next_due_at, s.pantry_item_id, s.dose_quantity,
                    s.is_private, COALESCE(u.display_name, u.username) AS owner_name,
                    pi.custom_name AS pantry_name, pi.quantity AS pantry_quantity, pi.unit AS pantry_unit,
                    pi.min_threshold AS pantry_min_threshold, pi.expiry_date AS pantry_expiry_date
             FROM personal_care_schedules s
             INNER JOIN users u ON u.id = s.owner_user_id
             LEFT JOIN pantry_items pi ON pi.id = s.pantry_item_id
             WHERE s.is_active = 1 AND u.is_active = 1 AND {$visSqlPc}
             ORDER BY s.next_due_at ASC
             LIMIT 60"
        );
        $st->execute([':pc_uid' => $userId]);
        $visibleScheds = [];
        foreach ($st->fetchAll() as $r) {
            $stockInfo = domo_personal_care_stock_info($r);
            $visibleScheds[] = [
                'person' => (int) $r['owner_user_id'] === $userId ? 'Tu' : (string) $r['owner_name'],
                'title' => (string) $r['title'],
                'care_type' => (string) $r['care_type'],
                'dosage_or_notes' => (string) ($r['dosage_or_notes'] ?? ''),
                'is_recurring' => (int) $r['is_recurring'] === 1,
                'recurrence' => (int) $r['is_recurring'] === 1 ? ($r['recurrence_value'] . ' ' . $r['recurrence_unit']) : 'singola',
                'next_due_at' => (string) $r['next_due_at'],
                'stock' => $stockInfo,
                'pantry_expiry_date' => $r['pantry_expiry_date'] ?: null,
            ];
        }

        $pendingShop = domo_can_view('shopping', $currentUser)
            ? $pdo->query("SELECT item_name, quantity, unit FROM shopping_items WHERE status = 'pending' LIMIT 50")->fetchAll()
            : [];

        $sys = 'Sei un assistente organizzativo per la gestione domestica di terapie, farmaci e integratori in Domo. Analizza SOLO i dati visibili forniti (non fornire diagnosi mediche ne modificare posologie) per stimare autonomia residua, segnalare scorte in esaurimento o in scadenza e consigliare quando passare in farmacia o contattare il medico per rinnovo ricetta.';
        $prompt = "Oggi e " . date('Y-m-d') . ".\n"
            . "Terapie/integratori visibili all'utente con relative scorte in armadietto/dispensa: "
            . json_encode($visibleScheds, JSON_UNESCAPED_UNICODE) . "\n"
            . "Articoli gia presenti in Lista Spesa: " . json_encode($pendingShop, JSON_UNESCAPED_UNICODE) . "\n"
            . 'Restituisci JSON con schema esatto: {"summary":"valutazione sintetica generale","alerts":[{"item_name":"Nome farmaco/terapia","status":"ok|warning|urgent","estimated_days_left":7,"recommendation":"azione pratica (es. rinnovo ricetta / acquisto in farmacia)"}]}';

        $res = domo_ai_call_json($runtimeCfg, $sys, $prompt);
        if (!$res['ok']) {
            domo_json_error($res['error'], 502);
        }
        domo_json_ok(['result' => $res['json'], 'latency_ms' => $res['latency_ms']]);
    }

    // ------------------------------------------------------------------------
    // AZIONE 12: Cura Persona — Scheda Riepilogo Pre-Visita Medica (privacy-strict)
    // ------------------------------------------------------------------------
    if ($action === 'personal_care_pre_visit') {
        domo_require_permission('personal_care', 'view', true);
        domo_ensure_personal_care_schema($pdo);

        $targetOwnerId = (int) ($data['owner_user_id'] ?? $userId);
        if ($targetOwnerId <= 0) {
            $targetOwnerId = $userId;
        }
        $isSelf = ($targetOwnerId === $userId);

        $uSt = $pdo->prepare('SELECT id, username, display_name FROM users WHERE id = :id AND is_active = 1 LIMIT 1');
        $uSt->execute([':id' => $targetOwnerId]);
        $targetUser = $uSt->fetch();
        if (!$targetUser) {
            domo_json_error('Persona non trovata.', 404);
        }

        // Filtro privacy rigoroso: per se stessi tutte le proprie voci, per altri SOLO is_private = 0!
        $privClause = $isSelf ? '1=1' : 's.is_private = 0';
        $sSt = $pdo->prepare(
            "SELECT s.title, s.care_type, s.dosage_or_notes, s.is_recurring, s.recurrence_unit, s.recurrence_value,
                    s.next_due_at, s.last_done_at, s.is_active
             FROM personal_care_schedules s
             WHERE s.owner_user_id = :oid AND {$privClause}
             ORDER BY s.is_active DESC, s.next_due_at ASC
             LIMIT 60"
        );
        $sSt->execute([':oid' => $targetOwnerId]);
        $scheds = $sSt->fetchAll();

        $histPrivClause = $isSelf ? '1=1' : 'COALESCE(is_private, 0) = 0';
        $hSt = $pdo->prepare(
            "SELECT performed_at, title, details
             FROM operational_history
             WHERE domain = 'personal_care' AND owner_user_id = :oid AND {$histPrivClause}
             ORDER BY performed_at DESC
             LIMIT 35"
        );
        $hSt->execute([':oid' => $targetOwnerId]);
        $hist = $hSt->fetchAll();

        $personLabel = (string) ($targetUser['display_name'] ?: $targetUser['username']);
        $sys = 'Sei un assistente organizzativo che prepara una scheda riepilogativa ordinata prima di una visita medica o specialistica. Basati ESCLUSIVAMENTE sui dati registrati dall\'utente, senza formulare diagnosi o consigli clinici. Organizza terapie in corso, visite/esami in programma, eventi recenti e domande pratiche utili da porre al medico.';
        $prompt = "Oggi e " . date('Y-m-d') . ".\n"
            . "Persona: {$personLabel}.\n"
            . "Terapie, integratori e visite visibili: " . json_encode($scheds, JSON_UNESCAPED_UNICODE) . "\n"
            . "Storico recente registrato: " . json_encode($hist, JSON_UNESCAPED_UNICODE) . "\n"
            . 'Restituisci JSON con schema esatto: {"header":"Intestazione sintetica scheda pre-visita","therapies_summary":["terapia/integratore con posologia"],"upcoming_visits":["visita/esame programmato"],"recent_events":["data - evento recente"],"questions_for_doctor":["domanda utile da porre al medico"],"notes":"promemoria documenti/referti da portare"}';

        $res = domo_ai_call_json($runtimeCfg, $sys, $prompt);
        if (!$res['ok']) {
            domo_json_error($res['error'], 502);
        }
        domo_json_ok(['result' => $res['json'], 'latency_ms' => $res['latency_ms']]);
    }

    domo_json_error('Azione AI non riconosciuta.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
