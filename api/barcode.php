<?php
declare(strict_types=1);

/**
 * Domo - Modulo A: API Catalogo Prodotti Privato & Lookup Multi-Sorgente EAN.
 *
 * Sorgenti lookup:
 * 1. Catalogo privato locale (products)
 * 2. Open Food Facts (alimentari)
 * 3. Open Products Facts (non alimentari / casa / animali)
 * 4. UPCitemdb (fallback generico)
 * Salva automaticamente i prodotti esterni nel catalogo locale.
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$currentUser = domo_require_auth(true);

$canReadAny = domo_can_view('products', $currentUser)
    || domo_can_view('pantry', $currentUser)
    || domo_can_view('shopping', $currentUser)
    || domo_can_view('pets', $currentUser);

if (!$canReadAny) {
    domo_json_error('Permessi insufficienti per accedere al catalogo prodotti.', 403);
}

$canOperateProducts = domo_can_operate('products', $currentUser);
$canAutoSaveLookup = $canOperateProducts
    || domo_can_operate('pantry', $currentUser)
    || domo_can_operate('shopping', $currentUser);

/**
 * Normalizza un codice EAN/UPC (solo cifre).
 */
function domo_normalize_ean(?string $raw): string
{
    $digits = preg_replace('/\D+/', '', (string) ($raw ?? ''));
    return is_string($digits) ? substr($digits, 0, 32) : '';
}

/**
 * Effettua una chiamata HTTP GET JSON sicura compatibile con shared hosting Aruba
 * (usa cURL se disponibile, altrimenti stream context HTTPS).
 *
 * @param array<string, string> $extraHeaders
 * @return array<string, mixed>|null
 */
function domo_http_get_json(string $url, array $extraHeaders = [], ?string &$lastError = null): ?array
{
    $timeout = max(4, (int) domo_config('external_apis.timeout_seconds', 8));
    $userAgent = (string) domo_config('external_apis.user_agent', 'DomoHomeApp/1.0 (contact@domo.local)');

    $headers = array_merge([
        'Accept: application/json',
        'User-Agent: ' . $userAgent,
    ], $extraHeaders);

    $body = null;

    if (function_exists('curl_init')) {
        $res = domo_curl_exec([
            CURLOPT_URL => $url,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($res['ok']) {
            $body = $res['body'];
        } elseif ($res['status'] === 0 && $res['error'] !== '') {
            $lastError = $res['error'];
        }
    } elseif (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $timeout,
                'header' => implode("\r\n", $headers) . "\r\n",
                'ignore_errors' => true,
            ],
        ]);
        $res = @file_get_contents($url, false, $ctx);
        if (is_string($res) && $res !== '') {
            $body = $res;
        }
    }

    if ($body === null) {
        return null;
    }

    $decoded = json_decode($body, true);
    return is_array($decoded) ? $decoded : null;
}

/**
 * Mappa categorie grezze dalle API esterne verso categorie italiane pulite di Domo.
 */
