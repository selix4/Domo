<?php
declare(strict_types=1);

/**
 * Domo - Servizio Modulare Timer Esecuzione Attivita & Statistiche Tempi Reali.
 *
 * Supporta Pulizie ('cleaning'), Manutenzioni ('maintenance') e Giardino ('garden'):
 * - Auto-verifica idempotente dello schema (active_timers + colonne durata in operational_history).
 * - Calcolo deterministico dei secondi trascorsi (resiliente a cambio pagina e standby smartphone).
 * - Statistiche per singola attivita (media minuti, ultimo tempo, numero esecuzioni) e per stanza.
 * - Stime realistiche di fallback per attivita mai cronometrate (usate dall'Ottimizzatore AI).
 */

/**
 * Assicura l'esistenza di active_timers e delle colonne durata su operational_history (MySQL + SQLite).
 */
function domo_ensure_timer_schema(?PDO $pdo = null): bool
{
    static $checked = false;
    static $ready = false;

    if ($checked) {
        return $ready;
    }
    $checked = true;

    try {
        $pdo ??= domo_db();
        $driver = domo_db_driver();

        if ($driver === 'sqlite') {
            $pdo->exec('
                CREATE TABLE IF NOT EXISTS active_timers (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    user_id INTEGER NOT NULL UNIQUE,
                    domain TEXT NOT NULL,
                    task_id INTEGER NOT NULL,
                    task_title TEXT NOT NULL,
                    room_or_zone TEXT NULL DEFAULT NULL,
                    started_at TEXT NOT NULL,
                    paused_at TEXT NULL DEFAULT NULL,
                    elapsed_seconds INTEGER NOT NULL DEFAULT 0,
                    paused_seconds INTEGER NOT NULL DEFAULT 0,
                    status TEXT NOT NULL DEFAULT \'running\',
                    updated_at TEXT NOT NULL
                );
            ');

            $cols = $pdo->query('PRAGMA table_info(operational_history)')->fetchAll();
            $existingCols = [];
            foreach ($cols as $c) {
                $existingCols[strtolower((string) ($c['name'] ?? ''))] = true;
            }
            if (!isset($existingCols['duration_seconds'])) {
                $pdo->exec('ALTER TABLE operational_history ADD COLUMN duration_seconds INTEGER NULL DEFAULT NULL');
            }
            if (!isset($existingCols['duration_minutes'])) {
                $pdo->exec('ALTER TABLE operational_history ADD COLUMN duration_minutes INTEGER NULL DEFAULT NULL');
            }
            if (!isset($existingCols['room_or_zone'])) {
                $pdo->exec('ALTER TABLE operational_history ADD COLUMN room_or_zone TEXT NULL DEFAULT NULL');
            }

            // Smart Countdown columns su active_timers e users (SQLite)
            $atCols = [];
            foreach ($pdo->query('PRAGMA table_info(active_timers)')->fetchAll() as $c) {
                $atCols[strtolower((string) ($c['name'] ?? ''))] = true;
            }
            if (!isset($atCols['countdown_mode'])) {
                $pdo->exec("ALTER TABLE active_timers ADD COLUMN countdown_mode TEXT NOT NULL DEFAULT 'last'");
            }
            if (!isset($atCols['target_seconds'])) {
                $pdo->exec('ALTER TABLE active_timers ADD COLUMN target_seconds INTEGER NULL DEFAULT NULL');
            }
            if (!isset($atCols['alert_on_zero'])) {
                $pdo->exec('ALTER TABLE active_timers ADD COLUMN alert_on_zero INTEGER NOT NULL DEFAULT 0');
            }

            $uCols = [];
            foreach ($pdo->query('PRAGMA table_info(users)')->fetchAll() as $c) {
                $uCols[strtolower((string) ($c['name'] ?? ''))] = true;
            }
            if (!isset($uCols['timer_countdown_ref'])) {
                $pdo->exec("ALTER TABLE users ADD COLUMN timer_countdown_ref TEXT NOT NULL DEFAULT 'last'");
            }
            if (!isset($uCols['timer_alert_on_zero'])) {
                $pdo->exec('ALTER TABLE users ADD COLUMN timer_alert_on_zero INTEGER NOT NULL DEFAULT 0');
            }

            // Durata stimata (estimated_minutes) + flag auto-sync da storico timer (SQLite)
            foreach (['cleaning_tasks', 'maintenance_items', 'garden_tasks'] as $eTbl) {
                $eCols = [];
                foreach ($pdo->query("PRAGMA table_info({$eTbl})")->fetchAll() as $c) {
                    $eCols[strtolower((string) ($c['name'] ?? ''))] = true;
                }
                if (!empty($eCols)) {
                    if (!isset($eCols['estimated_minutes'])) {
                        $pdo->exec("ALTER TABLE {$eTbl} ADD COLUMN estimated_minutes INTEGER NULL DEFAULT NULL");
                    }
                    if (!isset($eCols['auto_estimate_from_timer'])) {
                        $pdo->exec("ALTER TABLE {$eTbl} ADD COLUMN auto_estimate_from_timer INTEGER NOT NULL DEFAULT 1");
                    }
                }
            }
        } else {
            $pdo->exec('
                CREATE TABLE IF NOT EXISTS `active_timers` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `user_id` INT UNSIGNED NOT NULL,
                    `domain` VARCHAR(20) NOT NULL,
                    `task_id` INT UNSIGNED NOT NULL,
                    `task_title` VARCHAR(191) NOT NULL,
                    `room_or_zone` VARCHAR(120) NULL DEFAULT NULL,
                    `started_at` DATETIME NOT NULL,
                    `paused_at` DATETIME NULL DEFAULT NULL,
                    `elapsed_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
                    `paused_seconds` INT UNSIGNED NOT NULL DEFAULT 0,
                    `status` VARCHAR(16) NOT NULL DEFAULT \'running\',
                    `updated_at` DATETIME NOT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_active_timers_user` (`user_id`),
                    KEY `idx_active_timers_domain_task` (`domain`, `task_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
            ');

            $colStmt = $pdo->prepare(
                "SELECT COLUMN_NAME FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'operational_history'"
            );
            $colStmt->execute();
            $existingCols = [];
            foreach ($colStmt->fetchAll() as $c) {
                $existingCols[strtolower((string) ($c['COLUMN_NAME'] ?? ''))] = true;
            }
            if (!isset($existingCols['duration_seconds'])) {
                $pdo->exec('ALTER TABLE operational_history ADD COLUMN duration_seconds INT UNSIGNED NULL DEFAULT NULL');
            }
            if (!isset($existingCols['duration_minutes'])) {
                $pdo->exec('ALTER TABLE operational_history ADD COLUMN duration_minutes SMALLINT UNSIGNED NULL DEFAULT NULL');
            }
            if (!isset($existingCols['room_or_zone'])) {
                $pdo->exec('ALTER TABLE operational_history ADD COLUMN room_or_zone VARCHAR(120) NULL DEFAULT NULL');
            }

            // Smart Countdown columns su active_timers e users (MySQL)
            $addMyCol = static function (PDO $db, string $table, string $col, string $def): void {
                $s = $db->prepare(
                    'SELECT COUNT(*) FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c'
                );
                $s->execute([':t' => $table, ':c' => $col]);
                if ((int) $s->fetchColumn() === 0) {
                    $db->exec("ALTER TABLE `{$table}` ADD COLUMN `{$col}` {$def}");
                }
            };
            $addMyCol($pdo, 'active_timers', 'countdown_mode', "VARCHAR(20) NOT NULL DEFAULT 'last'");
            $addMyCol($pdo, 'active_timers', 'target_seconds', 'INT UNSIGNED NULL DEFAULT NULL');
            $addMyCol($pdo, 'active_timers', 'alert_on_zero', 'TINYINT(1) NOT NULL DEFAULT 0');
            $addMyCol($pdo, 'users', 'timer_countdown_ref', "VARCHAR(16) NOT NULL DEFAULT 'last'");
            $addMyCol($pdo, 'users', 'timer_alert_on_zero', 'TINYINT(1) NOT NULL DEFAULT 0');

            // Durata stimata (estimated_minutes) + flag auto-sync da storico timer (MySQL)
            foreach (['cleaning_tasks', 'maintenance_items', 'garden_tasks'] as $eTbl) {
                $addMyCol($pdo, $eTbl, 'estimated_minutes', 'SMALLINT UNSIGNED NULL DEFAULT NULL');
                $addMyCol($pdo, $eTbl, 'auto_estimate_from_timer', 'TINYINT(1) NOT NULL DEFAULT 1');
            }
        }

        $ready = true;
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

/**
 * Domini abilitati al cronometraggio attivita.
 *
 * @return list<string>
 */
function domo_timer_supported_domains(): array
{
    return ['cleaning', 'maintenance', 'garden'];
}

/**
 * Aggiorna automaticamente `estimated_minutes` sul task sorgente usando la media storica
 * dei timer registrati, se il flag `auto_estimate_from_timer` e attivo (1).
 */
function domo_sync_task_estimated_minutes_from_timers(PDO $pdo, string $domain, int $taskId): ?int
{
    if ($taskId <= 0 || !in_array($domain, domo_timer_supported_domains(), true)) {
        return null;
    }
    if (!domo_ensure_timer_schema($pdo)) {
        return null;
    }

    $table = match ($domain) {
        'cleaning' => 'cleaning_tasks',
        'maintenance' => 'maintenance_items',
        'garden' => 'garden_tasks',
        default => '',
    };
    if ($table === '') {
        return null;
    }

    try {
        $st = $pdo->prepare("SELECT auto_estimate_from_timer FROM {$table} WHERE id = :id LIMIT 1");
        $st->execute([':id' => $taskId]);
        $row = $st->fetch();
        if (!$row || (int) ($row['auto_estimate_from_timer'] ?? 1) !== 1) {
            return null;
        }

        $stats = domo_get_task_time_stats($pdo, $domain);
        $ts = $stats[$taskId] ?? null;
        if (!$ts || (int) ($ts['runs_count'] ?? 0) <= 0 || (int) ($ts['avg_minutes'] ?? 0) <= 0) {
            return null;
        }

        $avgMin = max(1, min(360, (int) $ts['avg_minutes']));
        $pdo->prepare("UPDATE {$table} SET estimated_minutes = :em, updated_at = :u WHERE id = :id")
            ->execute([':em' => $avgMin, ':u' => domo_now(), ':id' => $taskId]);

        return $avgMin;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Calcola i secondi effettivamente trascorsi (escluse le pause) per una riga active_timers.
 *
 * @param array<string, mixed> $row
 */
function domo_timer_compute_elapsed(array $row, ?int $nowTs = null): int
{
    $nowTs ??= time();
    $base = max(0, (int) ($row['elapsed_seconds'] ?? 0));
    if (($row['status'] ?? 'running') !== 'running') {
        return $base;
    }
    $startedTs = strtotime((string) ($row['started_at'] ?? ''));
    if ($startedTs === false) {
        return $base;
    }
    return $base + max(0, $nowTs - $startedTs);
}

/**
 * Restituisce le preferenze Smart Countdown salvate per l'utente ('last' | 'avg', alert_on_zero).
 *
 * @return array{countdown_ref: string, alert_on_zero: bool}
 */
function domo_get_user_timer_prefs(PDO $pdo, int $userId): array
{
    $default = ['countdown_ref' => 'last', 'alert_on_zero' => false];
    if ($userId <= 0 || !domo_ensure_timer_schema($pdo)) {
        return $default;
    }
    try {
        $st = $pdo->prepare('SELECT timer_countdown_ref, timer_alert_on_zero FROM users WHERE id = :id LIMIT 1');
        $st->execute([':id' => $userId]);
        $r = $st->fetch();
        if (!$r) {
            return $default;
        }
        $ref = (string) ($r['timer_countdown_ref'] ?? 'last');
        if (!in_array($ref, ['last', 'avg'], true)) {
            $ref = 'last';
        }
        return [
            'countdown_ref' => $ref,
            'alert_on_zero' => (int) ($r['timer_alert_on_zero'] ?? 0) === 1,
        ];
    } catch (Throwable $e) {
        return $default;
    }
}

/**
 * Restituisce il timer attivo dell'utente formattato per l'API/frontend, oppure null.
 * Include i dati Smart Countdown (countdown_mode, target_seconds, alert_on_zero, history_stats).
 *
 * @return array<string, mixed>|null
 */
function domo_get_active_timer(PDO $pdo, int $userId): ?array
{
    if ($userId <= 0 || !domo_ensure_timer_schema($pdo)) {
        return null;
    }

    $stmt = $pdo->prepare('SELECT * FROM active_timers WHERE user_id = :uid LIMIT 1');
    $stmt->execute([':uid' => $userId]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }

    $nowTs = time();
    $elapsed = domo_timer_compute_elapsed($row, $nowTs);
    $dom = (string) $row['domain'];
    $tid = (int) $row['task_id'];
    $allStats = domo_get_task_time_stats($pdo, $dom);
    $histStats = $allStats[$tid] ?? null;

    $cdMode = (string) ($row['countdown_mode'] ?? 'stopwatch');
    if (!in_array($cdMode, ['last', 'avg', 'stopwatch'], true)) {
        $cdMode = $histStats ? 'last' : 'stopwatch';
    }
    $targetSec = isset($row['target_seconds']) && (int) $row['target_seconds'] > 0
        ? (int) $row['target_seconds']
        : null;

    return [
        'id' => (int) $row['id'],
        'user_id' => (int) $row['user_id'],
        'domain' => $dom,
        'domain_label' => domo_domain_label($dom),
        'task_id' => $tid,
        'task_title' => (string) $row['task_title'],
        'room_or_zone' => $row['room_or_zone'] !== null ? (string) $row['room_or_zone'] : '',
        'started_at' => (string) $row['started_at'],
        'paused_at' => $row['paused_at'] !== null ? (string) $row['paused_at'] : null,
        'elapsed_seconds' => (int) $row['elapsed_seconds'],
        'paused_seconds' => (int) $row['paused_seconds'],
        'current_elapsed_seconds' => $elapsed,
        'status' => (string) $row['status'],
        'countdown_mode' => $cdMode,
        'target_seconds' => $targetSec,
        'alert_on_zero' => (int) ($row['alert_on_zero'] ?? 0) === 1,
        'history_stats' => $histStats,
        'server_now_ms' => $nowTs * 1000,
    ];
}

/**
 * Elimina l'eventuale timer attivo di un utente se coincide con l'attivita appena completata/eliminata.
 */
function domo_clear_active_timer_for_task(PDO $pdo, int $userId, string $domain, int $taskId): void
{
    if ($userId <= 0 || $taskId <= 0 || !domo_ensure_timer_schema($pdo)) {
        return;
    }
    try {
        $stmt = $pdo->prepare(
            'DELETE FROM active_timers WHERE user_id = :uid AND domain = :dom AND task_id = :tid'
        );
        $stmt->execute([':uid' => $userId, ':dom' => $domain, ':tid' => $taskId]);
    } catch (Throwable $e) {
        // Non bloccare mai il completamento dell'attivita
    }
}

/**
 * Calcola le statistiche storiche di durata per ciascun task_id di un dominio.
 *
 * @return array<int, array{avg_minutes: int, avg_seconds: int, last_minutes: int, last_seconds: int, runs_count: int}>
 */
function domo_get_task_time_stats(PDO $pdo, string $domain): array
{
    if (!in_array($domain, domo_timer_supported_domains(), true) || !domo_ensure_timer_schema($pdo)) {
        return [];
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT entity_id, duration_seconds, duration_minutes, performed_at
             FROM operational_history
             WHERE domain = :dom
               AND entity_id IS NOT NULL
               AND (duration_seconds IS NOT NULL OR duration_minutes IS NOT NULL)
             ORDER BY performed_at DESC, id DESC
             LIMIT 1500'
        );
        $stmt->execute([':dom' => $domain]);
        $rows = $stmt->fetchAll();
    } catch (Throwable $e) {
        return [];
    }

    $acc = [];
    foreach ($rows as $r) {
        $tid = (int) ($r['entity_id'] ?? 0);
        if ($tid <= 0) {
            continue;
        }
        $sec = (int) ($r['duration_seconds'] ?? 0);
        $min = (int) ($r['duration_minutes'] ?? 0);
        if ($sec <= 0 && $min > 0) {
            $sec = $min * 60;
        }
        if ($sec <= 0) {
            continue;
        }
        if ($min <= 0) {
            $min = max(1, (int) round($sec / 60));
        }

        if (!isset($acc[$tid])) {
            $acc[$tid] = [
                'sum_seconds' => 0,
                'runs_count' => 0,
                'last_seconds' => $sec,
                'last_minutes' => $min,
            ];
        }
        $acc[$tid]['sum_seconds'] += $sec;
        $acc[$tid]['runs_count']++;
    }

    $result = [];
    foreach ($acc as $tid => $st) {
        $avgSec = (int) round($st['sum_seconds'] / max(1, $st['runs_count']));
        $result[$tid] = [
            'avg_seconds' => $avgSec,
            'avg_minutes' => max(1, (int) round($avgSec / 60)),
            'last_seconds' => $st['last_seconds'],
            'last_minutes' => $st['last_minutes'],
            'runs_count' => $st['runs_count'],
        ];
    }

    return $result;
}

/**
 * Calcola il riepilogo statistico tempi per il modulo Pulizie (settimana, mese e durata media per stanza).
 *
 * @return array{
 *     week_minutes: int,
 *     week_runs: int,
 *     month_minutes: int,
 *     month_runs: int,
 *     by_room: list<array{room: string, avg_minutes: int, total_minutes: int, runs: int}>
 * }
 */
function domo_get_cleaning_stats_summary(PDO $pdo): array
{
    $empty = [
        'week_minutes' => 0,
        'week_runs' => 0,
        'month_minutes' => 0,
        'month_runs' => 0,
        'by_room' => [],
    ];
    if (!domo_ensure_timer_schema($pdo)) {
        return $empty;
    }

    $weekCutoff = date('Y-m-d 00:00:00', strtotime('-6 days'));
    $monthCutoff = date('Y-m-d 00:00:00', strtotime('-29 days'));

    try {
        $stmt = $pdo->prepare(
            "SELECT h.entity_id, h.duration_seconds, h.duration_minutes, h.room_or_zone, h.details, h.performed_at,
                    c.room AS task_room
             FROM operational_history h
             LEFT JOIN cleaning_tasks c ON c.id = h.entity_id
             WHERE h.domain = 'cleaning'
               AND (h.duration_seconds IS NOT NULL OR h.duration_minutes IS NOT NULL)
             ORDER BY h.performed_at DESC
             LIMIT 1000"
        );
        $stmt->execute();
        $rows = $stmt->fetchAll();
    } catch (Throwable $e) {
        return $empty;
    }

    $weekSec = 0;
    $weekRuns = 0;
    $monthSec = 0;
    $monthRuns = 0;
    $rooms = [];

    foreach ($rows as $r) {
        $sec = (int) ($r['duration_seconds'] ?? 0);
        $min = (int) ($r['duration_minutes'] ?? 0);
        if ($sec <= 0 && $min > 0) {
            $sec = $min * 60;
        }
        if ($sec <= 0) {
            continue;
        }

        $perf = (string) ($r['performed_at'] ?? '');
        if ($perf >= $weekCutoff) {
            $weekSec += $sec;
            $weekRuns++;
        }
        if ($perf >= $monthCutoff) {
            $monthSec += $sec;
            $monthRuns++;
        }

        $room = trim((string) ($r['room_or_zone'] ?? ''));
        if ($room === '') {
            $room = trim((string) ($r['task_room'] ?? ''));
        }
        if ($room === '' && preg_match('/Stanza:\s*([^·]+)/u', (string) ($r['details'] ?? ''), $m)) {
            $room = trim($m[1]);
        }
        if ($room === '') {
            $room = 'Generale';
        }

        if (!isset($rooms[$room])) {
            $rooms[$room] = ['sum_sec' => 0, 'runs' => 0];
        }
        $rooms[$room]['sum_sec'] += $sec;
        $rooms[$room]['runs']++;
    }

    $byRoom = [];
    foreach ($rooms as $roomName => $st) {
        $byRoom[] = [
            'room' => $roomName,
            'avg_minutes' => max(1, (int) round(($st['sum_sec'] / max(1, $st['runs'])) / 60)),
            'total_minutes' => max(1, (int) round($st['sum_sec'] / 60)),
            'runs' => $st['runs'],
        ];
    }
    usort($byRoom, static fn (array $a, array $b): int => $b['total_minutes'] <=> $a['total_minutes']);

    return [
        'week_minutes' => $weekSec > 0 ? max(1, (int) round($weekSec / 60)) : 0,
        'week_runs' => $weekRuns,
        'month_minutes' => $monthSec > 0 ? max(1, (int) round($monthSec / 60)) : 0,
        'month_runs' => $monthRuns,
        'by_room' => array_slice($byRoom, 0, 8),
    ];
}

/**
 * Stima realistica di fallback (in minuti) per attivita mai ancora cronometrate.
 */
function domo_estimate_fallback_minutes(string $domain, string $title, ?string $frequencyOrType = null): int
{
    $low = mb_strtolower(trim($title));

    if ($domain === 'cleaning') {
        if (str_contains($low, 'forno') || str_contains($low, 'frigo') || str_contains($low, 'vetri') || str_contains($low, 'finestr') || str_contains($low, 'cambio stagione')) {
            return 30;
        }
        if (str_contains($low, 'paviment') || str_contains($low, 'bagno') || str_contains($low, 'sanitari') || str_contains($low, 'cucina')) {
            return 20;
        }
        if (str_contains($low, 'aspir') || str_contains($low, 'polver') || str_contains($low, 'lenzuol') || str_contains($low, 'lett')) {
            return 15;
        }
        if (str_contains($low, 'ciotol') || str_contains($low, 'lettier') || str_contains($low, 'riordin') || str_contains($low, 'superfic') || str_contains($low, 'spazzat')) {
            return 10;
        }
        return match ($frequencyOrType) {
            'daily' => 10,
            'weekly' => 18,
            'monthly' => 25,
            'seasonal' => 35,
            default => 15,
        };
    }

    if ($domain === 'garden') {
        if (str_contains($low, 'tagli') || str_contains($low, 'prato') || str_contains($low, 'potat') || str_contains($low, 'siep')) {
            return 35;
        }
        if (str_contains($low, 'rinvas') || str_contains($low, 'semina') || str_contains($low, 'trattament')) {
            return 25;
        }
        if (str_contains($low, 'annaff') || str_contains($low, 'irrig') || str_contains($low, 'concim')) {
            return 10;
        }
        return 20;
    }

    // maintenance
    if (str_contains($low, 'filtr') || str_contains($low, 'controllo') || str_contains($low, 'batteri') || str_contains($low, 'pression')) {
        return 15;
    }
    return 30;
}
