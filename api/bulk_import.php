<?php
declare(strict_types=1);

/**
 * Domo - Importazione di Massa CSV / Excel (SOLO ADMIN, protetta da sessione e CSRF).
 *
 * Supporta 9 entita:
 * - users       (Utenti e Familiari)
 * - pets        (Animali Domestici)
 * - products    (Catalogo Prodotti)
 * - pantry      (Dispensa e Giacenze)
 * - shopping    (Lista della Spesa)
 * - cleaning    (Pulizie Ricorrenti)
 * - maintenance (Manutenzioni Casa)
 * - garden      (Giardino e Piante)
 * - lookups     (La Mia Casa e Categorie)
 *
 * Endpoints:
 * - GET  ?action=template&entity=... : scarica modello CSV UTF-8 BOM (separatore ';', pronto per Excel italiano)
 * - POST action=preview              : analizza CSV (file o testo incollato), valida e mostra anteprima senza scrivere
 * - POST action=execute              : esegue l'importazione delle righe valide in transazione
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$currentUser = domo_require_admin(true);
$pdo = domo_db();
$adminId = (int) $currentUser['id'];

/**
 * Definizioni colonne, etichette e righe di esempio per tutte le entita importabili.
 *
 * @return array<string, array{label: string, columns: list<string>, examples: list<list<string>>, help: string}>
 */
function domo_bulk_entities(): array
{
    $today = date('Y-m-d');
    $in7 = date('Y-m-d', strtotime('+7 days'));
    $in30 = date('Y-m-d', strtotime('+30 days'));

    return [
        'users' => [
            'label' => 'Utenti & Familiari',
            'columns' => ['username', 'display_name', 'email', 'role', 'password'],
            'examples' => [
                ['marco', 'Marco Rossi', 'marco@esempio.it', 'standard', ''],
                ['nonna_lucia', 'Nonna Lucia', '', 'limited', 'CasaSicura2026!'],
            ],
            'help' => 'role: admin | standard | limited. Se password e vuota, Domo genera una password temporanea sicura e chiede il cambio al primo accesso.',
        ],
        'pets' => [
            'label' => 'Animali Domestici',
            'columns' => ['name', 'species', 'breed', 'birth_date', 'weight_kg', 'microchip', 'vet_info', 'notes'],
            'examples' => [
                ['Luna', 'Cane', 'Golden Retriever', '2021-04-15', '28,5', '380260000123456', 'Clinica Vet San Marco', 'Sensibile ai pollini'],
                ['Milo', 'Gatto', 'Europeo', '2020-09-02', '4,6', '', 'Dr. Verdi', 'Sterilizzato'],
            ],
            'help' => 'Obbligatori: name, species. Date accettate: YYYY-MM-DD oppure GG/MM/AAAA.',
        ],
        'products' => [
            'label' => 'Catalogo Prodotti',
            'columns' => ['ean', 'name', 'brand', 'category', 'is_food', 'default_unit', 'default_min_threshold', 'default_location', 'notes'],
            'examples' => [
                ['8000430133409', 'Latte Intero Fresco', 'Granarolo', 'Latticini e Uova', '1', 'L', '2', 'Frigorifero', 'Bottiglia 1 L'],
                ['8001090603517', 'Detersivo Piatti Limone', 'Svelto', 'Detersivi e Pulizia', '0', 'flac', '1', 'Ripostiglio', '980 ml'],
            ],
            'help' => 'Obbligatorio: name. is_food: 1/si oppure 0/no. Duplicati su EAN vengono saltati automaticamente.',
        ],
        'pantry' => [
            'label' => 'Dispensa & Giacenze',
            'columns' => ['custom_name', 'location', 'quantity', 'unit', 'min_threshold', 'auto_reorder', 'expiry_date', 'notes'],
            'examples' => [
                ['Passata di Pomodoro Mutti', 'Dispensa cucina', '4', 'bott', '2', '1', $in30, 'Scorta dispensa'],
                ['Yogurt Greco', 'Frigorifero', '2', 'conf', '1', '1', $in7, 'Colazione'],
            ],
            'help' => 'Obbligatorio: custom_name. Collega automaticamente il prodotto se gia presente nel Catalogo.',
        ],
        'shopping' => [
            'label' => 'Lista della Spesa',
            'columns' => ['item_name', 'category', 'quantity', 'unit', 'priority', 'notes'],
            'examples' => [
                ['Mele Golden', 'Ortofrutta', '1,5', 'kg', 'normal', 'Croccanti'],
                ['Croccantini Cane 12kg', 'Animali', '1', 'sacco', 'high', 'Per Luna'],
            ],
            'help' => 'Obbligatorio: item_name. priority: low | normal | high.',
        ],
        'cleaning' => [
            'label' => 'Pulizie Ricorrenti',
            'columns' => ['title', 'room', 'frequency_type', 'interval_days', 'next_due_at', 'description'],
            'examples' => [
                ['Lavare pavimenti', 'Soggiorno', 'weekly', '7', $today, 'Detergente neutro pet-safe'],
                ['Pulizia sanitari e specchio', 'Bagno principale', 'weekly', '7', $today, 'Anticalcare delicato'],
            ],
            'help' => 'Obbligatorio: title. frequency_type: daily | weekly | monthly | seasonal | custom_days.',
        ],
        'maintenance' => [
            'label' => 'Manutenzioni Casa',
            'columns' => ['title', 'category', 'room', 'due_date', 'remind_days_before', 'is_recurring', 'recurrence_unit', 'recurrence_value', 'vendor_contact', 'estimated_cost', 'description'],
            'examples' => [
                ['Revisione annuale caldaia', 'Impianti e Caldaia', 'Lavanderia / Ripostiglio', $in30, '14', '1', 'months', '12', 'Termoidraulica Rossi', '110', 'Controllo fumi'],
                ['Pulizia filtri condizionatori', 'Climatizzazione', 'Soggiorno', $in30, '10', '1', 'months', '6', 'Fai da te', '15', 'Spray igienizzante'],
            ],
            'help' => 'Obbligatorio: title. recurrence_unit: none | days | months | years.',
        ],
        'garden' => [
            'label' => 'Giardino e Piante',
            'columns' => ['title', 'zone_or_plant', 'activity_type', 'schedule_mode', 'interval_days', 'active_seasons', 'next_due_at', 'description'],
            'examples' => [
                ['Irrigazione erbe aromatiche', 'Balcone / Terrazzo', 'watering', 'interval_days', '2', 'spring,summer,autumn', $today, 'Annaffiare la sera'],
                ['Concimazione limone', 'Limone in vaso', 'fertilizing', 'seasonal', '30', 'spring,summer', $in7, 'Concime bio per agrumi'],
            ],
            'help' => 'Obbligatorio: title. activity_type: watering | pruning | fertilizing | treatment | seeding | general.',
        ],
        'lookups' => [
            'label' => 'La Mia Casa & Categorie',
            'columns' => ['domain', 'label', 'icon_or_color', 'sort_order'],
            'examples' => [
                ['house_room', 'Studio', '#0284c7', '120'],
                ['house_room', 'Veranda', '#16a34a', '130'],
                ['shopping_category', 'Biologico', '#15803d', '160'],
            ],
            'help' => 'domain: house_room | shopping_category | pantry_location | pet_care_type.',
        ],
    ];
}