function domo_guess_category(string $rawText, bool $isFood): string
{
    $t = mb_strtolower($rawText);

    if (preg_match('/(cane|gatto|pet|dog|cat|crocchett|lettiera|animal)/i', $t)) {
        return 'Animali';
    }
    if (preg_match('/(detersiv|puliz|sapone piatti|lavatrice|candeggina|sgrassat|cleaning|detergent)/i', $t)) {
        return 'Detersivi e Pulizia';
    }
    if (preg_match('/(shampoo|bagnoschiuma|dentifric|igiene|sapone mani|cosmet|deodorant)/i', $t)) {
        return 'Igiene Persona';
    }
    if (preg_match('/(giardin|terriccio|concime|semi|piant|garden)/i', $t)) {
        return 'Giardino';
    }
    if (preg_match('/(farmac|integrator|medicin|cerott)/i', $t)) {
        return 'Farmacia';
    }

    if (!$isFood) {
        return 'Detersivi e Pulizia';
    }

    if (preg_match('/(latte|yogurt|formagg|burro|uova|dairy|milk|cheese|mozzarella)/i', $t)) {
        return 'Latticini e Uova';
    }
    if (preg_match('/(frutta|verdur|insalat|pomodor|mele|banan|fruit|vegetab)/i', $t)) {
        return 'Ortofrutta';
    }
    if (preg_match('/(pesce|tonno|salmone|merluzzo|fish)/i', $t)) {
        return 'Pesce';
    }
    if (preg_match('/(carne|pollo|prosciutto|bovino|suino|meat)/i', $t)) {
        return 'Carne';
    }
    if (preg_match('/(pane|focaccia|fette biscott|bread|bakery)/i', $t)) {
        return 'Pane e Forno';
    }
    if (preg_match('/(surgelat|gelat|frozen)/i', $t)) {
        return 'Surgelati';
    }
    if (preg_match('/(acqua|succo|birra|vino|bibit|caffe|te|beverage|drink|water)/i', $t)) {
        return 'Bevande';
    }
    if (preg_match('/(biscott|cioccolat|cereali|merend|snack|patatin|sweet|cookie)/i', $t)) {
        return 'Colazione e Snack';
    }
    if (preg_match('/(pasta|riso|farina|olio|sugo|conserv|legumi|cereals|sauce)/i', $t)) {
        return 'Dispensa e Pasta';
    }

    return domo_lookup_default_label('shopping_category', 'Altro');
}

/**
 * Suggerisce ubicazione dispensa di default in base alla categoria (mappatura configurabile in lookup_options).
 */
function domo_guess_location(string $category, bool $isFood): string
{
    return domo_resolve_pantry_location(null, null, $category, $isFood);
}

/**
 * Esegue il lookup esterno: Open Food Facts -> Open Products Facts -> UPCitemdb.
 *
 * @return array<string, mixed>|null
 */
function domo_lookup_external_barcode(string $ean, ?string &$netError = null): ?array
{
    $encoded = rawurlencode($ean);

    // 1. Open Food Facts (alimentari)
    $off = domo_http_get_json("https://world.openfoodfacts.org/api/v2/product/{$encoded}.json?fields=product_name,product_name_it,brands,categories,quantity,image_front_small_url,image_url", [], $netError);
    if ($off !== null && (int) ($off['status'] ?? 0) === 1 && !empty($off['product']) && is_array($off['product'])) {
        $p = $off['product'];
        $name = trim((string) ($p['product_name_it'] ?? $p['product_name'] ?? ''));
        if ($name !== '') {
            $brand = trim((string) ($p['brands'] ?? ''));
            $cats = (string) ($p['categories'] ?? '');
            $category = domo_guess_category($name . ' ' . $cats, true);
            return [
                'ean' => $ean,
                'name' => mb_substr($name, 0, 191),
                'brand' => $brand !== '' ? mb_substr($brand, 0, 120) : null,
                'category' => $category,
                'is_food' => 1,
                'default_unit' => 'pz',
                'default_min_threshold' => 1.0,
                'default_location' => domo_guess_location($category, true),
                'image_url' => (string) ($p['image_front_small_url'] ?? $p['image_url'] ?? ''),
                'lookup_source' => 'openfoodfacts',
                'notes' => !empty($p['quantity']) ? 'Formato: ' . trim((string) $p['quantity']) : null,
            ];
        }
    }

    // 2. Open Products Facts (non alimentari, casa, pulizia, animali)
    $opf = domo_http_get_json("https://world.openproductsfacts.org/api/v2/product/{$encoded}.json?fields=product_name,product_name_it,brands,categories,quantity,image_front_small_url,image_url");
    if ($opf !== null && (int) ($opf['status'] ?? 0) === 1 && !empty($opf['product']) && is_array($opf['product'])) {
        $p = $opf['product'];
        $name = trim((string) ($p['product_name_it'] ?? $p['product_name'] ?? ''));
        if ($name !== '') {
            $brand = trim((string) ($p['brands'] ?? ''));
            $cats = (string) ($p['categories'] ?? '');
            $category = domo_guess_category($name . ' ' . $cats, false);
            return [
                'ean' => $ean,
                'name' => mb_substr($name, 0, 191),
                'brand' => $brand !== '' ? mb_substr($brand, 0, 120) : null,
                'category' => $category,
                'is_food' => 0,
                'default_unit' => 'pz',
                'default_min_threshold' => 1.0,
                'default_location' => domo_guess_location($category, false),
                'image_url' => (string) ($p['image_front_small_url'] ?? $p['image_url'] ?? ''),
                'lookup_source' => 'openproductsfacts',
                'notes' => !empty($p['quantity']) ? 'Formato: ' . trim((string) $p['quantity']) : null,
            ];
        }
    }

    // 3. UPCitemdb (fallback generico)
    $upcKey = trim((string) domo_config('external_apis.upcitemdb_api_key', ''));
    $upcUrl = $upcKey !== ''
        ? "https://api.upcitemdb.com/prod/v1/lookup?upc={$encoded}"
        : "https://api.upcitemdb.com/prod/trial/lookup?upc={$encoded}";
    $upcHeaders = $upcKey !== '' ? ['user_key: ' . $upcKey, 'key_type: 3scale'] : [];

    $upc = domo_http_get_json($upcUrl, $upcHeaders);
    if ($upc !== null && !empty($upc['items'][0]) && is_array($upc['items'][0])) {
        $item = $upc['items'][0];
        $name = trim((string) ($item['title'] ?? ''));
        if ($name !== '') {
            $brand = trim((string) ($item['brand'] ?? ''));
            $rawCat = (string) ($item['category'] ?? '');
            $isFood = (bool) preg_match('/(food|beverage|grocery|aliment)/i', $rawCat);
            $category = domo_guess_category($name . ' ' . $rawCat, $isFood);
            $img = !empty($item['images'][0]) ? (string) $item['images'][0] : '';
            return [
                'ean' => $ean,
                'name' => mb_substr($name, 0, 191),
                'brand' => $brand !== '' ? mb_substr($brand, 0, 120) : null,
                'category' => $category,
                'is_food' => $isFood ? 1 : 0,
                'default_unit' => 'pz',
                'default_min_threshold' => 1.0,
                'default_location' => domo_guess_location($category, $isFood),
                'image_url' => $img,
                'lookup_source' => 'upcitemdb',
                'notes' => null,
            ];
        }
    }

    return null;
}

