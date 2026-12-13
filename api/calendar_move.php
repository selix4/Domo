<?php
declare(strict_types=1);

/**
 * Domo - API Vista Calendario Interattiva (Lettura eventi per intervallo date, Drag & Drop sposta e Resize durata).
 *
 * Endpoints:
 * - GET  ?start=YYYY-MM-DD&end=YYYY-MM-DD&domains=cleaning,maintenance,garden,pets
 *        Restituisce tutti gli eventi dei moduli autorizzati nell'intervallo richiesto
 *        (includendo anche eventuali attivita arretrate/in scadenza se ricadono nell'intervallo).
 * - POST action=move   (domain, id, due_date, due_time?, preserve_time?)
 *        Sposta data e/o ora di un'attivita e restituisce lo stato precedente per il pulsante Annulla.
 * - POST action=resize (domain, id, duration_minutes)
 *        Aggiorna la durata stimata (15..360 min) usata nella griglia oraria e nel feed .ics.
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$currentUser = domo_require_auth(true);
$pdo = domo_db();
domo_ensure_schedule_schema($pdo);
domo_ensure_timer_schema($pdo);
domo_ensure_recurrence_schema($pdo);
domo_ensure_deadlines_schema($pdo);

/**
 * Assicura in modo idempotente la colonna estimated_minutes per il resize durata in calendario.
 */
function domo_ensure_calendar_duration_columns(PDO $pdo): bool
{
    static $checked = false;
    static $ready = false;
    if ($checked) {
        return $ready;
    }
    $checked = true;

    try {
        $driver = domo_db_driver();
        $tables = ['cleaning_tasks', 'maintenance_items', 'garden_tasks'];
        foreach ($tables as $tbl) {
            if ($driver === 'sqlite') {
                $cols = $pdo->query("PRAGMA table_info({$tbl})")->fetchAll();
                $exists = false;
                foreach ($cols as $c) {
                    if (strtolower((string) ($c['name'] ?? '')) === 'estimated_minutes') {
                        $exists = true;
                        break;
                    }
                }
                if (!$exists) {
                    $pdo->exec("ALTER TABLE {$tbl} ADD COLUMN estimated_minutes INTEGER NULL DEFAULT NULL");
                }
            } else {
                $s = $pdo->prepare(
                    'SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = \'estimated_minutes\''
                );
                $s->execute([':t' => $tbl]);
                if ((int) $s->fetchColumn() === 0) {
                    $pdo->exec("ALTER TABLE `{$tbl}` ADD COLUMN `estimated_minutes` SMALLINT UNSIGNED NULL DEFAULT NULL");
                }
            }
        }
        $ready = true;
    } catch (Throwable $e) {
        $ready = false;
    }
    return $ready;
}

domo_ensure_calendar_duration_columns($pdo);

/**
 * Formatta una data ISO in etichetta leggibile italiana (es. "Giovedi 10 Dic").
 */
function domo_cal_nice_date(string $isoDate): string
{
    $ts = strtotime($isoDate);
    if ($ts === false) {
        return $isoDate;
    }
    $days = ['Domenica', 'Lunedi', 'Martedi', 'Mercoledi', 'Giovedi', 'Venerdi', 'Sabato'];
    $months = [1 => 'Gen', 'Feb', 'Mar', 'Apr', 'Mag', 'Giu', 'Lug', 'Ago', 'Set', 'Ott', 'Nov', 'Dic'];
    return ($days[(int) date('w', $ts)] ?? '') . ' ' . date('j', $ts) . ' ' . ($months[(int) date('n', $ts)] ?? '');
}

