<?php
declare(strict_types=1);

/**
 * Domo - Modulo C: API Pulizie e Turni Ricorrenti.
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$pdo = domo_db();
domo_ensure_schedule_schema($pdo);
domo_ensure_timer_schema($pdo);

if ($method === 'GET') {
    domo_require_permission('cleaning', 'view', true);

    $room = trim((string) ($_GET['room'] ?? ''));
    $taskType = trim((string) ($_GET['task_type'] ?? ''));
    $scope = trim((string) ($_GET['scope'] ?? 'all'));
    $assigned = (int) ($_GET['assigned_user_id'] ?? 0);
    $filter = trim((string) ($_GET['filter'] ?? 'all'));
    $includeInactive = (int) ($_GET['include_inactive'] ?? 0) === 1;

    $today = date('Y-m-d');
    $in7Days = date('Y-m-d', strtotime('+7 days'));

    $where = [];
    $params = [];

    if (!$includeInactive) {
        $where[] = 'c.is_active = 1';
    }
    if ($room !== '') {
        $where[] = 'c.room = :room';
        $params[':room'] = $room;
    }
    if ($taskType !== '') {
        $where[] = 'c.task_type = :task_type';
        $params[':task_type'] = $taskType;
    } elseif ($scope === 'rooms') {
        $where[] = "LOWER(COALESCE(c.task_type, 'Pulizia stanza')) = 'pulizia stanza'";
    } elseif ($scope === 'chores') {
        $where[] = "LOWER(COALESCE(c.task_type, 'Pulizia stanza')) <> 'pulizia stanza'";
    }
    if ($assigned > 0) {
        $where[] = 'c.assigned_user_id = :assigned';
        $params[':assigned'] = $assigned;
    }
    if ($filter === 'due_today') {
        $where[] = 'c.next_due_at <= :today';
        $params[':today'] = $today;
    } elseif ($filter === 'next_7') {
        $where[] = 'c.next_due_at <= :in7';
        $params[':in7'] = $in7Days;
    }

    $sql = 'SELECT c.*,
                   COALESCE(ua.display_name, ua.username) AS assigned_name,
                   COALESCE(ul.display_name, ul.username) AS last_completed_by_name
            FROM cleaning_tasks c
            LEFT JOIN users ua ON ua.id = c.assigned_user_id
            LEFT JOIN users ul ON ul.id = c.last_completed_by';
    if (!empty($where)) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY c.next_due_at ASC, CASE WHEN c.due_time IS NULL OR c.due_time = \'\' THEN 1 ELSE 0 END ASC, c.due_time ASC, c.title ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $items = $stmt->fetchAll();

    $timeStats = domo_get_task_time_stats($pdo, 'cleaning');
    foreach ($items as &$it) {
        $tid = (int) $it['id'];
        $it['task_type'] = trim((string) ($it['task_type'] ?? '')) ?: 'Pulizia stanza';
        $it['room'] = trim((string) ($it['room'] ?? ''));
        $it['due_time'] = domo_normalize_time($it['due_time'] !== null ? (string) $it['due_time'] : null);
        $it['estimated_minutes'] = isset($it['estimated_minutes']) && (int) $it['estimated_minutes'] > 0
            ? (int) $it['estimated_minutes']
            : null;
        $it['auto_estimate_from_timer'] = isset($it['auto_estimate_from_timer'])
            ? ((int) $it['auto_estimate_from_timer'] === 1 ? 1 : 0)
            : 1;
        $it['is_recurring'] = true;
        $it['time_stats'] = $timeStats[$tid] ?? null;
    }
    unset($it);

    domo_json_ok([
        'items' => $items,
        'cleaning_stats' => domo_get_cleaning_stats_summary($pdo),
    ]);
}

if ($method === 'POST') {
    domo_require_csrf(true);
    $currentUser = domo_require_permission('cleaning', 'operate', true);
    $data = domo_request_data();
    $action = (string) ($data['action'] ?? 'save');

    if ($action === 'save') {
        $id = (int) ($data['id'] ?? 0);
        $title = trim((string) ($data['title'] ?? ''));
        $taskType = trim((string) ($data['task_type'] ?? '')) ?: 'Pulizia stanza';
        $room = trim((string) ($data['room'] ?? ''));
        $description = trim((string) ($data['description'] ?? ''));
        $frequencyType = (string) ($data['frequency_type'] ?? 'weekly');
        $intervalDays = max(1, (int) ($data['interval_days'] ?? 7));
        $assignedUserId = !empty($data['assigned_user_id']) ? (int) $data['assigned_user_id'] : null;
        $nextDueAt = trim((string) ($data['next_due_at'] ?? date('Y-m-d')));
        $rawDueTime = trim((string) ($data['due_time'] ?? ''));
        $dueTime = domo_normalize_time($rawDueTime);
        $remindDays = max(0, min(30, (int) ($data['remind_days_before'] ?? 0)));
        $rawEstMin = isset($data['estimated_minutes']) ? trim((string) $data['estimated_minutes']) : '';
        $estimatedMinutes = null;
        if ($rawEstMin !== '') {
            if (!is_numeric($rawEstMin) || (int) round((float) $rawEstMin) < 1 || (int) round((float) $rawEstMin) > 360) {
                domo_json_error('La durata stimata deve essere compresa tra 1 e 360 minuti.', 422);
            }
            $estimatedMinutes = max(1, min(360, (int) round((float) $rawEstMin)));
        }
        $autoEstimate = array_key_exists('auto_estimate_from_timer', $data)
            ? ((int) $data['auto_estimate_from_timer'] === 1 ? 1 : 0)
            : 1;
        $isActive = (int) ($data['is_active'] ?? 1) === 1 ? 1 : 0;

        if ($title === '') {
            domo_json_error('Il titolo dell\'attivita domestica e obbligatorio.', 422);
        }
        if ($rawDueTime !== '' && $dueTime === null) {
            domo_json_error('Orario non valido (usa il formato HH:MM, es. 09:30).', 422);
        }
        if (!in_array($frequencyType, ['daily', 'weekly', 'monthly', 'seasonal', 'custom_days'], true)) {
            $frequencyType = 'weekly';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $nextDueAt)) {
            $nextDueAt = date('Y-m-d');
        }

        // Normalizza interval_days per i preset standard
        $effectiveDays = match ($frequencyType) {
            'daily' => 1,
            'weekly' => 7,
            'monthly' => 30,
            'seasonal' => 90,
            default => $intervalDays,
        };

        $now = domo_now();
        domo_ensure_recurrence_schema($pdo);
        $recEnd = domo_parse_recurrence_end($data);

        if ($id > 0) {
            $upd = $pdo->prepare(
                'UPDATE cleaning_tasks
                 SET title = :title,
                     task_type = :task_type,
                     room = :room,
                     description = :description,
                     frequency_type = :freq,
                     interval_days = :days,
                     assigned_user_id = :assigned,
                     next_due_at = :next_due,
                     due_time = :due_time,
                     remind_days_before = :remind,
                     estimated_minutes = :est_min,
                     auto_estimate_from_timer = :auto_est,
                     recurrence_end_mode = :rec_end_mode,
                     end_after_count = :end_after_count,
                     end_until_date = :end_until_date,
                     is_active = :active,
                     updated_at = :now
                 WHERE id = :id'
            );
            $upd->execute([
                ':title' => mb_substr($title, 0, 191),
                ':task_type' => mb_substr($taskType, 0, 80),
                ':room' => $room !== '' ? mb_substr($room, 0, 80) : '',
                ':description' => $description !== '' ? $description : null,
                ':freq' => $frequencyType,
                ':days' => $effectiveDays,
                ':assigned' => $assignedUserId,
                ':next_due' => $nextDueAt,
                ':due_time' => $dueTime,
                ':remind' => $remindDays,
                ':est_min' => $estimatedMinutes,
                ':auto_est' => $autoEstimate,
                ':rec_end_mode' => $recEnd['mode'],
                ':end_after_count' => $recEnd['after_count'],
                ':end_until_date' => $recEnd['until_date'],
                ':active' => $isActive,
                ':now' => $now,
                ':id' => $id,
            ]);
            domo_recurrence_rebuild_pending_for_series($pdo, 'cleaning', $id, false);
            domo_json_ok(['id' => $id]);
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO cleaning_tasks
                    (title, task_type, room, description, frequency_type, interval_days, assigned_user_id,
                     next_due_at, due_time, remind_days_before, estimated_minutes, auto_estimate_from_timer,
                     recurrence_end_mode, end_after_count, end_until_date,
                     is_active, created_by, created_at, updated_at)
                 VALUES
                    (:title, :task_type, :room, :description, :freq, :days, :assigned,
                     :next_due, :due_time, :remind, :est_min, :auto_est,
                     :rec_end_mode, :end_after_count, :end_until_date,
                     :active, :created_by, :created_at, :updated_at)'
            );
            $ins->execute([
                ':title' => mb_substr($title, 0, 191),
                ':task_type' => mb_substr($taskType, 0, 80),
                ':room' => $room !== '' ? mb_substr($room, 0, 80) : '',
                ':description' => $description !== '' ? $description : null,
                ':freq' => $frequencyType,
                ':days' => $effectiveDays,
                ':assigned' => $assignedUserId,
                ':next_due' => $nextDueAt,
                ':due_time' => $dueTime,
                ':remind' => $remindDays,
                ':est_min' => $estimatedMinutes,
                ':auto_est' => $autoEstimate,
                ':rec_end_mode' => $recEnd['mode'],
                ':end_after_count' => $recEnd['after_count'],
                ':end_until_date' => $recEnd['until_date'],
                ':active' => $isActive,
                ':created_by' => (int) $currentUser['id'],
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
            $newId = (int) $pdo->lastInsertId();
            domo_recurrence_rebuild_pending_for_series($pdo, 'cleaning', $newId, true);
            domo_json_ok(['id' => $newId]);
        }
    }

    if ($action === 'complete') {
        $id = (int) ($data['id'] ?? 0);
        $notes = trim((string) ($data['notes'] ?? ''));

        $stmt = $pdo->prepare('SELECT * FROM cleaning_tasks WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $task = $stmt->fetch();
        if (!$task) {
            domo_json_error('Attivita di pulizia non trovata.', 404);
        }

        $today = date('Y-m-d');
        $now = domo_now();
        $nextDue = domo_compute_next_due_date(
            $today,
            (string) $task['frequency_type'],
            (int) $task['interval_days']
        );

        $upd = $pdo->prepare(
            'UPDATE cleaning_tasks
             SET last_completed_at = :done_at,
                 last_completed_by = :done_by,
                 next_due_at = :next_due,
                 updated_at = :now
             WHERE id = :id'
        );
        $upd->execute([
            ':done_at' => $now,
            ':done_by' => (int) $currentUser['id'],
            ':next_due' => $nextDue,
            ':now' => $now,
            ':id' => $id,
        ]);

        $durMinRaw = $data['duration_minutes'] ?? null;
        $durSecRaw = $data['duration_seconds'] ?? null;
        $durSec = null;
        if ($durSecRaw !== null && (int) $durSecRaw > 0) {
            $durSec = (int) $durSecRaw;
        } elseif ($durMinRaw !== null && (int) $durMinRaw > 0) {
            $durSec = (int) $durMinRaw * 60;
        }

        $tType = trim((string) ($task['task_type'] ?? '')) ?: 'Pulizia stanza';
        $tRoom = trim((string) ($task['room'] ?? ''));
        $tTime = domo_normalize_time($task['due_time'] !== null ? (string) $task['due_time'] : null);

        $detailParts = [];
        $detailParts[] = 'Tipo: ' . $tType;
        if ($tRoom !== '') {
            $detailParts[] = 'Stanza: ' . $tRoom;
        }
        $detailParts[] = 'Prossima scadenza: ' . domo_format_date($nextDue) . ($tTime ? ' alle ' . $tTime : '');
        if ($durSec !== null) {
            $detailParts[] = 'Durata: ' . max(1, (int) round($durSec / 60)) . ' min';
        }
        if ($notes !== '') {
            $detailParts[] = 'Note: ' . $notes;
        }
        $details = implode(' · ', $detailParts);

        domo_log_history(
            'cleaning',
            'completed',
            $id,
            ($tType === 'Pulizia stanza' ? 'Pulizia svolta: ' : $tType . ': ') . $task['title'],
            $details,
            $currentUser,
            $durSec,
            $tRoom !== '' ? $tRoom : $tType
        );
        domo_clear_active_timer_for_task($pdo, (int) $currentUser['id'], 'cleaning', $id);
        if ($durSec !== null) {
            domo_sync_task_estimated_minutes_from_timers($pdo, 'cleaning', $id);
        }

        domo_json_ok([
            'next_due_at' => $nextDue,
            'due_time' => $tTime,
            'last_completed_at' => $now,
        ]);
    }

    if ($action === 'delete') {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            domo_json_error('ID non valido.', 422);
        }
        $stmt = $pdo->prepare('DELETE FROM cleaning_tasks WHERE id = :id');
        $stmt->execute([':id' => $id]);
        domo_json_ok(['deleted' => true]);
    }

    domo_json_error('Azione non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