$pdo = domo_db();

// ----------------------------------------------------------------------------
// GET: Elenco prodotti oppure Lookup EAN
// ----------------------------------------------------------------------------
if ($method === 'GET') {
    $eanParam = domo_normalize_ean((string) ($_GET['ean'] ?? ''));
    if ($eanParam !== '') {
        if (strlen($eanParam) < 6) {
            domo_json_error('Codice EAN non valido (minimo 6 cifre).', 422);
        }

        // 1. Ricerca nel catalogo privato locale
        $stmt = $pdo->prepare('SELECT * FROM products WHERE ean = :ean LIMIT 1');
        $stmt->execute([':ean' => $eanParam]);
        $local = $stmt->fetch();

        if ($local) {
            $resolvedLoc = domo_resolve_pantry_location(
                null,
                $local['default_location'] !== null ? (string) $local['default_location'] : null,
                (string) ($local['category'] ?? ''),
                isset($local['is_food']) ? ((int) $local['is_food'] === 1) : null,
                $pdo
            );
            $local['resolved_location'] = $resolvedLoc;
            domo_json_ok([
                'found' => true,
                'source' => 'local',
                'saved_automatically' => false,
                'product' => $local,
                'resolved_location' => $resolvedLoc,
                'pantry_locations' => domo_lookup_labels('pantry_location', true),
            ]);
        }

        // 2. Ricerca sulle API esterne
        $netError = null;
        $external = domo_lookup_external_barcode($eanParam, $netError);
        if ($external === null) {
            domo_json_ok([
                'found' => false,
                'ean' => $eanParam,
                'default_location' => domo_default_pantry_location(),
                'pantry_locations' => domo_lookup_labels('pantry_location', true),
                'categories' => domo_default_categories(),
                'category_location_map' => domo_category_pantry_location_map($pdo),
                'message' => $netError !== null
                    ? ('Errore di connessione verso i database esterni: ' . $netError)
                    : 'Prodotto non trovato nei database esterni. Puoi inserirlo manualmente nel catalogo privato.',
            ]);
        }

        // 3. Salvataggio automatico nel catalogo privato locale (se l'utente puo operare)
        $savedAuto = false;
        if ($canAutoSaveLookup) {
            $now = domo_now();
            $ins = $pdo->prepare(
                'INSERT INTO products
                    (ean, name, brand, category, is_food, default_unit, default_min_threshold,
                     default_location, image_url, lookup_source, notes, created_by, created_at, updated_at)
                 VALUES
                    (:ean, :name, :brand, :category, :is_food, :default_unit, :default_min_threshold,
                     :default_location, :image_url, :lookup_source, :notes, :created_by, :created_at, :updated_at)'
            );
            $ins->execute([
                ':ean' => $external['ean'],
                ':name' => $external['name'],
                ':brand' => $external['brand'],
                ':category' => $external['category'],
                ':is_food' => $external['is_food'],
                ':default_unit' => $external['default_unit'],
                ':default_min_threshold' => $external['default_min_threshold'],
                ':default_location' => $external['default_location'],
                ':image_url' => $external['image_url'] !== '' ? mb_substr($external['image_url'], 0, 500) : null,
                ':lookup_source' => $external['lookup_source'],
                ':notes' => $external['notes'],
                ':created_by' => (int) $currentUser['id'],
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);

            $newId = (int) $pdo->lastInsertId();
            $stmtNew = $pdo->prepare('SELECT * FROM products WHERE id = :id LIMIT 1');
            $stmtNew->execute([':id' => $newId]);
            $external = $stmtNew->fetch() ?: $external;
            $savedAuto = true;
        }

        $resolvedLocExt = domo_resolve_pantry_location(
            null,
            isset($external['default_location']) ? (string) $external['default_location'] : null,
            (string) ($external['category'] ?? ''),
            isset($external['is_food']) ? ((int) $external['is_food'] === 1) : null,
            $pdo
        );
        $external['resolved_location'] = $resolvedLocExt;

        domo_json_ok([
            'found' => true,
            'source' => $external['lookup_source'] ?? 'external',
            'saved_automatically' => $savedAuto,
            'product' => $external,
            'resolved_location' => $resolvedLocExt,
            'pantry_locations' => domo_lookup_labels('pantry_location', true),
        ]);
    }

    // Elenco catalogo filtrabile
    $q = trim((string) ($_GET['q'] ?? ''));
    $category = trim((string) ($_GET['category'] ?? ''));
    $isFood = (string) ($_GET['is_food'] ?? '');
    $includeArchived = (int) ($_GET['include_archived'] ?? 0) === 1;

    $where = [];
    $params = [];

    if (!$includeArchived) {
        $where[] = 'is_archived = 0';
    }
    if ($q !== '') {
        $where[] = '(name LIKE :q1 OR brand LIKE :q2 OR ean LIKE :q3 OR category LIKE :q4)';
        $like = '%' . $q . '%';
        $params[':q1'] = $like;
        $params[':q2'] = $like;
        $params[':q3'] = $like;
        $params[':q4'] = $like;
    }
    if ($category !== '') {
        $where[] = 'category = :category';
        $params[':category'] = $category;
    }
    if ($isFood === '0' || $isFood === '1') {
        $where[] = 'is_food = :is_food';
        $params[':is_food'] = (int) $isFood;
    }

    $sql = 'SELECT * FROM products';
    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY name ASC LIMIT 500';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    domo_json_ok([
        'items' => $stmt->fetchAll(),
    ]);
}