// ----------------------------------------------------------------------------
// GET: Eventi calendario filtrati per intervallo date e domini autorizzati
// ----------------------------------------------------------------------------
if ($method === 'GET') {
    $start = trim((string) ($_GET['start'] ?? date('Y-m-d', strtotime('monday this week'))));
    $end = trim((string) ($_GET['end'] ?? date('Y-m-d', strtotime('sunday this week'))));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start)) {
        $start = date('Y-m-d', strtotime('monday this week'));
    }
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $end) || $end < $start) {
        $end = date('Y-m-d', strtotime($start . ' +34 days'));
    }

    // Domini che l'utente puo visualizzare
    $allCandidates = ['cleaning', 'maintenance', 'garden', 'pets', 'personal_care', 'recipes'];
    $allowedDomains = [];
    foreach ($allCandidates as $dom) {
        if (domo_can_view($dom, $currentUser)) {
            $allowedDomains[] = $dom;
        }
    }

    $reqRaw = trim((string) ($_GET['domains'] ?? ''));
    if ($reqRaw === '' || $reqRaw === 'all') {
        $activeDomains = $allowedDomains;
    } else {
        $reqList = array_filter(array_map('trim', explode(',', $reqRaw)));
        $activeDomains = array_values(array_intersect($reqList, $allowedDomains));
    }

    $taskTypeColors = [];
    foreach (domo_get_lookups('household_task_type', false) as $lk) {
        $taskTypeColors[(string) $lk['label']] = (string) ($lk['icon_or_color'] ?: '#d97706');
    }

    // Estende automaticamente la finestra mobile (almeno 90 giorni o fino a $end) per tutte le serie ricorrenti attive
    domo_recurrence_ensure_window($pdo, $activeDomains, $end, 90);

    $events = [];

    // 1. Pulizie & Attivita Casa (dalle singole occorrenze materializzate)
    if (in_array('cleaning', $activeDomains, true)) {
        $canOp = domo_can_operate('cleaning', $currentUser);
        $stats = domo_get_task_time_stats($pdo, 'cleaning');
        $stmt = $pdo->prepare(
            "SELECT o.id AS occ_id, o.occurrence_index, o.due_date AS occ_date, o.due_time AS occ_time,
                    o.is_exception, o.override_title, o.override_room, o.override_duration,
                    c.*, COALESCE(ua.display_name, ua.username) AS assigned_name
             FROM task_occurrences o
             INNER JOIN cleaning_tasks c ON c.id = o.series_id
             LEFT JOIN users ua ON ua.id = c.assigned_user_id
             WHERE o.domain = 'cleaning' AND o.status = 'pending' AND c.is_active = 1
               AND o.due_date BETWEEN :s AND :e
             ORDER BY o.due_date ASC, CASE WHEN o.due_time IS NULL OR o.due_time = '' THEN 1 ELSE 0 END ASC, o.due_time ASC"
        );
        $stmt->execute([':s' => $start, ':e' => $end]);
        foreach ($stmt->fetchAll() as $r) {
            $id = (int) $r['id'];
            $occId = (int) $r['occ_id'];
            $tType = trim((string) ($r['task_type'] ?? '')) ?: 'Pulizia stanza';
            $tRoom = trim((string) ($r['override_room'] !== null && $r['override_room'] !== '' ? $r['override_room'] : ($r['room'] ?? '')));
            $tTime = domo_normalize_time($r['occ_time'] !== null ? (string) $r['occ_time'] : null);
            $st = $stats[$id] ?? null;
            $autoEst = !isset($r['auto_estimate_from_timer']) || (int) $r['auto_estimate_from_timer'] === 1;
            $savedEst = isset($r['estimated_minutes']) && (int) $r['estimated_minutes'] > 0 ? (int) $r['estimated_minutes'] : 0;
            $titleStr = trim((string) ($r['override_title'] ?? '')) !== '' ? (string) $r['override_title'] : (string) $r['title'];
            if (!empty($r['override_duration'])) {
                $dur = (int) $r['override_duration'];
            } elseif (!$autoEst && $savedEst > 0) {
                $dur = $savedEst;
            } elseif ($st && (int) ($st['avg_minutes'] ?? 0) > 0) {
                $dur = (int) $st['avg_minutes'];
            } elseif ($savedEst > 0) {
                $dur = $savedEst;
            } else {
                $dur = domo_estimate_fallback_minutes('cleaning', $titleStr, (string) ($r['frequency_type'] ?? ''));
            }

            $events[] = [
                'uid' => 'cleaning:' . $id . ':' . $occId,
                'id' => $id,
                'series_id' => $id,
                'occurrence_id' => $occId,
                'occurrence_index' => (int) ($r['occurrence_index'] ?? 1),
                'is_recurring' => domo_series_is_recurring('cleaning', $r),
                'is_exception' => (int) ($r['is_exception'] ?? 0) === 1,
                'recurrence_end_mode' => (string) ($r['recurrence_end_mode'] ?? 'never'),
                'end_after_count' => $r['end_after_count'] !== null ? (int) $r['end_after_count'] : null,
                'end_until_date' => $r['end_until_date'] ?: null,
                'domain' => 'cleaning',
                'domain_label' => $tType !== 'Pulizia stanza' ? $tType : 'Pulizie',
                'task_type' => $tType,
                'color' => $taskTypeColors[$tType] ?? '#d97706',
                'title' => $titleStr,
                'subtitle' => $tRoom !== '' ? $tRoom : $tType,
                'room' => $tRoom,
                'date' => (string) $r['occ_date'],
                'time' => $tTime,
                'all_day' => $tTime === null,
                'duration_minutes' => max(15, min(360, $dur)),
                'time_stats' => $st,
                'description' => (string) ($r['description'] ?? ''),
                'assigned_name' => (string) ($r['assigned_name'] ?? ''),
                'can_operate' => $canOp,
                'can_timer' => $canOp,
                'can_resize' => $canOp,
                'raw' => [
                    'id' => $id,
                    'title' => (string) $r['title'],
                    'task_type' => $tType,
                    'room' => (string) ($r['room'] ?? ''),
                    'frequency_type' => (string) $r['frequency_type'],
                    'interval_days' => (int) $r['interval_days'],
                    'next_due_at' => (string) $r['next_due_at'],
                    'due_time' => domo_normalize_time($r['due_time'] !== null ? (string) $r['due_time'] : null),
                    'assigned_user_id' => $r['assigned_user_id'] ? (int) $r['assigned_user_id'] : null,
                    'remind_days_before' => (int) ($r['remind_days_before'] ?? 0),
                    'estimated_minutes' => $savedEst > 0 ? $savedEst : null,
                    'auto_estimate_from_timer' => $autoEst ? 1 : 0,
                    'time_stats' => $st,
                    'description' => (string) ($r['description'] ?? ''),
                    'recurrence_end_mode' => (string) ($r['recurrence_end_mode'] ?? 'never'),
                    'end_after_count' => $r['end_after_count'] !== null ? (int) $r['end_after_count'] : null,
                    'end_until_date' => $r['end_until_date'] ?: null,
                ],
            ];
        }
    }

    // 2. Manutenzioni Casa & Scadenze Amministrative / Veicoli / Garanzie (dalle singole occorrenze)
    if (in_array('maintenance', $activeDomains, true)) {
        $canOp = domo_can_operate('maintenance', $currentUser);
        $stats = domo_get_task_time_stats($pdo, 'maintenance');
        $deadlineCatColors = [];
        foreach (domo_deadline_categories(false) as $dc) {
            $deadlineCatColors[(string) $dc['label']] = (string) $dc['color'];
        }
        $stmt = $pdo->prepare(
            "SELECT o.id AS occ_id, o.occurrence_index, o.due_date AS occ_date, o.due_time AS occ_time,
                    o.is_exception, o.override_title, o.override_room, o.override_duration,
                    m.*, COALESCE(ua.display_name, ua.username) AS assigned_name
             FROM task_occurrences o
             INNER JOIN maintenance_items m ON m.id = o.series_id
             LEFT JOIN users ua ON ua.id = m.assigned_user_id
             WHERE o.domain = 'maintenance' AND o.status = 'pending' AND m.status = 'pending'
               AND o.due_date BETWEEN :s AND :e
             ORDER BY o.due_date ASC, CASE WHEN o.due_time IS NULL OR o.due_time = '' THEN 1 ELSE 0 END ASC, o.due_time ASC"
        );
        $stmt->execute([':s' => $start, ':e' => $end]);
        foreach ($stmt->fetchAll() as $r) {
            $id = (int) $r['id'];
            $occId = (int) $r['occ_id'];
            $tTime = domo_normalize_time($r['occ_time'] !== null ? (string) $r['occ_time'] : null);
            $st = $stats[$id] ?? null;
            $explicitDur = !empty($r['override_duration'])
                ? (int) $r['override_duration']
                : (isset($r['estimated_minutes']) && (int) $r['estimated_minutes'] > 0 ? (int) $r['estimated_minutes'] : 0);
            $titleStr = trim((string) ($r['override_title'] ?? '')) !== '' ? (string) $r['override_title'] : (string) $r['title'];
            $dur = $explicitDur > 0
                ? $explicitDur
                : ($st ? (int) $st['avg_minutes'] : domo_estimate_fallback_minutes('maintenance', $titleStr));

            $itemKind = domo_normalize_deadline_kind((string) ($r['item_kind'] ?? ''), (string) ($r['category'] ?? ''));
            $isAdminKind = ($itemKind === 'admin');
            $catLabel = (string) ($r['category'] ?? 'Manutenzione');
            $evColor = $deadlineCatColors[$catLabel] ?? ($isAdminKind ? '#b45309' : '#0f766e');

            $subParts = [];
            if ($isAdminKind) {
                $subParts[] = $catLabel;
                if (!empty($r['reference_code'])) {
                    $subParts[] = (string) $r['reference_code'];
                }
                if ($r['estimated_cost'] !== null && (float) $r['estimated_cost'] > 0) {
                    $subParts[] = '€ ' . number_format((float) $r['estimated_cost'], 2, ',', '.');
                }
            } else {
                $subParts[] = trim((string) ($r['room'] ?: $catLabel ?: 'Casa'));
            }

            $descParts = [];
            if (!empty($r['reference_code'])) {
                $descParts[] = 'Rif.: ' . $r['reference_code'];
            }
            if (!empty($r['vendor_contact'])) {
                $descParts[] = ($isAdminKind ? 'Fornitore: ' : 'Tecnico: ') . $r['vendor_contact'];
            }
            if ($r['estimated_cost'] !== null && (float) $r['estimated_cost'] > 0) {
                $descParts[] = 'Stima: € ' . number_format((float) $r['estimated_cost'], 2, ',', '.');
            }
            if (!empty($r['description'])) {
                $descParts[] = (string) $r['description'];
            }

            $events[] = [
                'uid' => 'maintenance:' . $id . ':' . $occId,
                'id' => $id,
                'series_id' => $id,
                'occurrence_id' => $occId,
                'occurrence_index' => (int) ($r['occurrence_index'] ?? 1),
                'is_recurring' => domo_series_is_recurring('maintenance', $r),
                'is_exception' => (int) ($r['is_exception'] ?? 0) === 1,
                'recurrence_end_mode' => (string) ($r['recurrence_end_mode'] ?? 'never'),
                'end_after_count' => $r['end_after_count'] !== null ? (int) $r['end_after_count'] : null,
                'end_until_date' => $r['end_until_date'] ?: null,
                'domain' => 'maintenance',
                'domain_label' => $isAdminKind ? 'Scadenze' : 'Manutenzioni',
                'item_kind' => $itemKind,
                'task_type' => $catLabel,
                'color' => $evColor,
                'title' => $titleStr,
                'subtitle' => implode(' · ', $subParts),
                'room' => (string) ($r['room'] ?? ''),
                'date' => (string) $r['occ_date'],
                'time' => $tTime,
                'all_day' => $tTime === null,
                'duration_minutes' => max(15, min(360, $dur)),
                'time_stats' => $st,
                'description' => implode(' · ', $descParts),
                'assigned_name' => (string) ($r['assigned_name'] ?? ''),
                'can_operate' => $canOp,
                'can_timer' => $canOp && !$isAdminKind,
                'can_resize' => $canOp,
                'page_url' => domo_url('index.php?page=maintenance' . ($isAdminKind ? '&kind=admin' : '')),
            ];
        }
    }

    // 3. Giardino e Piante (dalle singole occorrenze)
    if (in_array('garden', $activeDomains, true)) {
        $canOp = domo_can_operate('garden', $currentUser);
        $stats = domo_get_task_time_stats($pdo, 'garden');
        $stmt = $pdo->prepare(
            "SELECT o.id AS occ_id, o.occurrence_index, o.due_date AS occ_date, o.due_time AS occ_time,
                    o.is_exception, o.override_title, o.override_room, o.override_duration,
                    g.*, COALESCE(ua.display_name, ua.username) AS assigned_name
             FROM task_occurrences o
             INNER JOIN garden_tasks g ON g.id = o.series_id
             LEFT JOIN users ua ON ua.id = g.assigned_user_id
             WHERE o.domain = 'garden' AND o.status = 'pending' AND g.is_active = 1
               AND o.due_date BETWEEN :s AND :e
             ORDER BY o.due_date ASC, CASE WHEN o.due_time IS NULL OR o.due_time = '' THEN 1 ELSE 0 END ASC, o.due_time ASC"
        );
        $stmt->execute([':s' => $start, ':e' => $end]);
        foreach ($stmt->fetchAll() as $r) {
            $id = (int) $r['id'];
            $occId = (int) $r['occ_id'];
            $tTime = domo_normalize_time($r['occ_time'] !== null ? (string) $r['occ_time'] : null);
            $st = $stats[$id] ?? null;
            $explicitDur = !empty($r['override_duration'])
                ? (int) $r['override_duration']
                : (isset($r['estimated_minutes']) && (int) $r['estimated_minutes'] > 0 ? (int) $r['estimated_minutes'] : 0);
            $titleStr = trim((string) ($r['override_title'] ?? '')) !== '' ? (string) $r['override_title'] : (string) $r['title'];
            $dur = $explicitDur > 0
                ? $explicitDur
                : ($st ? (int) $st['avg_minutes'] : domo_estimate_fallback_minutes('garden', $titleStr, (string) ($r['activity_type'] ?? '')));

            $events[] = [
                'uid' => 'garden:' . $id . ':' . $occId,
                'id' => $id,
                'series_id' => $id,
                'occurrence_id' => $occId,
                'occurrence_index' => (int) ($r['occurrence_index'] ?? 1),
                'is_recurring' => domo_series_is_recurring('garden', $r),
                'is_exception' => (int) ($r['is_exception'] ?? 0) === 1,
                'recurrence_end_mode' => (string) ($r['recurrence_end_mode'] ?? 'never'),
                'end_after_count' => $r['end_after_count'] !== null ? (int) $r['end_after_count'] : null,
                'end_until_date' => $r['end_until_date'] ?: null,
                'domain' => 'garden',
                'domain_label' => 'Giardino',
                'task_type' => (string) ($r['zone_or_plant'] ?? 'Giardino'),
                'color' => '#15803d',
                'title' => $titleStr,
                'subtitle' => (string) ($r['zone_or_plant'] ?? 'Giardino'),
                'room' => (string) ($r['zone_or_plant'] ?? ''),
                'date' => (string) $r['occ_date'],
                'time' => $tTime,
                'all_day' => $tTime === null,
                'duration_minutes' => max(15, min(360, $dur)),
                'time_stats' => $st,
                'description' => (string) ($r['description'] ?? ''),
                'assigned_name' => (string) ($r['assigned_name'] ?? ''),
                'can_operate' => $canOp,
                'can_timer' => $canOp,
                'can_resize' => $canOp,
                'page_url' => domo_url('index.php?page=garden'),
            ];
        }
    }

    // 4. Animali Domestici (terapie, visite, vaccini dalle singole occorrenze)
    if (in_array('pets', $activeDomains, true)) {
        $canOp = domo_can_operate('pets', $currentUser);
        $stmt = $pdo->prepare(
            "SELECT o.id AS occ_id, o.occurrence_index, o.due_date AS occ_date, o.due_time AS occ_time,
                    o.is_exception, o.override_title,
                    s.*, p.name AS pet_name, p.species AS pet_species
             FROM task_occurrences o
             INNER JOIN pet_care_schedules s ON s.id = o.series_id
             INNER JOIN pets p ON p.id = s.pet_id
             WHERE o.domain = 'pets' AND o.status = 'pending' AND s.is_active = 1 AND p.is_active = 1
               AND o.due_date BETWEEN :s AND :e
             ORDER BY o.due_date ASC, CASE WHEN o.due_time IS NULL OR o.due_time = '' THEN 1 ELSE 0 END ASC, o.due_time ASC"
        );
        $stmt->execute([':s' => $start, ':e' => $end]);
        foreach ($stmt->fetchAll() as $r) {
            $id = (int) $r['id'];
            $occId = (int) $r['occ_id'];
            $tTime = domo_normalize_time($r['occ_time'] !== null ? (string) $r['occ_time'] : null);
            $titleStr = trim((string) ($r['override_title'] ?? '')) !== ''
                ? (string) $r['override_title']
                : ($r['pet_name'] . ': ' . $r['title']);

            $events[] = [
                'uid' => 'pets:' . $id . ':' . $occId,
                'id' => $id,
                'series_id' => $id,
                'occurrence_id' => $occId,
                'occurrence_index' => (int) ($r['occurrence_index'] ?? 1),
                'is_recurring' => domo_series_is_recurring('pets', $r),
                'is_exception' => (int) ($r['is_exception'] ?? 0) === 1,
                'recurrence_end_mode' => (string) ($r['recurrence_end_mode'] ?? 'never'),
                'end_after_count' => $r['end_after_count'] !== null ? (int) $r['end_after_count'] : null,
                'end_until_date' => $r['end_until_date'] ?: null,
                'domain' => 'pets',
                'domain_label' => 'Animali',
                'task_type' => (string) ($r['care_type'] ?? 'Cure animali'),
                'color' => '#7e22ce',
                'title' => $titleStr,
                'subtitle' => (string) ($r['care_type'] ?? 'Animali'),
                'room' => (string) $r['pet_name'],
                'date' => (string) $r['occ_date'],
                'time' => $tTime,
                'all_day' => $tTime === null,
                'duration_minutes' => 30,
                'time_stats' => null,
                'description' => (string) ($r['dosage_or_notes'] ?? ''),
                'assigned_name' => '',
                'can_operate' => $canOp,
                'can_timer' => false,
                'can_resize' => false,
                'page_url' => domo_url('index.php?page=pets&pet_id=' . (int) $r['pet_id'] . '&only_due=1#calendario-cure'),
            ];
        }
    }

    // 5. Cura della Persona (strettamente filtrata per privacy del singolo utente!)
    if (in_array('personal_care', $activeDomains, true)) {
        domo_ensure_personal_care_schema($pdo);
        $visSql = domo_personal_care_visibility_sql('pc', ':pc_uid');
        $stmt = $pdo->prepare(
            "SELECT o.id AS occ_id, o.occurrence_index, o.due_date AS occ_date, o.due_time AS occ_time,
                    o.is_exception, o.override_title,
                    pc.*, COALESCE(u.display_name, u.username) AS owner_name
             FROM task_occurrences o
             INNER JOIN personal_care_schedules pc ON pc.id = o.series_id
             INNER JOIN users u ON u.id = pc.owner_user_id
             WHERE o.domain = 'personal_care' AND o.status = 'pending' AND pc.is_active = 1 AND u.is_active = 1
               AND {$visSql}
               AND o.due_date BETWEEN :s AND :e
             ORDER BY o.due_date ASC, CASE WHEN o.due_time IS NULL OR o.due_time = '' THEN 1 ELSE 0 END ASC, o.due_time ASC"
        );
        $stmt->execute([
            ':pc_uid' => (int) $currentUser['id'],
            ':s' => $start,
            ':e' => $end,
        ]);
        foreach ($stmt->fetchAll() as $r) {
            $id = (int) $r['id'];
            $occId = (int) $r['occ_id'];
            $tTime = domo_normalize_time($r['occ_time'] !== null ? (string) $r['occ_time'] : null);
            $isOwn = (int) $r['owner_user_id'] === (int) $currentUser['id'];
            $isPriv = (int) ($r['is_private'] ?? 1) === 1;
            $baseTitle = trim((string) ($r['override_title'] ?? '')) !== ''
                ? (string) $r['override_title']
                : (string) $r['title'];
            $titleStr = $isOwn
                ? ($isPriv ? '🔒 ' . $baseTitle : $baseTitle)
                : ($r['owner_name'] . ': ' . $baseTitle);
            $canOpItem = domo_personal_care_can_operate_item($pdo, $r, $currentUser);

            $events[] = [
                'uid' => 'personal_care:' . $id . ':' . $occId,
                'id' => $id,
                'series_id' => $id,
                'occurrence_id' => $occId,
                'occurrence_index' => (int) ($r['occurrence_index'] ?? 1),
                'is_recurring' => domo_series_is_recurring('personal_care', $r),
                'is_exception' => (int) ($r['is_exception'] ?? 0) === 1,
                'recurrence_end_mode' => (string) ($r['recurrence_end_mode'] ?? 'never'),
                'end_after_count' => $r['end_after_count'] !== null ? (int) $r['end_after_count'] : null,
                'end_until_date' => $r['end_until_date'] ?: null,
                'domain' => 'personal_care',
                'domain_label' => 'Cura Persona',
                'task_type' => (string) ($r['care_type'] ?? 'Terapie & Farmaci'),
                'color' => '#e11d48',
                'title' => $titleStr,
                'subtitle' => ($isPriv ? 'Privata · ' : ($isOwn ? 'Condivisa · ' : $r['owner_name'] . ' · ')) . (string) ($r['care_type'] ?? 'Cura Persona'),
                'room' => $isOwn ? ($isPriv ? 'Privata' : 'Condivisa') : (string) $r['owner_name'],
                'date' => (string) $r['occ_date'],
                'time' => $tTime,
                'all_day' => $tTime === null,
                'duration_minutes' => 30,
                'time_stats' => null,
                'description' => (string) ($r['dosage_or_notes'] ?? ''),
                'assigned_name' => (string) ($r['owner_name'] ?? ''),
                'can_operate' => $canOpItem,
                'can_timer' => false,
                'can_resize' => false,
                'page_url' => domo_url('index.php?page=personal_care'),
            ];
        }
    }

    // 6. Pasti Pianificati (Ricettario & Pianificatore Pasti)
    if (in_array('recipes', $activeDomains, true)) {
        domo_ensure_recipes_schema($pdo);
        $canOpRec = domo_can_operate('recipes', $currentUser);
        $slotsMeta = domo_meal_slots();
        $stmt = $pdo->prepare(
            "SELECT mp.*, r.title AS recipe_title, r.course AS recipe_course
             FROM meal_plan_entries mp
             LEFT JOIN recipes r ON r.id = mp.recipe_id
             WHERE mp.plan_date BETWEEN :s AND :e
             ORDER BY mp.plan_date ASC, mp.id ASC"
        );
        $stmt->execute([':s' => $start, ':e' => $end]);
        foreach ($stmt->fetchAll() as $r) {
            $id = (int) $r['id'];
            $slotKey = (string) ($r['meal_slot'] ?? 'dinner');
            $sm = $slotsMeta[$slotKey] ?? $slotsMeta['dinner'];
            $mealName = trim((string) ($r['recipe_title'] ?: $r['custom_title'] ?: 'Pasto'));
            $isCooked = ((string) ($r['status'] ?? 'planned')) === 'cooked';

            $events[] = [
                'uid' => 'recipes:' . $id,
                'id' => $id,
                'series_id' => $id,
                'occurrence_id' => 0,
                'occurrence_index' => 1,
                'is_recurring' => false,
                'is_exception' => false,
                'recurrence_end_mode' => 'never',
                'end_after_count' => null,
                'end_until_date' => null,
                'domain' => 'recipes',
                'domain_label' => 'Pasti',
                'task_type' => $sm['label'],
                'color' => '#d9480f',
                'title' => ($isCooked ? '✓ ' : $sm['emoji'] . ' ') . $sm['label'] . ': ' . $mealName,
                'subtitle' => ((int) ($r['servings'] ?? 2)) . ' porzioni' . (!empty($r['recipe_course']) ? ' · ' . $r['recipe_course'] : ''),
                'room' => $sm['label'],
                'date' => (string) $r['plan_date'],
                'time' => $sm['time'],
                'all_day' => false,
                'duration_minutes' => 45,
                'time_stats' => null,
                'description' => (string) ($r['notes'] ?? ''),
                'assigned_name' => '',
                'can_operate' => $canOpRec,
                'can_timer' => false,
                'can_resize' => false,
                'page_url' => !empty($r['recipe_id'])
                    ? domo_url('index.php?page=recipes&recipe_id=' . (int) $r['recipe_id'])
                    : domo_url('index.php?page=recipes&tab=plan'),
            ];
        }
    }

    // Ordine cronologico globale (data ASC -> orario ASC -> tutto il giorno)
    usort($events, static function (array $a, array $b): int {
        $c = strcmp((string) $a['date'], (string) $b['date']);
        if ($c !== 0) {
            return $c;
        }
        $ta = $a['time'] ?: '99:99';
        $tb = $b['time'] ?: '99:99';
        $ct = strcmp($ta, $tb);
        if ($ct !== 0) {
            return $ct;
        }
        return strcasecmp((string) $a['title'], (string) $b['title']);
    });

    domo_json_ok([
        'start' => $start,
        'end' => $end,
        'allowed_domains' => $allowedDomains,
        'events' => $events,
    ]);
}

