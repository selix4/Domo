<?php
declare(strict_types=1);

/**
 * Domo - API Ricorrenze Avanzate: Serie Ricorrenti e Singole Occorrenze.
 *
 * Endpoints:
 * - GET  ?action=series_info&domain=...&series_id=...
 *        Restituisce dettagli serie, regola di fine e numero di occorrenze future generate.
 * - POST action=sync_window (domains?, end_date?)
 *        Estende la finestra mobile (90 giorni) delle occorrenze future.
 * - POST action=move (domain, occurrence_id, series_id, scope: 'single'|'following'|'all', due_date, due_time?, preserve_time?)
 *        Spostamento granulare stile Google Calendar con supporto Annulla (Undo).
 * - POST action=update (domain, occurrence_id, series_id, scope: 'single'|'following'|'all', title?, room?, duration_minutes?, due_time?, recurrence_end_mode?, end_after_count?, end_until_date?)
 *        Modifica granulare di una singola occorrenza o dell'intera serie.
 * - POST action=complete_occurrence (domain, occurrence_id, series_id)
 *        Completa una singola occorrenza, registra lo storico ed estende la finestra mobile.
 * - POST action=skip_occurrence (domain, occurrence_id)
 *        Salta una singola occorrenza marcandola come eccezione ('skipped').
 * - POST action=delete (domain, series_id, occurrence_id?, due_date?, scope: 'single'|'following'|'all')
 *        Eliminazione granulare stile Google Calendar: singola occorrenza, questa e successive, o tutta la serie.
 */

require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/includes/recurrence.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$currentUser = domo_require_auth(true);
$pdo = domo_db();
domo_ensure_schedule_schema($pdo);
domo_ensure_recurrence_schema($pdo);

function domo_rec_nice_date(string $isoDate): string
{
    $ts = strtotime($isoDate);
    if ($ts === false) {
        return $isoDate;
    }
    $days = ['Domenica', 'Lunedi', 'Martedi', 'Mercoledi', 'Giovedi', 'Venerdi', 'Sabato'];
    $months = [1 => 'Gen', 'Feb', 'Mar', 'Apr', 'Mag', 'Giu', 'Lug', 'Ago', 'Set', 'Ott', 'Nov', 'Dic'];
    return ($days[(int) date('w', $ts)] ?? '') . ' ' . date('j', $ts) . ' ' . ($months[(int) date('n', $ts)] ?? '');
}

function domo_rec_series_table(string $domain): string
{
    return match ($domain) {
        'cleaning' => 'cleaning_tasks',
        'maintenance' => 'maintenance_items',
        'garden' => 'garden_tasks',
        'pets' => 'pet_care_schedules',
        'personal_care' => 'personal_care_schedules',
        default => '',
    };
}

// ----------------------------------------------------------------------------
// GET: Info serie e conteggio occorrenze
// ----------------------------------------------------------------------------
if ($method === 'GET') {
    $action = trim((string) ($_GET['action'] ?? 'series_info'));
    if ($action === 'series_info') {
        $domain = trim((string) ($_GET['domain'] ?? ''));
        $seriesId = (int) ($_GET['series_id'] ?? 0);
        $table = domo_rec_series_table($domain);
        if ($table === '' || $seriesId <= 0) {
            domo_json_error('Serie non valida.', 422);
        }
        domo_require_permission($domain, 'view', true);

        $st = $pdo->prepare("SELECT * FROM {$table} WHERE id = :id LIMIT 1");
        $st->execute([':id' => $seriesId]);
        $row = $st->fetch();
        if (!$row) {
            domo_json_error('Serie non trovata.', 404);
        }
        if ($domain === 'personal_care' && !domo_personal_care_can_view_item($row, $currentUser)) {
            domo_json_error('Accesso negato a questa voce personale.', 403);
        }

        domo_recurrence_sync_series($pdo, $domain, $row, 90);

        $occStmt = $pdo->prepare(
            "SELECT id, occurrence_index, due_date, due_time, status, is_exception
             FROM task_occurrences
             WHERE domain = :dom AND series_id = :sid AND status = 'pending'
             ORDER BY due_date ASC
             LIMIT 30"
        );
        $occStmt->execute([':dom' => $domain, ':sid' => $seriesId]);
        $upcoming = $occStmt->fetchAll();

        domo_json_ok([
            'domain' => $domain,
            'series_id' => $seriesId,
            'is_recurring' => domo_series_is_recurring($domain, $row),
            'recurrence_end_mode' => (string) ($row['recurrence_end_mode'] ?? 'never'),
            'end_after_count' => $row['end_after_count'] !== null ? (int) $row['end_after_count'] : null,
            'end_until_date' => $row['end_until_date'] ?: null,
            'upcoming_count' => count($upcoming),
            'upcoming' => $upcoming,
        ]);
    }

    domo_json_error('Azione GET non supportata.', 400);
}

