<?php
declare(strict_types=1);

/**
 * Domo - Ricerca Prodotti per Nome e Marca (Livello 1 Locale + Livello 2 Online OFF/OPF).
 *
 * - GET ?q=...&scope=local  : ricerca immediata sul catalogo privato locale (products).
 * - GET ?q=...&scope=online : ricerca su Open Food Facts + Open Products Facts (con cache breve 10 min).
 * - GET ?action=thumb&url=... : proxy miniatura CSP-safe ('self') con whitelist stretta sugli host immagini OFF/OPF.
 * - POST action=import      : importa il prodotto nel catalogo locale privato e opzionalmente lo aggiunge a Spesa.
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$actionGet = (string) ($_GET['action'] ?? '');

$currentUser = domo_require_auth($actionGet !== 'thumb');

$canReadAny = domo_can_view('products', $currentUser)
    || domo_can_view('pantry', $currentUser)
    || domo_can_view('shopping', $currentUser)
    || domo_can_view('pets', $currentUser);

if (!$canReadAny) {
    if ($actionGet === 'thumb') {
        http_response_code(403);
        exit;
    }
    domo_json_error('Permessi insufficienti per cercare prodotti.', 403);
}

$pdo = domo_db();

/**
 * Chiamata HTTP GET JSON tramite domo_curl_exec() con User-Agent conforme alle policy
 * Open Food Facts / Open Products Facts e diagnostica dettagliata di eventuali errori di rete/SSL.
 *
 * @return array{ok: bool, data: array<string, mixed>|null, status: int, error: string, is_ssl_error: bool}
 */
function domo_ps_http_get_json(string $url): array
{
    $timeout = max(6, (int) domo_config('external_apis.timeout_seconds', 10));
    $headers = [
        'Accept: application/json',
        'User-Agent: DomoHomeApp/1.0 (contact@domo.local)',
    ];

    $res = domo_curl_exec([
        CURLOPT_URL => $url,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 2,
        CURLOPT_CONNECTTIMEOUT => min(8, $timeout),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_HTTPHEADER => $headers,
    ]);

    if (!$res['ok']) {
        return [
            'ok' => false,
            'data' => null,
            'status' => $res['status'],
            'error' => $res['error'],
            'is_ssl_error' => $res['is_ssl_error'],
        ];
    }

    $decoded = json_decode($res['body'], true);
    if (!is_array($decoded)) {
        return [
            'ok' => false,
            'data' => null,
            'status' => $res['status'],
            'error' => 'Risposta JSON non valida dal database esterno.',
            'is_ssl_error' => false,
        ];
    }

    return [
        'ok' => true,
        'data' => $decoded,
        'status' => $res['status'],
        'error' => '',
        'is_ssl_error' => false,
    ];
}

/**
 * Indovina categoria italiana coerente con le categorie attive in lookup_options.
 */
function domo_ps_guess_category(string $rawText, bool $isFood): string
{
    $t = mb_strtolower($rawText);
    $activeCats = domo_lookup_labels('shopping_category', true);

    $pick = static function (array $candidates) use ($activeCats): ?string {
        foreach ($candidates as $cand) {
            foreach ($activeCats as $ac) {
                if (mb_strtolower($ac) === mb_strtolower($cand) || str_contains(mb_strtolower($ac), mb_strtolower($cand))) {
                    return $ac;
                }
            }
        }
        return null;
    };

    if (preg_match('/(cane|gatto|pet|dog|cat|crocchett|lettiera|animal)/i', $t)) {
        return $pick(['Animali']) ?? 'Animali';
    }
    if (preg_match('/(detersiv|puliz|sapone piatti|lavatrice|candeggina|sgrassat|cleaning|detergent)/i', $t)) {
        return $pick(['Casa e Detersivi', 'Detersivi e Pulizia', 'Detersivi']) ?? 'Detersivi e Pulizia';
    }
    if (preg_match('/(shampoo|bagnoschiuma|dentifric|igiene|sapone mani|cosmet|deodorant)/i', $t)) {
        return $pick(['Cura Persona', 'Igiene Persona']) ?? 'Igiene Persona';
    }
    if (preg_match('/(giardin|terriccio|concime|semi|piant)/i', $t)) {
        return $pick(['Giardino']) ?? 'Giardino';
    }
    if (preg_match('/(farmac|integrator|medicin|cerott)/i', $t)) {
        return $pick(['Farmacia/Parafarmacia', 'Farmacia']) ?? 'Farmacia';
    }
    if (!$isFood) {
        return $pick(['Casa e Detersivi', 'Detersivi e Pulizia', 'Altro']) ?? 'Altro';
    }
    if (preg_match('/(latte|yogurt|formagg|burro|uova|mozzarella|dairy|milk|cheese)/i', $t)) {
        return $pick(['Latticini e Frigo', 'Latticini e Uova', 'Latticini']) ?? 'Latticini e Uova';
    }
    if (preg_match('/(frutta|verdur|insalat|pomodor|mele|banan|fruit|vegetab)/i', $t)) {
        return $pick(['Ortofrutta', 'Frutta e Verdura']) ?? 'Ortofrutta';
    }
    if (preg_match('/(carne|pollo|pesce|tonno|salmone|prosciutto|meat|fish)/i', $t)) {
        return $pick(['Carne e Pesce', 'Carne', 'Pesce']) ?? 'Carne';
    }
    if (preg_match('/(surgelat|gelat|frozen)/i', $t)) {
        return $pick(['Surgelati']) ?? 'Surgelati';
    }
    if (preg_match('/(acqua|succo|birra|vino|bibit|caffe|te|beverage|drink)/i', $t)) {
        return $pick(['Bevande']) ?? 'Bevande';
    }
    if (preg_match('/(pane|biscott|cioccolat|cereali|merend|snack|colazion|bakery)/i', $t)) {
        return $pick(['Forno e Colazione', 'Colazione e Snack', 'Pane e Forno']) ?? 'Colazione e Snack';
    }
    if (preg_match('/(pasta|riso|farina|olio|sugo|pelati|conserv|legumi)/i', $t)) {
        return $pick(['Dispensa e Conserve', 'Dispensa e Pasta']) ?? 'Dispensa e Pasta';
    }

    return domo_lookup_default_label('shopping_category', 'Altro');
}

