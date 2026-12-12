<?php
declare(strict_types=1);

/**
 * Domo - Motore Ricorrenze Avanzate: Serie Ricorrenti e Singole Occorrenze (MySQL 8 + SQLite 3).
 *
 * Architettura:
 * - Le tabelle operative (cleaning_tasks, maintenance_items, garden_tasks, pet_care_schedules)
 *   fungono da definizione della SERIE (titolo, regola ricorrenza, stanza/categoria, orario base,
 *   condizione di fine: 'never' | 'after_count' | 'until_date').
 * - La tabella `task_occurrences` materializza le singole occorrenze future su una finestra mobile
 *   di 90 giorni (o fino al limite configurato), con flag `is_exception`, `due_date`, `due_time`,
 *   `status` ('pending' | 'completed' | 'skipped') e override opzionali.
 * - Consente spostamento/modifica granulare stile Google Calendar:
 *     1) 'single'    : Solo questa occorrenza (eccezione singola)
 *     2) 'following' : Questa e le successive (ricalcola le future non completate)
 *     3) 'all'       : Tutta la serie attiva
 */

/**
 * Assicura in modo idempotente la tabella task_occurrences e le colonne di fine ricorrenza
 * su cleaning_tasks, maintenance_items, garden_tasks e pet_care_schedules (MySQL + SQLite).
 */
function domo_ensure_recurrence_schema(PDO $pdo): bool
{
    static $checked = false;
    static $ready = false;
    if ($checked) {
        return $ready;
    }
    $checked = true;

    try {
        $driver = domo_db_driver();

        if ($driver === 'sqlite') {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS task_occurrences (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    domain TEXT NOT NULL,
                    series_id INTEGER NOT NULL,
                    occurrence_index INTEGER NOT NULL DEFAULT 1,
                    due_date TEXT NOT NULL,
                    due_time TEXT NULL DEFAULT NULL,
                    original_due_date TEXT NOT NULL,
                    status TEXT NOT NULL DEFAULT 'pending',
                    is_exception INTEGER NOT NULL DEFAULT 0,
                    override_title TEXT NULL DEFAULT NULL,
                    override_room TEXT NULL DEFAULT NULL,
                    override_duration INTEGER NULL DEFAULT NULL,
                    completed_at TEXT NULL DEFAULT NULL,
                    completed_by INTEGER NULL DEFAULT NULL,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL,
                    UNIQUE (domain, series_id, original_due_date)
                )"
            );
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_task_occ_range ON task_occurrences (domain, status, due_date)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_task_occ_series ON task_occurrences (domain, series_id, due_date)');

            $addSqliteCol = static function (PDO $db, string $table, string $col, string $def): void {
                $cols = $db->query("PRAGMA table_info({$table})")->fetchAll();
                foreach ($cols as $c) {
                    if (strtolower((string) ($c['name'] ?? '')) === strtolower($col)) {
                        return;
                    }
                }
                $db->exec("ALTER TABLE {$table} ADD COLUMN {$col} {$def}");
            };

            foreach (['cleaning_tasks', 'maintenance_items', 'garden_tasks', 'pet_care_schedules'] as $tbl) {
                $addSqliteCol($pdo, $tbl, 'recurrence_end_mode', "TEXT NOT NULL DEFAULT 'never'");
                $addSqliteCol($pdo, $tbl, 'end_after_count', 'INTEGER NULL DEFAULT NULL');
                $addSqliteCol($pdo, $tbl, 'end_until_date', 'TEXT NULL DEFAULT NULL');
            }
        } else {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS task_occurrences (
                    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    domain VARCHAR(24) NOT NULL,
                    series_id INT UNSIGNED NOT NULL,
                    occurrence_index INT UNSIGNED NOT NULL DEFAULT 1,
                    due_date DATE NOT NULL,
                    due_time VARCHAR(5) NULL DEFAULT NULL,
                    original_due_date DATE NOT NULL,
                    status VARCHAR(20) NOT NULL DEFAULT 'pending',
                    is_exception TINYINT(1) NOT NULL DEFAULT 0,
                    override_title VARCHAR(191) NULL DEFAULT NULL,
                    override_room VARCHAR(120) NULL DEFAULT NULL,
                    override_duration SMALLINT UNSIGNED NULL DEFAULT NULL,
                    completed_at DATETIME NULL DEFAULT NULL,
                    completed_by INT UNSIGNED NULL DEFAULT NULL,
                    created_at DATETIME NOT NULL,
                    updated_at DATETIME NOT NULL,
                    PRIMARY KEY (id),
                    UNIQUE KEY uq_task_occ_orig (domain, series_id, original_due_date),
                    KEY idx_task_occ_range (domain, status, due_date),
                    KEY idx_task_occ_series (domain, series_id, due_date)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );

            $addMysqlCol = static function (PDO $db, string $table, string $col, string $def): void {
                $s = $db->prepare(
                    'SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
                );
                $s->execute([':t' => $table, ':c' => $col]);
                if ((int) $s->fetchColumn() === 0) {
                    $db->exec("ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$def}");
                }
            };

            foreach (['cleaning_tasks', 'maintenance_items', 'garden_tasks', 'pet_care_schedules'] as $tbl) {
                $addMysqlCol($pdo, $tbl, 'recurrence_end_mode', "VARCHAR(20) NOT NULL DEFAULT 'never'");
                $addMysqlCol($pdo, $tbl, 'end_after_count', 'INT UNSIGNED NULL DEFAULT NULL');
                $addMysqlCol($pdo, $tbl, 'end_until_date', 'DATE NULL DEFAULT NULL');
            }
        }

        $ready = true;
    } catch (Throwable $e) {
        error_log('[Domo Recurrence Schema] ' . $e->getMessage());
        $ready = false;
    }

    return $ready;
}

