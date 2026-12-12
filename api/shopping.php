<?php
declare(strict_types=1);

/**
 * Domo - Modulo B: API Lista della Spesa Condivisa.
 * Spunta rapida mobile, raggruppamento per reparto, tracciamento chi ha aggiunto/acquistato,
 * spostamento in dispensa e registrazione nello storico operativo.
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$pdo = domo_db();

/**
 * Sposta una singola voce acquistata in dispensa (creando o incrementando un lotto)
 * rispettando la priorita ubicazione:
 * 1. Scelta manuale esplicita ($locationOverride)
 * 2. Ubicazione predefinita del prodotto in Catalogo Privato (products.default_location)
 * 3. Mappatura Reparto Spesa -> Ubicazione Dispensa (lookup_options)
 * 4. Fallback sicuro "Dispensa cucina".
 *
 * @param array<string, mixed> $item
 * @param array<string, mixed> $actor
 * @return array{pantry_item_id: int, location: string, item_name: string, quantity: float, unit: string}
 */
function domo_move_shopping_item_to_pantry(
    PDO $pdo,
    array $item,
    array $actor,
    ?string $locationOverride = null,
    ?string $expiryDate = null
): array {
    $productId = !empty($item['product_id']) ? (int) $item['product_id'] : null;
    $prodDefaultLoc = null;
    $prodCategory = null;
    $prodIsFood = null;
    $minThreshold = 1.0;

    if ($productId !== null) {
        $pStmt = $pdo->prepare('SELECT default_location, default_min_threshold, category, is_food FROM products WHERE id = :id LIMIT 1');
        $pStmt->execute([':id' => $productId]);
        $prod = $pStmt->fetch();
        if ($prod) {
            if (!empty($prod['default_location'])) {
                $prodDefaultLoc = (string) $prod['default_location'];
            }
            if (!empty($prod['category'])) {
                $prodCategory = (string) $prod['category'];
            }
            if (isset($prod['is_food'])) {
                $prodIsFood = ((int) $prod['is_food']) === 1;
            }
            $minThreshold = (float) ($prod['default_min_threshold'] ?? 1.0);
        }
    }

    $effectiveCat = trim((string) ($item['category'] ?? '')) !== ''
        ? (string) $item['category']
        : ($prodCategory ?? '');

    $location = domo_resolve_pantry_location(
        $locationOverride,
        $prodDefaultLoc,
        $effectiveCat,
        $prodIsFood,
        $pdo
    );

    $now = domo_now();
    $qty = max(0.01, (float) ($item['quantity'] ?? 1));
    $unit = (string) ($item['unit'] ?? 'pz');
    $pantryItemId = !empty($item['pantry_item_id']) ? (int) $item['pantry_item_id'] : null;
    $cleanExpiry = ($expiryDate !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiryDate)) ? $expiryDate : null;

    // Se proviene da un lotto dispensa specifico e non stiamo specificando una nuova scadenza diversa, incrementa quel lotto
    if ($pantryItemId !== null && $cleanExpiry === null) {
        $chk = $pdo->prepare('SELECT id, quantity, location FROM pantry_items WHERE id = :id LIMIT 1');
        $chk->execute([':id' => $pantryItemId]);
        $existing = $chk->fetch();
        if ($existing) {
            $nextLoc = ($locationOverride !== null && trim($locationOverride) !== '')
                ? $location
                : ((string) ($existing['location'] ?: $location));
            $upd = $pdo->prepare(
                'UPDATE pantry_items SET quantity = :qty, location = :loc, updated_by = :uid, updated_at = :now WHERE id = :id'
            );
            $upd->execute([
                ':qty' => round(((float) $existing['quantity']) + $qty, 2),
                ':loc' => $nextLoc,
                ':uid' => (int) $actor['id'],
                ':now' => $now,
                ':id' => $pantryItemId,
            ]);
            $location = $nextLoc;
            $targetPantryId = $pantryItemId;
        } else {
            $pantryItemId = null;
        }
    }

    if ($pantryItemId === null || $cleanExpiry !== null) {
        $ins = $pdo->prepare(
            'INSERT INTO pantry_items
                (product_id, custom_name, location, quantity, unit, min_threshold, auto_reorder,
                 expiry_date, notes, updated_by, created_at, updated_at)
             VALUES
                (:product_id, :custom_name, :location, :quantity, :unit, :min_threshold, 1,
                 :expiry_date, :notes, :updated_by, :created_at, :updated_at)'
        );
        $ins->execute([
            ':product_id' => $productId,
            ':custom_name' => (string) $item['item_name'],
            ':location' => $location,
            ':quantity' => $qty,
            ':unit' => $unit,
            ':min_threshold' => $minThreshold,
            ':expiry_date' => $cleanExpiry,
            ':notes' => $item['notes'] ?? null,
            ':updated_by' => (int) $actor['id'],
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);
        $targetPantryId = (int) $pdo->lastInsertId();
    }

    $updShop = $pdo->prepare(
        "UPDATE shopping_items
         SET status = 'moved_to_pantry',
             pantry_item_id = :pid,
             purchased_by = COALESCE(purchased_by, :uid),
             purchased_at = COALESCE(purchased_at, :now1),
             updated_at = :now2
         WHERE id = :id"
    );
    $updShop->execute([
        ':pid' => $targetPantryId,
        ':uid' => (int) $actor['id'],
        ':now1' => $now,
        ':now2' => $now,
        ':id' => (int) $item['id'],
    ]);

    domo_log_history(
        'pantry',
        'restocked',
        $targetPantryId,
        'Caricato in dispensa: ' . $item['item_name'],
        domo_format_qty($qty) . ' ' . $unit . ' in ' . $location . ($cleanExpiry ? ' (scad. ' . domo_format_date($cleanExpiry) . ')' : ''),
        $actor
    );

    return [
        'pantry_item_id' => $targetPantryId,
        'location' => $location,
        'item_name' => (string) $item['item_name'],
        'quantity' => $qty,
        'unit' => $unit,
    ];
}

