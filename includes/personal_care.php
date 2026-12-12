<?php
declare(strict_types=1);

/**
 * Domo - Modulo Cura della Persona (personal_care):
 * - Auto-verifica idempotente dello schema (MySQL 8 + SQLite 3)
 * - Motore di privacy granulare a doppio livello:
 *     1) Permessi modulo (`personal_care`: none | view | operate) + Modulo Casa attivo
 *     2) Privacy per singola voce (`is_private = 1` di default: visibile SOLO al proprietario,
 *        mai visibile ad altri familiari né all'amministratore) + Delega Caregiver su voci condivise (`is_private = 0`)
 * - Completamento terapia/visita con scarico scorta da Dispensa (`pantry_items`) e riordino discreto in Lista Spesa.
 */

/**
 * Assicura in modo idempotente tabelle, colonne e lookup iniziali del modulo Cura Persona.
 */
function domo_ensure_personal_care_schema(?PDO $pdo = null): bool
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
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS personal_care_schedules (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    owner_user_id INTEGER NOT NULL,
                    created_by INTEGER NULL DEFAULT NULL,
                    care_type TEXT NOT NULL DEFAULT 'Terapie & Farmaci',
                    title TEXT NOT NULL,
                    dosage_or_notes TEXT NULL DEFAULT NULL,
                    doctor_or_location TEXT NULL DEFAULT NULL,
                    is_private INTEGER NOT NULL DEFAULT 1,
                    is_recurring INTEGER NOT NULL DEFAULT 0,
                    recurrence_unit TEXT NOT NULL DEFAULT 'none',
                    recurrence_value INTEGER NOT NULL DEFAULT 1,
                    recurrence_end_mode TEXT NOT NULL DEFAULT 'never',
                    end_after_count INTEGER NULL DEFAULT NULL,
                    end_until_date TEXT NULL DEFAULT NULL,
                    next_due_at TEXT NOT NULL,
                    due_time TEXT NULL DEFAULT NULL,
                    remind_days_before INTEGER NOT NULL DEFAULT 0,
                    pantry_item_id INTEGER NULL DEFAULT NULL,
                    dose_quantity REAL NOT NULL DEFAULT 1,
                    discreet_shopping_label INTEGER NOT NULL DEFAULT 1,
                    last_done_at TEXT NULL DEFAULT NULL,
                    last_done_by INTEGER NULL DEFAULT NULL,
                    is_active INTEGER NOT NULL DEFAULT 1,
                    created_at TEXT NOT NULL,
                    updated_at TEXT NOT NULL
                )"
            );
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_pc_owner_active ON personal_care_schedules (owner_user_id, is_active, next_due_at)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_pc_privacy_due ON personal_care_schedules (is_active, is_private, next_due_at)');

            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS personal_care_delegations (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    owner_user_id INTEGER NOT NULL,
                    delegate_user_id INTEGER NOT NULL,
                    can_operate INTEGER NOT NULL DEFAULT 1,
                    created_by INTEGER NULL DEFAULT NULL,
                    created_at TEXT NOT NULL,
                    UNIQUE (owner_user_id, delegate_user_id)
                )'
            );

            $addSqliteCol = static function (PDO $db, string $table, string $col, string $def): void {
                $cols = $db->query("PRAGMA table_info({$table})")->fetchAll();
                foreach ($cols as $c) {
                    if (strtolower((string) ($c['name'] ?? '')) === strtolower($col)) {
                        return;
                    }
                }
                if (!empty($cols)) {
                    $db->exec("ALTER TABLE {$table} ADD COLUMN {$col} {$def}");
                }
            };
            $addSqliteCol($pdo, 'notification_settings', 'notify_personal_care', 'INTEGER NOT NULL DEFAULT 1');
            $addSqliteCol($pdo, 'notification_settings', 'discreet_lockscreen', 'INTEGER NOT NULL DEFAULT 0');
            $addSqliteCol($pdo, 'operational_history', 'is_private', 'INTEGER NOT NULL DEFAULT 0');
            $addSqliteCol($pdo, 'operational_history', 'owner_user_id', 'INTEGER NULL DEFAULT NULL');

            // Su SQLite rimuovi eventuale vecchio CHECK su operational_history.domain che esclude 'personal_care'
            $ohSql = (string) ($pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='operational_history'")->fetchColumn() ?: '');
            if ($ohSql !== '' && stripos($ohSql, 'CHECK') !== false && stripos($ohSql, 'personal_care') === false) {
                $existingCols = array_map(
                    static fn (array $c): string => (string) $c['name'],
                    $pdo->query('PRAGMA table_info(operational_history)')->fetchAll()
                );
                $inTx = $pdo->inTransaction();
                if (!$inTx) {
                    $pdo->exec('PRAGMA foreign_keys = OFF');
                    $pdo->beginTransaction();
                }
                try {
                    $pdo->exec(
                        "CREATE TABLE operational_history_pc_new (
                            id INTEGER PRIMARY KEY AUTOINCREMENT,
                            domain TEXT NOT NULL,
                            action_type TEXT NOT NULL DEFAULT 'completed',
                            entity_id INTEGER NULL DEFAULT NULL,
                            title TEXT NOT NULL,
                            details TEXT NULL DEFAULT NULL,
                            duration_seconds INTEGER NULL DEFAULT NULL,
                            duration_minutes INTEGER NULL DEFAULT NULL,
                            room_or_zone TEXT NULL DEFAULT NULL,
                            performed_by INTEGER NULL DEFAULT NULL,
                            performed_by_name TEXT NULL DEFAULT NULL,
                            performed_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                            is_demo INTEGER NOT NULL DEFAULT 0,
                            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                            is_private INTEGER NOT NULL DEFAULT 0,
                            owner_user_id INTEGER NULL DEFAULT NULL,
                            FOREIGN KEY (performed_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
                        )"
                    );
                    $targetCols = [
                        'id', 'domain', 'action_type', 'entity_id', 'title', 'details',
                        'duration_seconds', 'duration_minutes', 'room_or_zone',
                        'performed_by', 'performed_by_name', 'performed_at',
                        'is_demo', 'created_at', 'is_private', 'owner_user_id',
                    ];
                    $copyCols = array_values(array_intersect($targetCols, $existingCols));
                    $colList = implode(', ', $copyCols);
                    $pdo->exec("INSERT INTO operational_history_pc_new ({$colList}) SELECT {$colList} FROM operational_history");
                    $pdo->exec('DROP TABLE operational_history');
                    $pdo->exec('ALTER TABLE operational_history_pc_new RENAME TO operational_history');
                    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_history_domain_date ON operational_history(domain, performed_at)');
                    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_history_domain_entity ON operational_history(domain, entity_id, performed_at)');
                    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_history_user_date ON operational_history(performed_by, performed_at)');
                    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_history_performed_at ON operational_history(performed_at)');
                    if (!$inTx) {
                        $pdo->commit();
                        $pdo->exec('PRAGMA foreign_keys = ON');
                    }
                } catch (Throwable $e) {
                    if (!$inTx && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    if (!$inTx) {
                        $pdo->exec('PRAGMA foreign_keys = ON');
                    }
                }
            }

            // Su SQLite rimuovi eventuale vecchio CHECK su attachments.entity_type che esclude 'personal_care'
            $attSql = (string) ($pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='attachments'")->fetchColumn() ?: '');
            if ($attSql !== '' && stripos($attSql, 'CHECK') !== false && stripos($attSql, 'personal_care') === false) {
                $inTx = $pdo->inTransaction();
                if (!$inTx) {
                    $pdo->exec('PRAGMA foreign_keys = OFF');
                    $pdo->beginTransaction();
                }
                try {
                    $pdo->exec(
                        "CREATE TABLE attachments_pc_new (
                            id INTEGER PRIMARY KEY AUTOINCREMENT,
                            entity_type TEXT NOT NULL,
                            entity_id INTEGER NOT NULL,
                            original_name TEXT NOT NULL,
                            stored_name TEXT NOT NULL UNIQUE,
                            mime_type TEXT NOT NULL,
                            file_size INTEGER NOT NULL DEFAULT 0,
                            notes TEXT NULL DEFAULT NULL,
                            uploaded_by INTEGER NULL DEFAULT NULL,
                            created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
                            FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL ON UPDATE CASCADE
                        )"
                    );
                    $pdo->exec(
                        'INSERT INTO attachments_pc_new (id, entity_type, entity_id, original_name, stored_name, mime_type, file_size, notes, uploaded_by, created_at)
                         SELECT id, entity_type, entity_id, original_name, stored_name, mime_type, file_size, notes, uploaded_by, created_at FROM attachments'
                    );
                    $pdo->exec('DROP TABLE attachments');
                    $pdo->exec('ALTER TABLE attachments_pc_new RENAME TO attachments');
                    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_attachments_entity ON attachments(entity_type, entity_id)');
                    if (!$inTx) {
                        $pdo->commit();
                        $pdo->exec('PRAGMA foreign_keys = ON');
                    }
                } catch (Throwable $e) {
                    if (!$inTx && $pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    if (!$inTx) {
                        $pdo->exec('PRAGMA foreign_keys = ON');
                    }
                }
            }
        } else {
            $pdo->exec(
                "CREATE TABLE IF NOT EXISTS `personal_care_schedules` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `owner_user_id` INT UNSIGNED NOT NULL,
                    `created_by` INT UNSIGNED NULL DEFAULT NULL,
                    `care_type` VARCHAR(80) NOT NULL DEFAULT 'Terapie & Farmaci',
                    `title` VARCHAR(191) NOT NULL,
                    `dosage_or_notes` TEXT NULL DEFAULT NULL,
                    `doctor_or_location` VARCHAR(191) NULL DEFAULT NULL,
                    `is_private` TINYINT(1) NOT NULL DEFAULT 1,
                    `is_recurring` TINYINT(1) NOT NULL DEFAULT 0,
                    `recurrence_unit` VARCHAR(16) NOT NULL DEFAULT 'none',
                    `recurrence_value` INT UNSIGNED NOT NULL DEFAULT 1,
                    `recurrence_end_mode` VARCHAR(20) NOT NULL DEFAULT 'never',
                    `end_after_count` INT UNSIGNED NULL DEFAULT NULL,
                    `end_until_date` DATE NULL DEFAULT NULL,
                    `next_due_at` DATETIME NOT NULL,
                    `due_time` VARCHAR(5) NULL DEFAULT NULL,
                    `remind_days_before` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                    `pantry_item_id` INT UNSIGNED NULL DEFAULT NULL,
                    `dose_quantity` DECIMAL(10,2) NOT NULL DEFAULT 1.00,
                    `discreet_shopping_label` TINYINT(1) NOT NULL DEFAULT 1,
                    `last_done_at` DATETIME NULL DEFAULT NULL,
                    `last_done_by` INT UNSIGNED NULL DEFAULT NULL,
                    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                    `created_at` DATETIME NOT NULL,
                    `updated_at` DATETIME NOT NULL,
                    PRIMARY KEY (`id`),
                    KEY `idx_pc_owner_active` (`owner_user_id`, `is_active`, `next_due_at`),
                    KEY `idx_pc_privacy_due` (`is_active`, `is_private`, `next_due_at`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            );

            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS `personal_care_delegations` (
                    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
                    `owner_user_id` INT UNSIGNED NOT NULL,
                    `delegate_user_id` INT UNSIGNED NOT NULL,
                    `can_operate` TINYINT(1) NOT NULL DEFAULT 1,
                    `created_by` INT UNSIGNED NULL DEFAULT NULL,
                    `created_at` DATETIME NOT NULL,
                    PRIMARY KEY (`id`),
                    UNIQUE KEY `uq_pc_delegation` (`owner_user_id`, `delegate_user_id`),
                    KEY `idx_pc_delegate` (`delegate_user_id`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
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
            $addMysqlCol($pdo, 'notification_settings', 'notify_personal_care', 'TINYINT(1) NOT NULL DEFAULT 1');
            $addMysqlCol($pdo, 'notification_settings', 'discreet_lockscreen', 'TINYINT(1) NOT NULL DEFAULT 0');
            $addMysqlCol($pdo, 'operational_history', 'is_private', 'TINYINT(1) NOT NULL DEFAULT 0');
            $addMysqlCol($pdo, 'operational_history', 'owner_user_id', 'INT UNSIGNED NULL DEFAULT NULL');
            try {
                $ohDomType = (string) ($pdo->query(
                    "SELECT DATA_TYPE FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'operational_history' AND COLUMN_NAME = 'domain'"
                )->fetchColumn() ?: '');
                if (strtolower($ohDomType) === 'enum') {
                    $pdo->exec('ALTER TABLE `operational_history` MODIFY COLUMN `domain` VARCHAR(40) NOT NULL');
                }
                $attType = (string) ($pdo->query(
                    "SELECT DATA_TYPE FROM information_schema.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'attachments' AND COLUMN_NAME = 'entity_type'"
                )->fetchColumn() ?: '');
                if (strtolower($attType) === 'enum') {
                    $pdo->exec('ALTER TABLE `attachments` MODIFY COLUMN `entity_type` VARCHAR(40) NOT NULL');
                }
            } catch (Throwable $e) {
            }
        }

        // Popola le categorie iniziali in lookup_options se non ancora presenti
        $cnt = (int) $pdo->query("SELECT COUNT(*) FROM lookup_options WHERE domain = 'personal_care_type'")->fetchColumn();
        if ($cnt === 0) {
            $defaults = [
                ['Terapie & Farmaci', '#e11d48', 10],
                ['Integratori', '#f43f5e', 20],
                ['Visite mediche & Specialistiche', '#be123c', 30],
                ['Analisi & Esami', '#db2777', 40],
                ['Dentista / Prevenzione', '#ec4899', 50],
                ['Benessere & Cura', '#fb7185', 60],
            ];
            $now = domo_now();
            $ins = $pdo->prepare(
                'INSERT INTO lookup_options (domain, label, icon_or_color, sort_order, is_active, created_at, updated_at)
                 VALUES (:dom, :lbl, :col, :ord, 1, :c, :u)'
            );
            foreach ($defaults as [$lbl, $col, $ord]) {
                try {
                    $ins->execute([
                        ':dom' => 'personal_care_type',
                        ':lbl' => $lbl,
                        ':col' => $col,
                        ':ord' => $ord,
                        ':c' => $now,
                        ':u' => $now,
                    ]);
                } catch (Throwable $e) {
                }
            }
        }

        $ready = true;
    } catch (Throwable $e) {
        error_log('[Domo PersonalCare Schema] ' . $e->getMessage());
        $ready = false;
    }

    return $ready;
}

/**
 * Tipi dinamici di Cura della Persona (da lookup_options: personal_care_type).
 *
 * @return list<string>
 */
function domo_personal_care_types(): array
{
    domo_ensure_personal_care_schema();
    return domo_lookup_labels('personal_care_type', true);
}

/**
 * Restituisce la mappa [owner_user_id => bool can_operate] dei familiari per cui $delegateUserId ha delega caregiver.
 *
 * @return array<int, bool>
 */
function domo_personal_care_delegated_owners(PDO $pdo, int $delegateUserId, bool $refresh = false): array
{
    static $cache = [];
    if ($delegateUserId <= 0) {
        return [];
    }
    if (!$refresh && isset($cache[$delegateUserId])) {
        return $cache[$delegateUserId];
    }

    domo_ensure_personal_care_schema($pdo);
    $map = [];
    try {
        $st = $pdo->prepare(
            'SELECT owner_user_id, can_operate
             FROM personal_care_delegations
             WHERE delegate_user_id = :duid'
        );
        $st->execute([':duid' => $delegateUserId]);
        foreach ($st->fetchAll() as $row) {
            $oid = (int) $row['owner_user_id'];
            if ($oid > 0 && $oid !== $delegateUserId) {
                $map[$oid] = ((int) ($row['can_operate'] ?? 1)) === 1;
            }
        }
    } catch (Throwable $e) {
    }

    $cache[$delegateUserId] = $map;
    return $map;
}

/**
 * Predicato SQL standard per filtrare i record visibili a $userId:
 * - Il proprietario vede tutte le proprie voci (private e condivise).
 * - Gli altri utenti vedono SOLO le voci esplicitamente condivise (is_private = 0).
 */
function domo_personal_care_visibility_sql(string $alias, string $paramName = ':pc_uid'): string
{
    return "({$alias}.owner_user_id = {$paramName} OR {$alias}.is_private = 0)";
}

/**
 * Verifica rigorosa di lettura su una singola voce Cura Persona (rispettata anche per Admin).
 *
 * @param array<string, mixed> $item
 * @param array<string, mixed> $user
 */
function domo_personal_care_can_view_item(array $item, array $user): bool
{
    if (!domo_can_view('personal_care', $user)) {
        return false;
    }
    $uid = (int) ($user['id'] ?? 0);
    $ownerId = (int) ($item['owner_user_id'] ?? 0);
    if ($uid > 0 && $uid === $ownerId) {
        return true;
    }
    return ((int) ($item['is_private'] ?? 1)) === 0;
}

/**
 * Verifica rigorosa di modifica/gestione su una singola voce Cura Persona:
 * - Proprietario: puo operare su tutte le proprie voci (private e condivise).
 * - Caregiver delegato: puo operare SOLO sulle voci non private (is_private = 0) dell'assistito.
 * - Chiunque altro (incluso Admin non proprietario): MAI sulle voci private; sola vista sulle condivise senza delega.
 *
 * @param array<string, mixed> $item
 * @param array<string, mixed> $user
 */
function domo_personal_care_can_operate_item(PDO $pdo, array $item, array $user): bool
{
    if (!domo_can_operate('personal_care', $user)) {
        return false;
    }
    $uid = (int) ($user['id'] ?? 0);
    $ownerId = (int) ($item['owner_user_id'] ?? 0);
    if ($uid > 0 && $uid === $ownerId) {
        return true;
    }
    // Nessuno oltre al proprietario puo mai toccare o vedere una voce privata
    if (((int) ($item['is_private'] ?? 1)) === 1) {
        return false;
    }
    $delegated = domo_personal_care_delegated_owners($pdo, $uid);
    return !empty($delegated[$ownerId]);
}

/**
 * Verifica se un utente puo creare una voce per $targetOwnerId (sempre per se stesso; per un altro solo se delegato e non privata).
 *
 * @param array<string, mixed> $user
 */
function domo_personal_care_can_create_for(PDO $pdo, int $targetOwnerId, array $user, bool $isPrivate): bool
{
    if (!domo_can_operate('personal_care', $user)) {
        return false;
    }
    $uid = (int) ($user['id'] ?? 0);
    if ($targetOwnerId === $uid) {
        return true;
    }
    if ($isPrivate) {
        return false;
    }
    $delegated = domo_personal_care_delegated_owners($pdo, $uid);
    return !empty($delegated[$targetOwnerId]);
}

/**
 * Stima l'autonomia residua di un farmaco/integratore collegato a un lotto in Dispensa.
 *
 * @param array<string, mixed> $item
 * @return array{linked: bool, pantry_name: string, quantity: float, unit: string, min_threshold: float, dose_quantity: float, doses_left: int, days_left: ?int, is_low: bool}
 */
function domo_personal_care_stock_info(array $item): array
{
    $pid = (int) ($item['pantry_item_id'] ?? 0);
    if ($pid <= 0 || !isset($item['pantry_quantity'])) {
        return [
            'linked' => false,
            'pantry_name' => '',
            'quantity' => 0.0,
            'unit' => '',
            'min_threshold' => 0.0,
            'dose_quantity' => (float) ($item['dose_quantity'] ?? 1),
            'doses_left' => 0,
            'days_left' => null,
            'is_low' => false,
        ];
    }

    $qty = max(0.0, (float) $item['pantry_quantity']);
    $min = max(0.0, (float) ($item['pantry_min_threshold'] ?? 0));
    $dose = max(0.01, (float) ($item['dose_quantity'] ?? 1));
    $dosesLeft = (int) floor($qty / $dose);

    $daysLeft = null;
    if ((int) ($item['is_recurring'] ?? 0) === 1) {
        $unit = (string) ($item['recurrence_unit'] ?? 'none');
        $val = max(1, (int) ($item['recurrence_value'] ?? 1));
        $daysPerDose = match ($unit) {
            'hours' => $val / 24.0,
            'days' => (float) $val,
            'weeks' => $val * 7.0,
            'months' => $val * 30.0,
            'years' => $val * 365.0,
            default => null,
        };
        if ($daysPerDose !== null && $daysPerDose > 0) {
            $daysLeft = (int) floor($dosesLeft * $daysPerDose);
        }
    }

    $isLow = ($qty <= 0.0) || ($min > 0 && $qty <= $min) || ($daysLeft !== null && $daysLeft <= 5);

    return [
        'linked' => true,
        'pantry_name' => (string) ($item['pantry_name'] ?? ''),
        'quantity' => $qty,
        'unit' => (string) ($item['pantry_unit'] ?? 'pz'),
        'min_threshold' => $min,
        'dose_quantity' => $dose,
        'doses_left' => $dosesLeft,
        'days_left' => $daysLeft,
        'is_low' => $isLow,
    ];
}

/**
 * Scarica la scorta collegata in Dispensa (se presente) e gestisce eventuale riordino discreto in Lista Spesa.
 *
 * @param array<string, mixed> $item
 * @return array{stock_message: string, reordered: bool}
 */
function domo_personal_care_decrement_stock(PDO $pdo, array $item, int $actorId, string $now): array
{
    $stockMsg = '';
    $reordered = false;
    $pantryItemId = (int) ($item['pantry_item_id'] ?? 0);
    $doseQty = max(0.01, (float) ($item['dose_quantity'] ?? 1));

    if ($pantryItemId <= 0) {
        return ['stock_message' => '', 'reordered' => false];
    }

    $pSt = $pdo->prepare('SELECT * FROM pantry_items WHERE id = :pid LIMIT 1');
    $pSt->execute([':pid' => $pantryItemId]);
    $pRow = $pSt->fetch();
    if (!$pRow) {
        return ['stock_message' => '', 'reordered' => false];
    }

    $newQty = max(0.0, round((float) $pRow['quantity'] - $doseQty, 2));
    $pdo->prepare('UPDATE pantry_items SET quantity = :q, updated_at = :u WHERE id = :id')
        ->execute([':q' => $newQty, ':u' => $now, ':id' => $pantryItemId]);

    $dosesLeft = (int) floor($newQty / $doseQty);
    $stockMsg = 'Scorta residua: ' . domo_format_qty($newQty) . ' ' . $pRow['unit'] . " (~{$dosesLeft} dosi)";

    $minThr = (float) ($pRow['min_threshold'] ?? 0);
    $autoReorder = (int) ($pRow['auto_reorder'] ?? 1) === 1;
    if ($autoReorder && ($newQty <= 0 || ($minThr > 0 && $newQty <= $minThr))) {
        $isPrivate = (int) ($item['is_private'] ?? 1) === 1;
        $discreetReorder = (int) ($item['discreet_shopping_label'] ?? 1) === 1;
        $shopName = ($isPrivate && $discreetReorder)
            ? 'Articolo personale / Farmacia'
            : (string) $pRow['custom_name'];
        $shopNotes = ($isPrivate && $discreetReorder)
            ? 'Riordino automatico promemoria personale'
            : 'Riordino automatico da Cura Persona (' . $item['title'] . ')';

        $chk = $pdo->prepare(
            "SELECT id FROM shopping_items WHERE status = 'pending' AND LOWER(item_name) = LOWER(:nm) LIMIT 1"
        );
        $chk->execute([':nm' => $shopName]);
        if (!$chk->fetchColumn()) {
            $insShop = $pdo->prepare(
                "INSERT INTO shopping_items
                    (product_id, item_name, category, quantity, unit, priority, status, source_type, notes, added_by, created_at, updated_at)
                 VALUES
                    (:prod, :nm, :cat, 1, :unit, 'high', 'pending', 'auto_threshold', :notes, :uid, :c, :u)"
            );
            $insShop->execute([
                ':prod' => ($isPrivate && $discreetReorder) ? null : ($pRow['product_id'] ?: null),
                ':nm' => mb_substr($shopName, 0, 191),
                ':cat' => 'Altro',
                ':unit' => (string) ($pRow['unit'] ?: 'pz'),
                ':notes' => $shopNotes,
                ':uid' => $actorId > 0 ? $actorId : null,
                ':c' => $now,
                ':u' => $now,
            ]);
            $reordered = true;
        }
    }

    return ['stock_message' => $stockMsg, 'reordered' => $reordered];
}

/**
 * Registra l'assunzione/completamento di una voce Cura Persona:
 * - Aggiorna la prossima scadenza (se ricorrente) o chiude la voce singola
 * - Scala la scorta dalla Dispensa (se collegata) e crea eventuale riordino discreto in Lista Spesa
 * - Registra nello storico operativo con flag privacy (is_private + owner_user_id).
 *
 * @param array<string, mixed> $item
 * @param array<string, mixed> $actor
 * @return array{next_due_at: ?string, is_active: int, stock_message: string, reordered: bool}
 */
function domo_personal_care_complete_item(PDO $pdo, array $item, array $actor, string $notes = ''): array
{
    domo_ensure_personal_care_schema($pdo);

    $id = (int) $item['id'];
    $actorId = (int) ($actor['id'] ?? 0);
    $now = domo_now();
    $isRec = (int) ($item['is_recurring'] ?? 0) === 1
        && (string) ($item['recurrence_unit'] ?? 'none') !== 'none'
        && (int) ($item['recurrence_value'] ?? 0) > 0;

    $isActive = 1;
    $nextDue = (string) $item['next_due_at'];
    $dueTime = domo_normalize_time($item['due_time'] !== null ? (string) $item['due_time'] : null);
    if ($dueTime === null && strlen($nextDue) >= 16) {
        $parsedHm = domo_normalize_time(substr($nextDue, 11, 5));
        if ($parsedHm !== null && $parsedHm !== '00:00') {
            $dueTime = $parsedHm;
        }
    }

    if ($isRec) {
        $unit = (string) $item['recurrence_unit'];
        $val = max(1, (int) $item['recurrence_value']);
        $baseRef = $unit === 'hours' ? $now : (date('Y-m-d') . ' ' . ($dueTime ?: '08:00') . ':00');
        $nextDue = domo_compute_next_recurrence($baseRef, $unit, $val, false);
        $nextDateOnly = substr($nextDue, 0, 10);

        $endMode = (string) ($item['recurrence_end_mode'] ?? 'never');
        $endUntil = trim((string) ($item['end_until_date'] ?? ''));
        if ($endMode === 'until_date' && $endUntil !== '' && $nextDateOnly > $endUntil) {
            $isActive = 0;
        }
        if ($endMode === 'after_count' && !empty($item['end_after_count'])) {
            $rem = (int) $item['end_after_count'] - 1;
            if ($rem <= 0) {
                $isActive = 0;
            } else {
                $pdo->prepare('UPDATE personal_care_schedules SET end_after_count = :rem WHERE id = :id')
                    ->execute([':rem' => $rem, ':id' => $id]);
            }
        }
    } else {
        $isActive = 0;
    }

    $pdo->prepare(
        'UPDATE personal_care_schedules
         SET last_done_at = :done_at,
             last_done_by = :done_by,
             next_due_at = :next_due,
             is_active = :active,
             updated_at = :now
         WHERE id = :id'
    )->execute([
        ':done_at' => $now,
        ':done_by' => $actorId > 0 ? $actorId : null,
        ':next_due' => $nextDue,
        ':active' => $isActive,
        ':now' => $now,
        ':id' => $id,
    ]);

    // Scarico automatico scorta collegata in Dispensa (armadietto farmaci)
    $stockRes = domo_personal_care_decrement_stock($pdo, $item, $actorId, $now);
    $stockMsg = $stockRes['stock_message'];
    $reordered = $stockRes['reordered'];

    // Registra nello storico operativo con rispetto rigoroso di privacy (is_private + owner_user_id)
    $detParts = [
        'Categoria: ' . (string) ($item['care_type'] ?? 'Terapie & Farmaci'),
    ];
    if ($isRec && $isActive === 1) {
        $detParts[] = 'Prossima: ' . domo_format_datetime($nextDue);
    }
    if ($stockMsg !== '') {
        $detParts[] = $stockMsg;
    }
    if ($notes !== '') {
        $detParts[] = 'Note: ' . $notes;
    }

    $pdo->prepare(
        'INSERT INTO operational_history
            (domain, action_type, entity_id, title, details, performed_by, performed_by_name, performed_at, is_private, owner_user_id)
         VALUES
            (\'personal_care\', \'completed\', :ref, :title, :det, :uid, :uname, :at, :priv, :owner)'
    )->execute([
        ':ref' => $id,
        ':title' => mb_substr('Cura Persona: ' . (string) $item['title'], 0, 191),
        ':det' => implode(' · ', $detParts),
        ':uid' => $actorId > 0 ? $actorId : null,
        ':uname' => (string) ($actor['display_name'] ?? $actor['username'] ?? 'Sistema'),
        ':at' => $now,
        ':priv' => (int) ($item['is_private'] ?? 1),
        ':owner' => (int) ($item['owner_user_id'] ?? $actorId),
    ]);

    try {
        if (function_exists('domo_recurrence_rebuild_pending_for_series')) {
            domo_recurrence_rebuild_pending_for_series($pdo, 'personal_care', $id, false);
        }
    } catch (Throwable $e) {
    }

    return [
        'next_due_at' => $isActive === 1 ? $nextDue : null,
        'is_active' => $isActive,
        'stock_message' => $stockMsg,
        'reordered' => $reordered,
    ];
}
