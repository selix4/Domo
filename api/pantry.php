<?php
declare(strict_types=1);

/**
 * Domo - Modulo B: API Dispensa, Giacenze, Soglie Minime, Scadenze e Riordino Automatico.
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$pdo = domo_db();

/**
 * Se un articolo in dispensa scende sotto/uguale alla soglia minima (o arriva a 0)
 * e auto_reorder e attivo, aggiunge automaticamente una voce nella Lista della Spesa
 * evitando duplicati tra le voci ancora 'pending'.
 *
 * @param array<string, mixed> $pantryItem
 * @param array<string, mixed> $actor
 */
function domo_pantry_maybe_auto_reorder(PDO $pdo, array $pantryItem, array $actor, bool $force = false): bool
{
    $qty = (float) ($pantryItem['quantity'] ?? 0);
    $min = (float) ($pantryItem['min_threshold'] ?? 0);
    $autoReorder = (int) ($pantryItem['auto_reorder'] ?? 0) === 1;

    $shouldReorder = $force || ($autoReorder && ($qty <= 0 || ($min > 0 && $qty <= $min)));
    if (!$shouldReorder) {
        return false;
    }

    $productId = !empty($pantryItem['product_id']) ? (int) $pantryItem['product_id'] : null;
    $pantryId = (int) $pantryItem['id'];
    $name = trim((string) $pantryItem['custom_name']);

    // Controlla se esiste gia in lista spesa (pending)
    if ($productId !== null) {
        $chk = $pdo->prepare(
            "SELECT id FROM shopping_items
             WHERE status = 'pending' AND (product_id = :pid OR pantry_item_id = :pantry_id)
             LIMIT 1"
        );
        $chk->execute([':pid' => $productId, ':pantry_id' => $pantryId]);
    } else {
        $chk = $pdo->prepare(
            "SELECT id FROM shopping_items
             WHERE status = 'pending' AND (pantry_item_id = :pantry_id OR LOWER(item_name) = LOWER(:name))
             LIMIT 1"
        );
        $chk->execute([':pantry_id' => $pantryId, ':name' => $name]);
    }

    if ($chk->fetchColumn()) {
        return false;
    }

    // Recupera categoria dal catalogo prodotti se collegato
    $category = domo_lookup_default_label('shopping_category', 'Dispensa e Pasta');
    if ($productId !== null) {
        $catStmt = $pdo->prepare('SELECT category FROM products WHERE id = :id LIMIT 1');
        $catStmt->execute([':id' => $productId]);
        $foundCat = $catStmt->fetchColumn();
        if (is_string($foundCat) && $foundCat !== '') {
            $category = $foundCat;
        }
    } elseif (stripos((string) ($pantryItem['location'] ?? ''), 'ripost') !== false || stripos((string) ($pantryItem['location'] ?? ''), 'lavand') !== false) {
        $category = 'Detersivi e Pulizia';
    }

    $orderQty = $min > 0 ? max(1.0, ceil($min - $qty) ?: $min) : 1.0;
    $now = domo_now();

    $ins = $pdo->prepare(
        'INSERT INTO shopping_items
            (product_id, pantry_item_id, item_name, category, quantity, unit, priority,
             status, source_type, notes, added_by, created_at, updated_at)
         VALUES
            (:product_id, :pantry_item_id, :item_name, :category, :quantity, :unit, :priority,
             :status, :source_type, :notes, :added_by, :created_at, :updated_at)'
    );
    $ins->execute([
        ':product_id' => $productId,
        ':pantry_item_id' => $pantryId,
        ':item_name' => mb_substr($name, 0, 191),
        ':category' => mb_substr($category, 0, 80),
        ':quantity' => $orderQty,
        ':unit' => (string) ($pantryItem['unit'] ?? 'pz'),
        ':priority' => $qty <= 0 ? 'high' : 'normal',
        ':status' => 'pending',
        ':source_type' => 'auto_threshold',
        ':notes' => $qty <= 0 ? 'Scorta esaurita in dispensa' : 'Sotto soglia minima dispensa',
        ':added_by' => (int) $actor['id'],
        ':created_at' => $now,
        ':updated_at' => $now,
    ]);

    return true;
}