// ----------------------------------------------------------------------------
// GET: Elenco lista spesa (pending + purchased recenti)
// ----------------------------------------------------------------------------
if ($method === 'GET') {
    domo_require_permission('shopping', 'view', true);

    $stmt = $pdo->query(
        "SELECT s.*,
                COALESCE(ua.display_name, ua.username) AS added_by_name,
                COALESCE(up.display_name, up.username) AS purchased_by_name,
                p.ean AS product_ean,
                p.default_location AS product_default_location
         FROM shopping_items s
         LEFT JOIN users ua ON ua.id = s.added_by
         LEFT JOIN users up ON up.id = s.purchased_by
         LEFT JOIN products p ON p.id = s.product_id
         WHERE s.status IN ('pending', 'purchased')
         ORDER BY
            CASE s.status WHEN 'pending' THEN 0 ELSE 1 END,
            s.category ASC,
            CASE s.priority WHEN 'high' THEN 0 WHEN 'normal' THEN 1 ELSE 2 END,
            s.id DESC"
    );

    $rows = $stmt->fetchAll();
    $pending = [];
    $purchased = [];

    foreach ($rows as $row) {
        $row['resolved_location'] = domo_resolve_pantry_location(
            null,
            !empty($row['product_default_location']) ? (string) $row['product_default_location'] : null,
            (string) ($row['category'] ?? ''),
            null,
            $pdo
        );
        if ($row['status'] === 'pending') {
            $pending[] = $row;
        } else {
            $purchased[] = $row;
        }
    }

    domo_json_ok([
        'pending' => $pending,
        'purchased' => $purchased,
        'pantry_locations' => domo_lookup_labels('pantry_location', true),
    ]);
}