/**
 * Normalizza i parametri di fine ricorrenza provenienti da un form/API.
 *
 * @param array<string, mixed> $data
 * @return array{mode: string, after_count: ?int, until_date: ?string}
 */
function domo_parse_recurrence_end(array $data): array
{
    $mode = trim((string) ($data['recurrence_end_mode'] ?? 'never'));
    if (!in_array($mode, ['never', 'after_count', 'until_date'], true)) {
        $mode = 'never';
    }

    $afterCount = null;
    $untilDate = null;

    if ($mode === 'after_count') {
        $cnt = (int) ($data['end_after_count'] ?? 0);
        if ($cnt > 0) {
            $afterCount = max(1, min(365, $cnt));
        } else {
            $mode = 'never';
        }
    } elseif ($mode === 'until_date') {
        $raw = trim((string) ($data['end_until_date'] ?? ''));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            $untilDate = $raw;
        } else {
            $mode = 'never';
        }
    }

    return [
        'mode' => $mode,
        'after_count' => $afterCount,
        'until_date' => $untilDate,
    ];
}

/**
 * Indica se una riga sorgente rappresenta una serie ricorrente (piu occorrenze) o un'attivita singola.
 *
 * @param array<string, mixed> $row
 */
function domo_series_is_recurring(string $domain, array $row): bool
{
    if ($domain === 'cleaning') {
        return true;
    }
    if ($domain === 'garden') {
        return max(0, (int) ($row['interval_days'] ?? 0)) > 0;
    }
    if ($domain === 'maintenance' || $domain === 'pets' || $domain === 'personal_care') {
        return (int) ($row['is_recurring'] ?? 0) === 1
            && (string) ($row['recurrence_unit'] ?? 'none') !== 'none'
            && (int) ($row['recurrence_value'] ?? 0) > 0;
    }
    return false;
}

/**
 * Calcola la data (YYYY-MM-DD) della prossima occorrenza di giardino (incluso filtro stagionale).
 */