// ----------------------------------------------------------------------------
// GET: Elenco giacenze con filtri e riepilogo scadenze / soglie
// ----------------------------------------------------------------------------
if ($method === 'GET') {
    domo_require_permission('pantry', 'view', true);

    $location = trim((string) ($_GET['location'] ?? ''));
    $filter = trim((string) ($_GET['filter'] ?? 'all'));
    $q = trim((string) ($_GET['q'] ?? ''));

    $today = date('Y-m-d');
    $in7Days = date('Y-m-d', strtotime('+7 days'));

    $where = [];
    $params = [];

    if ($location !== '') {
        $where[] = 'pi.location = :location';
        $params[':location'] = $location;
    }

    if ($q !== '') {
        $where[] = '(pi.custom_name LIKE :q1 OR COALESCE(p.brand, \'\') LIKE :q2 OR COALESCE(p.ean, \'\') LIKE :q3)';
        $like = '%' . $q . '%';
        $params[':q1'] = $like;
        $params[':q2'] = $like;
        $params[':q3'] = $like;
    }

    if ($filter === 'expired') {
        $where[] = 'pi.quantity > 0 AND pi.expiry_date IS NOT NULL AND pi.expiry_date < :today';
        $params[':today'] = $today;
    } elseif ($filter === 'expiring') {
        $where[] = 'pi.quantity > 0 AND pi.expiry_date IS NOT NULL AND pi.expiry_date >= :today AND pi.expiry_date <= :in7';
        $params[':today'] = $today;
        $params[':in7'] = $in7Days;
    } elseif ($filter === 'low_stock') {
        $where[] = '(pi.quantity <= 0 OR (pi.min_threshold > 0 AND pi.quantity <= pi.min_threshold))';
    }

    $sql = 'SELECT pi.*, p.ean AS product_ean, p.brand AS product_brand, p.category AS product_category
            FROM pantry_items pi
            LEFT JOIN products p ON p.id = pi.product_id';
    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY CASE WHEN pi.expiry_date IS NULL THEN 1 ELSE 0 END, pi.expiry_date ASC, pi.custom_name ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $items = $stmt->fetchAll();

    // Contatori globali rapidi
    $stmtSummary = $pdo->prepare(
        'SELECT
            COUNT(*) AS total,
            SUM(CASE WHEN quantity > 0 AND expiry_date IS NOT NULL AND expiry_date < :t1 THEN 1 ELSE 0 END) AS expired_count,
            SUM(CASE WHEN quantity > 0 AND expiry_date IS NOT NULL AND expiry_date >= :t2 AND expiry_date <= :t3 THEN 1 ELSE 0 END) AS expiring_count,
            SUM(CASE WHEN quantity <= 0 OR (min_threshold > 0 AND quantity <= min_threshold) THEN 1 ELSE 0 END) AS low_stock_count
         FROM pantry_items'
    );
    $stmtSummary->execute([':t1' => $today, ':t2' => $today, ':t3' => $in7Days]);
    $summary = $stmtSummary->fetch() ?: [];

    domo_json_ok([
        'items' => $items,
        'summary' => [
            'total' => (int) ($summary['total'] ?? 0),
            'expired' => (int) ($summary['expired_count'] ?? 0),
            'expiring' => (int) ($summary['expiring_count'] ?? 0),
            'low_stock' => (int) ($summary['low_stock_count'] ?? 0),
        ],
    ]);
}