function domo_ps_guess_location(string $category, bool $isFood): string
{
    $activeLocs = domo_lookup_labels('pantry_location', true);
    $catLow = mb_strtolower($category);

    $want = 'Dispensa cucina';
    if (str_contains($catLow, 'lattic') || str_contains($catLow, 'frigo') || str_contains($catLow, 'ortofrutt') || str_contains($catLow, 'carne') || str_contains($catLow, 'pesce')) {
        $want = 'Frigorifero';
    } elseif (str_contains($catLow, 'surgelat')) {
        $want = 'Freezer';
    } elseif (str_contains($catLow, 'detersiv') || str_contains($catLow, 'puliz') || str_contains($catLow, 'igiene') || str_contains($catLow, 'persona') || !$isFood) {
        $want = 'Ripostiglio';
    }

    foreach ($activeLocs as $loc) {
        if (mb_strtolower($loc) === mb_strtolower($want) || str_contains(mb_strtolower($loc), mb_strtolower(explode(' ', $want)[0]))) {
            return $loc;
        }
    }
    return $activeLocs[0] ?? 'Dispensa cucina';
}

// ----------------------------------------------------------------------------
// GET ?action=thumb&url=... : Proxy miniatura CSP-safe (SOLO host immagini OFF/OPF)
// ----------------------------------------------------------------------------
if ($method === 'GET' && $actionGet === 'thumb') {
    $imgUrl = trim((string) ($_GET['url'] ?? ''));
    $parts = parse_url($imgUrl);
    $allowedHosts = ['images.openfoodfacts.org', 'images.openproductsfacts.org', 'static.openfoodfacts.org'];
    $host = strtolower((string) ($parts['host'] ?? ''));
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));

    if ($scheme !== 'https' || !in_array($host, $allowedHosts, true)) {
        http_response_code(400);
        exit;
    }

    $cacheDir = DOMO_ROOT . '/data/thumb_cache';
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0750, true);
    }
    $cacheKey = sha1($imgUrl);
    $cacheFile = $cacheDir . '/' . $cacheKey . '.img';
    $cacheMimeFile = $cacheDir . '/' . $cacheKey . '.mime';

    if (is_file($cacheFile) && is_file($cacheMimeFile) && (time() - filemtime($cacheFile)) < 86400 * 7) {
        $mime = trim((string) @file_get_contents($cacheMimeFile));
        if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            header('Content-Type: ' . $mime);
            header('Cache-Control: private, max-age=604800');
            header('X-Content-Type-Options: nosniff');
            readfile($cacheFile);
            exit;
        }
    }

    $bytes = null;
    $thumbRes = domo_curl_exec([
        CURLOPT_URL => $imgUrl,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_HTTPHEADER => ['User-Agent: DomoHomeApp/1.0 (contact@domo.local)'],
    ]);
    if ($thumbRes['ok'] && $thumbRes['status'] === 200 && strlen($thumbRes['body']) > 64 && strlen($thumbRes['body']) < 512000) {
        $bytes = $thumbRes['body'];
    }

    if ($bytes === null) {
        http_response_code(404);
        exit;
    }

    $mime = 'image/jpeg';
    if (function_exists('finfo_open')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        if ($fi !== false) {
            $mime = (string) finfo_buffer($fi, $bytes);
            finfo_close($fi);
        }
    }
    if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        http_response_code(415);
        exit;
    }

    @file_put_contents($cacheFile, $bytes, LOCK_EX);
    @file_put_contents($cacheMimeFile, $mime, LOCK_EX);

    header('Content-Type: ' . $mime);
    header('Cache-Control: private, max-age=604800');
    header('X-Content-Type-Options: nosniff');
    echo $bytes;
    exit;
}