// ----------------------------------------------------------------------------
// POST: Drag & Drop Spostamento (action=move) oppure Resize Durata (action=resize)
// ----------------------------------------------------------------------------
if ($method === 'POST') {
    domo_require_csrf(true);
    $data = domo_request_data();
    $action = trim((string) ($data['action'] ?? 'move'));
    $domain = trim((string) ($data['domain'] ?? ''));
    $id = (int) ($data['id'] ?? 0);

    if (!in_array($domain, ['cleaning', 'maintenance', 'garden', 'pets', 'personal_care', 'recipes'], true) || $id <= 0) {
        domo_json_error('Evento o modulo non valido.', 422);
    }
    domo_require_permission($domain, 'operate', true);

    $now = domo_now();

    if ($action === 'resize') {
        if (!in_array($domain, ['cleaning', 'maintenance', 'garden'], true)) {
            domo_json_error('Ridimensionamento durata non supportato per questo modulo.', 422);
        }
        $durMin = max(15, min(360, (int) ($data['duration_minutes'] ?? 30)));
        $table = match ($domain) {
            'cleaning' => 'cleaning_tasks',
            'maintenance' => 'maintenance_items',
            'garden' => 'garden_tasks',
        };
        $sel = $pdo->prepare("SELECT id, estimated_minutes FROM {$table} WHERE id = :id LIMIT 1");
        $sel->execute([':id' => $id]);
        $row = $sel->fetch();
        if (!$row) {
            domo_json_error('Attivita non trovata.', 404);
        }

        $upd = $pdo->prepare("UPDATE {$table} SET estimated_minutes = :dur, updated_at = :now WHERE id = :id");
        $upd->execute([':dur' => $durMin, ':now' => $now, ':id' => $id]);

        domo_json_ok([
            'resized' => true,
            'domain' => $domain,
            'id' => $id,
            'duration_minutes' => $durMin,
            'previous_duration_minutes' => $row['estimated_minutes'] !== null ? (int) $row['estimated_minutes'] : null,
            'message' => "Durata aggiornata a {$durMin} min.",
        ]);
    }

    if ($action === 'move') {
        $newDate = trim((string) ($data['due_date'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $newDate)) {
            domo_json_error('Data di destinazione non valida.', 422);
        }

        $preserveTime = !empty($data['preserve_time']);
        $rawTime = array_key_exists('due_time', $data) ? trim((string) ($data['due_time'] ?? '')) : null;
        $newTime = null;
        if (!$preserveTime && $rawTime !== null && $rawTime !== '') {
            $newTime = domo_normalize_time($rawTime);
            if ($newTime === null) {
                domo_json_error('Orario di destinazione non valido (usa HH:MM).', 422);
            }
        }

        $prevDate = '';
        $prevTime = null;
        $title = '';

        if ($domain === 'cleaning') {
            $sel = $pdo->prepare('SELECT id, title, next_due_at, due_time FROM cleaning_tasks WHERE id = :id LIMIT 1');
            $sel->execute([':id' => $id]);
            $row = $sel->fetch();
            if (!$row) {
                domo_json_error('Attivita non trovata.', 404);
            }
            $prevDate = (string) $row['next_due_at'];
            $prevTime = domo_normalize_time($row['due_time'] !== null ? (string) $row['due_time'] : null);
            $title = (string) $row['title'];
            $finalTime = $preserveTime ? $prevTime : $newTime;

            $upd = $pdo->prepare('UPDATE cleaning_tasks SET next_due_at = :d, due_time = :t, updated_at = :now WHERE id = :id');
            $upd->execute([':d' => $newDate, ':t' => $finalTime, ':now' => $now, ':id' => $id]);
        } elseif ($domain === 'maintenance') {
            $sel = $pdo->prepare('SELECT id, title, due_date, due_time FROM maintenance_items WHERE id = :id LIMIT 1');
            $sel->execute([':id' => $id]);
            $row = $sel->fetch();
            if (!$row) {
                domo_json_error('Manutenzione non trovata.', 404);
            }
            $prevDate = (string) $row['due_date'];
            $prevTime = domo_normalize_time($row['due_time'] !== null ? (string) $row['due_time'] : null);
            $title = (string) $row['title'];
            $finalTime = $preserveTime ? $prevTime : $newTime;

            $upd = $pdo->prepare('UPDATE maintenance_items SET due_date = :d, due_time = :t, updated_at = :now WHERE id = :id');
            $upd->execute([':d' => $newDate, ':t' => $finalTime, ':now' => $now, ':id' => $id]);
        } elseif ($domain === 'garden') {
            $sel = $pdo->prepare('SELECT id, title, next_due_at, due_time FROM garden_tasks WHERE id = :id LIMIT 1');
            $sel->execute([':id' => $id]);
            $row = $sel->fetch();
            if (!$row) {
                domo_json_error('Attivita giardino non trovata.', 404);
            }
            $prevDate = (string) $row['next_due_at'];
            $prevTime = domo_normalize_time($row['due_time'] !== null ? (string) $row['due_time'] : null);
            $title = (string) $row['title'];
            $finalTime = $preserveTime ? $prevTime : $newTime;

            $upd = $pdo->prepare('UPDATE garden_tasks SET next_due_at = :d, due_time = :t, updated_at = :now WHERE id = :id');
            $upd->execute([':d' => $newDate, ':t' => $finalTime, ':now' => $now, ':id' => $id]);
        } elseif ($domain === 'personal_care') {
            domo_ensure_personal_care_schema($pdo);
            $sel = $pdo->prepare('SELECT * FROM personal_care_schedules WHERE id = :id LIMIT 1');
            $sel->execute([':id' => $id]);
            $row = $sel->fetch();
            if (!$row) {
                domo_json_error('Promemoria Cura Persona non trovato.', 404);
            }
            if (!domo_personal_care_can_operate_item($pdo, $row, $currentUser)) {
                domo_json_error('Non hai i permessi per modificare questa voce personale.', 403);
            }
            $prevDate = substr((string) $row['next_due_at'], 0, 10);
            $prevTime = domo_normalize_time($row['due_time'] !== null ? (string) $row['due_time'] : null);
            if ($prevTime === null) {
                $rawHm = substr((string) $row['next_due_at'], 11, 5);
                if ($rawHm !== '' && $rawHm !== '00:00') {
                    $prevTime = domo_normalize_time($rawHm);
                }
            }
            $title = (string) $row['title'];
            $finalTime = $preserveTime ? $prevTime : $newTime;
            $newDt = $newDate . ' ' . ($finalTime ?: '00:00') . ':00';

            $upd = $pdo->prepare('UPDATE personal_care_schedules SET next_due_at = :dt, due_time = :t, updated_at = :now WHERE id = :id');
            $upd->execute([':dt' => $newDt, ':t' => $finalTime, ':now' => $now, ':id' => $id]);
        } elseif ($domain === 'recipes') {
            domo_ensure_recipes_schema($pdo);
            $sel = $pdo->prepare('SELECT mp.*, r.title AS recipe_title FROM meal_plan_entries mp LEFT JOIN recipes r ON r.id = mp.recipe_id WHERE mp.id = :id LIMIT 1');
            $sel->execute([':id' => $id]);
            $row = $sel->fetch();
            if (!$row) {
                domo_json_error('Pasto non trovato nel piano.', 404);
            }
            $slotsMeta = domo_meal_slots();
            $prevDate = (string) $row['plan_date'];
            $prevSlot = (string) ($row['meal_slot'] ?? 'dinner');
            $prevTime = $slotsMeta[$prevSlot]['time'] ?? '20:00';
            $title = trim((string) ($row['recipe_title'] ?: $row['custom_title'] ?: 'Pasto'));
            $finalTime = $preserveTime ? $prevTime : ($newTime ?: $prevTime);

            // Deduce il momento del giorno dall'orario di destinazione
            $newSlot = $prevSlot;
            if (!$preserveTime && $newTime !== null) {
                $h = (int) substr($newTime, 0, 2);
                $newSlot = $h < 11 ? 'breakfast' : ($h < 15 ? 'lunch' : ($h < 18 ? 'snack' : 'dinner'));
                $finalTime = $slotsMeta[$newSlot]['time'] ?? $newTime;
            }

            $pdo->prepare('UPDATE meal_plan_entries SET plan_date = :d, meal_slot = :sl, updated_at = :now WHERE id = :id')
                ->execute([':d' => $newDate, ':sl' => $newSlot, ':now' => $now, ':id' => $id]);
        } else {
            // pets
            $sel = $pdo->prepare('SELECT id, title, next_due_at FROM pet_care_schedules WHERE id = :id LIMIT 1');
            $sel->execute([':id' => $id]);
            $row = $sel->fetch();
            if (!$row) {
                domo_json_error('Promemoria animale non trovato.', 404);
            }
            $prevDate = substr((string) $row['next_due_at'], 0, 10);
            $rawPrevPetTime = substr((string) $row['next_due_at'], 11, 5);
            $prevTime = ($rawPrevPetTime === '' || $rawPrevPetTime === '00:00') ? null : domo_normalize_time($rawPrevPetTime);
            $title = (string) $row['title'];
            $finalTime = $preserveTime ? $prevTime : $newTime;
            $newDt = $newDate . ' ' . ($finalTime ?: '00:00') . ':00';

            $upd = $pdo->prepare('UPDATE pet_care_schedules SET next_due_at = :dt, updated_at = :now WHERE id = :id');
            $upd->execute([':dt' => $newDt, ':now' => $now, ':id' => $id]);
        }

        $niceDate = domo_cal_nice_date($newDate);
        $msg = 'Spostata a ' . $niceDate . ($finalTime ? ', ore ' . $finalTime : ' (tutto il giorno)');

        domo_json_ok([
            'moved' => true,
            'domain' => $domain,
            'id' => $id,
            'title' => $title,
            'due_date' => $newDate,
            'due_time' => $finalTime,
            'previous' => [
                'due_date' => $prevDate,
                'due_time' => $prevTime,
            ],
            'message' => $msg,
        ]);
    }

    domo_json_error('Azione calendario non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