// ----------------------------------------------------------------------------
// POST: Crea / Aggiorna / Elimina prodotto nel catalogo privato
// ----------------------------------------------------------------------------
if ($method === 'POST') {
    domo_require_csrf(true);
    domo_require_permission('products', 'operate', true);

    $data = domo_request_data();
    $action = (string) ($data['action'] ?? 'save');

    if ($action === 'delete') {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            domo_json_error('ID prodotto mancante.', 422);
        }
        $stmt = $pdo->prepare('DELETE FROM products WHERE id = :id');
        $stmt->execute([':id' => $id]);
        domo_json_ok(['deleted' => true]);
    }

    if ($action === 'save') {
        $id = (int) ($data['id'] ?? 0);
        $name = trim((string) ($data['name'] ?? ''));
        $ean = domo_normalize_ean((string) ($data['ean'] ?? ''));
        $brand = trim((string) ($data['brand'] ?? ''));
        $category = trim((string) ($data['category'] ?? 'Altro')) ?: 'Altro';
        $isFood = (int) ($data['is_food'] ?? 1) === 1 ? 1 : 0;
        $unit = trim((string) ($data['default_unit'] ?? 'pz')) ?: 'pz';
        $minThreshold = max(0.0, (float) str_replace(',', '.', (string) ($data['default_min_threshold'] ?? '1')));
        $location = trim((string) ($data['default_location'] ?? ''));
        $notes = trim((string) ($data['notes'] ?? ''));
        $imageUrl = trim((string) ($data['image_url'] ?? ''));

        if ($name === '') {
            domo_json_error('Il nome del prodotto e obbligatorio.', 422);
        }
        if ($location === '') {
            $location = domo_resolve_pantry_location(null, null, $category, $isFood === 1, $pdo);
        }
        $location = mb_substr($location, 0, 80);

        // Verifica univocita EAN se presente
        if ($ean !== '') {
            $chk = $pdo->prepare('SELECT id FROM products WHERE ean = :ean AND id <> :id LIMIT 1');
            $chk->execute([':ean' => $ean, ':id' => $id]);
            if ($chk->fetchColumn()) {
                domo_json_error('Esiste gia un prodotto con questo codice EAN nel catalogo.', 409);
            }
        }

        $now = domo_now();

        if ($id > 0) {
            $upd = $pdo->prepare(
                'UPDATE products
                 SET ean = :ean,
                     name = :name,
                     brand = :brand,
                     category = :category,
                     is_food = :is_food,
                     default_unit = :default_unit,
                     default_min_threshold = :default_min_threshold,
                     default_location = :default_location,
                     image_url = :image_url,
                     notes = :notes,
                     updated_at = :updated_at
                 WHERE id = :id'
            );
            $upd->execute([
                ':ean' => $ean !== '' ? $ean : null,
                ':name' => mb_substr($name, 0, 191),
                ':brand' => $brand !== '' ? mb_substr($brand, 0, 120) : null,
                ':category' => mb_substr($category, 0, 80),
                ':is_food' => $isFood,
                ':default_unit' => mb_substr($unit, 0, 30),
                ':default_min_threshold' => $minThreshold,
                ':default_location' => $location,
                ':image_url' => $imageUrl !== '' ? mb_substr($imageUrl, 0, 500) : null,
                ':notes' => $notes !== '' ? $notes : null,
                ':updated_at' => $now,
                ':id' => $id,
            ]);
            $productId = $id;
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO products
                    (ean, name, brand, category, is_food, default_unit, default_min_threshold,
                     default_location, image_url, lookup_source, notes, created_by, created_at, updated_at)
                 VALUES
                    (:ean, :name, :brand, :category, :is_food, :default_unit, :default_min_threshold,
                     :default_location, :image_url, :lookup_source, :notes, :created_by, :created_at, :updated_at)'
            );
            $ins->execute([
                ':ean' => $ean !== '' ? $ean : null,
                ':name' => mb_substr($name, 0, 191),
                ':brand' => $brand !== '' ? mb_substr($brand, 0, 120) : null,
                ':category' => mb_substr($category, 0, 80),
                ':is_food' => $isFood,
                ':default_unit' => mb_substr($unit, 0, 30),
                ':default_min_threshold' => $minThreshold,
                ':default_location' => $location,
                ':image_url' => $imageUrl !== '' ? mb_substr($imageUrl, 0, 500) : null,
                ':lookup_source' => 'manual',
                ':notes' => $notes !== '' ? $notes : null,
                ':created_by' => (int) $currentUser['id'],
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
            $productId = (int) $pdo->lastInsertId();
        }

        $stmt = $pdo->prepare('SELECT * FROM products WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $productId]);

        domo_json_ok([
            'product' => $stmt->fetch(),
        ]);
    }

    domo_json_error('Azione non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
