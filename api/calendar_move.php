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
    $allCandidates = ['cleaning', 'maintenance', 'garden', 'pets'];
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

    $events = [];

    // 1. Pulizie & Attivita Casa
    if (in_array('cleaning', $activeDomains, true)) {
        $canOp = domo_can_operate('cleaning', $currentUser);
        $stats = domo_get_task_time_stats($pdo, 'cleaning');
        $stmt = $pdo->prepare(
            'SELECT c.*, COALESCE(ua.display_name, ua.username) AS assigned_name
             FROM cleaning_tasks c
             LEFT JOIN users ua ON ua.id = c.assigned_user_id
             WHERE c.is_active = 1 AND c.next_due_at BETWEEN :s AND :e
             ORDER BY c.next_due_at ASC, CASE WHEN c.due_time IS NULL OR c.due_time = \'\' THEN 1 ELSE 0 END ASC, c.due_time ASC'
        );
        $stmt->execute([':s' => $start, ':e' => $end]);
        foreach ($stmt->fetchAll() as $r) {
            $id = (int) $r['id'];
            $tType = trim((string) ($r['task_type'] ?? '')) ?: 'Pulizia stanza';
            $tRoom = trim((string) ($r['room'] ?? ''));
            $tTime = domo_normalize_time($r['due_time'] !== null ? (string) $r['due_time'] : null);
            $st = $stats[$id] ?? null;
            $explicitDur = isset($r['estimated_minutes']) && (int) $r['estimated_minutes'] > 0 ? (int) $r['estimated_minutes'] : 0;
            $dur = $explicitDur > 0
                ? $explicitDur
                : ($st ? (int) $st['avg_minutes'] : domo_estimate_fallback_minutes('cleaning', (string) $r['title'], (string) ($r['frequency_type'] ?? '')));

            $events[] = [
                'uid' => 'cleaning:' . $id,
                'id' => $id,
                'domain' => 'cleaning',
                'domain_label' => $tType !== 'Pulizia stanza' ? $tType : 'Pulizie',
                'task_type' => $tType,
                'color' => $taskTypeColors[$tType] ?? '#d97706',
                'title' => (string) $r['title'],
                'subtitle' => $tRoom !== '' ? $tRoom : $tType,
                'room' => $tRoom,
                'date' => (string) $r['next_due_at'],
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
                    'room' => $tRoom,
                    'frequency_type' => (string) $r['frequency_type'],
                    'interval_days' => (int) $r['interval_days'],
                    'next_due_at' => (string) $r['next_due_at'],
                    'due_time' => $tTime,
                    'assigned_user_id' => $r['assigned_user_id'] ? (int) $r['assigned_user_id'] : null,
                    'remind_days_before' => (int) ($r['remind_days_before'] ?? 0),
                    'description' => (string) ($r['description'] ?? ''),
                ],
            ];
        }
    }

    // 2. Manutenzioni Casa
    if (in_array('maintenance', $activeDomains, true)) {
        $canOp = domo_can_operate('maintenance', $currentUser);
        $stats = domo_get_task_time_stats($pdo, 'maintenance');
        $stmt = $pdo->prepare(
            "SELECT m.*, COALESCE(ua.display_name, ua.username) AS assigned_name
             FROM maintenance_items m
             LEFT JOIN users ua ON ua.id = m.assigned_user_id
             WHERE m.status = 'pending' AND m.due_date BETWEEN :s AND :e
             ORDER BY m.due_date ASC, CASE WHEN m.due_time IS NULL OR m.due_time = '' THEN 1 ELSE 0 END ASC, m.due_time ASC"
        );
        $stmt->execute([':s' => $start, ':e' => $end]);
        foreach ($stmt->fetchAll() as $r) {
            $id = (int) $r['id'];
            $tTime = domo_normalize_time($r['due_time'] !== null ? (string) $r['due_time'] : null);
            $st = $stats[$id] ?? null;
            $explicitDur = isset($r['estimated_minutes']) && (int) $r['estimated_minutes'] > 0 ? (int) $r['estimated_minutes'] : 0;
            $dur = $explicitDur > 0
                ? $explicitDur
                : ($st ? (int) $st['avg_minutes'] : domo_estimate_fallback_minutes('maintenance', (string) $r['title']));

            $events[] = [
                'uid' => 'maintenance:' . $id,
                'id' => $id,
                'domain' => 'maintenance',
                'domain_label' => 'Manutenzioni',
                'task_type' => (string) ($r['category'] ?? 'Manutenzione'),
                'color' => '#0f766e',
                'title' => (string) $r['title'],
                'subtitle' => trim((string) ($r['room'] ?: ($r['category'] ?? 'Casa'))),
                'room' => (string) ($r['room'] ?? ''),
                'date' => (string) $r['due_date'],
                'time' => $tTime,
                'all_day' => $tTime === null,
                'duration_minutes' => max(15, min(360, $dur)),
                'time_stats' => $st,
                'description' => (string) ($r['description'] ?? ''),
                'assigned_name' => (string) ($r['assigned_name'] ?? ''),
                'can_operate' => $canOp,
                'can_timer' => $canOp,
                'can_resize' => $canOp,
                'page_url' => domo_url('index.php?page=maintenance'),
            ];
        }
    }

    // 3. Giardino e Piante
    if (in_array('garden', $activeDomains, true)) {
        $canOp = domo_can_operate('garden', $currentUser);
        $stats = domo_get_task_time_stats($pdo, 'garden');
        $stmt = $pdo->prepare(
            'SELECT g.*, COALESCE(ua.display_name, ua.username) AS assigned_name
             FROM garden_tasks g
             LEFT JOIN users ua ON ua.id = g.assigned_user_id
             WHERE g.is_active = 1 AND g.next_due_at BETWEEN :s AND :e
             ORDER BY g.next_due_at ASC, CASE WHEN g.due_time IS NULL OR g.due_time = \'\' THEN 1 ELSE 0 END ASC, g.due_time ASC'
        );
        $stmt->execute([':s' => $start, ':e' => $end]);
        foreach ($stmt->fetchAll() as $r) {
            $id = (int) $r['id'];
            $tTime = domo_normalize_time($r['due_time'] !== null ? (string) $r['due_time'] : null);
            $st = $stats[$id] ?? null;
            $explicitDur = isset($r['estimated_minutes']) && (int) $r['estimated_minutes'] > 0 ? (int) $r['estimated_minutes'] : 0;
            $dur = $explicitDur > 0
                ? $explicitDur
                : ($st ? (int) $st['avg_minutes'] : domo_estimate_fallback_minutes('garden', (string) $r['title'], (string) ($r['activity_type'] ?? '')));

            $events[] = [
                'uid' => 'garden:' . $id,
                'id' => $id,
                'domain' => 'garden',
                'domain_label' => 'Giardino',
                'task_type' => (string) ($r['zone_or_plant'] ?? 'Giardino'),
                'color' => '#15803d',
                'title' => (string) $r['title'],
                'subtitle' => (string) ($r['zone_or_plant'] ?? 'Giardino'),
                'room' => (string) ($r['zone_or_plant'] ?? ''),
                'date' => (string) $r['next_due_at'],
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

    // 4. Animali Domestici (terapie, visite, vaccini, scorte)
    if (in_array('pets', $activeDomains, true)) {
        $canOp = domo_can_operate('pets', $currentUser);
        $stmt = $pdo->prepare(
            'SELECT s.*, p.name AS pet_name, p.species AS pet_species
             FROM pet_care_schedules s
             INNER JOIN pets p ON p.id = s.pet_id
             WHERE s.is_active = 1 AND p.is_active = 1 AND s.next_due_at BETWEEN :s AND :e
             ORDER BY s.next_due_at ASC'
        );
        $stmt->execute([':s' => $start . ' 00:00:00', ':e' => $end . ' 23:59:59']);
        foreach ($stmt->fetchAll() as $r) {
            $id = (int) $r['id'];
            $dtStr = (string) $r['next_due_at'];
            $dIso = substr($dtStr, 0, 10);
            $rawPetTime = substr($dtStr, 11, 5);
            $tTime = ($rawPetTime === '' || $rawPetTime === '00:00') ? null : domo_normalize_time($rawPetTime);

            $events[] = [
                'uid' => 'pets:' . $id,
                'id' => $id,
                'domain' => 'pets',
                'domain_label' => 'Animali',
                'task_type' => (string) ($r['care_type'] ?? 'Cure animali'),
                'color' => '#7e22ce',
                'title' => $r['pet_name'] . ': ' . $r['title'],
                'subtitle' => (string) ($r['care_type'] ?? 'Animali'),
                'room' => (string) $r['pet_name'],
                'date' => $dIso,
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

    if (!in_array($domain, ['cleaning', 'maintenance', 'garden', 'pets'], true) || $id <= 0) {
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
