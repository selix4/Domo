<?php
declare(strict_types=1);

/**
 * Domo - Funzioni di utilita condivise (HTML, JSON, date, storico operativo, icone SVG).
 */

require_once dirname(__DIR__) . '/auth/permissions.php';
require_once __DIR__ . '/avatars.php';
require_once __DIR__ . '/timers.php';
require_once __DIR__ . '/recurrence.php';
require_once __DIR__ . '/personal_care.php';
require_once __DIR__ . '/recipes.php';
require_once __DIR__ . '/household_board.php';
require_once __DIR__ . '/deadlines.php';

/**
 * Escape sicuro per output HTML.
 */
function domo_e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Risolve una stringa localizzata dai file sotto lang/<locale>.php (es. 'dashboard.greeting').
 *
 * @param array<string, string|int|float> $vars
 */
function domo_t(string $key, string $fallback = '', array $vars = []): string
{
    static $dict = null;
    if ($dict === null) {
        $locale = preg_replace('/[^a-z_-]/i', '', (string) domo_config('app.locale', 'it')) ?: 'it';
        $file = DOMO_ROOT . '/lang/' . strtolower($locale) . '.php';
        if (!is_file($file)) {
            $file = DOMO_ROOT . '/lang/it.php';
        }
        $loaded = is_file($file) ? require $file : [];
        $dict = is_array($loaded) ? $loaded : [];
    }

    $node = $dict;
    foreach (explode('.', $key) as $segment) {
        if (!is_array($node) || !array_key_exists($segment, $node)) {
            $node = null;
            break;
        }
        $node = $node[$segment];
    }

    $text = is_string($node) ? $node : ($fallback !== '' ? $fallback : $key);
    if (!empty($vars)) {
        foreach ($vars as $k => $v) {
            $text = str_replace('{' . $k . '}', (string) $v, $text);
        }
    }
    return $text;
}

/**
 * Invia una risposta JSON standard e termina l'esecuzione.
 *
 * @param array<string, mixed> $payload
 */
function domo_json_response(array $payload, int $status = 200): never
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * @param array<string, mixed> $data
 */
function domo_json_ok(array $data = [], int $status = 200): never
{
    domo_json_response(['ok' => true] + $data, $status);
}

/**
 * @param array<string, mixed> $extra
 */
function domo_json_error(string $message, int $status = 400, array $extra = []): never
{
    domo_json_response(['ok' => false, 'error' => $message] + $extra, $status);
}

/**
 * Legge il payload della richiesta (JSON oppure POST form).
 *
 * @return array<string, mixed>
 */
function domo_request_data(): array
{
    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    if (str_contains($contentType, 'application/json')) {
        $raw = file_get_contents('php://input');
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return [];
    }

    return $_POST;
}

/**
 * Messaggi flash in sessione (success | error | warning | info).
 */
function domo_flash_set(string $type, string $message): void
{
    domo_start_session();
    $_SESSION['_domo_flashes'][] = [
        'type' => $type,
        'message' => $message,
    ];
}

/**
 * @return list<array{type: string, message: string}>
 */
function domo_flash_consume(): array
{
    domo_start_session();
    $flashes = $_SESSION['_domo_flashes'] ?? [];
    unset($_SESSION['_domo_flashes']);
    return is_array($flashes) ? $flashes : [];
}

/**
 * Registra un evento nello Storico Operativo (Modulo G).
 * Compatibile con MySQL e SQLite.
 *
 * @param array<string, mixed>|null $actor
 */
function domo_log_history(
    string $domain,
    string $actionType,
    ?int $entityId,
    string $title,
    ?string $details = null,
    ?array $actor = null,
    ?int $durationSeconds = null,
    ?string $roomOrZone = null
): void {
    $validDomains = ['shopping', 'pantry', 'cleaning', 'maintenance', 'pets', 'garden', 'personal_care', 'recipes'];
    if (!in_array($domain, $validDomains, true)) {
        return;
    }

    $actor ??= domo_current_user();
    $userId = $actor !== null ? (int) $actor['id'] : null;
    $userName = $actor !== null ? (string) ($actor['display_name'] ?: $actor['username']) : 'Sistema';

    $durSec = ($durationSeconds !== null && $durationSeconds > 0) ? min(86400, $durationSeconds) : null;
    $durMin = $durSec !== null ? max(1, (int) round($durSec / 60)) : null;
    $roomClean = ($roomOrZone !== null && trim($roomOrZone) !== '') ? mb_substr(trim($roomOrZone), 0, 120) : null;

    $hasTimerCols = domo_ensure_timer_schema(domo_db());

    if ($hasTimerCols) {
        $stmt = domo_db()->prepare(
            'INSERT INTO operational_history
                (domain, action_type, entity_id, title, details, duration_seconds, duration_minutes,
                 room_or_zone, performed_by, performed_by_name, performed_at)
             VALUES
                (:domain, :action_type, :entity_id, :title, :details, :dur_sec, :dur_min,
                 :room_zone, :performed_by, :performed_by_name, :performed_at)'
        );
        $stmt->execute([
            ':domain' => $domain,
            ':action_type' => substr($actionType, 0, 50),
            ':entity_id' => $entityId,
            ':title' => mb_substr(trim($title), 0, 191),
            ':details' => $details !== null && trim($details) !== '' ? trim($details) : null,
            ':dur_sec' => $durSec,
            ':dur_min' => $durMin,
            ':room_zone' => $roomClean,
            ':performed_by' => $userId,
            ':performed_by_name' => mb_substr($userName, 0, 100),
            ':performed_at' => domo_now(),
        ]);
        return;
    }

    $stmt = domo_db()->prepare(
        'INSERT INTO operational_history
            (domain, action_type, entity_id, title, details, performed_by, performed_by_name, performed_at)
         VALUES
            (:domain, :action_type, :entity_id, :title, :details, :performed_by, :performed_by_name, :performed_at)'
    );

    $stmt->execute([
        ':domain' => $domain,
        ':action_type' => substr($actionType, 0, 50),
        ':entity_id' => $entityId,
        ':title' => mb_substr(trim($title), 0, 191),
        ':details' => $details !== null && trim($details) !== '' ? trim($details) : null,
        ':performed_by' => $userId,
        ':performed_by_name' => mb_substr($userName, 0, 100),
        ':performed_at' => domo_now(),
    ]);
}

/**
 * Formatta una data ISO (YYYY-MM-DD o datetime) in formato italiano gg/mm/aaaa.
 */
function domo_format_date(?string $date): string
{
    if ($date === null || trim($date) === '') {
        return '—';
    }
    $ts = strtotime($date);
    return $ts === false ? $date : date('d/m/Y', $ts);
}

/**
 * Formatta data/ora ISO in formato italiano gg/mm/aaaa HH:ii.
 */
function domo_format_datetime(?string $datetime): string
{
    if ($datetime === null || trim($datetime) === '') {
        return '—';
    }
    $ts = strtotime($datetime);
    return $ts === false ? $datetime : date('d/m/Y H:i', $ts);
}

/**
 * Restituisce i giorni di differenza rispetto a oggi (<0 scaduto, 0 oggi, >0 futuro).
 */
function domo_days_until(?string $date): ?int
{
    if ($date === null || trim($date) === '') {
        return null;
    }
    $onlyDate = substr(trim($date), 0, 10);
    $target = DateTimeImmutable::createFromFormat('Y-m-d', $onlyDate);
    if (!$target) {
        return null;
    }
    $today = new DateTimeImmutable(date('Y-m-d'));
    $diff = $today->diff($target);
    $days = (int) $diff->days;
    return $diff->invert === 1 ? -$days : $days;
}

/**
 * Restituisce etichetta leggibile e classe badge per una scadenza.
 *
 * @return array{label: string, class: string}
 */