// ----------------------------------------------------------------------------
// POST: Salva, regola quantita, riordina, elimina
// ----------------------------------------------------------------------------
if ($method === 'POST') {
    domo_require_csrf(true);
    $currentUser = domo_require_permission('pantry', 'operate', true);
    $data = domo_request_data();
    $action = (string) ($data['action'] ?? 'save');

    if ($action === 'save') {
        $id = (int) ($data['id'] ?? 0);
        $productId = !empty($data['product_id']) ? (int) $data['product_id'] : null;
        $customName = trim((string) ($data['custom_name'] ?? ''));
        $location = trim((string) ($data['location'] ?? ''));
        $quantity = max(0.0, (float) str_replace(',', '.', (string) ($data['quantity'] ?? '1')));
        $unit = trim((string) ($data['unit'] ?? 'pz')) ?: 'pz';
        $minThreshold = max(0.0, (float) str_replace(',', '.', (string) ($data['min_threshold'] ?? '0')));
        $autoReorder = (int) ($data['auto_reorder'] ?? 1) === 1 ? 1 : 0;
        $expiryDate = trim((string) ($data['expiry_date'] ?? ''));
        $openedAt = trim((string) ($data['opened_at'] ?? ''));
        $notes = trim((string) ($data['notes'] ?? ''));

        $prodRow = null;
        if ($productId !== null) {
            $pStmt = $pdo->prepare('SELECT name, category, is_food, default_unit, default_location, default_min_threshold FROM products WHERE id = :id LIMIT 1');
            $pStmt->execute([':id' => $productId]);
            $prodRow = $pStmt->fetch() ?: null;
            if ($prodRow && $customName === '') {
                $customName = (string) $prodRow['name'];
            }
        }

        if ($customName === '') {
            domo_json_error('Inserisci il nome dell\'articolo in dispensa.', 422);
        }
        if ($location === '') {
            $location = domo_resolve_pantry_location(
                null,
                $prodRow && !empty($prodRow['default_location']) ? (string) $prodRow['default_location'] : null,
                $prodRow && !empty($prodRow['category']) ? (string) $prodRow['category'] : (string) ($data['category'] ?? ''),
                $prodRow && isset($prodRow['is_food']) ? ((int) $prodRow['is_food'] === 1) : null,
                $pdo
            );
        }
        $location = mb_substr($location, 0, 80);
        if ($expiryDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiryDate)) {
            domo_json_error('Formato data di scadenza non valido (atteso YYYY-MM-DD).', 422);
        }
        if ($openedAt !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $openedAt)) {
            $openedAt = '';
        }

        $now = domo_now();

        if ($id > 0) {
            $upd = $pdo->prepare(
                'UPDATE pantry_items
                 SET product_id = :product_id,
                     custom_name = :custom_name,
                     location = :location,
                     quantity = :quantity,
                     unit = :unit,
                     min_threshold = :min_threshold,
                     auto_reorder = :auto_reorder,
                     expiry_date = :expiry_date,
                     opened_at = :opened_at,
                     notes = :notes,
                     updated_by = :updated_by,
                     updated_at = :updated_at
                 WHERE id = :id'
            );
            $upd->execute([
                ':product_id' => $productId,
                ':custom_name' => mb_substr($customName, 0, 191),
                ':location' => $location,
                ':quantity' => $quantity,
                ':unit' => mb_substr($unit, 0, 30),
                ':min_threshold' => $minThreshold,
                ':auto_reorder' => $autoReorder,
                ':expiry_date' => $expiryDate !== '' ? $expiryDate : null,
                ':opened_at' => $openedAt !== '' ? $openedAt : null,
                ':notes' => $notes !== '' ? $notes : null,
                ':updated_by' => (int) $currentUser['id'],
                ':updated_at' => $now,
                ':id' => $id,
            ]);
            $itemId = $id;
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO pantry_items
                    (product_id, custom_name, location, quantity, unit, min_threshold, auto_reorder,
                     expiry_date, opened_at, notes, updated_by, created_at, updated_at)
                 VALUES
                    (:product_id, :custom_name, :location, :quantity, :unit, :min_threshold, :auto_reorder,
                     :expiry_date, :opened_at, :notes, :updated_by, :created_at, :updated_at)'
            );
            $ins->execute([
                ':product_id' => $productId,
                ':custom_name' => mb_substr($customName, 0, 191),
                ':location' => $location,
                ':quantity' => $quantity,
                ':unit' => mb_substr($unit, 0, 30),
                ':min_threshold' => $minThreshold,
                ':auto_reorder' => $autoReorder,
                ':expiry_date' => $expiryDate !== '' ? $expiryDate : null,
                ':opened_at' => $openedAt !== '' ? $openedAt : null,
                ':notes' => $notes !== '' ? $notes : null,
                ':updated_by' => (int) $currentUser['id'],
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
            $itemId = (int) $pdo->lastInsertId();
        }

        $rowStmt = $pdo->prepare('SELECT * FROM pantry_items WHERE id = :id LIMIT 1');
        $rowStmt->execute([':id' => $itemId]);
        $item = $rowStmt->fetch();

        $reordered = $item ? domo_pantry_maybe_auto_reorder($pdo, $item, $currentUser, false) : false;

        domo_json_ok([
            'item' => $item,
            'auto_reordered' => $reordered,
        ]);
    }

    if ($action === 'cashier_scan_add') {
        $productId = !empty($data['product_id']) ? (int) $data['product_id'] : null;
        $customName = trim((string) ($data['custom_name'] ?? ''));
        $manualLoc = trim((string) ($data['location'] ?? ''));
        $category = trim((string) ($data['category'] ?? ''));
        $qtyAdd = max(0.01, (float) str_replace(',', '.', (string) ($data['quantity'] ?? '1')));
        $unit = trim((string) ($data['unit'] ?? ''));
        $minThreshold = isset($data['min_threshold']) && $data['min_threshold'] !== ''
            ? max(0.0, (float) str_replace(',', '.', (string) $data['min_threshold']))
            : null;
        $isFoodParam = array_key_exists('is_food', $data) ? ((int) $data['is_food'] === 1) : null;

        $prodRow = null;
        if ($productId !== null) {
            $pStmt = $pdo->prepare('SELECT * FROM products WHERE id = :id LIMIT 1');
            $pStmt->execute([':id' => $productId]);
            $prodRow = $pStmt->fetch() ?: null;
            if ($prodRow) {
                if ($customName === '') {
                    $customName = (string) $prodRow['name'];
                }
                if ($category === '') {
                    $category = (string) ($prodRow['category'] ?? '');
                }
                if ($unit === '') {
                    $unit = (string) ($prodRow['default_unit'] ?? 'pz');
                }
                if ($minThreshold === null) {
                    $minThreshold = (float) ($prodRow['default_min_threshold'] ?? 1.0);
                }
                if ($isFoodParam === null && isset($prodRow['is_food'])) {
                    $isFoodParam = ((int) $prodRow['is_food']) === 1;
                }
            }
        }

        if ($customName === '') {
            domo_json_error('Nome articolo mancante per lo scarico in Dispensa.', 422);
        }
        if ($unit === '') {
            $unit = 'pz';
        }
        if ($minThreshold === null) {
            $minThreshold = 1.0;
        }

        $resolvedLoc = domo_resolve_pantry_location(
            $manualLoc !== '' ? $manualLoc : null,
            $prodRow && !empty($prodRow['default_location']) ? (string) $prodRow['default_location'] : null,
            $category,
            $isFoodParam,
            $pdo
        );

        $now = domo_now();
        $existing = null;
        if ($productId !== null) {
            $chk = $pdo->prepare(
                'SELECT * FROM pantry_items
                 WHERE product_id = :pid AND location = :loc AND expiry_date IS NULL
                 ORDER BY id DESC LIMIT 1'
            );
            $chk->execute([':pid' => $productId, ':loc' => $resolvedLoc]);
            $existing = $chk->fetch() ?: null;
        } else {
            $chk = $pdo->prepare(
                'SELECT * FROM pantry_items
                 WHERE LOWER(custom_name) = LOWER(:nm) AND location = :loc AND expiry_date IS NULL
                 ORDER BY id DESC LIMIT 1'
            );
            $chk->execute([':nm' => $customName, ':loc' => $resolvedLoc]);
            $existing = $chk->fetch() ?: null;
        }

        $merged = false;
        if ($existing) {
            $newQty = round(((float) $existing['quantity']) + $qtyAdd, 2);
            $pdo->prepare('UPDATE pantry_items SET quantity = :q, updated_by = :uid, updated_at = :now WHERE id = :id')
                ->execute([
                    ':q' => $newQty,
                    ':uid' => (int) $currentUser['id'],
                    ':now' => $now,
                    ':id' => (int) $existing['id'],
                ]);
            $itemId = (int) $existing['id'];
            $merged = true;
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO pantry_items
                    (product_id, custom_name, location, quantity, unit, min_threshold, auto_reorder,
                     expiry_date, opened_at, notes, updated_by, created_at, updated_at)
                 VALUES
                    (:product_id, :custom_name, :location, :quantity, :unit, :min_threshold, 1,
                     NULL, NULL, NULL, :updated_by, :created_at, :updated_at)'
            );
            $ins->execute([
                ':product_id' => $productId,
                ':custom_name' => mb_substr($customName, 0, 191),
                ':location' => $resolvedLoc,
                ':quantity' => $qtyAdd,
                ':unit' => mb_substr($unit, 0, 30),
                ':min_threshold' => $minThreshold,
                ':updated_by' => (int) $currentUser['id'],
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
            $itemId = (int) $pdo->lastInsertId();
            $newQty = $qtyAdd;
        }

        domo_log_history(
            'pantry',
            'restocked',
            $itemId,
            'Scarico scanner: ' . $customName,
            '+' . domo_format_qty($qtyAdd) . ' ' . $unit . ' in ' . $resolvedLoc,
            $currentUser
        );

        $rowStmt = $pdo->prepare('SELECT * FROM pantry_items WHERE id = :id LIMIT 1');
        $rowStmt->execute([':id' => $itemId]);
        $savedItem = $rowStmt->fetch();

        domo_json_ok([
            'item' => $savedItem,
            'pantry_item_id' => $itemId,
            'location' => $resolvedLoc,
            'merged' => $merged,
            'quantity_added' => $qtyAdd,
            'new_quantity' => $newQty,
        ]);
    }

    if ($action === 'change_location') {
        $id = (int) ($data['id'] ?? 0);
        $newLoc = trim((string) ($data['location'] ?? ''));
        if ($id <= 0 || $newLoc === '') {
            domo_json_error('Specifica un articolo e una nuova ubicazione validi.', 422);
        }
        $newLoc = mb_substr($newLoc, 0, 80);
        $chk = $pdo->prepare('SELECT id, custom_name, location FROM pantry_items WHERE id = :id LIMIT 1');
        $chk->execute([':id' => $id]);
        $row = $chk->fetch();
        if (!$row) {
            domo_json_error('Articolo dispensa non trovato.', 404);
        }
        $pdo->prepare('UPDATE pantry_items SET location = :loc, updated_by = :uid, updated_at = :now WHERE id = :id')
            ->execute([
                ':loc' => $newLoc,
                ':uid' => (int) $currentUser['id'],
                ':now' => domo_now(),
                ':id' => $id,
            ]);
        domo_json_ok([
            'updated' => true,
            'id' => $id,
            'location' => $newLoc,
            'message' => $row['custom_name'] . ' spostato in ' . $newLoc . '.',
        ]);
    }

    if ($action === 'adjust') {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            domo_json_error('Articolo dispensa non valido.', 422);
        }

        $stmt = $pdo->prepare('SELECT * FROM pantry_items WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $item = $stmt->fetch();
        if (!$item) {
            domo_json_error('Articolo non trovato.', 404);
        }

        $mode = (string) ($data['mode'] ?? 'delta');
        if ($mode === 'finish') {
            $newQty = 0.0;
        } else {
            $delta = (float) str_replace(',', '.', (string) ($data['delta'] ?? '0'));
            $newQty = max(0.0, round(((float) $item['quantity']) + $delta, 2));
        }

        $upd = $pdo->prepare(
            'UPDATE pantry_items SET quantity = :qty, updated_by = :uid, updated_at = :now WHERE id = :id'
        );
        $upd->execute([
            ':qty' => $newQty,
            ':uid' => (int) $currentUser['id'],
            ':now' => domo_now(),
            ':id' => $id,
        ]);

        $item['quantity'] = $newQty;
        $reordered = domo_pantry_maybe_auto_reorder($pdo, $item, $currentUser, $mode === 'finish' && (int) $item['auto_reorder'] === 1);

        domo_json_ok([
            'item' => $item,
            'auto_reordered' => $reordered,
        ]);
    }

    if ($action === 'cashier_scan_add') {
        $productId = !empty($data['product_id']) ? (int) $data['product_id'] : null;
        $customName = trim((string) ($data['custom_name'] ?? ''));
        $manualLoc = trim((string) ($data['location'] ?? ''));
        $category = trim((string) ($data['category'] ?? ''));
        $qtyAdd = max(0.01, (float) str_replace(',', '.', (string) ($data['quantity'] ?? '1')));
        $unit = trim((string) ($data['unit'] ?? ''));
        $minThreshold = isset($data['min_threshold']) && $data['min_threshold'] !== ''
            ? max(0.0, (float) str_replace(',', '.', (string) $data['min_threshold']))
            : null;
        $isFoodParam = array_key_exists('is_food', $data) ? ((int) $data['is_food'] === 1) : null;

        $prodRow = null;
        if ($productId !== null) {
            $pStmt = $pdo->prepare('SELECT * FROM products WHERE id = :id LIMIT 1');
            $pStmt->execute([':id' => $productId]);
            $prodRow = $pStmt->fetch() ?: null;
            if ($prodRow) {
                if ($customName === '') {
                    $customName = (string) $prodRow['name'];
                }
                if ($category === '') {
                    $category = (string) ($prodRow['category'] ?? '');
                }
                if ($unit === '') {
                    $unit = (string) ($prodRow['default_unit'] ?? 'pz');
                }
                if ($minThreshold === null) {
                    $minThreshold = (float) ($prodRow['default_min_threshold'] ?? 1.0);
                }
                if ($isFoodParam === null && isset($prodRow['is_food'])) {
                    $isFoodParam = ((int) $prodRow['is_food']) === 1;
                }
            }
        }

        if ($customName === '') {
            domo_json_error('Nome articolo mancante per lo scarico in Dispensa.', 422);
        }
        if ($unit === '') {
            $unit = 'pz';
        }
        if ($minThreshold === null) {
            $minThreshold = 1.0;
        }

        $resolvedLoc = domo_resolve_pantry_location(
            $manualLoc !== '' ? $manualLoc : null,
            $prodRow && !empty($prodRow['default_location']) ? (string) $prodRow['default_location'] : null,
            $category,
            $isFoodParam,
            $pdo
        );

        $now = domo_now();
        $existing = null;
        if ($productId !== null) {
            $chk = $pdo->prepare(
                'SELECT * FROM pantry_items
                 WHERE product_id = :pid AND location = :loc AND expiry_date IS NULL
                 ORDER BY id DESC LIMIT 1'
            );
            $chk->execute([':pid' => $productId, ':loc' => $resolvedLoc]);
            $existing = $chk->fetch() ?: null;
        } else {
            $chk = $pdo->prepare(
                'SELECT * FROM pantry_items
                 WHERE LOWER(custom_name) = LOWER(:nm) AND location = :loc AND expiry_date IS NULL
                 ORDER BY id DESC LIMIT 1'
            );
            $chk->execute([':nm' => $customName, ':loc' => $resolvedLoc]);
            $existing = $chk->fetch() ?: null;
        }

        $merged = false;
        if ($existing) {
            $newQty = round(((float) $existing['quantity']) + $qtyAdd, 2);
            $pdo->prepare('UPDATE pantry_items SET quantity = :q, updated_by = :uid, updated_at = :now WHERE id = :id')
                ->execute([
                    ':q' => $newQty,
                    ':uid' => (int) $currentUser['id'],
                    ':now' => $now,
                    ':id' => (int) $existing['id'],
                ]);
            $itemId = (int) $existing['id'];
            $merged = true;
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO pantry_items
                    (product_id, custom_name, location, quantity, unit, min_threshold, auto_reorder,
                     expiry_date, opened_at, notes, updated_by, created_at, updated_at)
                 VALUES
                    (:product_id, :custom_name, :location, :quantity, :unit, :min_threshold, 1,
                     NULL, NULL, NULL, :updated_by, :created_at, :updated_at)'
            );
            $ins->execute([
                ':product_id' => $productId,
                ':custom_name' => mb_substr($customName, 0, 191),
                ':location' => $resolvedLoc,
                ':quantity' => $qtyAdd,
                ':unit' => mb_substr($unit, 0, 30),
                ':min_threshold' => $minThreshold,
                ':updated_by' => (int) $currentUser['id'],
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
            $itemId = (int) $pdo->lastInsertId();
            $newQty = $qtyAdd;
        }

        domo_log_history(
            'pantry',
            'restocked',
            $itemId,
            'Scarico scanner: ' . $customName,
            '+' . domo_format_qty($qtyAdd) . ' ' . $unit . ' in ' . $resolvedLoc,
            $currentUser
        );

        $rowStmt = $pdo->prepare('SELECT * FROM pantry_items WHERE id = :id LIMIT 1');
        $rowStmt->execute([':id' => $itemId]);
        $savedItem = $rowStmt->fetch();

        domo_json_ok([
            'item' => $savedItem,
            'pantry_item_id' => $itemId,
            'location' => $resolvedLoc,
            'merged' => $merged,
            'quantity_added' => $qtyAdd,
            'new_quantity' => $newQty,
        ]);
    }

    if ($action === 'change_location') {
        $id = (int) ($data['id'] ?? 0);
        $newLoc = trim((string) ($data['location'] ?? ''));
        if ($id <= 0 || $newLoc === '') {
            domo_json_error('Specifica un articolo e una nuova ubicazione validi.', 422);
        }
        $newLoc = mb_substr($newLoc, 0, 80);
        $chk = $pdo->prepare('SELECT id, custom_name, location FROM pantry_items WHERE id = :id LIMIT 1');
        $chk->execute([':id' => $id]);
        $row = $chk->fetch();
        if (!$row) {
            domo_json_error('Articolo dispensa non trovato.', 404);
        }
        $pdo->prepare('UPDATE pantry_items SET location = :loc, updated_by = :uid, updated_at = :now WHERE id = :id')
            ->execute([
                ':loc' => $newLoc,
                ':uid' => (int) $currentUser['id'],
                ':now' => domo_now(),
                ':id' => $id,
            ]);
        domo_json_ok([
            'updated' => true,
            'id' => $id,
            'location' => $newLoc,
            'message' => $row['custom_name'] . ' spostato in ' . $newLoc . '.',
        ]);
    }

    if ($action === 'reorder') {
        $id = (int) ($data['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT * FROM pantry_items WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $item = $stmt->fetch();
        if (!$item) {
            domo_json_error('Articolo non trovato.', 404);
        }

        $added = domo_pantry_maybe_auto_reorder($pdo, $item, $currentUser, true);
        domo_json_ok([
            'added' => $added,
            'message' => $added
                ? 'Articolo aggiunto alla Lista della Spesa.'
                : 'Articolo gia presente nella Lista della Spesa.',
        ]);
    }

    if ($action === 'delete') {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            domo_json_error('ID articolo mancante.', 422);
        }
        $stmt = $pdo->prepare('DELETE FROM pantry_items WHERE id = :id');
        $stmt->execute([':id' => $id]);
        domo_json_ok(['deleted' => true]);
    }

    domo_json_error('Azione non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
