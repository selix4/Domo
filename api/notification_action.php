<?php
declare(strict_types=1);

/**
 * Domo - Endpoint Azioni Rapide Notifiche Web Push & App Badge (Prompt 19).
 *
 * - GET  ?action=latest_push&sub_token=...
 *        Restituisce l'ultimo payload ricco Web Push pendente per il Service Worker (senza sessione).
 * - GET  ?action=badge_count
 *        Restituisce il conteggio attività/scadenze aperte oggi per l'utente autenticato (per navigator.setAppBadge).
 * - POST { action: 'complete', token: '<HMAC>' }
 *        Segna completata l'attività (Pulizie, Manutenzioni, Giardino) o somministrata la cura Animale,
 *        aggiorna lo storico operativo e restituisce il nuovo badge_count.
 * - POST { action: 'snooze', token: '<HMAC>', minutes?: 30 }
 *        Posticipa il promemoria di 30 minuti registrandolo nella coda webpush_snoozes.
 */

require_once dirname(__DIR__) . '/includes/webpush_helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$pdo = domo_db();
domo_ensure_webpush_schema($pdo);

// ----------------------------------------------------------------------------
// GET: latest_push (HMAC sub_token per Service Worker) oppure badge_count (sessione)
// ----------------------------------------------------------------------------
if ($method === 'GET') {
    $action = trim((string) ($_GET['action'] ?? ''));

    if ($action === 'latest_push') {
        $subToken = trim((string) ($_GET['sub_token'] ?? ''));
        $claims = domo_webpush_verify_token($subToken);
        if (!$claims || ($claims['typ'] ?? '') !== 'sub' || empty($claims['uid'])) {
            domo_json_error('Token sottoscrizione non valido.', 401);
        }

        $uid = (int) $claims['uid'];
        $stmt = $pdo->prepare(
            'SELECT id, payload_json FROM webpush_pending
             WHERE user_id = :uid AND consumed = 0
             ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([':uid' => $uid]);
        $row = $stmt->fetch();

        if (!$row) {
            // Nessun payload in coda: restituisce comunque il badge_count aggiornato
            $uStmt = $pdo->prepare('SELECT id, username, display_name, role, is_active FROM users WHERE id = :id LIMIT 1');
            $uStmt->execute([':id' => $uid]);
            $uRow = $uStmt->fetch();
            $badge = ($uRow && (int) $uRow['is_active'] === 1)
                ? domo_count_user_open_today_tasks($pdo, $uRow)
                : 0;
            domo_json_ok(['payload' => null, 'badge_count' => $badge]);
        }

        $upd = $pdo->prepare('UPDATE webpush_pending SET consumed = 1 WHERE id = :id');
        $upd->execute([':id' => (int) $row['id']]);

        $payload = json_decode((string) $row['payload_json'], true);
        domo_json_ok([
            'payload' => is_array($payload) ? $payload : null,
        ]);
    }

    if ($action === 'badge_count') {
        $currentUser = domo_require_auth(true);
        $count = domo_count_user_open_today_tasks($pdo, $currentUser);
        domo_json_ok(['badge_count' => $count]);
    }

    domo_json_error('Azione GET non supportata.', 400);
}

// ----------------------------------------------------------------------------
// POST: Azioni rapide dalla tendina notifiche (complete / snooze) protette da HMAC
// ----------------------------------------------------------------------------
if ($method === 'POST') {
    $data = domo_request_data();
    $action = trim((string) ($data['action'] ?? ''));
    $token = trim((string) ($data['token'] ?? ''));

    $claims = domo_webpush_verify_token($token);
    if (!$claims || ($claims['typ'] ?? '') !== 'act' || empty($claims['uid'])) {
        domo_json_error('Token azione rapida non valido o scaduto.', 401);
    }

    $uid = (int) $claims['uid'];
    $domain = (string) ($claims['dom'] ?? '');
    $refId = (int) ($claims['id'] ?? 0);

    $uStmt = $pdo->prepare('SELECT id, username, display_name, email, role, is_active FROM users WHERE id = :id LIMIT 1');
    $uStmt->execute([':id' => $uid]);
    $user = $uStmt->fetch();
    if (!$user || (int) $user['is_active'] !== 1) {
        domo_json_error('Utente non attivo.', 403);
    }

    $now = domo_now();

    // Azione 2: Rimanda 30 minuti (snooze)
    if ($action === 'snooze') {
        $minutes = max(5, min(240, (int) ($data['minutes'] ?? 30)));
        $remindAt = date('Y-m-d H:i:s', time() + ($minutes * 60));
        $title = (string) ($claims['title'] ?? 'Promemoria Domo');
        $msg = (string) ($claims['msg'] ?? 'Promemoria posticipato.');
        $url = (string) ($claims['url'] ?? domo_webpush_target_url($domain, $refId));
        $prio = (string) ($claims['prio'] ?? 'normal');

        $ins = $pdo->prepare(
            'INSERT INTO webpush_snoozes
                (user_id, domain, ref_id, title, message, url, priority, remind_at, sent, created_at)
             VALUES
                (:uid, :dom, :ref, :title, :msg, :url, :prio, :rem, 0, :now)'
        );
        $ins->execute([
            ':uid' => $uid,
            ':dom' => mb_substr($domain ?: 'dashboard', 0, 32),
            ':ref' => max(0, $refId),
            ':title' => mb_substr($title, 0, 191),
            ':msg' => $msg,
            ':url' => mb_substr($url, 0, 255),
            ':prio' => $prio === 'urgent' ? 'urgent' : 'normal',
            ':rem' => $remindAt,
            ':now' => $now,
        ]);

        $badge = domo_count_user_open_today_tasks($pdo, $user);
        domo_json_ok([
            'snoozed' => true,
            'minutes' => $minutes,
            'remind_at' => $remindAt,
            'badge_count' => $badge,
            'message' => 'Promemoria rimandato alle ' . date('H:i', strtotime($remindAt)) . '.',
        ]);
    }

    // Azione 1: Segna fatto / Somministrato
    if ($action === 'complete') {
        if ($domain === 'test') {
            $badge = domo_count_user_open_today_tasks($pdo, $user);
            domo_json_ok([
                'completed' => true,
                'domain' => 'test',
                'badge_count' => $badge,
                'message' => 'Azione rapida di test eseguita correttamente!',
            ]);
        }

        if (!in_array($domain, ['cleaning', 'maintenance', 'garden', 'pets', 'personal_care'], true) || $refId <= 0) {
            domo_json_error('Questa notifica non supporta il completamento rapido.', 422);
        }

        if (!domo_can_operate($domain, $user)) {
            domo_json_error('Permessi insufficienti per completare questa attivita.', 403);
        }

        $today = date('Y-m-d');
        $completedTitle = '';
        $nextDueStr = '';

        if ($domain === 'cleaning') {
            $stmt = $pdo->prepare('SELECT * FROM cleaning_tasks WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $refId]);
            $task = $stmt->fetch();
            if (!$task) {
                domo_json_error('Attivita di pulizia non trovata.', 404);
            }
            $nextDue = domo_compute_next_due_date($today, (string) $task['frequency_type'], (int) $task['interval_days']);
            $upd = $pdo->prepare(
                'UPDATE cleaning_tasks
                 SET last_completed_at = :done_at, last_completed_by = :done_by, next_due_at = :next_due, updated_at = :now
                 WHERE id = :id'
            );
            $upd->execute([
                ':done_at' => $now,
                ':done_by' => $uid,
                ':next_due' => $nextDue,
                ':now' => $now,
                ':id' => $refId,
            ]);
            $completedTitle = (string) $task['title'];
            $nextDueStr = $nextDue;
            $details = 'Completata da notifica rapida'
                . (!empty($task['room']) ? ' · Stanza: ' . $task['room'] : '')
                . ' · Prossima: ' . domo_format_date($nextDue);
            domo_log_history('cleaning', 'completed', $refId, $completedTitle, $details, $user);
        } elseif ($domain === 'maintenance') {
            $stmt = $pdo->prepare('SELECT * FROM maintenance_items WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $refId]);
            $item = $stmt->fetch();
            if (!$item) {
                domo_json_error('Manutenzione non trovata.', 404);
            }
            $isRec = (int) $item['is_recurring'] === 1
                && (string) $item['recurrence_unit'] !== 'none'
                && (int) $item['recurrence_value'] > 0;
            if ($isRec) {
                $nextDue = domo_compute_next_recurrence($today, (string) $item['recurrence_unit'], (int) $item['recurrence_value'], true);
                $newStatus = 'pending';
            } else {
                $nextDue = (string) $item['due_date'];
                $newStatus = 'completed';
            }
            $upd = $pdo->prepare(
                'UPDATE maintenance_items
                 SET status = :st, due_date = :due, last_completed_at = :done_at, last_completed_by = :done_by, updated_at = :now
                 WHERE id = :id'
            );
            $upd->execute([
                ':st' => $newStatus,
                ':due' => $nextDue,
                ':done_at' => $now,
                ':done_by' => $uid,
                ':now' => $now,
                ':id' => $refId,
            ]);
            $completedTitle = (string) $item['title'];
            $nextDueStr = $nextDue;
            $details = 'Completata da notifica rapida · Categoria: ' . $item['category']
                . ($isRec ? ' · Prossima: ' . domo_format_date($nextDue) : '');
            domo_log_history('maintenance', 'completed', $refId, $completedTitle, $details, $user);
        } elseif ($domain === 'garden') {
            $stmt = $pdo->prepare('SELECT * FROM garden_tasks WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $refId]);
            $task = $stmt->fetch();
            if (!$task) {
                domo_json_error('Attivita giardino non trovata.', 404);
            }
            $nextDue = domo_compute_next_garden_due(
                $today,
                (string) $task['schedule_mode'],
                (int) $task['interval_days'],
                $task['active_seasons'] !== null ? (string) $task['active_seasons'] : null,
                $task['active_months'] !== null ? (string) $task['active_months'] : null
            );
            $upd = $pdo->prepare(
                'UPDATE garden_tasks
                 SET last_completed_at = :done_at, last_completed_by = :done_by, next_due_at = :next_due, updated_at = :now
                 WHERE id = :id'
            );
            $upd->execute([
                ':done_at' => $now,
                ':done_by' => $uid,
                ':next_due' => $nextDue,
                ':now' => $now,
                ':id' => $refId,
            ]);
            $completedTitle = (string) $task['title'];
            $nextDueStr = $nextDue;
            $details = 'Completata da notifica rapida · Zona: ' . $task['zone_or_plant'] . ' · Prossima: ' . domo_format_date($nextDue);
            domo_log_history('garden', 'completed', $refId, $completedTitle, $details, $user);
        } elseif ($domain === 'pets') {
            $stmt = $pdo->prepare(
                'SELECT s.*, p.name AS pet_name
                 FROM pet_care_schedules s
                 INNER JOIN pets p ON p.id = s.pet_id
                 WHERE s.id = :id LIMIT 1'
            );
            $stmt->execute([':id' => $refId]);
            $care = $stmt->fetch();
            if (!$care) {
                domo_json_error('Promemoria animale non trovato.', 404);
            }
            $isRec = (int) $care['is_recurring'] === 1
                && (string) $care['recurrence_unit'] !== 'none'
                && (int) $care['recurrence_value'] > 0;
            if ($isRec) {
                $nextDue = domo_compute_next_recurrence($now, (string) $care['recurrence_unit'], (int) $care['recurrence_value'], false);
                $stillActive = 1;
            } else {
                $nextDue = (string) $care['next_due_at'];
                $stillActive = 0;
            }
            $upd = $pdo->prepare(
                'UPDATE pet_care_schedules
                 SET last_done_at = :done_at, last_done_by = :done_by, next_due_at = :next_due, is_active = :active, updated_at = :now
                 WHERE id = :id'
            );
            $upd->execute([
                ':done_at' => $now,
                ':done_by' => $uid,
                ':next_due' => $nextDue,
                ':active' => $stillActive,
                ':now' => $now,
                ':id' => $refId,
            ]);
            $completedTitle = $care['pet_name'] . ' — ' . $care['title'];
            $nextDueStr = $nextDue;
            $details = 'Somministrato/Completato da notifica rapida'
                . (!empty($care['dosage_or_notes']) ? ' · ' . $care['dosage_or_notes'] : '')
                . ($isRec ? ' · Prossima: ' . domo_format_datetime($nextDue) : '');
            domo_log_history('pets', 'administered', $refId, $completedTitle, $details, $user);
        } elseif ($domain === 'personal_care') {
            domo_ensure_personal_care_schema($pdo);
            $stmt = $pdo->prepare('SELECT * FROM personal_care_schedules WHERE id = :id LIMIT 1');
            $stmt->execute([':id' => $refId]);
            $care = $stmt->fetch();
            if (!$care) {
                domo_json_error('Promemoria Cura Persona non trovato.', 404);
            }
            if (!domo_personal_care_can_operate_item($pdo, $care, $user)) {
                domo_json_error('Permessi insufficienti o voce privata protetta.', 403);
            }
            $resPc = domo_personal_care_complete_item($pdo, $care, $user, 'Confermato da notifica rapida');
            $completedTitle = ((int) ($care['is_private'] ?? 1) === 1) ? 'Promemoria personale' : (string) $care['title'];
            $nextDueStr = (string) ($resPc['next_due_at'] ?? '');
        }

        // Annulla eventuali snooze ancora aperti sullo stesso elemento
        try {
            $cancelSnz = $pdo->prepare('UPDATE webpush_snoozes SET sent = 1 WHERE user_id = :uid AND domain = :dom AND ref_id = :ref AND sent = 0');
            $cancelSnz->execute([':uid' => $uid, ':dom' => $domain, ':ref' => $refId]);
        } catch (Throwable $e) {
        }

        $badge = domo_count_user_open_today_tasks($pdo, $user);
        domo_json_ok([
            'completed' => true,
            'domain' => $domain,
            'id' => $refId,
            'title' => $completedTitle,
            'next_due_at' => $nextDueStr,
            'badge_count' => $badge,
            'message' => 'Completata: ' . $completedTitle,
        ]);
    }

    domo_json_error('Azione rapida non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