function domo_due_badge(?string $date): array
{
    $days = domo_days_until($date);
    if ($days === null) {
        return ['label' => 'Nessuna data', 'class' => 'badge-muted'];
    }
    if ($days < 0) {
        $abs = abs($days);
        return [
            'label' => $abs === 1 ? 'Scaduto ieri' : "Scaduto da {$abs} gg",
            'class' => 'badge-danger',
        ];
    }
    if ($days === 0) {
        return ['label' => 'Oggi', 'class' => 'badge-warning'];
    }
    if ($days === 1) {
        return ['label' => 'Domani', 'class' => 'badge-warning'];
    }
    if ($days <= 7) {
        return ['label' => "Tra {$days} gg", 'class' => 'badge-info'];
    }
    return ['label' => domo_format_date($date), 'class' => 'badge-neutral'];
}

/**
 * Calcola la prossima data di scadenza per pulizie / ricorrenze a giorni/mesi.
 */
function domo_compute_next_due_date(string $fromDate, string $frequencyType, int $intervalDays = 7): string
{
    $base = new DateTimeImmutable(substr($fromDate, 0, 10));
    $days = max(1, $intervalDays);

    $next = match ($frequencyType) {
        'daily' => $base->modify('+1 day'),
        'weekly' => $base->modify('+7 days'),
        'monthly' => $base->modify('+1 month'),
        'seasonal' => $base->modify('+3 months'),
        default => $base->modify("+{$days} days"),
    };

    return $next->format('Y-m-d');
}

/**
 * Calcola la prossima data/ora per ricorrenze manutenzioni / cure animali.
 */
function domo_compute_next_recurrence(string $fromDatetime, string $unit, int $value, bool $dateOnly = false): string
{
    $base = new DateTimeImmutable($fromDatetime);
    $amount = max(1, $value);

    $next = match ($unit) {
        'hours' => $base->modify("+{$amount} hours"),
        'days' => $base->modify("+{$amount} days"),
        'weeks' => $base->modify("+{$amount} weeks"),
        'months' => $base->modify("+{$amount} months"),
        'years' => $base->modify("+{$amount} years"),
        default => $base,
    };

    return $dateOnly ? $next->format('Y-m-d') : $next->format('Y-m-d H:i:s');
}

/**
 * Formatta una quantita rimuovendo gli zeri decimali inutili (es. 2.00 -> 2, 1.50 -> 1,5).
 */
function domo_format_qty(float|int|string $qty): string
{
    $num = (float) $qty;
    if (abs($num - round($num)) < 0.001) {
        return (string) (int) round($num);
    }
    return rtrim(rtrim(number_format($num, 2, ',', ''), '0'), ',');
}

/**
 * Metadati dei 4 domini anagrafici configurabili in lookup_options.
 *
 * @return array<string, array{title: string, singular: string, placeholder: string, description: string}>
 */
function domo_lookup_domains(): array
{
    return [
        'house_room' => [
            'title' => 'La Mia Casa (Stanze / Zone)',
            'singular' => 'stanza',
            'placeholder' => 'es. Camera matrimoniale, Bagno servizio, Mansarda...',
            'description' => 'Stanze e ambienti reali della tua casa, usati nelle tendine di Pulizie & Attivita Casa e Manutenzioni.',
        ],
        'household_task_type' => [
            'title' => 'Tipi Attivita Casa',
            'singular' => 'tipo attivita casa',
            'placeholder' => 'es. Bucato & Lavatrice, Stendere / Asciugatrice, Differenziata...',
            'description' => 'Categorie di pulizie e faccende domestiche ricorrenti (lavatrice, stendere, stiratura, raccolta differenziata, ecc.).',
        ],
        'shopping_category' => [
            'title' => 'Reparti / Categorie Spesa',
            'singular' => 'reparto',
            'placeholder' => 'es. Ortofrutta, Latticini, Detersivi, Biologico...',
            'description' => 'Reparti usati per raggruppare la Lista della Spesa e classificare il Catalogo Prodotti.',
        ],
        'pantry_location' => [
            'title' => 'Locali / Ubicazioni Dispensa',
            'singular' => 'ubicazione',
            'placeholder' => 'es. Frigorifero, Cantina, Garage, Dispensa cucina...',
            'description' => 'Dove conservi scorte e prodotti in casa.',
        ],
        'pet_care_type' => [
            'title' => 'Tipi Attivita / Cura Animali',
            'singular' => 'tipo attivita',
            'placeholder' => 'es. Vaccini, Terapie cicliche, Toelettatura, Pesatura...',
            'description' => 'Tipologie di interventi, terapie e scorte pianificabili nella sezione Animali.',
        ],
        'personal_care_type' => [
            'title' => 'Tipi Cura della Persona',
            'singular' => 'categoria cura persona',
            'placeholder' => 'es. Terapie & Farmaci, Integratori, Visite, Esami, Dentista...',
            'description' => 'Categorie di terapie, integratori, visite mediche, esami e benessere nella sezione Cura Persona.',
        ],
        'deadline_category' => [
            'title' => 'Manutenzioni & Scadenze',
            'singular' => 'categoria scadenza',
            'placeholder' => 'es. Bollo / Assicurazione auto, Utenze, Garanzie, Impianti...',
            'description' => 'Categorie configurabili per manutenzioni tecniche casa, scadenze amministrative, veicoli, utenze, contratti e garanzie.',
        ],
    ];
}

/**
 * Normalizza un orario in formato HH:MM (accetta HH:MM o HH:MM:SS), restituendo null se vuoto/invalido.
 */
function domo_normalize_time(?string $raw): ?string
{
    if ($raw === null) {
        return null;
    }
    $clean = trim($raw);
    if ($clean === '') {
        return null;
    }
    if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $clean, $m)) {
        return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
    }
    return null;
}

/**
 * Auto-verifica idempotente dello schema per Prompt 17 (MySQL + SQLite):
 * - Aggiorna lookup_options per supportare 'household_task_type' e popola i valori iniziali se assenti.
 * - Aggiunge task_type e due_time su cleaning_tasks (rendendo room opzionale), e due_time su maintenance_items e garden_tasks.
 */
