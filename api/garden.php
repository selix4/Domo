<?php
declare(strict_types=1);

/**
 * Domo - Modulo F: API Giardino e Piante (attivita periodiche e stagionali).
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$pdo = domo_db();
domo_ensure_schedule_schema($pdo);

/**
 * Restituisce la stagione astronomica/meteorologica approssimata di un mese (1..12).
 */
function domo_month_to_season(int $month): string
{
    return match (true) {
        $month >= 3 && $month <= 5 => 'spring',
        $month >= 6 && $month <= 8 => 'summer',
        $month >= 9 && $month <= 11 => 'autumn',
        default => 'winter',
    };
}

/**
 * Calcola la prossima scadenza per attivita giardino tenendo conto di eventuali
 * stagioni o mesi attivi configurati.
 */
function domo_compute_next_garden_due(
    string $fromDate,
    string $scheduleMode,
    int $intervalDays,
    ?string $activeSeasons,
    ?string $activeMonths
): string {
    $days = max(1, $intervalDays);
    $candidate = (new DateTimeImmutable(substr($fromDate, 0, 10)))->modify("+{$days} days");

    if ($scheduleMode !== 'seasonal') {
        return $candidate->format('Y-m-d');
    }

    $seasons = array_values(array_filter(array_map('trim', explode(',', (string) $activeSeasons))));
    $months = array_values(array_filter(array_map('intval', explode(',', (string) $activeMonths))));

    if (empty($seasons) && empty($months)) {
        return $candidate->format('Y-m-d');
    }

    // Cerca il primo giorno valido nei prossimi 370 giorni
    for ($i = 0; $i < 370; $i++) {
        $m = (int) $candidate->format('n');
        $s = domo_month_to_season($m);
        $monthOk = empty($months) || in_array($m, $months, true);
        $seasonOk = empty($seasons) || in_array($s, $seasons, true);
        if ($monthOk && $seasonOk) {
            return $candidate->format('Y-m-d');
        }
        $candidate = $candidate->modify('+1 day');
    }

    return $candidate->format('Y-m-d');
}

if ($method === 'GET') {
    domo_require_permission('garden', 'view', true);

    $zone = trim((string) ($_GET['zone'] ?? ''));
    $activityType = trim((string) ($_GET['activity_type'] ?? ''));

    $where = ['g.is_active = 1'];
    $params = [];

    if ($zone !== '') {
        $where[] = 'g.zone_or_plant = :zone';
        $params[':zone'] = $zone;
    }
    if ($activityType !== '') {
        $where[] = 'g.activity_type = :type';
        $params[':type'] = $activityType;
    }

    $sql = 'SELECT g.*,
                   COALESCE(ua.display_name, ua.username) AS assigned_name,
                   COALESCE(ul.display_name, ul.username) AS last_completed_by_name
            FROM garden_tasks g
            LEFT JOIN users ua ON ua.id = g.assigned_user_id
            LEFT JOIN users ul ON ul.id = g.last_completed_by
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY g.next_due_at ASC, CASE WHEN g.due_time IS NULL OR g.due_time = \'\' THEN 1 ELSE 0 END ASC, g.due_time ASC, g.zone_or_plant ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $items = $stmt->fetchAll();

    $timeStats = domo_get_task_time_stats($pdo, 'garden');
    foreach ($items as &$it) {
        $tid = (int) $it['id'];
        $it['due_time'] = domo_normalize_time($it['due_time'] !== null ? (string) $it['due_time'] : null);
        $it['time_stats'] = $timeStats[$tid] ?? null;
    }
    unset($it);

    domo_json_ok([
        'items' => $items,
    ]);
}

