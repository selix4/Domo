<?php
declare(strict_types=1);

/**
 * Domo - API Cronometro Attivita (Avvio, Pausa, Riprendi, Annulla, Completa e Statistiche Tempi).
 *
 * Domini supportati: 'cleaning', 'maintenance', 'garden'.
 * Endpoints:
 * - GET  ?stats=cleaning                       : restituisce timer attivo dell'utente + statistiche opzionali
 * - GET  ?action=task_stats&domain=...         : restituisce medie/ultimo tempo per ogni task_id del dominio
 * - POST action=start   (domain, task_id)      : avvia timer per l'utente (persiste in active_timers)
 * - POST action=pause                          : mette in pausa il timer attivo
 * - POST action=resume                         : riprende il timer in pausa
 * - POST action=cancel                         : annulla il timer senza completare l'attivita
 * - POST action=complete (duration_minutes?, notes?) : completa l'attivita salvando durata effettiva nello storico
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$currentUser = domo_require_auth(true);
$pdo = domo_db();
$userId = (int) $currentUser['id'];
domo_ensure_timer_schema($pdo);

/**
 * Calcola la prossima scadenza per attivita giardino (coerente con api/garden.php).
 */
function domo_timer_next_garden_due(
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

    for ($i = 0; $i < 370; $i++) {
        $m = (int) $candidate->format('n');
        $s = match (true) {
            $m >= 3 && $m <= 5 => 'spring',
            $m >= 6 && $m <= 8 => 'summer',
            $m >= 9 && $m <= 11 => 'autumn',
            default => 'winter',
        };
        $monthOk = empty($months) || in_array($m, $months, true);
        $seasonOk = empty($seasons) || in_array($s, $seasons, true);
        if ($monthOk && $seasonOk) {
            return $candidate->format('Y-m-d');
        }
        $candidate = $candidate->modify('+1 day');
    }

    return $candidate->format('Y-m-d');
}

/**
 * Carica il task sorgente verificandone esistenza e metadati (titolo, stanza/zona).
 *
 * @return array{title: string, room_or_zone: string, row: array<string, mixed>}|null
 */