function domo_ensure_schedule_schema(?PDO $pdo = null): bool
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
            // 1. Verifica se lookup_options ha vecchio vincolo CHECK senza household_task_type
            $tblSql = (string) ($pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='lookup_options'")->fetchColumn() ?: '');
            if ($tblSql !== '' && stripos($tblSql, 'CHECK') !== false && stripos($tblSql, 'household_task_type') === false) {
                $pdo->beginTransaction();
                try {
                    $pdo->exec('
                        CREATE TABLE lookup_options_new (
                            id INTEGER PRIMARY KEY AUTOINCREMENT,
                            domain TEXT NOT NULL,
                            label TEXT NOT NULL,
                            icon_or_color TEXT NULL DEFAULT NULL,
                            sort_order INTEGER NOT NULL DEFAULT 0,
                            is_active INTEGER NOT NULL DEFAULT 1,
                            created_at TEXT NOT NULL DEFAULT (datetime(\'now\', \'localtime\')),
                            updated_at TEXT NOT NULL DEFAULT (datetime(\'now\', \'localtime\')),
                            UNIQUE (domain, label)
                        );
                    ');
                    $pdo->exec('
                        INSERT INTO lookup_options_new (id, domain, label, icon_or_color, sort_order, is_active, created_at, updated_at)
                        SELECT id, domain, label, icon_or_color, sort_order, is_active, created_at, updated_at FROM lookup_options;
                    ');
                    $pdo->exec('DROP TABLE lookup_options;');
                    $pdo->exec('ALTER TABLE lookup_options_new RENAME TO lookup_options;');
                    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_lookup_domain_active_sort ON lookup_options(domain, is_active, sort_order);');
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                }
            }

            // 2. Aggiungi colonne mancanti su cleaning_tasks, maintenance_items, garden_tasks
            $addColIfMissing = static function (PDO $db, string $table, string $col, string $def): void {
                $cols = $db->query("PRAGMA table_info({$table})")->fetchAll();
                foreach ($cols as $c) {
                    if (strtolower((string) ($c['name'] ?? '')) === strtolower($col)) {
                        return;
                    }
                }
                $db->exec("ALTER TABLE {$table} ADD COLUMN {$col} {$def}");
            };
            $addColIfMissing($pdo, 'cleaning_tasks', 'task_type', "TEXT NOT NULL DEFAULT 'Pulizia stanza'");
            $addColIfMissing($pdo, 'cleaning_tasks', 'due_time', 'TEXT NULL DEFAULT NULL');
            $addColIfMissing($pdo, 'maintenance_items', 'due_time', 'TEXT NULL DEFAULT NULL');
            $addColIfMissing($pdo, 'garden_tasks', 'due_time', 'TEXT NULL DEFAULT NULL');
        } else {
            // MySQL: allarga lookup_options.domain a VARCHAR(40) se ancora ENUM
            $domType = (string) ($pdo->query(
                "SELECT DATA_TYPE FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lookup_options' AND COLUMN_NAME = 'domain'"
            )->fetchColumn() ?: '');
            if (strtolower($domType) === 'enum') {
                $pdo->exec('ALTER TABLE lookup_options MODIFY COLUMN domain VARCHAR(40) NOT NULL');
            }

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
            $addMysqlCol($pdo, 'cleaning_tasks', 'task_type', "VARCHAR(80) NOT NULL DEFAULT 'Pulizia stanza'");
            $addMysqlCol($pdo, 'cleaning_tasks', 'due_time', 'TIME NULL DEFAULT NULL');
            $addMysqlCol($pdo, 'maintenance_items', 'due_time', 'TIME NULL DEFAULT NULL');
            $addMysqlCol($pdo, 'garden_tasks', 'due_time', 'TIME NULL DEFAULT NULL');
            // Rendi room nullable su cleaning_tasks
            try {
                $pdo->exec("ALTER TABLE `cleaning_tasks` MODIFY COLUMN `room` VARCHAR(80) NULL DEFAULT ''");
            } catch (Throwable $e) {
                // ignore
            }
        }

        // 3. Seed iniziale idempotente dei tipi attivita domestiche
        $cnt = (int) $pdo->query("SELECT COUNT(*) FROM lookup_options WHERE domain = 'household_task_type'")->fetchColumn();
        if ($cnt === 0) {
            $defaults = [
                ['Pulizia stanza', '#d97706', 10],
                ['Bucato & Lavatrice', '#0284c7', 20],
                ['Stendere / Asciugatrice', '#0891b2', 30],
                ['Stiratura', '#7c3aed', 40],
                ['Raccolta differenziata / Rifiuti', '#15803d', 50],
                ['Gestione casa generica', '#475569', 60],
            ];
            $now = domo_now();
            $ins = $pdo->prepare(
                'INSERT INTO lookup_options (domain, label, icon_or_color, sort_order, is_active, created_at, updated_at)
                 VALUES (\'household_task_type\', :lbl, :col, :so, 1, :c, :u)'
            );
            foreach ($defaults as [$lbl, $col, $so]) {
                try {
                    $ins->execute([':lbl' => $lbl, ':col' => $col, ':so' => $so, ':c' => $now, ':u' => $now]);
                } catch (Throwable $e) {
                    // Gia presente
                }
            }
        }

        $ready = true;
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

/**
 * Migrazione idempotente a runtime (MySQL + SQLite) per la colonna
 * lookup_options.default_target_label (associazione shopping_category -> pantry_location).
 */
function domo_ensure_lookup_mapping_schema(?PDO $pdo = null): bool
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
            $cols = $pdo->query('PRAGMA table_info(lookup_options)')->fetchAll();
            $exists = false;
            foreach ($cols as $c) {
                if (strtolower((string) ($c['name'] ?? '')) === 'default_target_label') {
                    $exists = true;
                    break;
                }
            }
            if (!$exists) {
                $pdo->exec('ALTER TABLE lookup_options ADD COLUMN default_target_label TEXT NULL DEFAULT NULL');
            }
        } else {
            $st = $pdo->prepare(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'lookup_options' AND COLUMN_NAME = 'default_target_label'"
            );
            $st->execute();
            if ((int) $st->fetchColumn() === 0) {
                $pdo->exec('ALTER TABLE `lookup_options` ADD COLUMN `default_target_label` VARCHAR(100) NULL DEFAULT NULL AFTER `icon_or_color`');
            }
        }

        // Seed idempotente delle mappature logiche iniziali solo per le righe ancora NULL
        $locRows = $pdo->query(
            "SELECT label FROM lookup_options WHERE domain = 'pantry_location' AND is_active = 1 ORDER BY sort_order ASC, label ASC"
        )->fetchAll();
        $activeLocs = array_map(static fn (array $r): string => (string) $r['label'], $locRows);
        $pickLoc = static function (array $candidates, string $fallback) use ($activeLocs): string {
            foreach ($candidates as $cand) {
                foreach ($activeLocs as $al) {
                    if (mb_strtolower($al) === mb_strtolower($cand)) {
                        return $al;
                    }
                }
            }
            foreach ($activeLocs as $al) {
                if (mb_strtolower($al) === mb_strtolower($fallback)) {
                    return $al;
                }
            }
            return $fallback;
        };

        $locFrigo = $pickLoc(['Frigorifero'], 'Frigorifero');
        $locFreezer = $pickLoc(['Freezer'], 'Freezer');
        $locDispensa = $pickLoc(['Dispensa cucina', 'Dispensa'], 'Dispensa cucina');
        $locRipostiglio = $pickLoc(['Ripostiglio', 'Lavanderia'], $locDispensa);

        $catRows = $pdo->query(
            "SELECT id, label FROM lookup_options WHERE domain = 'shopping_category' AND (default_target_label IS NULL OR default_target_label = '')"
        )->fetchAll();

        if (!empty($catRows)) {
            $upd = $pdo->prepare('UPDATE lookup_options SET default_target_label = :tgt WHERE id = :id');
            foreach ($catRows as $cr) {
                $low = mb_strtolower(trim((string) $cr['label']));
                $target = $locDispensa;
                if (preg_match('/(latticin|frigo|uova|carne|pesce|ortofrutt|frutta|verdur|salum|formagg)/u', $low)) {
                    $target = $locFrigo;
                } elseif (preg_match('/(surgelat|freezer|gelat|congelat)/u', $low)) {
                    $target = $locFreezer;
                } elseif (preg_match('/(detersiv|puliz|igiene|cura persona|lavander|giardin)/u', $low)) {
                    $target = $locRipostiglio;
                }
                $upd->execute([':tgt' => $target, ':id' => (int) $cr['id']]);
            }
        }

        $ready = true;
    } catch (Throwable $e) {
        $ready = false;
    }

    return $ready;
}

/**
 * Carica le voci configurabili dalla tabella centralizzata lookup_options.
 *
 * @return list<array<string, mixed>>
 */
function domo_get_lookups(string $domain, bool $onlyActive = true): array
{
    if ($domain === 'household_task_type') {
        domo_ensure_schedule_schema();
    } elseif ($domain === 'deadline_category') {
        domo_ensure_deadlines_schema();
    }
    $hasMapCol = domo_ensure_lookup_mapping_schema();
    $selectCols = $hasMapCol
        ? 'id, domain, label, icon_or_color, default_target_label, sort_order, is_active'
        : 'id, domain, label, icon_or_color, sort_order, is_active';

    $sql = "SELECT {$selectCols}
            FROM lookup_options
            WHERE domain = :domain";
    if ($onlyActive) {
        $sql .= ' AND is_active = 1';
    }
    $sql .= ' ORDER BY sort_order ASC, label ASC';

    $stmt = domo_db()->prepare($sql);
    $stmt->execute([':domain' => $domain]);
    $rows = $stmt->fetchAll();
    if (!$hasMapCol) {
        foreach ($rows as &$r) {
            $r['default_target_label'] = null;
        }
        unset($r);
    }
    return $rows;
}

/**
 * Restituisce solo le etichette (label) di un dominio lookup.
 *
 * @return list<string>
 */
function domo_lookup_labels(string $domain, bool $onlyActive = true): array
{
    return array_values(array_map(
        static fn(array $row): string => (string) $row['label'],
        domo_get_lookups($domain, $onlyActive)
    ));
}

/**
 * Restituisce l'etichetta predefinita di un dominio lookup:
 * se $fallback e tra le voci attive, la preferisce (evitando di ricadere sempre sulla prima riga come "Frigorifero").
 */
function domo_lookup_default_label(string $domain, string $fallback = 'Altro'): string
{
    $labels = domo_lookup_labels($domain, true);
    foreach ($labels as $lbl) {
        if (mb_strtolower($lbl) === mb_strtolower($fallback)) {
            return $lbl;
        }
    }
    return $labels[0] ?? $fallback;
}

/**
 * Ubicazione di fallback sicura per la Dispensa (preferisce sempre "Dispensa cucina", mai "Frigorifero").
 */
function domo_default_pantry_location(): string
{
    $labels = domo_lookup_labels('pantry_location', true);
    foreach (['Dispensa cucina', 'Dispensa', 'Altro'] as $preferred) {
        foreach ($labels as $lbl) {
            if (mb_strtolower($lbl) === mb_strtolower($preferred)) {
                return $lbl;
            }
        }
    }
    return $labels[0] ?? 'Dispensa cucina';
}

/**
 * Restituisce la mappa [categoria_spesa => ubicazione_dispensa_predefinita] da lookup_options.
 *
 * @return array<string, string>
 */
function domo_category_pantry_location_map(?PDO $pdo = null): array
{
    domo_ensure_lookup_mapping_schema($pdo);
    $activeLocs = domo_lookup_labels('pantry_location', true);
    $activeLocByLow = [];
    foreach ($activeLocs as $al) {
        $activeLocByLow[mb_strtolower($al)] = $al;
    }
    $fallbackLoc = domo_default_pantry_location();

    $map = [];
    foreach (domo_get_lookups('shopping_category', true) as $catRow) {
        $catLbl = (string) $catRow['label'];
        $rawTarget = trim((string) ($catRow['default_target_label'] ?? ''));
        if ($rawTarget !== '' && isset($activeLocByLow[mb_strtolower($rawTarget)])) {
            $map[$catLbl] = $activeLocByLow[mb_strtolower($rawTarget)];
        } elseif ($rawTarget !== '') {
            $map[$catLbl] = $rawTarget;
        } else {
            $map[$catLbl] = $fallbackLoc;
        }
    }
    return $map;
}

/**
 * Risolve l'ubicazione di destinazione in Dispensa seguendo la priorita:
 * 1. Ubicazione manuale scelta esplicitamente dall'utente al momento dello scarico
 * 2. Ubicazione specifica salvata sul prodotto nel Catalogo Privato (products.default_location)
 * 3. Ubicazione predefinita associata al Reparto/Categoria (shopping_category -> pantry_location)
 * 4. Fallback sicuro: "Dispensa cucina" (mai ciecamente la prima voce della lista come "Frigorifero").
 */
function domo_resolve_pantry_location(
    ?string $manualLocation = null,
    ?string $productDefaultLocation = null,
    ?string $category = null,
    ?bool $isFood = null,
    ?PDO $pdo = null
): string {
    domo_ensure_lookup_mapping_schema($pdo);
    $activeLocs = domo_lookup_labels('pantry_location', true);
    $canonical = static function (string $loc) use ($activeLocs): string {
        $trimmed = trim($loc);
        foreach ($activeLocs as $al) {
            if (mb_strtolower($al) === mb_strtolower($trimmed)) {
                return $al;
            }
        }
        return $trimmed;
    };

    // 1. Ubicazione manuale esplicita
    if ($manualLocation !== null && trim($manualLocation) !== '') {
        return mb_substr($canonical($manualLocation), 0, 80);
    }

    // 2. Ubicazione specifica del prodotto nel Catalogo Privato
    $prodLoc = trim((string) ($productDefaultLocation ?? ''));
    if ($prodLoc !== '' && mb_strtolower($prodLoc) !== 'dispensa') {
        return mb_substr($canonical($prodLoc), 0, 80);
    }

    // 3. Mappatura configurabile Reparto Spesa -> Ubicazione Dispensa
    $cat = trim((string) ($category ?? ''));
    if ($cat !== '') {
        $map = domo_category_pantry_location_map($pdo);
        foreach ($map as $catKey => $targetLoc) {
            if (mb_strtolower($catKey) === mb_strtolower($cat) && trim($targetLoc) !== '') {
                return mb_substr($canonical($targetLoc), 0, 80);
            }
        }

        // Euristica coerente se la categoria non e presente in lookup_options
        $low = mb_strtolower($cat);
        if (preg_match('/(latticin|frigo|uova|carne|pesce|ortofrutt|frutta|verdur|salum|formagg)/u', $low)) {
            return $canonical('Frigorifero');
        }
        if (preg_match('/(surgelat|freezer|gelat|congelat)/u', $low)) {
            return $canonical('Freezer');
        }
        if (preg_match('/(detersiv|puliz|igiene|cura persona|lavander|giardin)/u', $low)) {
            foreach (['Ripostiglio', 'Lavanderia'] as $cand) {
                foreach ($activeLocs as $al) {
                    if (mb_strtolower($al) === mb_strtolower($cand)) {
                        return $al;
                    }
                }
            }
        }
    }

    if ($isFood === false) {
        foreach (['Ripostiglio', 'Lavanderia'] as $cand) {
            foreach ($activeLocs as $al) {
                if (mb_strtolower($al) === mb_strtolower($cand)) {
                    return $al;
                }
            }
        }
    }

    // 4. Fallback sicuro: Dispensa cucina
    return domo_default_pantry_location();
}

/**
 * Ubicazioni dinamiche della dispensa (da lookup_options: pantry_location).
 *
 * @return array<string, string>
 */
function domo_pantry_locations(): array
{
    $labels = domo_lookup_labels('pantry_location', true);
    $out = [];
    foreach ($labels as $lbl) {
        $out[$lbl] = $lbl;
    }
    return $out;
}

/**
 * Categorie/reparti dinamici per spesa e catalogo prodotti (da lookup_options: shopping_category).
 *
 * @return list<string>
 */
function domo_default_categories(): array
{
    return domo_lookup_labels('shopping_category', true);
}

/**
 * Stanze dinamiche di "La Mia Casa" (da lookup_options: house_room).
 *
 * @return list<string>
 */
function domo_house_rooms(): array
{
    return domo_lookup_labels('house_room', true);
}

/**
 * Tipi di cura/attivita animali dinamici (da lookup_options: pet_care_type).
 *
 * @return list<string>
 */
function domo_pet_care_types(): array
{
    return domo_lookup_labels('pet_care_type', true);
}

/**
 * Tipi dinamici di attivita domestiche / pulizie (da lookup_options: household_task_type).
 *
 * @return list<string>
 */
function domo_household_task_types(): array
{
    return domo_lookup_labels('household_task_type', true);
}

/**
 * Restituisce la configurazione AI effettiva (personale o condivisa dall'admin)
 * per l'utente corrente, oppure null se l'AI BYOK non e attiva/configurata.
 *
 * @param array<string, mixed>|null $user
 * @return array<string, mixed>|null
 */
function domo_ai_effective_config(?array $user = null, bool $refresh = false): ?array
{
    static $cache = [];

    $user ??= domo_current_user();
    if ($user === null) {
        return null;
    }

    $uid = (int) $user['id'];
    if (!$refresh && array_key_exists($uid, $cache)) {
        return $cache[$uid];
    }

    try {
        $pdo = domo_db();

        // 1. Configurazione personale attiva
        $stmt = $pdo->prepare(
            "SELECT id, user_id, provider, api_key_encrypted, api_key_hint, model_name,
                    custom_endpoint, is_shared_with_family, is_enabled
             FROM ai_settings
             WHERE user_id = :uid AND is_enabled = 1 AND provider <> 'none'
               AND api_key_encrypted IS NOT NULL AND api_key_encrypted <> ''
             LIMIT 1"
        );
        $stmt->execute([':uid' => $uid]);
        $own = $stmt->fetch();
        if ($own) {
            $own['source'] = 'personal';
            $cache[$uid] = $own;
            return $own;
        }

        // 2. Configurazione condivisa da un amministratore con la famiglia
        $shared = $pdo->query(
            "SELECT a.id, a.user_id, a.provider, a.api_key_encrypted, a.api_key_hint, a.model_name,
                    a.custom_endpoint, a.is_shared_with_family, a.is_enabled
             FROM ai_settings a
             INNER JOIN users u ON u.id = a.user_id
             WHERE u.role = 'admin' AND u.is_active = 1
               AND a.is_enabled = 1 AND a.is_shared_with_family = 1
               AND a.provider <> 'none'
               AND a.api_key_encrypted IS NOT NULL AND a.api_key_encrypted <> ''
             ORDER BY a.id ASC
             LIMIT 1"
        )->fetch();

        if ($shared) {
            $shared['source'] = 'family_shared';
            $cache[$uid] = $shared;
            return $shared;
        }
    } catch (Throwable $e) {
        // Se la tabella ai_settings non esiste ancora su MySQL prima della migrazione, Domo continua al 100% senza AI
        $cache[$uid] = null;
        return null;
    }

    $cache[$uid] = null;
    return null;
}

/**
 * Indica se l'Assistente AI opzionale e attivo per l'utente corrente.
 */
function domo_ai_is_available(?array $user = null): bool
{
    return domo_ai_effective_config($user) !== null;
}

// ============================================================================
// MOTORE TEMI MODULARI (themes/<slug>/) E PERSONALIZZAZIONI UTENTE
// ============================================================================

/**
 * Elenco dei 4 temi core preinstallati in Domo (protetti da eliminazione accidentale).
 *
 * @return list<string>
 */
function domo_core_theme_slugs(): array
{
    return ['mint-breeze', 'warm-terracotta', 'nordic-light', 'deep-marine', 'forest-botanical'];
}

/**
 * Scansiona la directory themes/ e restituisce tutti i temi validi trovati.
 *
 * @return array<string, array<string, mixed>>
 */
function domo_discover_themes(bool $refresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$refresh) {
        return $cache;
    }

    $themesDir = DOMO_ROOT . '/themes';
    $found = [];

    if (is_dir($themesDir)) {
        $entries = scandir($themesDir) ?: [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (!preg_match('/^[a-z0-9-]{2,64}$/', $entry)) {
                continue;
            }
            $dir = $themesDir . '/' . $entry;
            $metaFile = $dir . '/theme.json';
            $cssFile = $dir . '/theme.css';
            if (!is_dir($dir) || !is_file($metaFile) || !is_file($cssFile)) {
                continue;
            }
            $raw = @file_get_contents($metaFile);
            if (!is_string($raw)) {
                continue;
            }
            $meta = json_decode($raw, true);
            if (!is_array($meta) || empty($meta['name'])) {
                continue;
            }

            $slug = $entry;
            $variant = strtolower((string) ($meta['variant'] ?? 'light')) === 'dark' ? 'dark' : 'light';
            $found[$slug] = [
                'slug' => $slug,
                'name' => mb_substr((string) $meta['name'], 0, 80),
                'description' => mb_substr((string) ($meta['description'] ?? ''), 0, 240),
                'author' => mb_substr((string) ($meta['author'] ?? 'Domo'), 0, 80),
                'version' => mb_substr((string) ($meta['version'] ?? '1.0.0'), 0, 20),
                'variant' => $variant,
                'preview' => is_array($meta['preview'] ?? null) ? $meta['preview'] : [],
                'tokens' => is_array($meta['tokens'] ?? null) ? $meta['tokens'] : [],
                'is_core' => in_array($slug, domo_core_theme_slugs(), true),
                'has_layout_override' => in_array($slug, domo_core_theme_slugs(), true) && is_file($dir . '/layout.php'),
                'css_url' => domo_url('themes/' . $slug . '/theme.css'),
            ];
        }
    }

    // Ordina mettendo prima i 4 temi core nell'ordine curato, poi eventuali temi custom in ordine alfabetico
    $ordered = [];
    foreach (domo_core_theme_slugs() as $coreSlug) {
        if (isset($found[$coreSlug])) {
            $ordered[$coreSlug] = $found[$coreSlug];
            unset($found[$coreSlug]);
        }
    }
    ksort($found);
    foreach ($found as $slug => $meta) {
        $ordered[$slug] = $meta;
    }

    $cache = $ordered;
    return $cache;
}

/**
 * Restituisce il tema predefinito di sistema salvato in app_settings.
 */
function domo_get_system_default_theme(): string
{
    $themes = domo_discover_themes();
    $fallback = isset($themes['warm-terracotta'])
        ? 'warm-terracotta'
        : (isset($themes['nordic-light']) ? 'nordic-light' : (string) (array_key_first($themes) ?? 'warm-terracotta'));

    try {
        $stmt = domo_db()->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'default_theme_slug' LIMIT 1");
        $stmt->execute();
        $val = (string) ($stmt->fetchColumn() ?: '');
        if ($val !== '' && isset($themes[$val])) {
            return $val;
        }
    } catch (Throwable $e) {
        // Tabella non ancora migrata
    }

    return $fallback;
}

/**
 * Valida e sanitizza le personalizzazioni utente (Customizer) per sicurezza CSS/CSP.
 *
 * @param array<string, mixed> $raw
 * @return array<string, string>
 */
function domo_sanitize_theme_overrides(array $raw): array
{
    $clean = [];
    $colorKeys = ['accent_primary', 'accent_secondary', 'bg_app', 'bg_surface'];
    foreach ($colorKeys as $ck) {
        $val = trim((string) ($raw[$ck] ?? ''));
        if (preg_match('/^#[0-9a-fA-F]{6}$/', $val)) {
            $clean[$ck] = strtolower($val);
        }
    }

    if (isset($raw['radius_card']) && $raw['radius_card'] !== '') {
        $r = max(0, min(28, (int) $raw['radius_card']));
        $clean['radius_card'] = (string) $r;
    }

    $density = (string) ($raw['density'] ?? '');
    if (in_array($density, ['compact', 'normal', 'spacious'], true)) {
        $clean['density'] = $density;
    }

    $fontPreset = (string) ($raw['font_preset'] ?? '');
    if (in_array($fontPreset, ['system', 'humanist', 'editorial', 'geometric'], true)) {
        $clean['font_preset'] = $fontPreset;
    }

    $cardStyle = (string) ($raw['card_style'] ?? '');
    if (in_array($cardStyle, ['bordered', 'elevated', 'soft'], true)) {
        $clean['card_style'] = $cardStyle;
    }

    $sidebarStyle = (string) ($raw['sidebar_style'] ?? '');
    if (in_array($sidebarStyle, ['solid', 'tinted', 'elevated'], true)) {
        $clean['sidebar_style'] = $sidebarStyle;
    }

    return $clean;
}

/**
 * Risolve tema attivo + personalizzazioni per l'utente corrente (o ospite in login).
 *
 * @param array<string, mixed>|null $user
 * @return array{slug: string, theme: array<string, mixed>, overrides: array<string, string>, updated_at: string}
 */
function domo_get_user_theme_state(?array $user = null, bool $refresh = false): array
{
    static $cache = [];

    $uid = $user !== null ? (int) ($user['id'] ?? 0) : 0;
    if (!$refresh && isset($cache[$uid])) {
        return $cache[$uid];
    }

    $themes = domo_discover_themes($refresh);
    $slug = domo_get_system_default_theme();
    $overrides = [];
    $updatedAt = '1';

    if ($uid > 0) {
        try {
            $stmt = domo_db()->prepare(
                'SELECT active_theme_slug, theme_overrides_json, updated_at
                 FROM user_theme_settings
                 WHERE user_id = :uid
                 LIMIT 1'
            );
            $stmt->execute([':uid' => $uid]);
            $row = $stmt->fetch();
            if ($row) {
                $cand = (string) ($row['active_theme_slug'] ?? '');
                if ($cand !== '' && isset($themes[$cand])) {
                    $slug = $cand;
                }
                if (!empty($row['theme_overrides_json'])) {
                    $dec = json_decode((string) $row['theme_overrides_json'], true);
                    if (is_array($dec)) {
                        $overrides = domo_sanitize_theme_overrides($dec);
                    }
                }
                $updatedAt = (string) ($row['updated_at'] ?? '1');
            } elseif (($user['theme_preference'] ?? '') === 'dark' && isset($themes['deep-marine'])) {
                $slug = 'deep-marine';
            }
        } catch (Throwable $e) {
            if (($user['theme_preference'] ?? '') === 'dark' && isset($themes['deep-marine'])) {
                $slug = 'deep-marine';
            }
        }
    }

    $themeMeta = $themes[$slug] ?? [
        'slug' => 'nordic-light',
        'name' => 'Nordic Daylight',
        'variant' => 'light',
        'css_url' => domo_url('themes/nordic-light/theme.css'),
        'preview' => [],
        'tokens' => [],
        'has_layout_override' => false,
    ];

    $state = [
        'slug' => $themeMeta['slug'],
        'theme' => $themeMeta,
        'overrides' => $overrides,
        'updated_at' => $updatedAt,
    ];
    $cache[$uid] = $state;
    return $state;
}

/**
 * Etichette italiane per domini storico/notifiche.
 */
function domo_domain_label(string $domain): string
{
    return match ($domain) {
        'shopping' => 'Spesa',
        'pantry' => 'Dispensa',
        'cleaning' => 'Pulizie',
        'maintenance' => 'Manutenzioni',
        'pets' => 'Animali',
        'garden' => 'Giardino',
        'personal_care' => 'Cura Persona',
        'recipes' => 'Ricettario & Pasti',
        default => ucfirst($domain),
    };
}

/**
 * Restituisce l'icona SVG inline leggera (funziona offline senza CDN).
 */
function domo_icon(string $name, string $class = 'icon'): string
{
    $paths = [
        'home' => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9.5V20a1 1 0 0 0 1 1h4v-6h4v6h4a1 1 0 0 0 1-1V9.5"/>',
        'cart' => '<circle cx="9" cy="20" r="1.5"/><circle cx="17" cy="20" r="1.5"/><path d="M3 4h2l2.4 11.2a1 1 0 0 0 1 .8h9.8a1 1 0 0 0 1-.8L21 7H6"/>',
        'box' => '<path d="M21 8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16Z"/><path d="m3.3 7 8.7 5 8.7-5"/><path d="M12 22V12"/>',
        'barcode' => '<path d="M3 5v14"/><path d="M7 5v14"/><path d="M11 5v14"/><path d="M14 5v14"/><path d="M18 5v14"/><path d="M21 5v14"/>',
        'sparkles' => '<path d="m12 3-1.9 5.8a2 2 0 0 1-1.3 1.3L3 12l5.8 1.9a2 2 0 0 1 1.3 1.3L12 21l1.9-5.8a2 2 0 0 1 1.3-1.3L21 12l-5.8-1.9a2 2 0 0 1-1.3-1.3Z"/>',
        'wrench' => '<path d="M14.7 6.3a4 4 0 0 0-5.4 5.4l-5.6 5.6a1.5 1.5 0 0 0 2.1 2.1l5.6-5.6a4 4 0 0 0 5.4-5.4l-2.3 2.3-2.1-2.1Z"/>',
        'paw' => '<circle cx="6.5" cy="9.5" r="2"/><circle cx="10.5" cy="6" r="2"/><circle cx="14.5" cy="6" r="2"/><circle cx="18.5" cy="9.5" r="2"/><path d="M12 12c-3.5 0-6 2.3-6 5 0 1.7 1.3 3 3 3h6c1.7 0 3-1.3 3-3 0-2.7-2.5-5-6-5Z"/>',
        'leaf' => '<path d="M11 20A7 7 0 0 1 9.8 6.1C15.5 5 17 4.5 19 2c1 2 2 4.2 2 8 0 5.5-4.8 10-10 10Z"/><path d="M2 21c0-3 1.9-5.5 5.1-6.7"/>',
        'clock' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
        'calendar' => '<rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/>',
        'users' => '<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/>',
        'settings' => '<circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.6.85 1 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1Z"/>',
        'sun' => '<circle cx="12" cy="12" r="4"/><path d="M12 2v2"/><path d="M12 20v2"/><path d="m4.93 4.93 1.41 1.41"/><path d="m17.66 17.66 1.41 1.41"/><path d="M2 12h2"/><path d="M20 12h2"/><path d="m6.34 17.66-1.41 1.41"/><path d="m19.07 4.93-1.41 1.41"/>',
        'moon' => '<path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/>',
        'menu' => '<path d="M4 6h16"/><path d="M4 12h16"/><path d="M4 18h16"/>',
        'logout' => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/>',
        'plus' => '<path d="M12 5v14"/><path d="M5 12h14"/>',
        'check' => '<polyline points="20 6 9 17 4 12"/>',
        'alert' => '<path d="m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3Z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
        'x' => '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>',
        'user' => '<path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>',
        'palette' => '<circle cx="13.5" cy="6.5" r="1"/><circle cx="17.5" cy="10.5" r="1"/><circle cx="8.5" cy="7.5" r="1"/><circle cx="6.5" cy="12.5" r="1"/><path d="M12 2C6.5 2 2 6.5 2 12s4.5 10 10 10c.9 0 1.5-.7 1.5-1.5 0-.4-.1-.7-.4-1-.3-.3-.4-.6-.4-1 0-.8.7-1.5 1.5-1.5H16c3.3 0 6-2.7 6-6 0-5-4.5-9-10-9Z"/>',
        'bell' => '<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>',
        'shield' => '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/>',
        'heart' => '<path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/>',
        'utensils' => '<path d="M3 2v7c0 1.1.9 2 2 2h4a2 2 0 0 0 2-2V2"/><path d="M7 2v20"/><path d="M21 15V2v0a5 5 0 0 0-5 5v6c0 1.1.9 2 2 2h3Zm0 0v7"/>',
        'clipboard' => '<rect x="8" y="2" width="8" height="4" rx="1"/><path d="M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2"/><path d="M9 12h6"/><path d="M9 16h6"/>',
        'lock' => '<rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>',
        'help' => '<circle cx="12" cy="12" r="10"/><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"/><line x1="12" y1="17" x2="12.01" y2="17"/>',
    ];

    $inner = $paths[$name] ?? $paths['home'];
    $safeClass = domo_e($class);
    return '<svg class="' . $safeClass . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $inner . '</svg>';
}

/**
 * Restituisce lo stato di configurazione dei certificati CA SSL per PHP cURL
 * (utile per la diagnostica in Impostazioni -> Sistema e per l'auto-rilevamento di config/cacert.pem).
 *
 * @return array{
 *     curl_loaded: bool,
 *     is_windows: bool,
 *     ini_cainfo: string,
 *     ini_cainfo_valid: bool,
 *     local_cacert_path: string,
 *     local_cacert_exists: bool,
 *     status: string,
 *     detail: string
 * }
 */
function domo_curl_ssl_status(): array
{
    $curlLoaded = function_exists('curl_init');
    $isWindows = (PHP_OS_FAMILY === 'Windows');
    $iniCaInfo = trim((string) ini_get('curl.cainfo'));
    $iniCaInfoValid = $iniCaInfo !== '' && is_file($iniCaInfo) && is_readable($iniCaInfo);

    $localCaPath = __DIR__ . '/../config/cacert.pem';
    $localCaExists = is_file($localCaPath) && is_readable($localCaPath) && (int) @filesize($localCaPath) > 1024;

    if (!$curlLoaded) {
        $status = 'fail';
        $detail = 'Estensione PHP cURL non attiva: impossibile interrogare API esterne (AI, ricerca prodotti, Telegram/WhatsApp).';
    } elseif ($localCaExists) {
        $status = 'ok';
        $detail = 'CA bundle locale rilevato e attivo (config/cacert.pem): verifica certificati SSL rigorosa operativa.';
    } elseif ($iniCaInfoValid) {
        $status = 'ok';
        $detail = 'Certificati CA configurati in php.ini (curl.cainfo = ' . basename($iniCaInfo) . ').';
    } elseif ($isWindows) {
        $status = 'warn';
        $detail = 'Su Windows ne curl.cainfo (php.ini) ne config/cacert.pem risultano presenti: le chiamate HTTPS esterne potrebbero fallire con "unable to get local issuer certificate". Scarica il bundle Mozilla da https://curl.se/ca/cacert.pem e salvalo in config/cacert.pem.';
    } else {
        $status = 'ok';
        $detail = 'Ambiente ' . PHP_OS_FAMILY . ': cURL utilizza i certificati CA di sistema (config/cacert.pem non necessario su hosting Linux Aruba).';
    }

    return [
        'curl_loaded' => $curlLoaded,
        'is_windows' => $isWindows,
        'ini_cainfo' => $iniCaInfo,
        'ini_cainfo_valid' => $iniCaInfoValid,
        'local_cacert_path' => $localCaPath,
        'local_cacert_exists' => $localCaExists,
        'status' => $status,
        'detail' => $detail,
    ];
}

/**
 * Helper centralizzato per tutte le chiamate HTTP/HTTPS esterne tramite PHP cURL.
 *
 * - Applica sempre di default la verifica SSL rigorosa (CURLOPT_SSL_VERIFYPEER = true, CURLOPT_SSL_VERIFYHOST = 2).
 * - Se esiste il file opzionale config/cacert.pem (es. ambiente locale Windows), imposta automaticamente CURLOPT_CAINFO.
 * - Su hosting Linux (Aruba) senza config/cacert.pem usa normalmente lo store CA di sistema.
 *
 * @param array<int, mixed> $options Opzioni CURLOPT_* (deve includere CURLOPT_URL).
 * @return array{ok: bool, status: int, body: string, error: string, errno: int, is_ssl_error: bool}
 */
function domo_curl_exec(array $options): array
{
    if (!function_exists('curl_init')) {
        return [
            'ok' => false,
            'status' => 0,
            'body' => '',
            'error' => 'Estensione PHP cURL non disponibile sul server.',
            'errno' => -1,
            'is_ssl_error' => false,
        ];
    }

    $url = isset($options[CURLOPT_URL]) ? (string) $options[CURLOPT_URL] : '';
    if ($url === '') {
        return [
            'ok' => false,
            'status' => 0,
            'body' => '',
            'error' => 'URL richiesta cURL mancante.',
            'errno' => -1,
            'is_ssl_error' => false,
        ];
    }

    $defaults = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ];

    // Auto-rilevamento CA bundle locale opzionale (es. sviluppo Windows locale)
    $localCaBundle = __DIR__ . '/../config/cacert.pem';
    if (!isset($options[CURLOPT_CAINFO]) && is_file($localCaBundle) && is_readable($localCaBundle)) {
        $defaults[CURLOPT_CAINFO] = $localCaBundle;
    }

    // Forza verifica SSL rigorosa salvo esplicita configurazione coerente
    $finalOptions = $options + $defaults;
    $finalOptions[CURLOPT_SSL_VERIFYPEER] = true;
    $finalOptions[CURLOPT_SSL_VERIFYHOST] = 2;

    $ch = curl_init();
    if ($ch === false) {
        return [
            'ok' => false,
            'status' => 0,
            'body' => '',
            'error' => 'Errore inizializzazione sessione cURL.',
            'errno' => -1,
            'is_ssl_error' => false,
        ];
    }

    curl_setopt_array($ch, $finalOptions);
    $raw = curl_exec($ch);
    $errno = curl_errno($ch);
    $curlErr = curl_error($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $sslErrnos = [35, 51, 58, 60, 77, 83];
    $isSslError = in_array($errno, $sslErrnos, true)
        || ($curlErr !== '' && (stripos($curlErr, 'SSL') !== false || stripos($curlErr, 'certificate') !== false));

    if ($raw === false) {
        $msg = $curlErr !== '' ? $curlErr : 'Errore di connessione verso il servizio esterno.';
        if ($isSslError && ($errno === 60 || $errno === 77 || stripos($msg, 'local issuer certificate') !== false)) {
            $msg = 'Errore certificato SSL (' . $msg . '). Su Windows/locale scarica cacert.pem da https://curl.se/ca/cacert.pem e salvalo in config/cacert.pem (oppure imposta curl.cainfo in php.ini).';
        } elseif ($errno === 28) {
            $msg = 'Timeout connessione verso il servizio esterno (' . $msg . '). Riprova tra qualche secondo.';
        }

        return [
            'ok' => false,
            'status' => $httpCode,
            'body' => '',
            'error' => $msg,
            'errno' => $errno,
            'is_ssl_error' => $isSslError,
        ];
    }

    $ok = ($httpCode >= 200 && $httpCode < 300);
    return [
        'ok' => $ok,
        'status' => $httpCode,
        'body' => (string) $raw,
        'error' => $ok ? '' : "Risposta HTTP {$httpCode} dal servizio esterno.",
        'errno' => $errno,
        'is_ssl_error' => false,
    ];
}

/**
 * Restituisce true se l'istanza gira in Modalita Demo Pubblica (DEMO_MODE).
 * Supporta sia la costante PHP DEMO_MODE sia config['app']['demo_mode'].
 */
function domo_is_demo_mode(): bool
{
    if (defined('DEMO_MODE')) {
        return (bool) DEMO_MODE;
    }
    return (bool) domo_config('app.demo_mode', false);
}

/**
 * Intervallo di auto-reset dell'istanza demo pubblica (in ore, default 6).
 */
function domo_demo_reset_hours(): int
{
    $hours = defined('DEMO_RESET_HOURS')
        ? (int) DEMO_RESET_HOURS
        : (int) domo_config('app.demo_reset_hours', 6);
    return max(1, min(168, $hours));
}

/**
 * Restituisce l'URL configurato per le donazioni (DONATION_URL / app.donation_url)
 * solo se e un URL https:// valido, altrimenti stringa vuota.
 */
function domo_donation_url(): string
{
    $raw = defined('DONATION_URL')
        ? trim((string) DONATION_URL)
        : trim((string) domo_config('app.donation_url', ''));
    if ($raw === '' || filter_var($raw, FILTER_VALIDATE_URL) === false) {
        return '';
    }
    $scheme = strtolower((string) parse_url($raw, PHP_URL_SCHEME));
    return $scheme === 'https' ? $raw : '';
}

/**
 * Blocca un'operazione critica quando DEMO_MODE e attivo (risposta JSON 403).
 */
function domo_block_in_demo_mode(string $message = 'Operazione disabilitata nella Modalita Demo Pubblica.'): void
{
    if (domo_is_demo_mode()) {
        domo_json_error($message, 403);
    }
}

/**
 * Genera HTML discreto per il pulsante "Supporta Domo / Dona ora" quando DONATION_URL e valorizzato.
 */
function domo_donation_link_html(string $label = 'Supporta Domo', string $extraClass = 'btn btn-ghost btn-sm'): string
{
    $url = domo_donation_url();
    if ($url === '') {
        return '';
    }
    return '<a class="' . domo_e($extraClass) . ' domo-donate-link" href="' . domo_e($url) . '" target="_blank" rel="noopener noreferrer">&#9829; ' . domo_e($label) . '</a>';
}

/**
 * Legge una chiave di configurazione globale dalla tabella app_settings (MySQL + SQLite).
 */
function domo_get_app_setting(string $key, ?string $default = null): ?string
{
    try {
        $stmt = domo_db()->prepare('SELECT setting_value FROM app_settings WHERE setting_key = :k LIMIT 1');
        $stmt->execute([':k' => $key]);
        $val = $stmt->fetchColumn();
        if ($val !== false && $val !== null) {
            return (string) $val;
        }
    } catch (Throwable $e) {
        // Tabella non ancora creata in installazioni legacy
    }
    return $default;
}

/**
 * Salva (upsert) una chiave globale nella tabella app_settings (MySQL + SQLite).
 */
function domo_set_app_setting(string $key, ?string $value): void
{
    $pdo = domo_db();
    $now = domo_now();
    try {
        if (domo_db_driver() === 'sqlite') {
            $pdo->exec('CREATE TABLE IF NOT EXISTS app_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NULL DEFAULT NULL, updated_at TEXT NOT NULL)');
        } else {
            $pdo->exec('CREATE TABLE IF NOT EXISTS app_settings (setting_key VARCHAR(120) PRIMARY KEY, setting_value TEXT NULL DEFAULT NULL, updated_at DATETIME NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        }
    } catch (Throwable $e) {
        // Tabella gia esistente o permessi DDL limitati
    }

    if (domo_db_driver() === 'sqlite') {
        $stmt = $pdo->prepare(
            'INSERT INTO app_settings (setting_key, setting_value, updated_at)
             VALUES (:k, :v, :now)
             ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, updated_at = excluded.updated_at'
        );
    } else {
        $stmt = $pdo->prepare(
            'INSERT INTO app_settings (setting_key, setting_value, updated_at)
             VALUES (:k, :v, :now)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)'
        );
    }
    $stmt->execute([':k' => $key, ':v' => $value, ':now' => $now]);
}

/**
 * Catalogo dei moduli opzionali della casa attivabili/disattivabili dall'amministratore.
 * I moduli core (Dashboard, Calendario, Lista Spesa, Dispensa, Catalogo Prodotti, Pulizie & Casa) restano sempre attivi.
 *
 * @return array<string, array{key: string, label: string, icon: string, description: string, setting_key: string, mod_class: string}>
 */
function domo_optional_house_modules(): array
{
    return [
        'garden' => [
            'key' => 'garden',
            'label' => domo_t('house_modules.garden_label', 'Giardino e Piante'),
            'icon' => 'leaf',
            'description' => domo_t('house_modules.garden_desc', 'Annaffiature, potature, orto e cure stagionali di piante o spazi esterni.'),
            'setting_key' => 'module_enabled_garden',
            'mod_class' => 'mod-garden',
        ],
        'pets' => [
            'key' => 'pets',
            'label' => domo_t('house_modules.pets_label', 'Animali Domestici'),
            'icon' => 'paw',
            'description' => domo_t('house_modules.pets_desc', 'Anagrafica animali, vaccini, visite veterinarie, terapie e scorte dedicate.'),
            'setting_key' => 'module_enabled_pets',
            'mod_class' => 'mod-pets',
        ],
        'maintenance' => [
            'key' => 'maintenance',
            'label' => domo_t('house_modules.maintenance_label', 'Manutenzioni Casa'),
            'icon' => 'wrench',
            'description' => domo_t('house_modules.maintenance_desc', 'Scadenze casa, caldaia, filtri, impianti e interventi di manutenzione periodica.'),
            'setting_key' => 'module_enabled_maintenance',
            'mod_class' => 'mod-maintenance',
        ],
        'personal_care' => [
            'key' => 'personal_care',
            'label' => domo_t('house_modules.personal_care_label', 'Cura Persona'),
            'icon' => 'heart',
            'description' => domo_t('house_modules.personal_care_desc', 'Terapie personali, farmaci, integratori, visite mediche, analisi e benessere con privacy privata/condivisa.'),
            'setting_key' => 'module_enabled_personal_care',
            'mod_class' => 'mod-personal-care',
        ],
        'recipes' => [
            'key' => 'recipes',
            'label' => domo_t('house_modules.recipes_label', 'Ricettario & Pasti'),
            'icon' => 'utensils',
            'description' => domo_t('house_modules.recipes_desc', 'Archivio ricette di casa, verifica giacenze in Dispensa, invio mancanti in Spesa e pianificatore pasti.'),
            'setting_key' => 'module_enabled_recipes',
            'mod_class' => 'mod-recipes',
        ],
        'household_board' => [
            'key' => 'household_board',
            'label' => domo_t('house_modules.household_board_label', 'Bacheca & Rubrica'),
            'icon' => 'clipboard',
            'description' => domo_t('house_modules.household_board_desc', 'Note condivise/post-it fissabili in Dashboard, liste riutilizzabili (valigia, chiusura casa) e rubrica contatti utili/emergenze.'),
            'setting_key' => 'module_enabled_household_board',
            'mod_class' => 'mod-household-board',
        ],
    ];
}

/**
 * Restituisce lo stato attivo/disattivo (bool) dei moduli opzionali della casa.
 * Tutti attivi (true) per default se non ancora configurati.
 *
 * @return array<string, bool>
 */
function domo_get_house_modules_state(bool $refresh = false): array
{
    static $cache = null;
    if (!$refresh && is_array($cache)) {
        return $cache;
    }

    $catalog = domo_optional_house_modules();
    $state = [];
    foreach ($catalog as $modKey => $meta) {
        $raw = domo_get_app_setting($meta['setting_key'], '1');
        $state[$modKey] = ($raw === null || $raw === '' || $raw === '1' || strtolower($raw) === 'true');
    }

    $cache = $state;
    return $state;
}

/**
 * Indica se un modulo e attivo a livello globale per la casa.
 * I moduli core (non presenti tra gli opzionali) restituiscono sempre true.
 */
function domo_is_house_module_enabled(string $module): bool
{
    $state = domo_get_house_modules_state();
    if (!array_key_exists($module, $state)) {
        return true;
    }
    return (bool) $state[$module];
}

/**
 * Risolve le chiavi VAPID per Web Push controllando in ordine:
 * 1) Database app_settings (configurabili dal pannello Admin in Impostazioni -> Alert & Notifiche)
 * 2) config/config.php -> notifications.webpush.*
 * 3) config/config.php -> webpush.* (fallback tollerante se incollato alla root di config.php)
 *
 * @return array{subject: string, public_key: string, private_key: string, configured: bool, source: string, private_hint: string}
 */
function domo_webpush_vapid_config(): array
{
    $dbPub = trim((string) (domo_get_app_setting('webpush_vapid_public_key', '') ?? ''));
    $dbPriv = trim((string) (domo_get_app_setting('webpush_vapid_private_key', '') ?? ''));
    $dbSubj = trim((string) (domo_get_app_setting('webpush_vapid_subject', '') ?? ''));

    $cfgPub = trim((string) domo_config('notifications.webpush.vapid_public_key', ''));
    $cfgPriv = trim((string) domo_config('notifications.webpush.vapid_private_key', ''));
    $cfgSubj = trim((string) domo_config('notifications.webpush.vapid_subject', ''));

    // Fallback tollerante se l'utente ha incollato 'webpush' direttamente alla root di config.php
    if ($cfgPub === '' && $cfgPriv === '') {
        $cfgPub = trim((string) domo_config('webpush.vapid_public_key', ''));
        $cfgPriv = trim((string) domo_config('webpush.vapid_private_key', ''));
        if ($cfgSubj === '') {
            $cfgSubj = trim((string) domo_config('webpush.vapid_subject', ''));
        }
    }

    if ($dbPub !== '' && $dbPriv !== '') {
        $pub = $dbPub;
        $priv = $dbPriv;
        $subj = $dbSubj !== '' ? $dbSubj : ($cfgSubj !== '' ? $cfgSubj : 'mailto:admin@localhost');
        $source = 'database';
    } elseif ($cfgPub !== '' && $cfgPriv !== '') {
        $pub = $cfgPub;
        $priv = $cfgPriv;
        $subj = $cfgSubj !== '' ? $cfgSubj : 'mailto:admin@localhost';
        $source = 'config';
    } else {
        $pub = $dbPub !== '' ? $dbPub : $cfgPub;
        $priv = $dbPriv !== '' ? $dbPriv : $cfgPriv;
        $subj = $dbSubj !== '' ? $dbSubj : ($cfgSubj !== '' ? $cfgSubj : '');
        $source = 'none';
    }

    $privHint = $priv !== ''
        ? (strlen($priv) > 4 ? '••••••' . substr($priv, -4) : '••••')
        : '';

    return [
        'subject' => $subj,
        'public_key' => $pub,
        'private_key' => $priv,
        'configured' => ($pub !== '' && $priv !== ''),
        'source' => $source,
        'private_hint' => $privHint,
    ];
}