// ----------------------------------------------------------------------------
// GET: Ricerca testuale prodotti per nome/marca (locale o online OFF/OPF)
// ----------------------------------------------------------------------------
if ($method === 'GET') {
    $q = trim((string) ($_GET['q'] ?? ''));
    $scope = strtolower(trim((string) ($_GET['scope'] ?? 'local'))); // 'local' | 'online'

    if (mb_strlen($q) < 3) {
        domo_json_ok(['items' => [], 'scope' => $scope, 'cached' => false]);
    }

    // LIVELLO 1: Catalogo locale privato (immediato)
    if ($scope === 'local') {
        $like = '%' . $q . '%';
        $stmt = $pdo->prepare(
            'SELECT id, ean, name, brand, category, is_food, default_unit,
                    default_min_threshold, default_location, image_url, lookup_source, notes
             FROM products
             WHERE is_archived = 0
               AND (name LIKE :q1 OR COALESCE(brand, \'\') LIKE :q2 OR COALESCE(ean, \'\') LIKE :q3 OR category LIKE :q4)
             ORDER BY
                CASE WHEN LOWER(name) LIKE LOWER(:starts) THEN 0 ELSE 1 END,
                name ASC
             LIMIT 10'
        );
        $stmt->execute([
            ':q1' => $like,
            ':q2' => $like,
            ':q3' => $like,
            ':q4' => $like,
            ':starts' => $q . '%',
        ]);

        domo_json_ok([
            'scope' => 'local',
            'cached' => false,
            'items' => $stmt->fetchAll(),
        ]);
    }

    // LIVELLO 2: Database online (Open Food Facts + Open Products Facts) con cache breve 10 minuti
    if ($scope === 'online') {
        $cacheDir = DOMO_ROOT . '/data/search_cache';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0750, true);
        }
        $normQuery = mb_strtolower(preg_replace('/\s+/', ' ', $q) ?? $q);
        $cacheFile = $cacheDir . '/' . sha1($normQuery) . '.json';

        if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < 600) {
            $cachedRaw = @file_get_contents($cacheFile);
            if (is_string($cachedRaw)) {
                $cachedItems = json_decode($cachedRaw, true);
                if (is_array($cachedItems)) {
                    domo_json_ok([
                        'scope' => 'online',
                        'cached' => true,
                        'items' => $cachedItems,
                    ]);
                }
            }
        }

        $encoded = rawurlencode($q);
        $fields = 'code,product_name,product_name_it,brands,categories,quantity,image_front_small_url';

        $offUrl = "https://it.openfoodfacts.org/cgi/search.pl?search_terms={$encoded}&search_simple=1&action=process&json=1&page_size=10&fields={$fields}";
        $opfUrl = "https://world.openproductsfacts.org/cgi/search.pl?search_terms={$encoded}&search_simple=1&action=process&json=1&page_size=10&fields={$fields}";

        $results = [];
        $seenKeys = [];
        $sourceErrors = [];
        $successCount = 0;

        $appendFrom = static function (?array $resp, bool $isFood, string $source) use (&$results, &$seenKeys): void {
            if ($resp === null || empty($resp['products']) || !is_array($resp['products'])) {
                return;
            }
            foreach ($resp['products'] as $p) {
                if (!is_array($p)) {
                    continue;
                }
                $name = trim((string) ($p['product_name_it'] ?? $p['product_name'] ?? ''));
                if ($name === '') {
                    continue;
                }
                $ean = preg_replace('/\D+/', '', (string) ($p['code'] ?? '')) ?: '';
                $brand = trim((string) ($p['brands'] ?? ''));
                $dedupKey = $ean !== '' ? 'ean:' . $ean : 'name:' . mb_strtolower($name . '|' . $brand);
                if (isset($seenKeys[$dedupKey])) {
                    continue;
                }
                $seenKeys[$dedupKey] = true;

                $cats = (string) ($p['categories'] ?? '');
                $category = domo_ps_guess_category($name . ' ' . $brand . ' ' . $cats, $isFood);
                $location = domo_ps_guess_location($category, $isFood);
                $rawImg = trim((string) ($p['image_front_small_url'] ?? ''));
                $thumbUrl = ($rawImg !== '' && str_starts_with($rawImg, 'https://images.open'))
                    ? domo_url('api/product_search.php?action=thumb&url=' . rawurlencode($rawImg))
                    : '';

                $results[] = [
                    'ean' => $ean !== '' ? substr($ean, 0, 32) : null,
                    'name' => mb_substr($name, 0, 191),
                    'brand' => $brand !== '' ? mb_substr($brand, 0, 120) : null,
                    'category' => $category,
                    'is_food' => $isFood ? 1 : 0,
                    'default_unit' => 'pz',
                    'default_min_threshold' => 1.0,
                    'default_location' => $location,
                    'thumb_url' => $thumbUrl,
                    'image_url' => $rawImg !== '' ? mb_substr($rawImg, 0, 500) : null,
                    'lookup_source' => $source,
                    'notes' => !empty($p['quantity']) ? 'Formato: ' . trim((string) $p['quantity']) : null,
                ];
            }
        };

        $offRes = domo_ps_http_get_json($offUrl);
        if ($offRes['ok']) {
            $successCount++;
            $appendFrom($offRes['data'], true, 'openfoodfacts');
        } else {
            $sourceErrors[] = 'Open Food Facts: ' . $offRes['error'];
        }

        $opfRes = domo_ps_http_get_json($opfUrl);
        if ($opfRes['ok']) {
            $successCount++;
            $appendFrom($opfRes['data'], false, 'openproductsfacts');
        } else {
            $sourceErrors[] = 'Open Products Facts: ' . $opfRes['error'];
        }

        // Se TUTTE le sorgenti esterne hanno fallito (es. errore SSL, timeout, rete), segnala subito l'errore diagnostico senza salvare in cache!
        if ($successCount === 0 && !empty($sourceErrors)) {
            $isSsl = ($offRes['is_ssl_error'] ?? false) || ($opfRes['is_ssl_error'] ?? false);
            $diagnosticMsg = $isSsl
                ? $offRes['error']
                : ('Impossibile interrogare i database esterni — ' . implode(' | ', $sourceErrors));
            domo_json_error($diagnosticMsg, 502, [
                'is_ssl_error' => $isSsl,
                'source_errors' => $sourceErrors,
            ]);
        }

        // Limita ai primi 10 risultati migliori
        $results = array_slice($results, 0, 10);

        // Salva in cache solo se entrambe le sorgenti hanno risposto regolarmente
        if ($successCount === 2) {
            @file_put_contents($cacheFile, json_encode($results, JSON_UNESCAPED_UNICODE), LOCK_EX);
        }

        // Pulizia occasionale cache vecchia (> 1 ora)
        if (random_int(1, 20) === 1) {
            foreach (glob($cacheDir . '/*.json') ?: [] as $cf) {
                if ((time() - filemtime($cf)) > 3600) {
                    @unlink($cf);
                }
            }
        }

        domo_json_ok([
            'scope' => 'online',
            'cached' => false,
            'items' => $results,
            'warnings' => $sourceErrors,
        ]);
    }

    domo_json_error('Parametro scope non valido (atteso local o online).', 422);
}