/**
 * Converte una data italiana (GG/MM/AAAA) o ISO (YYYY-MM-DD) in YYYY-MM-DD (o null se vuota/invalida).
 */
function domo_bulk_parse_date(string $raw): ?string
{
    $v = trim($raw);
    if ($v === '') {
        return null;
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m)) {
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $v : null;
    }
    if (preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4})$/', $v, $m)) {
        $d = (int) $m[1];
        $mo = (int) $m[2];
        $y = (int) $m[3];
        if (checkdate($mo, $d, $y)) {
            return sprintf('%04d-%02d-%02d', $y, $mo, $d);
        }
    }
    return null;
}

function domo_bulk_parse_bool(string $raw, int $default = 1): int
{
    $v = mb_strtolower(trim($raw));
    if ($v === '') {
        return $default;
    }
    if (in_array($v, ['1', 'si', 'sì', 'yes', 'true', 'y', 's'], true)) {
        return 1;
    }
    if (in_array($v, ['0', 'no', 'false', 'n'], true)) {
        return 0;
    }
    return $default;
}

function domo_bulk_parse_float(string $raw, float $default = 0.0): float
{
    $v = trim(str_replace(['€', ' '], '', $raw));
    if ($v === '') {
        return $default;
    }
    // Gestisce formato europeo "1.250,50" oppure "1,5"
    if (str_contains($v, ',') && str_contains($v, '.')) {
        $v = str_replace('.', '', $v);
    }
    $v = str_replace(',', '.', $v);
    return is_numeric($v) ? (float) $v : $default;
}

/**
 * Parsing robusto di contenuto CSV/TSV (auto-rileva separatore ';', ',' o TAB e rimuove BOM UTF-8).
 *
 * @param list<string> $expectedColumns
 * @return array{delimiter: string, headers: list<string>, rows: list<array<string, string>>}
 */