// ----------------------------------------------------------------------------
// POST: Aggiungi, spunta, modifica, sposta in dispensa, pulisci, elimina
// ----------------------------------------------------------------------------
if ($method === 'POST') {
    domo_require_csrf(true);
    $currentUser = domo_require_permission('shopping', 'operate', true);
    $data = domo_request_data();
    $action = (string) ($data['action'] ?? 'add');

    if ($action === 'add') {
        $productId = !empty($data['product_id']) ? (int) $data['product_id'] : null;
        $itemName = trim((string) ($data['item_name'] ?? ''));
        $category = trim((string) ($data['category'] ?? ''));
        $quantity = max(0.01, (float) str_replace(',', '.', (string) ($data['quantity'] ?? '1')));
        $unit = trim((string) ($data['unit'] ?? ''));
        $priority = (string) ($data['priority'] ?? 'normal');
        $sourceType = (string) ($data['source_type'] ?? 'manual');
        $notes = trim((string) ($data['notes'] ?? ''));

        if ($productId !== null) {
            $pStmt = $pdo->prepare('SELECT name, category, default_unit FROM products WHERE id = :id LIMIT 1');
            $pStmt->execute([':id' => $productId]);
            $prod = $pStmt->fetch();
            if ($prod) {
                if ($itemName === '') {
                    $itemName = (string) $prod['name'];
                }
                if ($category === '') {
                    $category = (string) $prod['category'];
                }
                if ($unit === '') {
                    $unit = (string) $prod['default_unit'];
                }
            }
        }

        if ($itemName === '') {
            domo_json_error('Inserisci il nome dell\'articolo da comprare.', 422);
        }
        if ($category === '') {
            $category = 'Altro';
        }
        if ($unit === '') {
            $unit = 'pz';
        }
        if (!in_array($priority, ['low', 'normal', 'high'], true)) {
            $priority = 'normal';
        }
        if (!in_array($sourceType, ['manual', 'auto_threshold', 'pet_supply', 'barcode'], true)) {
            $sourceType = 'manual';
        }

        $now = domo_now();
        $ins = $pdo->prepare(
            'INSERT INTO shopping_items
                (product_id, item_name, category, quantity, unit, priority, status, source_type, notes, added_by, created_at, updated_at)
             VALUES
                (:product_id, :item_name, :category, :quantity, :unit, :priority, :status, :source_type, :notes, :added_by, :created_at, :updated_at)'
        );
        $ins->execute([
            ':product_id' => $productId,
            ':item_name' => mb_substr($itemName, 0, 191),
            ':category' => mb_substr($category, 0, 80),
            ':quantity' => $quantity,
            ':unit' => mb_substr($unit, 0, 30),
            ':priority' => $priority,
            ':status' => 'pending',
            ':source_type' => $sourceType,
            ':notes' => $notes !== '' ? mb_substr($notes, 0, 255) : null,
            ':added_by' => (int) $currentUser['id'],
            ':created_at' => $now,
            ':updated_at' => $now,
        ]);

        domo_json_ok([
            'id' => (int) $pdo->lastInsertId(),
            'item_name' => mb_substr($itemName, 0, 191),
            'category' => mb_substr($category, 0, 80),
            'quantity' => $quantity,
            'unit' => mb_substr($unit, 0, 30),
        ]);
    }

    if ($action === 'toggle') {
        $id = (int) ($data['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT * FROM shopping_items WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $item = $stmt->fetch();
        if (!$item) {
            domo_json_error('Voce non trovata.', 404);
        }

        $now = domo_now();
        $newStatus = $item['status'] === 'pending' ? 'purchased' : 'pending';

        if ($newStatus === 'purchased') {
            $upd = $pdo->prepare(
                "UPDATE shopping_items
                 SET status = 'purchased', purchased_by = :uid, purchased_at = :now1, updated_at = :now2
                 WHERE id = :id"
            );
            $upd->execute([
                ':uid' => (int) $currentUser['id'],
                ':now1' => $now,
                ':now2' => $now,
                ':id' => $id,
            ]);

            domo_log_history(
                'shopping',
                'purchased',
                $id,
                'Acquistato: ' . $item['item_name'],
                domo_format_qty($item['quantity']) . ' ' . $item['unit'] . ' (' . $item['category'] . ')',
                $currentUser
            );
        } else {
            $upd = $pdo->prepare(
                "UPDATE shopping_items
                 SET status = 'pending', purchased_by = NULL, purchased_at = NULL, updated_at = :now
                 WHERE id = :id"
            );
            $upd->execute([':now' => $now, ':id' => $id]);
        }

        domo_json_ok(['status' => $newStatus]);
    }

    if ($action === 'update') {
        $id = (int) ($data['id'] ?? 0);
        $itemName = trim((string) ($data['item_name'] ?? ''));
        $category = trim((string) ($data['category'] ?? 'Altro')) ?: 'Altro';
        $quantity = max(0.01, (float) str_replace(',', '.', (string) ($data['quantity'] ?? '1')));
        $unit = trim((string) ($data['unit'] ?? 'pz')) ?: 'pz';
        $priority = (string) ($data['priority'] ?? 'normal');
        $notes = trim((string) ($data['notes'] ?? ''));

        if ($id <= 0 || $itemName === '') {
            domo_json_error('Dati articolo non validi.', 422);
        }
        if (!in_array($priority, ['low', 'normal', 'high'], true)) {
            $priority = 'normal';
        }

        $upd = $pdo->prepare(
            'UPDATE shopping_items
             SET item_name = :name, category = :category, quantity = :qty, unit = :unit,
                 priority = :priority, notes = :notes, updated_at = :now
             WHERE id = :id'
        );
        $upd->execute([
            ':name' => mb_substr($itemName, 0, 191),
            ':category' => mb_substr($category, 0, 80),
            ':qty' => $quantity,
            ':unit' => mb_substr($unit, 0, 30),
            ':priority' => $priority,
            ':notes' => $notes !== '' ? mb_substr($notes, 0, 255) : null,
            ':now' => domo_now(),
            ':id' => $id,
        ]);

        domo_json_ok(['updated' => true]);
    }

    if ($action === 'move_to_pantry') {
        if (!domo_can_operate('pantry', $currentUser)) {
            domo_json_error('Non hai il permesso di modificare la Dispensa.', 403);
        }

        $id = (int) ($data['id'] ?? 0);
        $location = !empty($data['location']) ? (string) $data['location'] : null;
        $expiry = !empty($data['expiry_date']) ? trim((string) $data['expiry_date']) : null;

        if ($id > 0) {
            $stmt = $pdo->prepare('SELECT * FROM shopping_items WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $id]);
            $item = $stmt->fetch();
            if (!$item) {
                domo_json_error('Voce non trovata.', 404);
            }
            $movedInfo = domo_move_shopping_item_to_pantry($pdo, $item, $currentUser, $location, $expiry);
            domo_json_ok([
                'moved' => 1,
                'pantry_item_id' => $movedInfo['pantry_item_id'],
                'location' => $movedInfo['location'],
                'moved_items' => [$movedInfo],
            ]);
        }

        // Spostamento in blocco di tutte le voci 'purchased'
        $items = $pdo->query("SELECT * FROM shopping_items WHERE status = 'purchased'")->fetchAll();
        $movedItems = [];
        foreach ($items as $item) {
            $movedItems[] = domo_move_shopping_item_to_pantry($pdo, $item, $currentUser, null, null);
        }

        domo_json_ok([
            'moved' => count($movedItems),
            'moved_items' => $movedItems,
        ]);
    }

    if ($action === 'clear_purchased') {
        $stmt = $pdo->exec("DELETE FROM shopping_items WHERE status = 'purchased'");
        domo_json_ok(['cleared' => (int) $stmt]);
    }

    if ($action === 'delete') {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            domo_json_error('ID non valido.', 422);
        }
        $stmt = $pdo->prepare('DELETE FROM shopping_items WHERE id = :id');
        $stmt->execute([':id' => $id]);
        domo_json_ok(['deleted' => true]);
    }

    domo_json_error('Azione non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