// ----------------------------------------------------------------------------
// POST: Importa prodotto trovato online nel catalogo locale (+ aggiunta rapida opzionale)
// ----------------------------------------------------------------------------
if ($method === 'POST') {
    domo_require_csrf(true);

    $canImport = domo_can_operate('products', $currentUser)
        || domo_can_operate('shopping', $currentUser)
        || domo_can_operate('pantry', $currentUser);
    if (!$canImport) {
        domo_json_error('Permessi insufficienti per importare prodotti.', 403);
    }

    $data = domo_request_data();
    $action = (string) ($data['action'] ?? 'import');
    if ($action !== 'import') {
        domo_json_error('Azione non supportata.', 400);
    }

    $name = trim((string) ($data['name'] ?? ''));
    if ($name === '') {
        domo_json_error('Nome prodotto obbligatorio.', 422);
    }

    $ean = preg_replace('/\D+/', '', (string) ($data['ean'] ?? '')) ?: '';
    $brand = trim((string) ($data['brand'] ?? ''));
    $category = trim((string) ($data['category'] ?? '')) ?: domo_lookup_default_label('shopping_category', 'Altro');
    $isFood = (int) ($data['is_food'] ?? 1) === 1 ? 1 : 0;
    $unit = trim((string) ($data['default_unit'] ?? 'pz')) ?: 'pz';
    $minThreshold = max(0.0, (float) ($data['default_min_threshold'] ?? 1));
    $location = trim((string) ($data['default_location'] ?? '')) ?: domo_lookup_default_label('pantry_location', 'Dispensa cucina');
    $source = (string) ($data['lookup_source'] ?? 'openfoodfacts');
    if (!in_array($source, ['local', 'openfoodfacts', 'openproductsfacts', 'upcitemdb', 'manual'], true)) {
        $source = 'openfoodfacts';
    }
    $notes = trim((string) ($data['notes'] ?? ''));
    $imageUrl = trim((string) ($data['image_url'] ?? ''));

    // Verifica se gia presente in catalogo locale (per EAN o nome+marca esatto)
    $existing = null;
    if ($ean !== '') {
        $s = $pdo->prepare('SELECT * FROM products WHERE ean = :ean LIMIT 1');
        $s->execute([':ean' => $ean]);
        $existing = $s->fetch() ?: null;
    }
    if ($existing === null) {
        $s = $pdo->prepare('SELECT * FROM products WHERE LOWER(name) = LOWER(:n) AND LOWER(COALESCE(brand, \'\')) = LOWER(:b) LIMIT 1');
        $s->execute([':n' => $name, ':b' => $brand]);
        $existing = $s->fetch() ?: null;
    }

    $now = domo_now();
    $wasCreated = false;
    if ($existing) {
        $product = $existing;
    } else {
        $ins = $pdo->prepare(
            'INSERT INTO products
                (ean, name, brand, category, is_food, default_unit, default_min_threshold,
                 default_location, image_url, lookup_source, notes, created_by, created_at, updated_at)
             VALUES
                (:ean, :name, :brand, :category, :is_food, :unit, :min_t,
                 :loc, :img, :src, :notes, :uid, :c, :u)'
        );
        $ins->execute([
            ':ean' => $ean !== '' ? substr($ean, 0, 32) : null,
            ':name' => mb_substr($name, 0, 191),
            ':brand' => $brand !== '' ? mb_substr($brand, 0, 120) : null,
            ':category' => mb_substr($category, 0, 80),
            ':is_food' => $isFood,
            ':unit' => mb_substr($unit, 0, 30),
            ':min_t' => $minThreshold,
            ':loc' => mb_substr($location, 0, 80),
            ':img' => $imageUrl !== '' ? mb_substr($imageUrl, 0, 500) : null,
            ':src' => $source,
            ':notes' => $notes !== '' ? $notes : null,
            ':uid' => (int) $currentUser['id'],
            ':c' => $now,
            ':u' => $now,
        ]);
        $pid = (int) $pdo->lastInsertId();
        $stmtP = $pdo->prepare('SELECT * FROM products WHERE id = :id LIMIT 1');
        $stmtP->execute([':id' => $pid]);
        $product = $stmtP->fetch();
        $wasCreated = true;
    }

    $target = (string) ($data['target'] ?? 'catalog'); // 'catalog' | 'shopping' | 'pantry'
    $addedToShopping = false;

    if ($target === 'shopping' && domo_can_operate('shopping', $currentUser)) {
        $qty = max(0.01, (float) str_replace(',', '.', (string) ($data['quantity'] ?? '1')));
        $insS = $pdo->prepare(
            'INSERT INTO shopping_items
                (product_id, item_name, category, quantity, unit, priority, status, source_type, notes, added_by, created_at, updated_at)
             VALUES
                (:pid, :name, :cat, :qty, :unit, :prio, :st, :src, :notes, :uid, :c, :u)'
        );
        $insS->execute([
            ':pid' => (int) $product['id'],
            ':name' => (string) $product['name'],
            ':cat' => (string) $product['category'],
            ':qty' => $qty,
            ':unit' => (string) $product['default_unit'],
            ':prio' => 'normal',
            ':st' => 'pending',
            ':src' => 'manual',
            ':notes' => !empty($product['brand']) ? (string) $product['brand'] : null,
            ':uid' => (int) $currentUser['id'],
            ':c' => $now,
            ':u' => $now,
        ]);
        $addedToShopping = true;
    }

    domo_json_ok([
        'product' => $product,
        'created_in_catalog' => $wasCreated,
        'added_to_shopping' => $addedToShopping,
    ]);
}

domo_json_error('Metodo HTTP non consentito.', 405);