function domo_bulk_parse_csv_text(string $rawText, array $expectedColumns): array
{
    // Rimuove eventuale UTF-8 BOM
    $text = preg_replace('/^\xEF\xBB\xBF/', '', $rawText) ?? $rawText;
    // Converte eventuale Windows-1252/ISO-8859-1 di Excel in UTF-8
    if (!mb_check_encoding($text, 'UTF-8') && function_exists('mb_convert_encoding')) {
        $text = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }
    $text = trim($text);
    if ($text === '') {
        return ['delimiter' => ';', 'headers' => [], 'rows' => []];
    }

    // Rileva delimitatore sulla prima riga non vuota
    $firstLine = strtok($text, "\r\n") ?: '';
    $counts = [
        ';' => substr_count($firstLine, ';'),
        ',' => substr_count($firstLine, ','),
        "\t" => substr_count($firstLine, "\t"),
    ];
    arsort($counts);
    $bestDelim = (string) array_key_first($counts);
    if (($counts[$bestDelim] ?? 0) === 0) {
        $bestDelim = ';';
    }

    $fp = fopen('php://temp', 'r+');
    if ($fp === false) {
        return ['delimiter' => $bestDelim, 'headers' => [], 'rows' => []];
    }
    fwrite($fp, $text);
    rewind($fp);

    $rawRows = [];
    while (($cols = fgetcsv($fp, 0, $bestDelim, '"', '')) !== false) {
        // Salta righe completamente vuote
        $nonEmpty = array_filter($cols, static fn ($c): bool => trim((string) $c) !== '');
        if (empty($nonEmpty)) {
            continue;
        }
        $rawRows[] = array_map(static fn ($c): string => trim((string) $c), $cols);
        if (count($rawRows) > 501) {
            break;
        }
    }
    fclose($fp);

    if (empty($rawRows)) {
        return ['delimiter' => $bestDelim, 'headers' => [], 'rows' => []];
    }

    // Verifica se la prima riga e una riga di intestazioni riconosciute
    $firstNorm = array_map(
        static fn (string $h): string => strtolower(preg_replace('/[^a-z0-9_]+/i', '_', $h) ?? $h),
        $rawRows[0]
    );
    $matchesHeader = count(array_intersect($firstNorm, $expectedColumns)) >= 1;

    if ($matchesHeader) {
        $headers = $firstNorm;
        array_shift($rawRows);
    } else {
        // Se l'utente ha incollato righe senza intestazione, usa l'ordine standard delle colonne
        $headers = $expectedColumns;
    }

    $assocRows = [];
    foreach ($rawRows as $r) {
        $map = [];
        foreach ($expectedColumns as $col) {
            $map[$col] = '';
        }
        foreach ($headers as $idx => $hName) {
            if (array_key_exists($idx, $r) && in_array($hName, $expectedColumns, true)) {
                $map[$hName] = $r[$idx];
            }
        }
        $assocRows[] = $map;
    }

    return [
        'delimiter' => $bestDelim,
        'headers' => $headers,
        'rows' => array_slice($assocRows, 0, 500),
    ];
}

// ----------------------------------------------------------------------------
// GET: Metadati entita oppure Download modello CSV pronto per Excel
// ----------------------------------------------------------------------------
if ($method === 'GET') {
    $entities = domo_bulk_entities();
    $action = trim((string) ($_GET['action'] ?? 'meta'));

    if ($action === 'template') {
        $entity = trim((string) ($_GET['entity'] ?? ''));
        if (!isset($entities[$entity])) {
            domo_json_error('Entita modello CSV non valida.', 422);
        }

        $def = $entities[$entity];
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="domo_modello_' . $entity . '.csv"');
        header('X-Content-Type-Options: nosniff');

        echo "\xEF\xBB\xBF"; // UTF-8 BOM per apertura immediata con accenti corretti su Excel
        $out = fopen('php://output', 'w');
        if ($out !== false) {
            fputcsv($out, $def['columns'], ';', '"', '');
            foreach ($def['examples'] as $ex) {
                fputcsv($out, $ex, ';', '"', '');
            }
            fclose($out);
        }
        exit;
    }

    $summary = [];
    foreach ($entities as $key => $def) {
        $summary[$key] = [
            'key' => $key,
            'label' => $def['label'],
            'columns' => $def['columns'],
            'help' => $def['help'],
        ];
    }
    domo_json_ok(['entities' => $summary]);
}