if ($method === 'POST') {
    domo_require_csrf(true);
    $currentUser = domo_require_permission('garden', 'operate', true);
    $data = domo_request_data();
    $action = (string) ($data['action'] ?? 'save');

    if ($action === 'save') {
        $id = (int) ($data['id'] ?? 0);
        $title = trim((string) ($data['title'] ?? ''));
        $zone = trim((string) ($data['zone_or_plant'] ?? 'Giardino')) ?: 'Giardino';
        $activityType = (string) ($data['activity_type'] ?? 'watering');
        $description = trim((string) ($data['description'] ?? ''));
        $scheduleMode = (string) ($data['schedule_mode'] ?? 'interval_days');
        $intervalDays = max(1, (int) ($data['interval_days'] ?? 7));

        $seasonsRaw = $data['active_seasons'] ?? '';
        if (is_array($seasonsRaw)) {
            $seasonsList = array_intersect(array_map('strval', $seasonsRaw), ['spring', 'summer', 'autumn', 'winter']);
            $activeSeasons = implode(',', $seasonsList);
        } else {
            $seasonsList = array_intersect(
                array_map('trim', explode(',', (string) $seasonsRaw)),
                ['spring', 'summer', 'autumn', 'winter']
            );
            $activeSeasons = implode(',', $seasonsList);
        }

        $activeMonths = trim((string) ($data['active_months'] ?? ''));
        $assignedUserId = !empty($data['assigned_user_id']) ? (int) $data['assigned_user_id'] : null;
        $nextDueAt = trim((string) ($data['next_due_at'] ?? date('Y-m-d')));
        $rawDueTime = trim((string) ($data['due_time'] ?? ''));
        $dueTime = domo_normalize_time($rawDueTime);
        $remindDays = max(0, min(30, (int) ($data['remind_days_before'] ?? 0)));

        if ($title === '') {
            domo_json_error('Il titolo dell\'attivita di giardino e obbligatorio.', 422);
        }
        if ($rawDueTime !== '' && $dueTime === null) {
            domo_json_error('Orario non valido (usa formato HH:MM).', 422);
        }
        if (!in_array($activityType, ['watering', 'pruning', 'fertilizing', 'treatment', 'seeding', 'general'], true)) {
            $activityType = 'general';
        }
        if (!in_array($scheduleMode, ['interval_days', 'seasonal'], true)) {
            $scheduleMode = 'interval_days';
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $nextDueAt)) {
            $nextDueAt = date('Y-m-d');
        }

        $now = domo_now();
        domo_ensure_recurrence_schema($pdo);
        $recEnd = domo_parse_recurrence_end($data);

        if ($id > 0) {
            $upd = $pdo->prepare(
                'UPDATE garden_tasks
                 SET title = :title, zone_or_plant = :zone, activity_type = :type,
                     description = :description, schedule_mode = :mode, interval_days = :days,
                     active_seasons = :seasons, active_months = :months, assigned_user_id = :assigned,
                     next_due_at = :next_due, due_time = :due_time, remind_days_before = :remind,
                     recurrence_end_mode = :rec_end_mode, end_after_count = :end_after_count, end_until_date = :end_until_date,
                     updated_at = :now
                 WHERE id = :id'
            );
            $upd->execute([
                ':title' => mb_substr($title, 0, 191),
                ':zone' => mb_substr($zone, 0, 120),
                ':type' => $activityType,
                ':description' => $description !== '' ? $description : null,
                ':mode' => $scheduleMode,
                ':days' => $intervalDays,
                ':seasons' => $activeSeasons !== '' ? $activeSeasons : null,
                ':months' => $activeMonths !== '' ? mb_substr($activeMonths, 0, 40) : null,
                ':assigned' => $assignedUserId,
                ':next_due' => $nextDueAt,
                ':due_time' => $dueTime,
                ':remind' => $remindDays,
                ':rec_end_mode' => $recEnd['mode'],
                ':end_after_count' => $recEnd['after_count'],
                ':end_until_date' => $recEnd['until_date'],
                ':now' => $now,
                ':id' => $id,
            ]);
            domo_recurrence_rebuild_pending_for_series($pdo, 'garden', $id, false);
            domo_json_ok(['id' => $id]);
        } else {
            $ins = $pdo->prepare(
                'INSERT INTO garden_tasks
                    (title, zone_or_plant, activity_type, description, schedule_mode, interval_days,
                     active_seasons, active_months, assigned_user_id, next_due_at, due_time, remind_days_before,
                     recurrence_end_mode, end_after_count, end_until_date,
                     is_active, created_by, created_at, updated_at)
                 VALUES
                    (:title, :zone, :type, :description, :mode, :days,
                     :seasons, :months, :assigned, :next_due, :due_time, :remind,
                     :rec_end_mode, :end_after_count, :end_until_date,
                     1, :created_by, :created_at, :updated_at)'
            );
            $ins->execute([
                ':title' => mb_substr($title, 0, 191),
                ':zone' => mb_substr($zone, 0, 120),
                ':type' => $activityType,
                ':description' => $description !== '' ? $description : null,
                ':mode' => $scheduleMode,
                ':days' => $intervalDays,
                ':seasons' => $activeSeasons !== '' ? $activeSeasons : null,
                ':months' => $activeMonths !== '' ? mb_substr($activeMonths, 0, 40) : null,
                ':assigned' => $assignedUserId,
                ':next_due' => $nextDueAt,
                ':due_time' => $dueTime,
                ':remind' => $remindDays,
                ':rec_end_mode' => $recEnd['mode'],
                ':end_after_count' => $recEnd['after_count'],
                ':end_until_date' => $recEnd['until_date'],
                ':created_by' => (int) $currentUser['id'],
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
            $newId = (int) $pdo->lastInsertId();
            domo_recurrence_rebuild_pending_for_series($pdo, 'garden', $newId, true);
            domo_json_ok(['id' => $newId]);
        }
    }

    if ($action === 'complete') {
        $id = (int) ($data['id'] ?? 0);
        $notes = trim((string) ($data['notes'] ?? ''));

        $stmt = $pdo->prepare('SELECT * FROM garden_tasks WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $task = $stmt->fetch();
        if (!$task) {
            domo_json_error('Attivita giardino non trovata.', 404);
        }

        $today = date('Y-m-d');
        $now = domo_now();
        $nextDue = domo_compute_next_garden_due(
            $today,
            (string) $task['schedule_mode'],
            (int) $task['interval_days'],
            $task['active_seasons'] !== null ? (string) $task['active_seasons'] : null,
            $task['active_months'] !== null ? (string) $task['active_months'] : null
        );

        $upd = $pdo->prepare(
            'UPDATE garden_tasks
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

        $details = 'Zona/Pianta: ' . $task['zone_or_plant'] . ' · Prossima: ' . domo_format_date($nextDue);
        if ($durSec !== null) {
            $details .= ' · Durata: ' . max(1, (int) round($durSec / 60)) . ' min';
        }
        if ($notes !== '') {
            $details .= ' · Note: ' . $notes;
        }

        domo_log_history(
            'garden',
            'completed',
            $id,
            'Giardino: ' . $task['title'],
            $details,
            $currentUser,
            $durSec,
            (string) $task['zone_or_plant']
        );
        domo_clear_active_timer_for_task($pdo, (int) $currentUser['id'], 'garden', $id);

        domo_json_ok([
            'next_due_at' => $nextDue,
        ]);
    }

    if ($action === 'delete') {
        $id = (int) ($data['id'] ?? 0);
        if ($id <= 0) {
            domo_json_error('ID non valido.', 422);
        }
        $stmt = $pdo->prepare('DELETE FROM garden_tasks WHERE id = :id');
        $stmt->execute([':id' => $id]);
        domo_json_ok(['deleted' => true]);
    }

    domo_json_error('Azione non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
