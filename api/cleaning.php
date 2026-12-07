<?php
declare(strict_types=1);

/**
 * Domo - Modulo C: API Pulizie e Turni Ricorrenti.
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$pdo = domo_db();

if ($method === 'GET') {
    domo_require_permission('cleaning', 'view', true);

    $room = trim((string) ($_GET['room'] ?? ''));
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
    $sql .= ' ORDER BY c.next_due_at ASC, c.room ASC, c.title ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $items = $stmt->fetchAll();

    $timeStats = domo_get_task_time_stats($pdo, 'cleaning');
    foreach ($items as &$it) {
        $tid = (int) $it['id'];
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
        $room = trim((string) ($data['room'] ?? 'Generale')) ?: 'Generale';
        $description = trim((string) ($data['description'] ?? ''));
        $frequencyType = (string) ($data['frequency_type'] ?? 'weekly');
        $intervalDays = max(1, (int) ($data['interval_days'] ?? 7));
        $assignedUserId = !empty($data['assigned_user_id']) ? (int) $data['assigned_user_id'] : null;
        $nextDueAt = trim((string) ($data['next_due_at'] ?? date('Y-m-d')));
        $remindDays = max(0, min(30, (int) ($data['remind_days_before'] ?? 0)));
        $isActive = (int) ($data['is_active'] ?? 1) === 1 ? 1 : 0;

        if ($title === '') {
            domo_json_error('Il titolo dell\'attivita di pulizia e obbligatorio.', 422);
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

        if ($id > 0) {
            $upd = $pdo->prepare(
                'UPDATE cleaning_tasks
                 SET title = :title,
                     room = :room,
                     description = :description,
                     frequency_type = :freq,
                     interval_days = :days,
                     assigned_user_id = :assigned,
                     next_due_at = :next_due,
                     remind_days_before = :remind,
                     is_active = :active,
                     updated_at = :now
                 WHERE id = :id'
            );
            $upd->execute([
                ':title' => mb_substr($title, 0, 191),
                ':room' => mb_substr($room, 0, 80),
                ':description' => $description !== '' ? $description : null,
                ':freq' => $frequencyType,
                ':days' => $effectiveDays,
                ':assigned' => $assignedUserId,
                ':next_due' => $nextDueAt,
                ':remind' => $remindDays,
                ':active' => $isActive,
                ':now' => $now,
                ':id' => $id,
            ]);
            domo_json_ok(['id' => $id]);
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO cleaning_tasks
                    (title, room, description, frequency_type, interval_days, assigned_user_id,
                     next_due_at, remind_days_before, is_active, created_by, created_at, updated_at)
                 VALUES
                    (:title, :room, :description, :freq, :days, :assigned,
                     :next_due, :remind, :active, :created_by, :created_at, :updated_at)'
            );
            $ins->execute([
                ':title' => mb_substr($title, 0, 191),
                ':room' => mb_substr($room, 0, 80),
                ':description' => $description !== '' ? $description : null,
                ':freq' => $frequencyType,
                ':days' => $effectiveDays,
                ':assigned' => $assignedUserId,
                ':next_due' => $nextDueAt,
                ':remind' => $remindDays,
                ':active' => $isActive,
                ':created_by' => (int) $currentUser['id'],
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
            domo_json_ok(['id' => (int) $pdo->lastInsertId()]);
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

        $details = 'Stanza: ' . $task['room'] . ' · Prossima scadenza: ' . domo_format_date($nextDue);
        if ($durSec !== null) {
            $details .= ' · Durata: ' . max(1, (int) round($durSec / 60)) . ' min';
        }
        if ($notes !== '') {
            $details .= ' · Note: ' . $notes;
        }
        domo_log_history(
            'cleaning',
            'completed',
            $id,
            'Pulizia svolta: ' . $task['title'],
            $details,
            $currentUser,
            $durSec,
            (string) $task['room']
        );
        domo_clear_active_timer_for_task($pdo, (int) $currentUser['id'], 'cleaning', $id);

        domo_json_ok([
            'next_due_at' => $nextDue,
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