function domo_timer_load_task(PDO $pdo, string $domain, int $taskId): ?array
{
    if ($taskId <= 0) {
        return null;
    }

    if ($domain === 'cleaning') {
        $stmt = $pdo->prepare('SELECT * FROM cleaning_tasks WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $taskId]);
        $row = $stmt->fetch();
        return $row ? [
            'title' => (string) $row['title'],
            'room_or_zone' => trim((string) ($row['room'] ?? '')) ?: trim((string) ($row['task_type'] ?? 'Casa')),
            'row' => $row,
        ] : null;
    }

    if ($domain === 'maintenance') {
        $stmt = $pdo->prepare('SELECT * FROM maintenance_items WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $taskId]);
        $row = $stmt->fetch();
        return $row ? [
            'title' => (string) $row['title'],
            'room_or_zone' => (string) ($row['room'] ?: ($row['category'] ?? 'Casa')),
            'row' => $row,
        ] : null;
    }

    if ($domain === 'garden') {
        $stmt = $pdo->prepare('SELECT * FROM garden_tasks WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $taskId]);
        $row = $stmt->fetch();
        return $row ? [
            'title' => (string) $row['title'],
            'room_or_zone' => (string) ($row['zone_or_plant'] ?? 'Giardino'),
            'row' => $row,
        ] : null;
    }

    return null;
}

// ----------------------------------------------------------------------------
// GET: Timer attivo dell'utente e/o statistiche tempi
// ----------------------------------------------------------------------------
if ($method === 'GET') {
    $action = trim((string) ($_GET['action'] ?? 'current'));

    if ($action === 'task_stats') {
        $domain = trim((string) ($_GET['domain'] ?? 'cleaning'));
        if (!in_array($domain, domo_timer_supported_domains(), true)) {
            domo_json_error('Dominio statistiche non supportato.', 422);
        }
        domo_require_permission($domain, 'view', true);
        $payload = [
            'domain' => $domain,
            'task_stats' => domo_get_task_time_stats($pdo, $domain),
            'active_timer' => domo_get_active_timer($pdo, $userId),
        ];
        if ($domain === 'cleaning') {
            $payload['cleaning_stats'] = domo_get_cleaning_stats_summary($pdo);
        }
        domo_json_ok($payload);
    }

    $resp = [
        'active_timer' => domo_get_active_timer($pdo, $userId),
        'timer_prefs' => domo_get_user_timer_prefs($pdo, $userId),
    ];
    if (trim((string) ($_GET['stats'] ?? '')) === 'cleaning' && domo_can_view('cleaning', $currentUser)) {
        $resp['cleaning_stats'] = domo_get_cleaning_stats_summary($pdo);
    }
    domo_json_ok($resp);
}

// ----------------------------------------------------------------------------
// POST: Avvio / Pausa / Riprendi / Annulla / Completa e salva tempo
// ----------------------------------------------------------------------------
if ($method === 'POST') {
    domo_require_csrf(true);
    $data = domo_request_data();
    $action = trim((string) ($data['action'] ?? ''));
    $now = domo_now();
    $nowTs = time();

    if ($action === 'start') {
        $domain = trim((string) ($data['domain'] ?? ''));
        $taskId = (int) ($data['task_id'] ?? 0);
        if (!in_array($domain, domo_timer_supported_domains(), true) || $taskId <= 0) {
            domo_json_error('Attivita o modulo non valido per avviare il timer.', 422);
        }
        domo_require_permission($domain, 'operate', true);

        $taskMeta = domo_timer_load_task($pdo, $domain, $taskId);
        if ($taskMeta === null) {
            domo_json_error('Attivita non trovata.', 404);
        }

        // Sostituisce eventuale timer precedente dello stesso utente (1 timer attivo per utente)
        $pdo->prepare('DELETE FROM active_timers WHERE user_id = :uid')->execute([':uid' => $userId]);

        // Smart Countdown: usa lo storico cronometrato (ultimo o media) oppure la durata stimata manuale del task
        $prefs = domo_get_user_timer_prefs($pdo, $userId);
        $allStats = domo_get_task_time_stats($pdo, $domain);
        $taskStats = $allStats[$taskId] ?? null;
        $manualEstMin = isset($taskMeta['row']['estimated_minutes']) && (int) $taskMeta['row']['estimated_minutes'] > 0
            ? max(1, min(360, (int) $taskMeta['row']['estimated_minutes']))
            : 0;
        $autoEstFlag = !isset($taskMeta['row']['auto_estimate_from_timer'])
            || (int) $taskMeta['row']['auto_estimate_from_timer'] === 1;

        $reqMode = trim((string) ($data['countdown_mode'] ?? ''));
        if ($taskStats !== null && (int) ($taskStats['runs_count'] ?? 0) > 0 && ($autoEstFlag || $reqMode !== '')) {
            $cdMode = in_array($reqMode, ['last', 'avg', 'stopwatch'], true)
                ? $reqMode
                : $prefs['countdown_ref'];
            $targetSeconds = match ($cdMode) {
                'avg' => max(60, (int) ($taskStats['avg_seconds'] ?? ((int) $taskStats['avg_minutes'] * 60))),
                'last' => max(60, (int) ($taskStats['last_seconds'] ?? ((int) $taskStats['last_minutes'] * 60))),
                default => null,
            };
        } elseif ($manualEstMin > 0 && $reqMode !== 'stopwatch') {
            $cdMode = 'avg';
            $targetSeconds = $manualEstMin * 60;
        } else {
            $cdMode = 'stopwatch';
            $targetSeconds = null;
        }
        $alertOnZero = array_key_exists('alert_on_zero', $data)
            ? ((int) $data['alert_on_zero'] === 1 ? 1 : 0)
            : ($prefs['alert_on_zero'] ? 1 : 0);

        $ins = $pdo->prepare(
            'INSERT INTO active_timers
                (user_id, domain, task_id, task_title, room_or_zone, started_at, paused_at,
                 elapsed_seconds, paused_seconds, status, countdown_mode, target_seconds, alert_on_zero, updated_at)
             VALUES
                (:uid, :dom, :tid, :title, :rz, :started, NULL, 0, 0, \'running\', :cdm, :tsec, :aoz, :upd)'
        );
        $ins->execute([
            ':uid' => $userId,
            ':dom' => $domain,
            ':tid' => $taskId,
            ':title' => mb_substr($taskMeta['title'], 0, 191),
            ':rz' => $taskMeta['room_or_zone'] !== '' ? mb_substr($taskMeta['room_or_zone'], 0, 120) : null,
            ':started' => $now,
            ':cdm' => $cdMode,
            ':tsec' => $targetSeconds,
            ':aoz' => $alertOnZero,
            ':upd' => $now,
        ]);

        domo_json_ok([
            'active_timer' => domo_get_active_timer($pdo, $userId),
            'timer_prefs' => domo_get_user_timer_prefs($pdo, $userId),
        ]);
    }

    if ($action === 'update_prefs') {
        $prefs = domo_get_user_timer_prefs($pdo, $userId);
        $reqMode = isset($data['countdown_mode']) ? trim((string) $data['countdown_mode']) : null;
        $reqAlert = array_key_exists('alert_on_zero', $data) ? ((int) $data['alert_on_zero'] === 1 ? 1 : 0) : null;

        $newUserRef = ($reqMode === 'last' || $reqMode === 'avg') ? $reqMode : $prefs['countdown_ref'];
        $newUserAlert = $reqAlert !== null ? $reqAlert : ($prefs['alert_on_zero'] ? 1 : 0);

        $pdo->prepare(
            'UPDATE users SET timer_countdown_ref = :ref, timer_alert_on_zero = :aoz, updated_at = :upd WHERE id = :id'
        )->execute([
            ':ref' => $newUserRef,
            ':aoz' => $newUserAlert,
            ':upd' => $now,
            ':id' => $userId,
        ]);

        // Aggiorna anche l'eventuale timer attivo dell'utente in tempo reale
        $st = $pdo->prepare('SELECT * FROM active_timers WHERE user_id = :uid LIMIT 1');
        $st->execute([':uid' => $userId]);
        $tRow = $st->fetch();
        if ($tRow) {
            $tDom = (string) $tRow['domain'];
            $tId = (int) $tRow['task_id'];
            $statsMap = domo_get_task_time_stats($pdo, $tDom);
            $hSt = $statsMap[$tId] ?? null;

            $effMode = ($reqMode !== null && in_array($reqMode, ['last', 'avg', 'stopwatch'], true))
                ? $reqMode
                : (string) ($tRow['countdown_mode'] ?? 'stopwatch');
            $effTarget = null;
            if ($hSt && (int) ($hSt['runs_count'] ?? 0) > 0) {
                if ($effMode === 'avg') {
                    $effTarget = max(60, (int) ($hSt['avg_seconds'] ?? ((int) $hSt['avg_minutes'] * 60)));
                } elseif ($effMode === 'last') {
                    $effTarget = max(60, (int) ($hSt['last_seconds'] ?? ((int) $hSt['last_minutes'] * 60)));
                }
            } else {
                $effMode = 'stopwatch';
            }

            $pdo->prepare(
                'UPDATE active_timers
                 SET countdown_mode = :cdm, target_seconds = :tsec, alert_on_zero = :aoz, updated_at = :upd
                 WHERE id = :id'
            )->execute([
                ':cdm' => $effMode,
                ':tsec' => $effTarget,
                ':aoz' => $newUserAlert,
                ':upd' => $now,
                ':id' => (int) $tRow['id'],
            ]);
        }

        domo_json_ok([
            'active_timer' => domo_get_active_timer($pdo, $userId),
            'timer_prefs' => domo_get_user_timer_prefs($pdo, $userId),
        ]);
    }

    if ($action === 'pause') {
        $stmt = $pdo->prepare('SELECT * FROM active_timers WHERE user_id = :uid LIMIT 1');
        $stmt->execute([':uid' => $userId]);
        $row = $stmt->fetch();
        if (!$row) {
            domo_json_error('Nessun timer attivo da mettere in pausa.', 404);
        }

        if (($row['status'] ?? '') === 'running') {
            $newElapsed = domo_timer_compute_elapsed($row, $nowTs);
            $upd = $pdo->prepare(
                'UPDATE active_timers
                 SET elapsed_seconds = :el, paused_at = :pa, status = \'paused\', updated_at = :upd
                 WHERE id = :id'
            );
            $upd->execute([
                ':el' => $newElapsed,
                ':pa' => $now,
                ':upd' => $now,
                ':id' => (int) $row['id'],
            ]);
        }

        domo_json_ok([
            'active_timer' => domo_get_active_timer($pdo, $userId),
        ]);
    }

    if ($action === 'resume') {
        $stmt = $pdo->prepare('SELECT * FROM active_timers WHERE user_id = :uid LIMIT 1');
        $stmt->execute([':uid' => $userId]);
        $row = $stmt->fetch();
        if (!$row) {
            domo_json_error('Nessun timer in pausa da riprendere.', 404);
        }

        if (($row['status'] ?? '') === 'paused') {
            $pausedAtTs = strtotime((string) ($row['paused_at'] ?? ''));
            $extraPaused = $pausedAtTs !== false ? max(0, $nowTs - $pausedAtTs) : 0;
            $newPausedTotal = (int) ($row['paused_seconds'] ?? 0) + $extraPaused;

            $upd = $pdo->prepare(
                'UPDATE active_timers
                 SET started_at = :st, paused_at = NULL, paused_seconds = :ps, status = \'running\', updated_at = :upd
                 WHERE id = :id'
            );
            $upd->execute([
                ':st' => $now,
                ':ps' => $newPausedTotal,
                ':upd' => $now,
                ':id' => (int) $row['id'],
            ]);
        }

        domo_json_ok([
            'active_timer' => domo_get_active_timer($pdo, $userId),
        ]);
    }

    if ($action === 'cancel') {
        $pdo->prepare('DELETE FROM active_timers WHERE user_id = :uid')->execute([':uid' => $userId]);
        domo_json_ok(['active_timer' => null, 'cancelled' => true]);
    }

    if ($action === 'complete') {
        $stmt = $pdo->prepare('SELECT * FROM active_timers WHERE user_id = :uid LIMIT 1');
        $stmt->execute([':uid' => $userId]);
        $timerRow = $stmt->fetch();

        if (!$timerRow) {
            domo_json_error('Nessun timer attivo da completare.', 404);
        }

        $domain = (string) $timerRow['domain'];
        $taskId = (int) $timerRow['task_id'];
        if (!in_array($domain, domo_timer_supported_domains(), true)) {
            domo_json_error('Dominio timer non valido.', 422);
        }
        domo_require_permission($domain, 'operate', true);

        $measuredSeconds = domo_timer_compute_elapsed($timerRow, $nowTs);
        $measuredMinutes = max(1, (int) round($measuredSeconds / 60));

        // Permette all'utente di correggere i minuti nella modale di conferma
        $overrideMinRaw = $data['duration_minutes'] ?? null;
        if ($overrideMinRaw !== null && $overrideMinRaw !== '') {
            $finalMinutes = max(1, min(720, (int) round((float) str_replace(',', '.', (string) $overrideMinRaw))));
            $finalSeconds = ($finalMinutes === $measuredMinutes && $measuredSeconds > 0)
                ? $measuredSeconds
                : ($finalMinutes * 60);
        } else {
            $finalSeconds = max(60, $measuredSeconds);
            $finalMinutes = max(1, (int) round($finalSeconds / 60));
        }

        $notes = trim((string) ($data['notes'] ?? ''));
        $taskMeta = domo_timer_load_task($pdo, $domain, $taskId);
        if ($taskMeta === null) {
            $pdo->prepare('DELETE FROM active_timers WHERE id = :id')->execute([':id' => (int) $timerRow['id']]);
            domo_json_error('L\'attivita collegata non esiste piu.', 404);
        }

        $row = $taskMeta['row'];
        $today = date('Y-m-d');
        $nextDue = null;
        $roomOrZone = $taskMeta['room_or_zone'];

        $pdo->beginTransaction();
        try {
            if ($domain === 'cleaning') {
                $nextDue = domo_compute_next_due_date(
                    $today,
                    (string) $row['frequency_type'],
                    (int) $row['interval_days']
                );
                $pdo->prepare(
                    'UPDATE cleaning_tasks
                     SET last_completed_at = :done_at, last_completed_by = :done_by,
                         next_due_at = :next_due, updated_at = :upd
                     WHERE id = :id'
                )->execute([
                    ':done_at' => $now,
                    ':done_by' => $userId,
                    ':next_due' => $nextDue,
                    ':upd' => $now,
                    ':id' => $taskId,
                ]);

                $details = 'Stanza: ' . $row['room'] . ' · Durata: ' . $finalMinutes . ' min · Prossima scadenza: ' . domo_format_date($nextDue);
                if ($notes !== '') {
                    $details .= ' · Note: ' . $notes;
                }
                domo_log_history('cleaning', 'completed', $taskId, 'Pulizia svolta: ' . $row['title'], $details, $currentUser, $finalSeconds, (string) $row['room']);
            } elseif ($domain === 'maintenance') {
                $isRecurring = (int) $row['is_recurring'] === 1
                    && (string) $row['recurrence_unit'] !== 'none'
                    && (int) $row['recurrence_value'] > 0;
                if ($isRecurring) {
                    $nextDue = domo_compute_next_recurrence($today, (string) $row['recurrence_unit'], (int) $row['recurrence_value'], true);
                    $newStatus = 'pending';
                } else {
                    $nextDue = (string) $row['due_date'];
                    $newStatus = 'completed';
                }
                $pdo->prepare(
                    'UPDATE maintenance_items
                     SET status = :st, due_date = :due, last_completed_at = :done_at,
                         last_completed_by = :done_by, updated_at = :upd
                     WHERE id = :id'
                )->execute([
                    ':st' => $newStatus,
                    ':due' => $nextDue,
                    ':done_at' => $now,
                    ':done_by' => $userId,
                    ':upd' => $now,
                    ':id' => $taskId,
                ]);

                $details = 'Categoria: ' . $row['category'] . ' · Durata: ' . $finalMinutes . ' min';
                if ($isRecurring) {
                    $details .= ' · Prossima scadenza: ' . domo_format_date($nextDue);
                }
                if ($notes !== '') {
                    $details .= ' · Note: ' . $notes;
                }
                domo_log_history('maintenance', 'completed', $taskId, 'Manutenzione eseguita: ' . $row['title'], $details, $currentUser, $finalSeconds, $roomOrZone);
            } elseif ($domain === 'garden') {
                $nextDue = domo_timer_next_garden_due(
                    $today,
                    (string) $row['schedule_mode'],
                    (int) $row['interval_days'],
                    $row['active_seasons'] !== null ? (string) $row['active_seasons'] : null,
                    $row['active_months'] !== null ? (string) $row['active_months'] : null
                );
                $pdo->prepare(
                    'UPDATE garden_tasks
                     SET last_completed_at = :done_at, last_completed_by = :done_by,
                         next_due_at = :next_due, updated_at = :upd
                     WHERE id = :id'
                )->execute([
                    ':done_at' => $now,
                    ':done_by' => $userId,
                    ':next_due' => $nextDue,
                    ':upd' => $now,
                    ':id' => $taskId,
                ]);

                $details = 'Zona/Pianta: ' . $row['zone_or_plant'] . ' · Durata: ' . $finalMinutes . ' min · Prossima: ' . domo_format_date($nextDue);
                if ($notes !== '') {
                    $details .= ' · Note: ' . $notes;
                }
                domo_log_history('garden', 'completed', $taskId, 'Giardino: ' . $row['title'], $details, $currentUser, $finalSeconds, (string) $row['zone_or_plant']);
            }

            $pdo->prepare('DELETE FROM active_timers WHERE id = :id')->execute([':id' => (int) $timerRow['id']]);
            $pdo->commit();
            $syncedEstMin = domo_sync_task_estimated_minutes_from_timers($pdo, $domain, $taskId);
            try {
                domo_recurrence_rebuild_pending_for_series($pdo, $domain, $taskId, false);
            } catch (Throwable $e) {
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            domo_json_error('Errore salvataggio completamento: ' . $e->getMessage(), 500);
        }

        domo_json_ok([
            'completed' => true,
            'domain' => $domain,
            'task_id' => $taskId,
            'task_title' => $taskMeta['title'],
            'duration_seconds' => $finalSeconds,
            'duration_minutes' => $finalMinutes,
            'synced_estimated_minutes' => $syncedEstMin,
            'next_due_at' => $nextDue,
            'active_timer' => null,
            'message' => "Attivita completata e salvata ({$finalMinutes} min)!",
        ]);
    }

    domo_json_error('Azione timer non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