// ----------------------------------------------------------------------------
// POST: Spostamento / Modifica granulare / Completamento / Salto occorrenza
// ----------------------------------------------------------------------------
if ($method === 'POST') {
    domo_require_csrf(true);
    $data = domo_request_data();
    $action = trim((string) ($data['action'] ?? ''));
    $now = domo_now();
    $userId = (int) $currentUser['id'];

    if ($action === 'sync_window') {
        $reqDomains = is_array($data['domains'] ?? null)
            ? $data['domains']
            : ['cleaning', 'maintenance', 'garden', 'pets', 'personal_care'];
        $allowed = [];
        foreach ($reqDomains as $d) {
            $d = trim((string) $d);
            if (domo_rec_series_table($d) !== '' && domo_can_view($d, $currentUser)) {
                $allowed[] = $d;
            }
        }
        $endDate = trim((string) ($data['end_date'] ?? ''));
        domo_recurrence_ensure_window($pdo, $allowed, preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate) ? $endDate : null, 90);
        domo_json_ok(['synced' => true, 'domains' => $allowed]);
    }

    $domain = trim((string) ($data['domain'] ?? ''));
    $table = domo_rec_series_table($domain);
    if ($table === '') {
        domo_json_error('Modulo non valido.', 422);
    }
    domo_require_permission($domain, 'operate', true);

    $occurrenceId = (int) ($data['occurrence_id'] ?? 0);
    $seriesId = (int) ($data['series_id'] ?? $data['id'] ?? 0);

    // Risolvi occorrenza e serie padre
    $occRow = null;
    if ($occurrenceId > 0) {
        $oSt = $pdo->prepare('SELECT * FROM task_occurrences WHERE id = :oid AND domain = :dom LIMIT 1');
        $oSt->execute([':oid' => $occurrenceId, ':dom' => $domain]);
        $occRow = $oSt->fetch() ?: null;
        if ($occRow && $seriesId <= 0) {
            $seriesId = (int) $occRow['series_id'];
        }
    }

    if ($seriesId <= 0) {
        domo_json_error('Identificativo serie o occorrenza mancante.', 422);
    }

    $sSt = $pdo->prepare("SELECT * FROM {$table} WHERE id = :id LIMIT 1");
    $sSt->execute([':id' => $seriesId]);
    $seriesRow = $sSt->fetch();
    if (!$seriesRow) {
        domo_json_error('Serie attivita non trovata.', 404);
    }
    if ($domain === 'personal_care' && !domo_personal_care_can_operate_item($pdo, $seriesRow, $currentUser)) {
        domo_json_error('Non hai i permessi per modificare questa voce personale.', 403);
    }

    // ------------------------------------------------------------------------
    // 1. MOVE granulare (single | following | all)
    // ------------------------------------------------------------------------
    if ($action === 'move') {
        $scope = trim((string) ($data['scope'] ?? 'single'));
        if (!in_array($scope, ['single', 'following', 'all'], true)) {
            $scope = 'single';
        }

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
                domo_json_error('Orario non valido (usa HH:MM).', 422);
            }
        }

        $baseSched = domo_series_base_schedule($domain, $seriesRow);
        $oldDate = $occRow ? (string) $occRow['due_date'] : $baseSched['date'];
        $oldTime = $occRow
            ? domo_normalize_time($occRow['due_time'] !== null ? (string) $occRow['due_time'] : null)
            : $baseSched['time'];
        $finalTime = $preserveTime ? $oldTime : $newTime;

        $oldTs = strtotime($oldDate);
        $newTs = strtotime($newDate);
        $deltaDays = ($oldTs !== false && $newTs !== false) ? (int) round(($newTs - $oldTs) / 86400) : 0;

        $pdo->beginTransaction();
        try {
            if ($scope === 'single' && $occRow) {
                // Solo questa occorrenza -> marcata come eccezione
                $pdo->prepare(
                    'UPDATE task_occurrences
                     SET due_date = :dd, due_time = :dt, is_exception = 1, updated_at = :u
                     WHERE id = :oid'
                )->execute([
                    ':dd' => $newDate,
                    ':dt' => $finalTime,
                    ':u' => $now,
                    ':oid' => (int) $occRow['id'],
                ]);

                // Se non e una serie ricorrente, aggiorna anche la riga padre
                if (!domo_series_is_recurring($domain, $seriesRow)) {
                    if ($domain === 'maintenance') {
                        $pdo->prepare('UPDATE maintenance_items SET due_date = :d, due_time = :t, updated_at = :u WHERE id = :id')
                            ->execute([':d' => $newDate, ':t' => $finalTime, ':u' => $now, ':id' => $seriesId]);
                    } elseif ($domain === 'pets') {
                        $dtStr = $newDate . ' ' . ($finalTime ?: '00:00') . ':00';
                        $pdo->prepare('UPDATE pet_care_schedules SET next_due_at = :dt, updated_at = :u WHERE id = :id')
                            ->execute([':dt' => $dtStr, ':u' => $now, ':id' => $seriesId]);
                    } elseif ($domain === 'cleaning') {
                        $pdo->prepare('UPDATE cleaning_tasks SET next_due_at = :d, due_time = :t, updated_at = :u WHERE id = :id')
                            ->execute([':d' => $newDate, ':t' => $finalTime, ':u' => $now, ':id' => $seriesId]);
                    } elseif ($domain === 'garden') {
                        $pdo->prepare('UPDATE garden_tasks SET next_due_at = :d, due_time = :t, updated_at = :u WHERE id = :id')
                            ->execute([':d' => $newDate, ':t' => $finalTime, ':u' => $now, ':id' => $seriesId]);
                    } elseif ($domain === 'personal_care') {
                        $dtStr = $newDate . ' ' . ($finalTime ?: '00:00') . ':00';
                        $pdo->prepare('UPDATE personal_care_schedules SET next_due_at = :dt, due_time = :t, updated_at = :u WHERE id = :id')
                            ->execute([':dt' => $dtStr, ':t' => $finalTime, ':u' => $now, ':id' => $seriesId]);
                    }
                }
            } elseif ($scope === 'following') {
                // Questa e tutte le successive non ancora completate
                $pivotOrig = $occRow ? (string) $occRow['original_due_date'] : $oldDate;
                $pdo->prepare(
                    "DELETE FROM task_occurrences
                     WHERE domain = :dom AND series_id = :sid AND status = 'pending' AND original_due_date >= :piv"
                )->execute([':dom' => $domain, ':sid' => $seriesId, ':piv' => $pivotOrig]);

                // Aggiorna orario base e data ancora se questa era la prima pendente
                if ($domain === 'cleaning') {
                    $pdo->prepare('UPDATE cleaning_tasks SET due_time = :t, next_due_at = CASE WHEN next_due_at >= :piv THEN :nd ELSE next_due_at END, updated_at = :u WHERE id = :id')
                        ->execute([':t' => $finalTime, ':piv' => $pivotOrig, ':nd' => $newDate, ':u' => $now, ':id' => $seriesId]);
                } elseif ($domain === 'maintenance') {
                    $pdo->prepare('UPDATE maintenance_items SET due_time = :t, due_date = CASE WHEN due_date >= :piv THEN :nd ELSE due_date END, updated_at = :u WHERE id = :id')
                        ->execute([':t' => $finalTime, ':piv' => $pivotOrig, ':nd' => $newDate, ':u' => $now, ':id' => $seriesId]);
                } elseif ($domain === 'garden') {
                    $pdo->prepare('UPDATE garden_tasks SET due_time = :t, next_due_at = CASE WHEN next_due_at >= :piv THEN :nd ELSE next_due_at END, updated_at = :u WHERE id = :id')
                        ->execute([':t' => $finalTime, ':piv' => $pivotOrig, ':nd' => $newDate, ':u' => $now, ':id' => $seriesId]);
                } elseif ($domain === 'pets') {
                    $dtStr = $newDate . ' ' . ($finalTime ?: '00:00') . ':00';
                    $pdo->prepare('UPDATE pet_care_schedules SET next_due_at = :dt, updated_at = :u WHERE id = :id')
                        ->execute([':dt' => $dtStr, ':u' => $now, ':id' => $seriesId]);
                } elseif ($domain === 'personal_care') {
                    $dtStr = $newDate . ' ' . ($finalTime ?: '00:00') . ':00';
                    $pdo->prepare('UPDATE personal_care_schedules SET next_due_at = :dt, due_time = :t, updated_at = :u WHERE id = :id')
                        ->execute([':dt' => $dtStr, ':t' => $finalTime, ':u' => $now, ':id' => $seriesId]);
                }

                // Ricarica la serie aggiornata e rigenera da $newDate
                $sSt->execute([':id' => $seriesId]);
                $freshSeries = $sSt->fetch();
                if ($freshSeries) {
                    // Temporaneamente imposta ancora su $newDate per rigenerare da qui in avanti
                    if ($domain === 'maintenance') {
                        $freshSeries['due_date'] = $newDate;
                    } elseif ($domain === 'pets') {
                        $freshSeries['next_due_at'] = $newDate . ' ' . ($finalTime ?: '00:00') . ':00';
                    } elseif ($domain === 'personal_care') {
                        $freshSeries['next_due_at'] = $newDate . ' ' . ($finalTime ?: '00:00') . ':00';
                        $freshSeries['due_time'] = $finalTime;
                    } else {
                        $freshSeries['next_due_at'] = $newDate;
                    }
                    domo_recurrence_sync_series($pdo, $domain, $freshSeries, 90);
                }
            } else {
                // 'all': Tutta la serie attiva (sposta ancora di deltaDays + aggiorna orario base e tutte le pendenti)
                $shiftedAnchor = $deltaDays !== 0
                    ? date('Y-m-d', strtotime($baseSched['date'] . ($deltaDays >= 0 ? " +{$deltaDays} days" : " {$deltaDays} days")))
                    : $baseSched['date'];

                if ($domain === 'cleaning') {
                    $pdo->prepare('UPDATE cleaning_tasks SET next_due_at = :d, due_time = :t, updated_at = :u WHERE id = :id')
                        ->execute([':d' => $shiftedAnchor, ':t' => $finalTime, ':u' => $now, ':id' => $seriesId]);
                } elseif ($domain === 'maintenance') {
                    $pdo->prepare('UPDATE maintenance_items SET due_date = :d, due_time = :t, updated_at = :u WHERE id = :id')
                        ->execute([':d' => $shiftedAnchor, ':t' => $finalTime, ':u' => $now, ':id' => $seriesId]);
                } elseif ($domain === 'garden') {
                    $pdo->prepare('UPDATE garden_tasks SET next_due_at = :d, due_time = :t, updated_at = :u WHERE id = :id')
                        ->execute([':d' => $shiftedAnchor, ':t' => $finalTime, ':u' => $now, ':id' => $seriesId]);
                } elseif ($domain === 'pets') {
                    $dtStr = $shiftedAnchor . ' ' . ($finalTime ?: '00:00') . ':00';
                    $pdo->prepare('UPDATE pet_care_schedules SET next_due_at = :dt, updated_at = :u WHERE id = :id')
                        ->execute([':dt' => $dtStr, ':u' => $now, ':id' => $seriesId]);
                } elseif ($domain === 'personal_care') {
                    $dtStr = $shiftedAnchor . ' ' . ($finalTime ?: '00:00') . ':00';
                    $pdo->prepare('UPDATE personal_care_schedules SET next_due_at = :dt, due_time = :t, updated_at = :u WHERE id = :id')
                        ->execute([':dt' => $dtStr, ':t' => $finalTime, ':u' => $now, ':id' => $seriesId]);
                }

                domo_recurrence_rebuild_pending_for_series($pdo, $domain, $seriesId, true);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            domo_json_error('Errore durante lo spostamento della ricorrenza: ' . $e->getMessage(), 500);
        }

        $scopeLabel = match ($scope) {
            'following' => ' (questa e successive)',
            'all' => ' (tutta la serie)',
            default => '',
        };
        $msg = 'Spostata a ' . domo_rec_nice_date($newDate)
            . ($finalTime ? ', ore ' . $finalTime : ' (tutto il giorno)')
            . $scopeLabel;

        domo_json_ok([
            'moved' => true,
            'scope' => $scope,
            'domain' => $domain,
            'series_id' => $seriesId,
            'occurrence_id' => $occRow ? (int) $occRow['id'] : 0,
            'due_date' => $newDate,
            'due_time' => $finalTime,
            'previous' => [
                'due_date' => $oldDate,
                'due_time' => $oldTime,
            ],
            'message' => $msg,
        ]);
    }

    // ------------------------------------------------------------------------
    // 2. COMPLETE_OCCURRENCE: completa una singola occorrenza e avanza la serie
    // ------------------------------------------------------------------------
    if ($action === 'complete_occurrence') {
        $today = date('Y-m-d');
        $pdo->beginTransaction();
        try {
            if ($occRow) {
                $pdo->prepare(
                    "UPDATE task_occurrences
                     SET status = 'completed', completed_at = :ca, completed_by = :cb, updated_at = :u
                     WHERE id = :oid"
                )->execute([':ca' => $now, ':cb' => $userId, ':u' => $now, ':oid' => (int) $occRow['id']]);
            }

            // Assicura che la finestra futura 90 giorni resti popolata prima di calcolare la prossima scadenza
            domo_recurrence_sync_series($pdo, $domain, $seriesRow, 90);
            $nextDate = domo_recurrence_advance_parent_from_occurrences($pdo, $domain, $seriesId);

            // Aggiorna anche last_completed_at / last_done_at e registra storico operativo
            $title = (string) ($occRow['override_title'] ?: ($seriesRow['title'] ?? 'Attivita'));
            if ($domain === 'cleaning') {
                $pdo->prepare('UPDATE cleaning_tasks SET last_completed_at = :ca, last_completed_by = :cb, updated_at = :u WHERE id = :id')
                    ->execute([':ca' => $now, ':cb' => $userId, ':u' => $now, ':id' => $seriesId]);
                $det = (!empty($seriesRow['room']) ? 'Stanza: ' . $seriesRow['room'] . ' · ' : '')
                    . ($nextDate ? 'Prossima: ' . domo_format_date($nextDate) : 'Serie completata');
                domo_log_history('cleaning', 'completed', $seriesId, $title, $det, $currentUser, null, (string) ($seriesRow['room'] ?? ''));
            } elseif ($domain === 'maintenance') {
                $pdo->prepare('UPDATE maintenance_items SET last_completed_at = :ca, last_completed_by = :cb, updated_at = :u WHERE id = :id')
                    ->execute([':ca' => $now, ':cb' => $userId, ':u' => $now, ':id' => $seriesId]);
                $det = 'Categoria: ' . ($seriesRow['category'] ?? 'Casa') . ($nextDate ? ' · Prossima: ' . domo_format_date($nextDate) : '');
                domo_log_history('maintenance', 'completed', $seriesId, $title, $det, $currentUser, null, (string) ($seriesRow['room'] ?? ''));
            } elseif ($domain === 'garden') {
                $pdo->prepare('UPDATE garden_tasks SET last_completed_at = :ca, last_completed_by = :cb, updated_at = :u WHERE id = :id')
                    ->execute([':ca' => $now, ':cb' => $userId, ':u' => $now, ':id' => $seriesId]);
                $det = 'Zona: ' . ($seriesRow['zone_or_plant'] ?? 'Giardino') . ($nextDate ? ' · Prossima: ' . domo_format_date($nextDate) : ' · Serie completata');
                domo_log_history('garden', 'completed', $seriesId, $title, $det, $currentUser, null, (string) ($seriesRow['zone_or_plant'] ?? ''));
            } elseif ($domain === 'pets') {
                $pdo->prepare('UPDATE pet_care_schedules SET last_done_at = :ca, last_done_by = :cb, updated_at = :u WHERE id = :id')
                    ->execute([':ca' => $now, ':cb' => $userId, ':u' => $now, ':id' => $seriesId]);
                $det = $nextDate ? ('Prossima: ' . domo_format_date($nextDate)) : 'Ciclo completato';
                domo_log_history('pets', 'administered', $seriesId, $title, $det, $currentUser);
            } elseif ($domain === 'personal_care') {
                domo_ensure_personal_care_schema($pdo);
                $pdo->prepare('UPDATE personal_care_schedules SET last_done_at = :ca, last_done_by = :cb, updated_at = :u WHERE id = :id')
                    ->execute([':ca' => $now, ':cb' => $userId, ':u' => $now, ':id' => $seriesId]);
                $stockRes = domo_personal_care_decrement_stock($pdo, $seriesRow, $userId, $now);
                $detParts = [
                    'Categoria: ' . (string) ($seriesRow['care_type'] ?? 'Terapie & Farmaci'),
                    $nextDate ? ('Prossima: ' . domo_format_date($nextDate)) : 'Ciclo completato',
                ];
                if ($stockRes['stock_message'] !== '') {
                    $detParts[] = $stockRes['stock_message'];
                }
                $pdo->prepare(
                    'INSERT INTO operational_history
                        (domain, action_type, entity_id, title, details, performed_by, performed_by_name, performed_at, is_private, owner_user_id)
                     VALUES
                        (\'personal_care\', \'completed\', :ref, :title, :det, :uid, :uname, :at, :priv, :owner)'
                )->execute([
                    ':ref' => $seriesId,
                    ':title' => mb_substr('Cura Persona: ' . $title, 0, 191),
                    ':det' => implode(' · ', $detParts),
                    ':uid' => $userId,
                    ':uname' => (string) ($currentUser['display_name'] ?? $currentUser['username'] ?? 'Utente'),
                    ':at' => $now,
                    ':priv' => (int) ($seriesRow['is_private'] ?? 1),
                    ':owner' => (int) ($seriesRow['owner_user_id'] ?? $userId),
                ]);
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            domo_json_error('Errore completamento occorrenza: ' . $e->getMessage(), 500);
        }

        domo_json_ok([
            'completed' => true,
            'next_due_at' => $nextDate,
            'message' => $nextDate
                ? 'Completata! Prossima occorrenza: ' . domo_format_date($nextDate)
                : 'Occorrenza completata (fine serie raggiunta).',
        ]);
    }

    // ------------------------------------------------------------------------
    // 3. SKIP_OCCURRENCE: salta una singola occorrenza senza alterare la serie
    // ------------------------------------------------------------------------
    if ($action === 'skip_occurrence') {
        if (!$occRow) {
            domo_json_error('Occorrenza non trovata.', 404);
        }
        $pdo->prepare(
            "UPDATE task_occurrences
             SET status = 'skipped', is_exception = 1, updated_at = :u
             WHERE id = :oid"
        )->execute([':u' => $now, ':oid' => (int) $occRow['id']]);

        domo_recurrence_sync_series($pdo, $domain, $seriesRow, 90);
        $nextDate = domo_recurrence_advance_parent_from_occurrences($pdo, $domain, $seriesId);

        domo_json_ok([
            'skipped' => true,
            'next_due_at' => $nextDate,
            'message' => 'Occorrenza saltata per questa data.',
        ]);
    }

    // ------------------------------------------------------------------------
    // 4. DELETE granulare (single | following | all) stile Google Calendar
    // ------------------------------------------------------------------------
    if ($action === 'delete') {
        $scope = trim((string) ($data['scope'] ?? 'all'));
        if (!in_array($scope, ['single', 'following', 'all'], true)) {
            $scope = 'all';
        }

        $isRecurring = domo_series_is_recurring($domain, $seriesRow);
        if (!$isRecurring) {
            $scope = 'all';
        }

        $baseSched = domo_series_base_schedule($domain, $seriesRow);
        $reqDate = trim((string) ($data['due_date'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $reqDate)) {
            $reqDate = $baseSched['date'];
        }

        // Assicura che le occorrenze siano materializzate se la chiamata proviene dalla vista elenco (senza occurrence_id)
        if ($scope !== 'all' && !$occRow) {
            domo_recurrence_sync_series($pdo, $domain, $seriesRow, 90);
            $findOcc = $pdo->prepare(
                "SELECT * FROM task_occurrences
                 WHERE domain = :dom AND series_id = :sid AND status = 'pending' AND due_date = :dd
                 ORDER BY id ASC
                 LIMIT 1"
            );
            $findOcc->execute([':dom' => $domain, ':sid' => $seriesId, ':dd' => $reqDate]);
            $occRow = $findOcc->fetch() ?: null;
            if (!$occRow) {
                $findFirst = $pdo->prepare(
                    "SELECT * FROM task_occurrences
                     WHERE domain = :dom AND series_id = :sid AND status = 'pending'
                     ORDER BY due_date ASC, id ASC
                     LIMIT 1"
                );
                $findFirst->execute([':dom' => $domain, ':sid' => $seriesId]);
                $occRow = $findFirst->fetch() ?: null;
            }
        }

        $nextDate = null;
        $seriesClosed = false;

        $pdo->beginTransaction();
        try {
            if ($scope === 'single') {
                if ($occRow) {
                    $pdo->prepare(
                        "UPDATE task_occurrences
                         SET status = 'skipped', is_exception = 1, updated_at = :u
                         WHERE id = :oid"
                    )->execute([':u' => $now, ':oid' => (int) $occRow['id']]);
                }

                // Estende la finestra mobile se necessario prima di calcolare la prossima scadenza
                domo_recurrence_sync_series($pdo, $domain, $seriesRow, 90);
                $nextDate = domo_recurrence_advance_parent_from_occurrences($pdo, $domain, $seriesId);
                $seriesClosed = ($nextDate === null);
            } elseif ($scope === 'following') {
                $pivotDate = $occRow ? (string) $occRow['due_date'] : $reqDate;
                $pivotOrig = $occRow ? (string) $occRow['original_due_date'] : $pivotDate;
                $prevDay = date('Y-m-d', strtotime($pivotDate . ' -1 day'));

                // Elimina tutte le occorrenze future pendenti da questa data in avanti (preserva storico passato)
                $pdo->prepare(
                    "DELETE FROM task_occurrences
                     WHERE domain = :dom AND series_id = :sid AND status = 'pending'
                       AND (due_date >= :piv1 OR original_due_date >= :piv2)"
                )->execute([
                    ':dom' => $domain,
                    ':sid' => $seriesId,
                    ':piv1' => $pivotDate,
                    ':piv2' => $pivotOrig,
                ]);

                // Imposta la fine serie al giorno precedente
                $pdo->prepare(
                    "UPDATE {$table}
                     SET recurrence_end_mode = 'until_date',
                         end_until_date = :until_d,
                         end_after_count = NULL,
                         updated_at = :u
                     WHERE id = :id"
                )->execute([
                    ':until_d' => $prevDay,
                    ':u' => $now,
                    ':id' => $seriesId,
                ]);

                // Riallinea il padre: se non restano occorrenze pendenti prima del taglio, chiude/disattiva la serie
                $nextDate = domo_recurrence_advance_parent_from_occurrences($pdo, $domain, $seriesId);
                $seriesClosed = ($nextDate === null);
                if ($seriesClosed && in_array($domain, ['cleaning', 'maintenance', 'garden'], true)) {
                    try {
                        $pdo->prepare('DELETE FROM active_timers WHERE domain = :dom AND task_id = :tid')
                            ->execute([':dom' => $domain, ':tid' => $seriesId]);
                    } catch (Throwable $e) {
                    }
                }
            } else {
                // 'all': elimina definitivamente la serie e tutte le occorrenze collegate
                $pdo->prepare('DELETE FROM task_occurrences WHERE domain = :dom AND series_id = :sid')
                    ->execute([':dom' => $domain, ':sid' => $seriesId]);
                if (in_array($domain, ['cleaning', 'maintenance', 'garden'], true)) {
                    try {
                        $pdo->prepare('DELETE FROM active_timers WHERE domain = :dom AND task_id = :tid')
                            ->execute([':dom' => $domain, ':tid' => $seriesId]);
                    } catch (Throwable $e) {
                    }
                }
                $pdo->prepare("DELETE FROM {$table} WHERE id = :id")->execute([':id' => $seriesId]);
                $seriesClosed = true;
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            domo_json_error('Errore durante l\'eliminazione: ' . $e->getMessage(), 500);
        }

        $msg = match ($scope) {
            'single' => $nextDate
                ? 'Occorrenza eliminata. Prossima: ' . domo_format_date($nextDate) . '.'
                : 'Occorrenza eliminata (fine serie raggiunta).',
            'following' => $seriesClosed
                ? 'Questa occorrenza e le successive eliminate (serie chiusa, storico conservato).'
                : 'Occorrenze eliminate a partire da ' . domo_rec_nice_date($pivotDate ?? $reqDate) . ' (storico conservato).',
            default => $isRecurring ? 'Intera serie ricorrente eliminata.' : 'Attivita eliminata.',
        };

        domo_json_ok([
            'deleted' => true,
            'scope' => $scope,
            'domain' => $domain,
            'series_id' => $seriesId,
            'next_due_at' => $nextDate,
            'series_closed' => $seriesClosed,
            'message' => $msg,
        ]);
    }

    domo_json_error('Azione ricorrenza non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