// ----------------------------------------------------------------------------
// POST: Anteprima validata (action=preview) o Esecuzione import (action=execute)
// ----------------------------------------------------------------------------
if ($method === 'POST') {
    domo_require_csrf(true);
    domo_block_in_demo_mode('L\'importazione di massa e disabilitata nella Modalita Demo Pubblica.');

    $entities = domo_bulk_entities();
    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    $data = str_contains($contentType, 'multipart/form-data') ? $_POST : domo_request_data();

    $action = trim((string) ($data['action'] ?? 'preview'));
    $entity = trim((string) ($data['entity'] ?? ''));
    if (!in_array($action, ['preview', 'execute'], true)) {
        domo_json_error('Azione non supportata.', 400);
    }
    if (!isset($entities[$entity])) {
        domo_json_error('Seleziona un\'entita valida da importare.', 422);
    }

    // Sorgente dati: file CSV caricato oppure testo incollato
    $csvText = '';
    if (!empty($_FILES['csv_file']) && is_array($_FILES['csv_file']) && is_uploaded_file((string) ($_FILES['csv_file']['tmp_name'] ?? ''))) {
        $size = (int) ($_FILES['csv_file']['size'] ?? 0);
        if ($size <= 0 || $size > 2 * 1024 * 1024) {
            domo_json_error('File CSV non valido o troppo grande (max 2 MB).', 422);
        }
        $csvText = (string) file_get_contents((string) $_FILES['csv_file']['tmp_name']);
    } else {
        $csvText = (string) ($data['csv_text'] ?? '');
    }

    if (trim($csvText) === '') {
        domo_json_error('Carica un file CSV oppure incolla almeno una riga di dati.', 422);
    }

    $def = $entities[$entity];
    $parsed = domo_bulk_parse_csv_text($csvText, $def['columns']);
    if (empty($parsed['rows'])) {
        domo_json_error('Nessuna riga dati trovata nel CSV (verifica che ci sia almeno una riga oltre le intestazioni).', 422);
    }

    // Pre-carica set esistenti per rilevamento duplicati veloce e accurato
    $existingUsers = [];
    $existingEmails = [];
    $existingEans = [];
    $existingPets = [];
    $existingLookups = [];
    $productsByName = [];

    if ($entity === 'users') {
        foreach ($pdo->query('SELECT username, email FROM users')->fetchAll() as $u) {
            $existingUsers[mb_strtolower((string) $u['username'])] = true;
            if (!empty($u['email'])) {
                $existingEmails[mb_strtolower((string) $u['email'])] = true;
            }
        }
    } elseif ($entity === 'products') {
        foreach ($pdo->query('SELECT ean FROM products WHERE ean IS NOT NULL AND ean <> \'\'')->fetchAll() as $p) {
            $existingEans[(string) $p['ean']] = true;
        }
    } elseif ($entity === 'pantry') {
        foreach ($pdo->query('SELECT id, name FROM products WHERE is_archived = 0')->fetchAll() as $p) {
            $productsByName[mb_strtolower(trim((string) $p['name']))] = (int) $p['id'];
        }
    } elseif ($entity === 'pets') {
        foreach ($pdo->query('SELECT name, species FROM pets WHERE is_active = 1')->fetchAll() as $pt) {
            $existingPets[mb_strtolower(trim((string) $pt['name']) . '|' . trim((string) $pt['species']))] = true;
        }
    } elseif ($entity === 'lookups') {
        foreach ($pdo->query('SELECT domain, label FROM lookup_options')->fetchAll() as $lk) {
            $existingLookups[mb_strtolower((string) $lk['domain'] . '|' . trim((string) $lk['label']))] = true;
        }
    }

    $defaultCategory = domo_lookup_default_label('shopping_category', 'Altro');
    $defaultLocation = domo_lookup_default_label('pantry_location', 'Dispensa cucina');
    $defaultRoom = domo_lookup_default_label('house_room', 'Generale');

    $validated = [];
    $validCount = 0;
    $dupCount = 0;
    $errCount = 0;
    $seenInBatch = [];

    foreach ($parsed['rows'] as $idx => $row) {
        $lineNum = $idx + 1;
        $status = 'ok'; // 'ok' | 'duplicate' | 'error'
        $reason = 'Pronta per l\'importazione';
        $normalized = [];
        $summaryLabel = '';

        if ($entity === 'users') {
            $username = trim($row['username']);
            $displayName = trim($row['display_name']) ?: $username;
            $email = trim($row['email']);
            $role = strtolower(trim($row['role'] ?: 'standard'));
            $pass = trim($row['password']);
            $summaryLabel = $username . ($displayName !== $username ? " ({$displayName})" : '');

            if (!preg_match('/^[a-zA-Z0-9._-]{3,64}$/', $username)) {
                $status = 'error';
                $reason = 'Username non valido (3-64 caratteri alfanumerici, punto, _ o -).';
            } elseif (!in_array($role, ['admin', 'standard', 'limited'], true)) {
                $status = 'error';
                $reason = "Ruolo '{$role}' non valido (usa admin, standard o limited).";
            } elseif ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $status = 'error';
                $reason = "Email '{$email}' non valida.";
            } elseif ($pass !== '' && strlen($pass) < 8) {
                $status = 'error';
                $reason = 'Password troppo corta (minimo 8 caratteri, oppure lascia vuoto per password temporanea automatica).';
            } elseif (isset($existingUsers[mb_strtolower($username)]) || isset($seenInBatch['u:' . mb_strtolower($username)])) {
                $status = 'duplicate';
                $reason = "Username '{$username}' gia esistente (verra saltato).";
            } elseif ($email !== '' && (isset($existingEmails[mb_strtolower($email)]) || isset($seenInBatch['e:' . mb_strtolower($email)]))) {
                $status = 'duplicate';
                $reason = "Email '{$email}' gia associata a un altro utente (verra saltata).";
            } else {
                $seenInBatch['u:' . mb_strtolower($username)] = true;
                if ($email !== '') {
                    $seenInBatch['e:' . mb_strtolower($email)] = true;
                }
                $normalized = [
                    'username' => $username,
                    'display_name' => mb_substr($displayName, 0, 100),
                    'email' => $email !== '' ? mb_substr($email, 0, 191) : null,
                    'role' => $role,
                    'password' => $pass,
                ];
                $reason = $pass === ''
                    ? "Ruolo: {$role} · verra generata una password temporanea"
                    : "Ruolo: {$role}";
            }
        } elseif ($entity === 'pets') {
            $name = trim($row['name']);
            $species = trim($row['species']);
            $summaryLabel = $name . ($species !== '' ? " ({$species})" : '');
            $birth = domo_bulk_parse_date($row['birth_date']);
            $weight = trim($row['weight_kg']) !== '' ? domo_bulk_parse_float($row['weight_kg'], 0.0) : null;
            $key = mb_strtolower($name . '|' . $species);

            if ($name === '' || $species === '') {
                $status = 'error';
                $reason = 'Nome e specie sono obbligatori.';
            } elseif (trim($row['birth_date']) !== '' && $birth === null) {
                $status = 'error';
                $reason = "Data di nascita '{$row['birth_date']}' non valida (usa YYYY-MM-DD o GG/MM/AAAA).";
            } elseif (isset($existingPets[$key]) || isset($seenInBatch[$key])) {
                $status = 'duplicate';
                $reason = "Animale '{$name}' ({$species}) gia presente (verra saltato).";
            } else {
                $seenInBatch[$key] = true;
                $normalized = [
                    'name' => mb_substr($name, 0, 100),
                    'species' => mb_substr($species, 0, 60),
                    'breed' => trim($row['breed']) !== '' ? mb_substr(trim($row['breed']), 0, 100) : null,
                    'birth_date' => $birth,
                    'weight_kg' => $weight !== null && $weight > 0 ? $weight : null,
                    'microchip' => trim($row['microchip']) !== '' ? mb_substr(trim($row['microchip']), 0, 64) : null,
                    'vet_info' => trim($row['vet_info']) !== '' ? mb_substr(trim($row['vet_info']), 0, 255) : null,
                    'notes' => trim($row['notes']) !== '' ? trim($row['notes']) : null,
                ];
            }
        } elseif ($entity === 'products') {
            $name = trim($row['name']);
            $ean = preg_replace('/\D+/', '', $row['ean']) ?: '';
            $brand = trim($row['brand']);
            $summaryLabel = $name . ($brand !== '' ? " · {$brand}" : '');

            if ($name === '') {
                $status = 'error';
                $reason = 'Il nome prodotto e obbligatorio.';
            } elseif ($ean !== '' && (isset($existingEans[$ean]) || isset($seenInBatch['ean:' . $ean]))) {
                $status = 'duplicate';
                $reason = "EAN {$ean} gia presente in catalogo (verra saltato).";
            } else {
                if ($ean !== '') {
                    $seenInBatch['ean:' . $ean] = true;
                }
                $normalized = [
                    'ean' => $ean !== '' ? substr($ean, 0, 32) : null,
                    'name' => mb_substr($name, 0, 191),
                    'brand' => $brand !== '' ? mb_substr($brand, 0, 120) : null,
                    'category' => trim($row['category']) !== '' ? mb_substr(trim($row['category']), 0, 80) : $defaultCategory,
                    'is_food' => domo_bulk_parse_bool($row['is_food'], 1),
                    'default_unit' => trim($row['default_unit']) !== '' ? mb_substr(trim($row['default_unit']), 0, 30) : 'pz',
                    'default_min_threshold' => max(0.0, domo_bulk_parse_float($row['default_min_threshold'], 1.0)),
                    'default_location' => trim($row['default_location']) !== '' ? mb_substr(trim($row['default_location']), 0, 80) : $defaultLocation,
                    'notes' => trim($row['notes']) !== '' ? trim($row['notes']) : null,
                ];
            }
        } elseif ($entity === 'pantry') {
            $name = trim($row['custom_name']);
            $exp = domo_bulk_parse_date($row['expiry_date']);
            $summaryLabel = $name;

            if ($name === '') {
                $status = 'error';
                $reason = 'Il nome prodotto (custom_name) e obbligatorio.';
            } elseif (trim($row['expiry_date']) !== '' && $exp === null) {
                $status = 'error';
                $reason = "Scadenza '{$row['expiry_date']}' non valida.";
            } else {
                $normalized = [
                    'product_id' => $productsByName[mb_strtolower($name)] ?? null,
                    'custom_name' => mb_substr($name, 0, 191),
                    'location' => trim($row['location']) !== '' ? mb_substr(trim($row['location']), 0, 80) : $defaultLocation,
                    'quantity' => max(0.0, domo_bulk_parse_float($row['quantity'], 1.0)),
                    'unit' => trim($row['unit']) !== '' ? mb_substr(trim($row['unit']), 0, 30) : 'pz',
                    'min_threshold' => max(0.0, domo_bulk_parse_float($row['min_threshold'], 0.0)),
                    'auto_reorder' => domo_bulk_parse_bool($row['auto_reorder'], 1),
                    'expiry_date' => $exp,
                    'notes' => trim($row['notes']) !== '' ? trim($row['notes']) : null,
                ];
            }
        } elseif ($entity === 'shopping') {
            $name = trim($row['item_name']);
            $prio = strtolower(trim($row['priority'] ?: 'normal'));
            if (!in_array($prio, ['low', 'normal', 'high'], true)) {
                $prio = 'normal';
            }
            $summaryLabel = $name;
            if ($name === '') {
                $status = 'error';
                $reason = 'Il nome articolo (item_name) e obbligatorio.';
            } else {
                $normalized = [
                    'item_name' => mb_substr($name, 0, 191),
                    'category' => trim($row['category']) !== '' ? mb_substr(trim($row['category']), 0, 80) : $defaultCategory,
                    'quantity' => max(0.01, domo_bulk_parse_float($row['quantity'], 1.0)),
                    'unit' => trim($row['unit']) !== '' ? mb_substr(trim($row['unit']), 0, 30) : 'pz',
                    'priority' => $prio,
                    'notes' => trim($row['notes']) !== '' ? mb_substr(trim($row['notes']), 0, 255) : null,
                ];
            }
        } elseif ($entity === 'cleaning') {
            $title = trim($row['title']);
            $freq = strtolower(trim($row['frequency_type'] ?: 'weekly'));
            if (!in_array($freq, ['daily', 'weekly', 'monthly', 'seasonal', 'custom_days'], true)) {
                $freq = 'weekly';
            }
            $due = domo_bulk_parse_date($row['next_due_at']) ?? date('Y-m-d');
            $summaryLabel = $title;
            if ($title === '') {
                $status = 'error';
                $reason = 'Il titolo attivita e obbligatorio.';
            } else {
                $days = max(1, (int) domo_bulk_parse_float($row['interval_days'], 7));
                $normalized = [
                    'title' => mb_substr($title, 0, 191),
                    'room' => trim($row['room']) !== '' ? mb_substr(trim($row['room']), 0, 80) : $defaultRoom,
                    'frequency_type' => $freq,
                    'interval_days' => match ($freq) {
                        'daily' => 1,
                        'weekly' => 7,
                        'monthly' => 30,
                        'seasonal' => 90,
                        default => $days,
                    },
                    'next_due_at' => $due,
                    'description' => trim($row['description']) !== '' ? trim($row['description']) : null,
                ];
            }
        } elseif ($entity === 'maintenance') {
            $title = trim($row['title']);
            $due = domo_bulk_parse_date($row['due_date']) ?? date('Y-m-d', strtotime('+30 days'));
            $unit = strtolower(trim($row['recurrence_unit'] ?: 'none'));
            if (!in_array($unit, ['none', 'days', 'months', 'years'], true)) {
                $unit = 'none';
            }
            $summaryLabel = $title;
            if ($title === '') {
                $status = 'error';
                $reason = 'Il titolo manutenzione e obbligatorio.';
            } else {
                $isRec = domo_bulk_parse_bool($row['is_recurring'], $unit !== 'none' ? 1 : 0);
                $cost = trim($row['estimated_cost']) !== '' ? max(0.0, domo_bulk_parse_float($row['estimated_cost'], 0.0)) : null;
                $normalized = [
                    'title' => mb_substr($title, 0, 191),
                    'category' => trim($row['category']) !== '' ? mb_substr(trim($row['category']), 0, 80) : 'Impianti',
                    'room' => trim($row['room']) !== '' ? mb_substr(trim($row['room']), 0, 80) : null,
                    'due_date' => $due,
                    'remind_days_before' => max(0, min(90, (int) domo_bulk_parse_float($row['remind_days_before'], 14))),
                    'is_recurring' => $isRec,
                    'recurrence_unit' => $isRec === 1 && $unit !== 'none' ? $unit : 'none',
                    'recurrence_value' => $isRec === 1 && $unit !== 'none' ? max(1, (int) domo_bulk_parse_float($row['recurrence_value'], 12)) : 0,
                    'vendor_contact' => trim($row['vendor_contact']) !== '' ? mb_substr(trim($row['vendor_contact']), 0, 191) : null,
                    'estimated_cost' => $cost,
                    'description' => trim($row['description']) !== '' ? trim($row['description']) : null,
                ];
            }
        } elseif ($entity === 'garden') {
            $title = trim($row['title']);
            $act = strtolower(trim($row['activity_type'] ?: 'watering'));
            if (!in_array($act, ['watering', 'pruning', 'fertilizing', 'treatment', 'seeding', 'general'], true)) {
                $act = 'general';
            }
            $mode = strtolower(trim($row['schedule_mode'] ?: 'interval_days'));
            if (!in_array($mode, ['interval_days', 'seasonal'], true)) {
                $mode = 'interval_days';
            }
            $due = domo_bulk_parse_date($row['next_due_at']) ?? date('Y-m-d');
            $summaryLabel = $title;
            if ($title === '') {
                $status = 'error';
                $reason = 'Il titolo lavoro giardino e obbligatorio.';
            } else {
                $normalized = [
                    'title' => mb_substr($title, 0, 191),
                    'zone_or_plant' => trim($row['zone_or_plant']) !== '' ? mb_substr(trim($row['zone_or_plant']), 0, 120) : 'Giardino',
                    'activity_type' => $act,
                    'schedule_mode' => $mode,
                    'interval_days' => max(1, (int) domo_bulk_parse_float($row['interval_days'], 7)),
                    'active_seasons' => trim($row['active_seasons']) !== '' ? mb_substr(trim($row['active_seasons']), 0, 60) : null,
                    'next_due_at' => $due,
                    'description' => trim($row['description']) !== '' ? trim($row['description']) : null,
                ];
            }
        } elseif ($entity === 'lookups') {
            $domain = strtolower(trim($row['domain']));
            $label = trim($row['label']);
            $validDomains = ['house_room', 'shopping_category', 'pantry_location', 'pet_care_type'];
            $summaryLabel = $label . ($domain !== '' ? " ({$domain})" : '');
            $key = mb_strtolower($domain . '|' . $label);

            if (!in_array($domain, $validDomains, true)) {
                $status = 'error';
                $reason = "Dominio '{$domain}' non valido (usa house_room, shopping_category, pantry_location o pet_care_type).";
            } elseif ($label === '') {
                $status = 'error';
                $reason = 'Il nome voce (label) e obbligatorio.';
            } elseif (isset($existingLookups[$key]) || isset($seenInBatch[$key])) {
                $status = 'duplicate';
                $reason = "Voce '{$label}' gia presente in {$domain} (verra saltata).";
            } else {
                $seenInBatch[$key] = true;
                $color = trim($row['icon_or_color']);
                if ($color !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
                    $color = '#0b6e7c';
                }
                $normalized = [
                    'domain' => $domain,
                    'label' => mb_substr($label, 0, 100),
                    'icon_or_color' => $color !== '' ? $color : '#0b6e7c',
                    'sort_order' => (int) domo_bulk_parse_float($row['sort_order'], 100),
                ];
            }
        }

        if ($status === 'ok') {
            $validCount++;
        } elseif ($status === 'duplicate') {
            $dupCount++;
        } else {
            $errCount++;
        }

        $validated[] = [
            'line' => $lineNum,
            'label' => $summaryLabel !== '' ? $summaryLabel : "Riga {$lineNum}",
            'status' => $status,
            'reason' => $reason,
            'data' => $normalized,
        ];
    }

    if ($action === 'preview') {
        domo_json_ok([
            'entity' => $entity,
            'entity_label' => $def['label'],
            'total_rows' => count($validated),
            'valid_count' => $validCount,
            'duplicate_count' => $dupCount,
            'error_count' => $errCount,
            'rows' => array_map(
                static fn (array $r): array => [
                    'line' => $r['line'],
                    'label' => $r['label'],
                    'status' => $r['status'],
                    'reason' => $r['reason'],
                ],
                array_slice($validated, 0, 100)
            ),
        ]);
    }

    // ------------------------------------------------------------------------
    // ESECUZIONE IMPORTAZIONE IN TRANSAZIONE
    // ------------------------------------------------------------------------
    if ($validCount === 0) {
        domo_json_error('Nessuna riga valida da importare (verifica gli errori o duplicati in anteprima).', 422);
    }

    $now = domo_now();
    $inserted = 0;
    $generatedPasswords = [];

    $pdo->beginTransaction();
    try {
        foreach ($validated as $item) {
            if ($item['status'] !== 'ok') {
                continue;
            }
            $d = $item['data'];

            if ($entity === 'users') {
                $plainPwd = $d['password'];
                $mustChange = 0;
                if ($plainPwd === '') {
                    $plainPwd = 'Domo-' . substr(bin2hex(random_bytes(5)), 0, 8) . '!';
                    $mustChange = 1;
                    $generatedPasswords[] = [
                        'username' => $d['username'],
                        'display_name' => $d['display_name'],
                        'temp_password' => $plainPwd,
                    ];
                }
                $ins = $pdo->prepare(
                    'INSERT INTO users
                        (username, display_name, email, password_hash, role, is_active,
                         must_change_password, theme_preference, calendar_token, created_by, created_at, updated_at)
                     VALUES
                        (:u, :dn, :em, :ph, :r, 1, :mc, \'system\', :ct, :cb, :c, :up)'
                );
                $ins->execute([
                    ':u' => $d['username'],
                    ':dn' => $d['display_name'],
                    ':em' => $d['email'],
                    ':ph' => password_hash($plainPwd, PASSWORD_DEFAULT),
                    ':r' => $d['role'],
                    ':mc' => $mustChange,
                    ':ct' => domo_generate_calendar_token(),
                    ':cb' => $adminId,
                    ':c' => $now,
                    ':up' => $now,
                ]);
                $newUid = (int) $pdo->lastInsertId();
                $pdo->prepare('INSERT INTO notification_settings (user_id, created_at, updated_at) VALUES (:uid, :c, :u)')
                    ->execute([':uid' => $newUid, ':c' => $now, ':u' => $now]);
            } elseif ($entity === 'pets') {
                $pdo->prepare(
                    'INSERT INTO pets
                        (name, species, breed, birth_date, weight_kg, microchip, vet_info, notes,
                         is_active, created_by, created_at, updated_at)
                     VALUES
                        (:n, :sp, :br, :bd, :kg, :mc, :vet, :no, 1, :cb, :c, :u)'
                )->execute([
                    ':n' => $d['name'], ':sp' => $d['species'], ':br' => $d['breed'], ':bd' => $d['birth_date'],
                    ':kg' => $d['weight_kg'], ':mc' => $d['microchip'], ':vet' => $d['vet_info'], ':no' => $d['notes'],
                    ':cb' => $adminId, ':c' => $now, ':u' => $now,
                ]);
            } elseif ($entity === 'products') {
                $pdo->prepare(
                    'INSERT INTO products
                        (ean, name, brand, category, is_food, default_unit, default_min_threshold,
                         default_location, lookup_source, notes, is_archived, created_by, created_at, updated_at)
                     VALUES
                        (:ean, :n, :br, :cat, :f, :un, :min, :loc, \'manual\', :no, 0, :cb, :c, :u)'
                )->execute([
                    ':ean' => $d['ean'], ':n' => $d['name'], ':br' => $d['brand'], ':cat' => $d['category'],
                    ':f' => $d['is_food'], ':un' => $d['default_unit'], ':min' => $d['default_min_threshold'],
                    ':loc' => $d['default_location'], ':no' => $d['notes'], ':cb' => $adminId, ':c' => $now, ':u' => $now,
                ]);
            } elseif ($entity === 'pantry') {
                $pdo->prepare(
                    'INSERT INTO pantry_items
                        (product_id, custom_name, location, quantity, unit, min_threshold, auto_reorder,
                         expiry_date, notes, updated_by, created_at, updated_at)
                     VALUES
                        (:pid, :n, :loc, :q, :un, :min, :ar, :exp, :no, :ub, :c, :u)'
                )->execute([
                    ':pid' => $d['product_id'], ':n' => $d['custom_name'], ':loc' => $d['location'],
                    ':q' => $d['quantity'], ':un' => $d['unit'], ':min' => $d['min_threshold'],
                    ':ar' => $d['auto_reorder'], ':exp' => $d['expiry_date'], ':no' => $d['notes'],
                    ':ub' => $adminId, ':c' => $now, ':u' => $now,
                ]);
            } elseif ($entity === 'shopping') {
                $pdo->prepare(
                    'INSERT INTO shopping_items
                        (item_name, category, quantity, unit, priority, status, source_type, notes,
                         added_by, created_at, updated_at)
                     VALUES
                        (:n, :cat, :q, :un, :pr, \'pending\', \'manual\', :no, :ab, :c, :u)'
                )->execute([
                    ':n' => $d['item_name'], ':cat' => $d['category'], ':q' => $d['quantity'],
                    ':un' => $d['unit'], ':pr' => $d['priority'], ':no' => $d['notes'],
                    ':ab' => $adminId, ':c' => $now, ':u' => $now,
                ]);
            } elseif ($entity === 'cleaning') {
                $pdo->prepare(
                    'INSERT INTO cleaning_tasks
                        (title, room, description, frequency_type, interval_days, next_due_at,
                         remind_days_before, is_active, created_by, created_at, updated_at)
                     VALUES
                        (:t, :r, :desc, :ft, :days, :due, 0, 1, :cb, :c, :u)'
                )->execute([
                    ':t' => $d['title'], ':r' => $d['room'], ':desc' => $d['description'],
                    ':ft' => $d['frequency_type'], ':days' => $d['interval_days'], ':due' => $d['next_due_at'],
                    ':cb' => $adminId, ':c' => $now, ':u' => $now,
                ]);
            } elseif ($entity === 'maintenance') {
                $pdo->prepare(
                    'INSERT INTO maintenance_items
                        (title, category, room, description, due_date, remind_days_before, is_recurring,
                         recurrence_unit, recurrence_value, status, vendor_contact, estimated_cost,
                         created_by, created_at, updated_at)
                     VALUES
                        (:t, :cat, :r, :desc, :due, :rem, :rec, :ru, :rv, \'pending\', :vc, :cost, :cb, :c, :u)'
                )->execute([
                    ':t' => $d['title'], ':cat' => $d['category'], ':r' => $d['room'], ':desc' => $d['description'],
                    ':due' => $d['due_date'], ':rem' => $d['remind_days_before'], ':rec' => $d['is_recurring'],
                    ':ru' => $d['recurrence_unit'], ':rv' => $d['recurrence_value'], ':vc' => $d['vendor_contact'],
                    ':cost' => $d['estimated_cost'], ':cb' => $adminId, ':c' => $now, ':u' => $now,
                ]);
            } elseif ($entity === 'garden') {
                $pdo->prepare(
                    'INSERT INTO garden_tasks
                        (title, zone_or_plant, activity_type, description, schedule_mode, interval_days,
                         active_seasons, next_due_at, remind_days_before, is_active, created_by, created_at, updated_at)
                     VALUES
                        (:t, :z, :at, :desc, :sm, :days, :sea, :due, 0, 1, :cb, :c, :u)'
                )->execute([
                    ':t' => $d['title'], ':z' => $d['zone_or_plant'], ':at' => $d['activity_type'],
                    ':desc' => $d['description'], ':sm' => $d['schedule_mode'], ':days' => $d['interval_days'],
                    ':sea' => $d['active_seasons'], ':due' => $d['next_due_at'], ':cb' => $adminId, ':c' => $now, ':u' => $now,
                ]);
            } elseif ($entity === 'lookups') {
                $pdo->prepare(
                    'INSERT INTO lookup_options
                        (domain, label, icon_or_color, sort_order, is_active, created_at, updated_at)
                     VALUES
                        (:dom, :lbl, :col, :so, 1, :c, :u)'
                )->execute([
                    ':dom' => $d['domain'], ':lbl' => $d['label'], ':col' => $d['icon_or_color'],
                    ':so' => $d['sort_order'], ':c' => $now, ':u' => $now,
                ]);
            }

            $inserted++;
        }

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        domo_json_error('Errore durante l\'importazione di massa: ' . $e->getMessage(), 500);
    }

    domo_json_ok([
        'entity' => $entity,
        'entity_label' => $def['label'],
        'inserted' => $inserted,
        'skipped_duplicates' => $dupCount,
        'skipped_errors' => $errCount,
        'generated_passwords' => $generatedPasswords,
        'message' => "Importati {$inserted} record in {$def['label']}"
            . ($dupCount > 0 ? " ({$dupCount} duplicati saltati)" : '')
            . ($errCount > 0 ? " ({$errCount} righe con errori saltate)" : '') . '.',
    ]);
}

domo_json_error('Metodo HTTP non consentito.', 405);