function domo_recurrence_garden_step(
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
 * Calcola la data (YYYY-MM-DD) della prossima occorrenza successiva a $fromDate.
 * Restituisce null se la serie non e ricorrente.
 *
 * @param array<string, mixed> $row
 */
function domo_recurrence_next_date(string $domain, array $row, string $fromDate): ?string
{
    if (!domo_series_is_recurring($domain, $row)) {
        return null;
    }

    if ($domain === 'cleaning') {
        return domo_compute_next_due_date(
            $fromDate,
            (string) ($row['frequency_type'] ?? 'weekly'),
            max(1, (int) ($row['interval_days'] ?? 7))
        );
    }

    if ($domain === 'maintenance') {
        return domo_compute_next_recurrence(
            $fromDate,
            (string) ($row['recurrence_unit'] ?? 'months'),
            max(1, (int) ($row['recurrence_value'] ?? 1)),
            true
        );
    }

    if ($domain === 'garden') {
        return domo_recurrence_garden_step(
            $fromDate,
            (string) ($row['schedule_mode'] ?? 'interval'),
            max(1, (int) ($row['interval_days'] ?? 7)),
            $row['active_seasons'] !== null ? (string) $row['active_seasons'] : null,
            $row['active_months'] !== null ? (string) $row['active_months'] : null
        );
    }

    if ($domain === 'pets' || $domain === 'personal_care') {
        $unit = (string) ($row['recurrence_unit'] ?? 'days');
        $val = max(1, (int) ($row['recurrence_value'] ?? 1));
        if ($unit === 'hours') {
            // Per terapie a ore, proietta almeno al giorno successivo nella griglia calendario
            $daysStep = max(1, (int) ceil($val / 24));
            return (new DateTimeImmutable($fromDate))->modify("+{$daysStep} days")->format('Y-m-d');
        }
        return domo_compute_next_recurrence($fromDate, $unit, $val, true);
    }

    return null;
}

/**
 * Estrae data base (YYYY-MM-DD) e ora base (?HH:MM) di una riga serie.
 *
 * @param array<string, mixed> $row
 * @return array{date: string, time: ?string}
 */
function domo_series_base_schedule(string $domain, array $row): array
{
    if ($domain === 'maintenance') {
        return [
            'date' => substr((string) ($row['due_date'] ?? date('Y-m-d')), 0, 10),
            'time' => domo_normalize_time($row['due_time'] !== null ? (string) $row['due_time'] : null),
        ];
    }
    if ($domain === 'pets') {
        $dt = (string) ($row['next_due_at'] ?? date('Y-m-d 09:00:00'));
        $hm = substr($dt, 11, 5);
        return [
            'date' => substr($dt, 0, 10),
            'time' => ($hm === '' || $hm === '00:00') ? null : domo_normalize_time($hm),
        ];
    }
    if ($domain === 'personal_care') {
        $dt = (string) ($row['next_due_at'] ?? date('Y-m-d 09:00:00'));
        $explicit = isset($row['due_time']) && $row['due_time'] !== null && trim((string) $row['due_time']) !== ''
            ? domo_normalize_time((string) $row['due_time'])
            : null;
        $hm = substr($dt, 11, 5);
        $fallback = ($hm === '' || $hm === '00:00') ? null : domo_normalize_time($hm);
        return [
            'date' => substr($dt, 0, 10),
            'time' => $explicit ?? $fallback,
        ];
    }
    return [
        'date' => substr((string) ($row['next_due_at'] ?? date('Y-m-d')), 0, 10),
        'time' => domo_normalize_time($row['due_time'] !== null ? (string) $row['due_time'] : null),
    ];
}

/**
 * Materializza/estende in modo idempotente le occorrenze future di una singola serie
 * su una finestra mobile (default 90 giorni) rispettando end_after_count e end_until_date.
 * Non sovrascrive mai occorrenze marcate come eccezione (is_exception = 1) o gia completate/saltate.
 *
 * @param array<string, mixed> $seriesRow
 */
function domo_recurrence_sync_series(
    PDO $pdo,
    string $domain,
    array $seriesRow,
    int $windowDays = 90,
    ?string $minWindowEnd = null
): void {
    if (!domo_ensure_recurrence_schema($pdo)) {
        return;
    }

    $seriesId = (int) ($seriesRow['id'] ?? 0);
    if ($seriesId <= 0) {
        return;
    }

    $base = domo_series_base_schedule($domain, $seriesRow);
    $anchorDate = $base['date'];
    $baseTime = $base['time'];
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $anchorDate)) {
        return;
    }

    $isRecurring = domo_series_is_recurring($domain, $seriesRow);
    $endMode = (string) ($seriesRow['recurrence_end_mode'] ?? 'never');
    $endAfter = isset($seriesRow['end_after_count']) && (int) $seriesRow['end_after_count'] > 0
        ? (int) $seriesRow['end_after_count']
        : null;
    $endUntil = !empty($seriesRow['end_until_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $seriesRow['end_until_date'])
        ? (string) $seriesRow['end_until_date']
        : null;

    $defaultEnd = date('Y-m-d', strtotime('+' . max(30, $windowDays) . ' days'));
    $windowEnd = ($minWindowEnd !== null && $minWindowEnd > $defaultEnd) ? $minWindowEnd : $defaultEnd;
    if ($endMode === 'until_date' && $endUntil !== null && $endUntil < $windowEnd) {
        $windowEnd = $endUntil;
    }

    // Carica occorrenze gia esistenti per la serie (indicizzate per original_due_date)
    $st = $pdo->prepare(
        'SELECT id, occurrence_index, due_date, due_time, original_due_date, status, is_exception
         FROM task_occurrences
         WHERE domain = :dom AND series_id = :sid
         ORDER BY original_due_date ASC'
    );
    $st->execute([':dom' => $domain, ':sid' => $seriesId]);
    $existingByOrig = [];
    $completedOrSkippedCount = 0;
    foreach ($st->fetchAll() as $ex) {
        $existingByOrig[(string) $ex['original_due_date']] = $ex;
        if (($ex['status'] ?? '') !== 'pending') {
            $completedOrSkippedCount++;
        }
    }

    $now = domo_now();
    $insertSql = domo_db_driver() === 'sqlite'
        ? "INSERT OR IGNORE INTO task_occurrences
            (domain, series_id, occurrence_index, due_date, due_time, original_due_date, status, is_exception, created_at, updated_at)
           VALUES (:dom, :sid, :idx, :dd, :dt, :odd, 'pending', 0, :c, :u)"
        : "INSERT IGNORE INTO task_occurrences
            (domain, series_id, occurrence_index, due_date, due_time, original_due_date, status, is_exception, created_at, updated_at)
           VALUES (:dom, :sid, :idx, :dd, :dt, :odd, 'pending', 0, :c, :u)";
    $insStmt = $pdo->prepare($insertSql);

    // Calcola sequenza date a partire dalla data ancora della serie
    $cursor = $anchorDate;
    $seqCount = $completedOrSkippedCount;
    $generatedDates = [];
    $maxSafety = 180; // sicurezza contro loop infiniti (es. daily oltre 6 mesi)

    for ($step = 0; $step < $maxSafety; $step++) {
        if ($endMode === 'until_date' && $endUntil !== null && $cursor > $endUntil) {
            break;
        }
        if ($step > 0 && $cursor > $windowEnd) {
            break;
        }

        if (isset($existingByOrig[$cursor])) {
            $ex = $existingByOrig[$cursor];
            if (($ex['status'] ?? '') === 'pending') {
                $seqCount++;
                $generatedDates[$cursor] = true;
            }
        } else {
            $seqCount++;
            if ($endMode === 'after_count' && $endAfter !== null && $seqCount > $endAfter) {
                break;
            }
            $insStmt->execute([
                ':dom' => $domain,
                ':sid' => $seriesId,
                ':idx' => $seqCount,
                ':dd' => $cursor,
                ':dt' => $baseTime,
                ':odd' => $cursor,
                ':c' => $now,
                ':u' => $now,
            ]);
            $generatedDates[$cursor] = true;
        }

        if ($endMode === 'after_count' && $endAfter !== null && $seqCount >= $endAfter) {
            break;
        }
        if (!$isRecurring) {
            break;
        }

        $next = domo_recurrence_next_date($domain, $seriesRow, $cursor);
        if ($next === null || $next <= $cursor) {
            break;
        }
        $cursor = $next;
    }

    // Se la serie ha una data di fine o un limite N, rimuove eventuali occorrenze future non-eccezione oltre il limite
    if ($endMode === 'until_date' && $endUntil !== null) {
        $pdo->prepare(
            "DELETE FROM task_occurrences
             WHERE domain = :dom AND series_id = :sid AND status = 'pending' AND is_exception = 0 AND due_date > :lim"
        )->execute([':dom' => $domain, ':sid' => $seriesId, ':lim' => $endUntil]);
    } elseif ($endMode === 'after_count' && $endAfter !== null) {
        $pdo->prepare(
            "DELETE FROM task_occurrences
             WHERE domain = :dom AND series_id = :sid AND status = 'pending' AND is_exception = 0 AND occurrence_index > :cnt"
        )->execute([':dom' => $domain, ':sid' => $seriesId, ':cnt' => $endAfter]);
    }
}

/**
 * Estende la finestra mobile (almeno 90 giorni o fino a $targetEndDate) per tutte le serie attive
 * dei domini richiesti. Chiamata automaticamente dal Calendario e dal Cron giornaliero.
 *
 * @param list<string> $domains
 */
function domo_recurrence_ensure_window(PDO $pdo, array $domains, ?string $targetEndDate = null, int $windowDays = 90): void
{
    if (!domo_ensure_recurrence_schema($pdo)) {
        return;
    }

    foreach ($domains as $dom) {
        if ($dom === 'cleaning') {
            $rows = $pdo->query('SELECT * FROM cleaning_tasks WHERE is_active = 1')->fetchAll();
            foreach ($rows as $r) {
                domo_recurrence_sync_series($pdo, 'cleaning', $r, $windowDays, $targetEndDate);
            }
        } elseif ($dom === 'maintenance') {
            $rows = $pdo->query("SELECT * FROM maintenance_items WHERE status = 'pending'")->fetchAll();
            foreach ($rows as $r) {
                domo_recurrence_sync_series($pdo, 'maintenance', $r, $windowDays, $targetEndDate);
            }
        } elseif ($dom === 'garden') {
            $rows = $pdo->query('SELECT * FROM garden_tasks WHERE is_active = 1')->fetchAll();
            foreach ($rows as $r) {
                domo_recurrence_sync_series($pdo, 'garden', $r, $windowDays, $targetEndDate);
            }
        } elseif ($dom === 'pets') {
            $rows = $pdo->query(
                'SELECT s.* FROM pet_care_schedules s INNER JOIN pets p ON p.id = s.pet_id WHERE s.is_active = 1 AND p.is_active = 1'
            )->fetchAll();
            foreach ($rows as $r) {
                domo_recurrence_sync_series($pdo, 'pets', $r, $windowDays, $targetEndDate);
            }
        } elseif ($dom === 'personal_care') {
            if (function_exists('domo_ensure_personal_care_schema')) {
                domo_ensure_personal_care_schema($pdo);
            }
            $rows = $pdo->query(
                'SELECT s.* FROM personal_care_schedules s INNER JOIN users u ON u.id = s.owner_user_id WHERE s.is_active = 1 AND u.is_active = 1'
            )->fetchAll();
            foreach ($rows as $r) {
                domo_recurrence_sync_series($pdo, 'personal_care', $r, $windowDays, $targetEndDate);
            }
        }
    }
}

/**
 * Rigenera da zero le occorrenze pendenti non-eccezione di una serie dopo una modifica della serie padre.
 */
function domo_recurrence_rebuild_pending_for_series(PDO $pdo, string $domain, int $seriesId, bool $clearExceptions = false): void
{
    if (!domo_ensure_recurrence_schema($pdo) || $seriesId <= 0) {
        return;
    }

    $table = match ($domain) {
        'cleaning' => 'cleaning_tasks',
        'maintenance' => 'maintenance_items',
        'garden' => 'garden_tasks',
        'pets' => 'pet_care_schedules',
        'personal_care' => 'personal_care_schedules',
        default => '',
    };
    if ($table === '') {
        return;
    }

    $sqlDel = $clearExceptions
        ? "DELETE FROM task_occurrences WHERE domain = :dom AND series_id = :sid AND status = 'pending'"
        : "DELETE FROM task_occurrences WHERE domain = :dom AND series_id = :sid AND status = 'pending' AND is_exception = 0";
    $pdo->prepare($sqlDel)->execute([':dom' => $domain, ':sid' => $seriesId]);

    $st = $pdo->prepare("SELECT * FROM {$table} WHERE id = :id LIMIT 1");
    $st->execute([':id' => $seriesId]);
    $row = $st->fetch();
    if (!$row) {
        return;
    }
    if ($domain === 'maintenance' && (string) ($row['status'] ?? '') !== 'pending') {
        return;
    }
    if ($domain !== 'maintenance' && (int) ($row['is_active'] ?? 1) !== 1) {
        return;
    }

    domo_recurrence_sync_series($pdo, $domain, $row, 90);
}

/**
 * Aggiorna la data della serie padre (next_due_at / due_date) allineandola alla prima occorrenza
 * pendente rimanente dopo un completamento o salto. Se la serie ha raggiunto la fine, la chiude.
 */
function domo_recurrence_advance_parent_from_occurrences(PDO $pdo, string $domain, int $seriesId): ?string
{
    $st = $pdo->prepare(
        "SELECT due_date, due_time FROM task_occurrences
         WHERE domain = :dom AND series_id = :sid AND status = 'pending'
         ORDER BY due_date ASC, CASE WHEN due_time IS NULL OR due_time = '' THEN 1 ELSE 0 END ASC, due_time ASC
         LIMIT 1"
    );
    $st->execute([':dom' => $domain, ':sid' => $seriesId]);
    $next = $st->fetch();
    $now = domo_now();

    if ($next) {
        $nextDate = (string) $next['due_date'];
        $nextTime = domo_normalize_time($next['due_time'] !== null ? (string) $next['due_time'] : null);
        if ($domain === 'cleaning') {
            $pdo->prepare('UPDATE cleaning_tasks SET next_due_at = :d, updated_at = :u WHERE id = :id')
                ->execute([':d' => $nextDate, ':u' => $now, ':id' => $seriesId]);
        } elseif ($domain === 'maintenance') {
            $pdo->prepare('UPDATE maintenance_items SET due_date = :d, updated_at = :u WHERE id = :id')
                ->execute([':d' => $nextDate, ':u' => $now, ':id' => $seriesId]);
        } elseif ($domain === 'garden') {
            $pdo->prepare('UPDATE garden_tasks SET next_due_at = :d, updated_at = :u WHERE id = :id')
                ->execute([':d' => $nextDate, ':u' => $now, ':id' => $seriesId]);
        } elseif ($domain === 'pets') {
            $dt = $nextDate . ' ' . ($nextTime ?: '00:00') . ':00';
            $pdo->prepare('UPDATE pet_care_schedules SET next_due_at = :dt, updated_at = :u WHERE id = :id')
                ->execute([':dt' => $dt, ':u' => $now, ':id' => $seriesId]);
        } elseif ($domain === 'personal_care') {
            $dt = $nextDate . ' ' . ($nextTime ?: '00:00') . ':00';
            $pdo->prepare('UPDATE personal_care_schedules SET next_due_at = :dt, due_time = :t, updated_at = :u WHERE id = :id')
                ->execute([':dt' => $dt, ':t' => $nextTime, ':u' => $now, ':id' => $seriesId]);
        }
        return $nextDate;
    }

    // Nessuna occorrenza futura rimanente (es. serie terminata per after_count o until_date)
    if ($domain === 'maintenance') {
        $pdo->prepare("UPDATE maintenance_items SET status = 'completed', updated_at = :u WHERE id = :id")
            ->execute([':u' => $now, ':id' => $seriesId]);
    } elseif ($domain === 'cleaning') {
        $pdo->prepare('UPDATE cleaning_tasks SET is_active = 0, updated_at = :u WHERE id = :id')
            ->execute([':u' => $now, ':id' => $seriesId]);
    } elseif ($domain === 'garden') {
        $pdo->prepare('UPDATE garden_tasks SET is_active = 0, updated_at = :u WHERE id = :id')
            ->execute([':u' => $now, ':id' => $seriesId]);
    } elseif ($domain === 'pets') {
        $pdo->prepare('UPDATE pet_care_schedules SET is_active = 0, updated_at = :u WHERE id = :id')
            ->execute([':u' => $now, ':id' => $seriesId]);
    } elseif ($domain === 'personal_care') {
        $pdo->prepare('UPDATE personal_care_schedules SET is_active = 0, updated_at = :u WHERE id = :id')
            ->execute([':u' => $now, ':id' => $seriesId]);
    }

    return null;
}
