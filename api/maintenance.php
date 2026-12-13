<?php
declare(strict_types=1);

/**
 * Domo - Modulo D: API Manutenzioni Casa & Scadenze Amministrative, Veicoli e Garanzie.
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$pdo = domo_db();
domo_ensure_schedule_schema($pdo);
domo_ensure_deadlines_schema($pdo);

if ($method === 'GET') {
    domo_require_permission('maintenance', 'view', true);

    $status = trim((string) ($_GET['status'] ?? 'pending'));
    $kind = trim((string) ($_GET['item_kind'] ?? ''));
    $category = trim((string) ($_GET['category'] ?? ''));
    $room = trim((string) ($_GET['room'] ?? ''));
    $q = trim((string) ($_GET['q'] ?? ''));
    $inNoticeOnly = ($status === 'notice');

    $where = [];
    $params = [];

    if ($inNoticeOnly) {
        $where[] = "m.status = 'pending'";
    } elseif (in_array($status, ['pending', 'completed', 'cancelled'], true)) {
        $where[] = 'm.status = :status';
        $params[':status'] = $status;
    }
    if (in_array($kind, ['technical', 'admin'], true)) {
        $where[] = 'm.item_kind = :kind';
        $params[':kind'] = $kind;
    }
    if ($category !== '') {
        $where[] = 'm.category = :category';
        $params[':category'] = $category;
    }
    if ($room !== '') {
        $where[] = 'm.room = :room';
        $params[':room'] = $room;
    }
    if ($q !== '') {
        $like = '%' . $q . '%';
        $where[] = "(m.title LIKE :q1 OR m.category LIKE :q2 OR COALESCE(m.reference_code, '') LIKE :q3 OR COALESCE(m.vendor_contact, '') LIKE :q4 OR COALESCE(m.description, '') LIKE :q5)";
        $params[':q1'] = $like;
        $params[':q2'] = $like;
        $params[':q3'] = $like;
        $params[':q4'] = $like;
        $params[':q5'] = $like;
    }

    $sql = 'SELECT m.*,
                   COALESCE(ua.display_name, ua.username) AS assigned_name,
                   COALESCE(ul.display_name, ul.username) AS last_completed_by_name
            FROM maintenance_items m
            LEFT JOIN users ua ON ua.id = m.assigned_user_id
            LEFT JOIN users ul ON ul.id = m.last_completed_by';
    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= " ORDER BY CASE m.status WHEN 'pending' THEN 0 WHEN 'completed' THEN 1 ELSE 2 END,
                       m.due_date ASC,
                       CASE WHEN m.due_time IS NULL OR m.due_time = '' THEN 1 ELSE 0 END ASC,
                       m.due_time ASC";

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $items = $stmt->fetchAll();

    // Conteggio allegati protetti per scadenza/manutenzione
    $attCounts = [];
    try {
        $aRows = $pdo->query(
            "SELECT entity_id, COUNT(*) AS cnt FROM attachments WHERE entity_type = 'maintenance' GROUP BY entity_id"
        )->fetchAll();
        foreach ($aRows as $ar) {
            $attCounts[(int) $ar['entity_id']] = (int) $ar['cnt'];
        }
    } catch (Throwable $e) {
    }

    $today = date('Y-m-d');
    $todayTs = strtotime($today) ?: time();
    $timeStats = domo_get_task_time_stats($pdo, 'maintenance');

    $filtered = [];
    foreach ($items as $it) {
        $tid = (int) $it['id'];
        $dueDate = (string) ($it['due_date'] ?? $today);
        $dueTs = strtotime($dueDate) ?: $todayTs;
        $daysLeft = (int) round(($dueTs - $todayTs) / 86400);
        $remind = max(0, (int) ($it['remind_days_before'] ?? 14));
        $isPending = ((string) ($it['status'] ?? 'pending')) === 'pending';
        $isInNotice = $isPending && ($daysLeft <= $remind);

        if ($inNoticeOnly && !$isInNotice) {
            continue;
        }

        $it['item_kind'] = domo_normalize_deadline_kind((string) ($it['item_kind'] ?? ''), (string) ($it['category'] ?? ''));
        $it['due_time'] = domo_normalize_time($it['due_time'] !== null ? (string) $it['due_time'] : null);
        $it['time_stats'] = $timeStats[$tid] ?? null;
        $it['attachments_count'] = $attCounts[$tid] ?? 0;
        $it['days_until_due'] = $daysLeft;
        $it['is_in_notice_window'] = $isInNotice;
        $filtered[] = $it;
    }

    // Conteggi sintetici per tab tipologia e badge "In preavviso"
    $summary = [
        'all_pending' => 0,
        'technical_pending' => 0,
        'admin_pending' => 0,
        'in_notice_window' => 0,
        'overdue' => 0,
    ];
    try {
        $allPend = $pdo->query("SELECT item_kind, category, due_date, remind_days_before FROM maintenance_items WHERE status = 'pending'")->fetchAll();
        foreach ($allPend as $p) {
            $summary['all_pending']++;
            $pk = domo_normalize_deadline_kind((string) ($p['item_kind'] ?? ''), (string) ($p['category'] ?? ''));
            if ($pk === 'admin') {
                $summary['admin_pending']++;
            } else {
                $summary['technical_pending']++;
            }
            $dTs = strtotime((string) ($p['due_date'] ?? $today)) ?: $todayTs;
            $dLeft = (int) round(($dTs - $todayTs) / 86400);
            $rem = max(0, (int) ($p['remind_days_before'] ?? 14));
            if ($dLeft < 0) {
                $summary['overdue']++;
            }
            if ($dLeft <= $rem) {
                $summary['in_notice_window']++;
            }
        }
    } catch (Throwable $e) {
    }

    domo_json_ok([
        'items' => $filtered,
        'summary' => $summary,
    ]);
}

if ($method === 'POST') {
    domo_require_csrf(true);
    $currentUser = domo_require_permission('maintenance', 'operate', true);
    $data = domo_request_data();
    $action = (string) ($data['action'] ?? 'save');

    if ($action === 'save') {
        $id = (int) ($data['id'] ?? 0);
        $title = trim((string) ($data['title'] ?? ''));
        $category = trim((string) ($data['category'] ?? 'Impianti e Caldaia')) ?: 'Impianti e Caldaia';
        $itemKind = domo_normalize_deadline_kind((string) ($data['item_kind'] ?? ''), $category);
        $room = trim((string) ($data['room'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));
        $dueDate = trim((string) ($data['due_date'] ?? date('Y-m-d')));
        $rawDueTime = trim((string) ($data['due_time'] ?? ''));
        $dueTime = domo_normalize_time($rawDueTime);
        $remindDays = max(0, min(365, (int) ($data['remind_days_before'] ?? ($itemKind === 'admin' ? 30 : 14))));
        $isRecurring = (int) ($data['is_recurring'] ?? 0) === 1 ? 1 : 0;
        $recurrenceUnit = (string) ($data['recurrence_unit'] ?? 'none');
        $recurrenceValue = max(0, (int) ($data['recurrence_value'] ?? 0));
        $status = (string) ($data['status'] ?? 'pending');
        $assignedUserId = !empty($data['assigned_user_id']) ? (int) $data['assigned_user_id'] : null;
        $vendor = trim((string) ($data['vendor_contact'] ?? ''));
        $referenceCode = trim((string) ($data['reference_code'] ?? ''));
        $costRaw = trim((string) ($data['estimated_cost'] ?? ''));
        $estimatedCost = $costRaw !== '' ? max(0.0, (float) str_replace(',', '.', $costRaw)) : null;

        if ($title === '') {
            domo_json_error('Il titolo della manutenzione/scadenza e obbligatorio.', 422);
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate)) {
            domo_json_error('Data scadenza non valida.', 422);
        }
        if ($rawDueTime !== '' && $dueTime === null) {
            domo_json_error('Orario non valido (usa formato HH:MM).', 422);
        }
        if (!in_array($recurrenceUnit, ['none', 'days', 'months', 'years'], true)) {
            $recurrenceUnit = 'none';
        }
        if ($isRecurring === 0 || $recurrenceUnit === 'none' || $recurrenceValue <= 0) {
            $isRecurring = 0;
            $recurrenceUnit = 'none';
            $recurrenceValue = 0;
        }
        if (!in_array($status, ['pending', 'completed', 'cancelled'], true)) {
            $status = 'pending';
        }

        $now = domo_now();
        domo_ensure_recurrence_schema($pdo);
        $recEnd = domo_parse_recurrence_end($data);

        if ($id > 0) {
            $upd = $pdo->prepare(
                'UPDATE maintenance_items
                 SET title = :title,
                     category = :category,
                     item_kind = :item_kind,
                     room = :room,
                     description = :description,
                     due_date = :due_date,
                     due_time = :due_time,
                     remind_days_before = :remind,
                     is_recurring = :is_rec,
                     recurrence_unit = :rec_unit,
                     recurrence_value = :rec_val,
                     recurrence_end_mode = :rec_end_mode,
                     end_after_count = :end_after_count,
                     end_until_date = :end_until_date,
                     status = :status,
                     assigned_user_id = :assigned,
                     vendor_contact = :vendor,
                     reference_code = :ref_code,
                     estimated_cost = :cost,
                     updated_at = :now
                 WHERE id = :id'
            );
            $upd->execute([
                ':title' => mb_substr($title, 0, 191),
                ':category' => mb_substr($category, 0, 80),
                ':item_kind' => $itemKind,
                ':room' => $room !== '' ? mb_substr($room, 0, 80) : null,
                ':description' => $description !== '' ? $description : null,
                ':due_date' => $dueDate,
                ':due_time' => $dueTime,
                ':remind' => $remindDays,
                ':is_rec' => $isRecurring,
                ':rec_unit' => $recurrenceUnit,
                ':rec_val' => $recurrenceValue,
                ':rec_end_mode' => $recEnd['mode'],
                ':end_after_count' => $recEnd['after_count'],
                ':end_until_date' => $recEnd['until_date'],
                ':status' => $status,
                ':assigned' => $assignedUserId,
                ':vendor' => $vendor !== '' ? mb_substr($vendor, 0, 191) : null,
                ':ref_code' => $referenceCode !== '' ? mb_substr($referenceCode, 0, 120) : null,
                ':cost' => $estimatedCost,
                ':now' => $now,
                ':id' => $id,
            ]);
            domo_recurrence_rebuild_pending_for_series($pdo, 'maintenance', $id, false);
            domo_json_ok(['id' => $id]);
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO maintenance_items
                    (title, category, item_kind, room, description, due_date, due_time, remind_days_before, is_recurring,
                     recurrence_unit, recurrence_value, recurrence_end_mode, end_after_count, end_until_date,
                     status, assigned_user_id, vendor_contact, reference_code,
                     estimated_cost, created_by, created_at, updated_at)
                 VALUES
                    (:title, :category, :item_kind, :room, :description, :due_date, :due_time, :remind, :is_rec,
                     :rec_unit, :rec_val, :rec_end_mode, :end_after_count, :end_until_date,
                     :status, :assigned, :vendor, :ref_code,
                     :cost, :created_by, :created_at, :updated_at)'
            );
            $ins->execute([
                ':title' => mb_substr($title, 0, 191),
                ':category' => mb_substr($category, 0, 80),
                ':item_kind' => $itemKind,
                ':room' => $room !== '' ? mb_substr($room, 0, 80) : null,
                ':description' => $description !== '' ? $description : null,
                ':due_date' => $dueDate,
                ':due_time' => $dueTime,
                ':remind' => $remindDays,
                ':is_rec' => $isRecurring,
                ':rec_unit' => $recurrenceUnit,
                ':rec_val' => $recurrenceValue,
                ':rec_end_mode' => $recEnd['mode'],
                ':end_after_count' => $recEnd['after_count'],
                ':end_until_date' => $recEnd['until_date'],
                ':status' => $status,
                ':assigned' => $assignedUserId,
                ':vendor' => $vendor !== '' ? mb_substr($vendor, 0, 191) : null,
                ':ref_code' => $referenceCode !== '' ? mb_substr($referenceCode, 0, 120) : null,
                ':cost' => $estimatedCost,
                ':created_by' => (int) $currentUser['id'],
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
            $newId = (int) $pdo->lastInsertId();
            domo_recurrence_rebuild_pending_for_series($pdo, 'maintenance', $newId, true);
            domo_json_ok(['id' => $newId]);
        }
    }

    if ($action === 'complete') {
        $id = (int) ($data['id'] ?? 0);
        $notes = trim((string) ($data['notes'] ?? ''));

        $stmt = $pdo->prepare('SELECT * FROM maintenance_items WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $item = $stmt->fetch();
        if (!$item) {
            domo_json_error('Scadenza/manutenzione non trovata.', 404);
        }

        $now = domo_now();
        $today = date('Y-m-d');
        $itemKind = domo_normalize_deadline_kind((string) ($item['item_kind'] ?? ''), (string) ($item['category'] ?? ''));
        $isRecurring = (int) $item['is_recurring'] === 1
            && (string) $item['recurrence_unit'] !== 'none'
            && (int) $item['recurrence_value'] > 0;

        $rescheduled = false;
        if ($isRecurring) {
            // Per scadenze amministrative/veicoli (bollo, assicurazione, revisione), se rinnovate in anticipo o entro 60 gg,
            // conserva la cadenza esatta rispetto alla data di scadenza originale.
            $origDue = (string) ($item['due_date'] ?? $today);
            $baseDate = ($itemKind === 'admin' && $origDue >= date('Y-m-d', strtotime('-60 days')))
                ? $origDue
                : $today;

            $nextDue = domo_compute_next_recurrence(
                $baseDate,
                (string) $item['recurrence_unit'],
                (int) $item['recurrence_value'],
                true
            );

            $endMode = (string) ($item['recurrence_end_mode'] ?? 'never');
            $endUntil = trim((string) ($item['end_until_date'] ?? ''));
            if ($endMode === 'until_date' && $endUntil !== '' && $nextDue > $endUntil) {
                $newStatus = 'completed';
                $nextDue = $origDue;
                $rescheduled = false;
            } else {
                $newStatus = 'pending';
                $rescheduled = true;
            }
        } else {
            $nextDue = (string) $item['due_date'];
            $newStatus = 'completed';
        }

        $upd = $pdo->prepare(
            'UPDATE maintenance_items
             SET status = :status,
                 due_date = :due_date,
                 last_completed_at = :done_at,
                 last_completed_by = :done_by,
                 updated_at = :now
             WHERE id = :id'
        );
        $upd->execute([
            ':status' => $newStatus,
            ':due_date' => $nextDue,
            ':done_at' => $now,
            ':done_by' => (int) $currentUser['id'],
            ':now' => $now,
            ':id' => $id,
        ]);

        domo_ensure_recurrence_schema($pdo);
        domo_recurrence_rebuild_pending_for_series($pdo, 'maintenance', $id, false);

        $durMinRaw = $data['duration_minutes'] ?? null;
        $durSecRaw = $data['duration_seconds'] ?? null;
        $durSec = null;
        if ($durSecRaw !== null && (int) $durSecRaw > 0) {
            $durSec = (int) $durSecRaw;
        } elseif ($durMinRaw !== null && (int) $durMinRaw > 0) {
            $durSec = (int) $durMinRaw * 60;
        }

        $detailsParts = ['Categoria: ' . $item['category']];
        if (!empty($item['reference_code'])) {
            $detailsParts[] = 'Rif.: ' . $item['reference_code'];
        }
        if ($item['estimated_cost'] !== null && (float) $item['estimated_cost'] > 0) {
            $detailsParts[] = 'Importo: € ' . number_format((float) $item['estimated_cost'], 2, ',', '.');
        }
        if ($durSec !== null) {
            $detailsParts[] = 'Durata: ' . max(1, (int) round($durSec / 60)) . ' min';
        }
        if ($rescheduled) {
            $detailsParts[] = 'Prossima scadenza: ' . domo_format_date($nextDue);
        }
        if ($notes !== '') {
            $detailsParts[] = 'Note: ' . $notes;
        }

        $actionPrefix = $itemKind === 'admin' ? 'Scadenza completata/rinnovata: ' : 'Manutenzione eseguita: ';
        domo_log_history(
            'maintenance',
            'completed',
            $id,
            $actionPrefix . $item['title'],
            implode(' · ', $detailsParts),
            $currentUser,
            $durSec,
            (string) ($item['room'] ?: $item['category'])
        );
        domo_clear_active_timer_for_task($pdo, (int) $currentUser['id'], 'maintenance', $id);

        domo_json_ok([
            'status' => $newStatus,
            'due_date' => $nextDue,
            'recurring_rescheduled' => $rescheduled,
        ]);
    }

    if ($action === 'delete') {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            domo_json_error('ID non valido.', 422);
        }
        $pdo->prepare("DELETE FROM task_occurrences WHERE domain = 'maintenance' AND series_id = :id")->execute([':id' => $id]);
        $stmt = $pdo->prepare('DELETE FROM maintenance_items WHERE id = :id');
        $stmt->execute([':id' => $id]);
        domo_json_ok(['deleted' => true]);
    }

    domo_json_error('Azione non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
