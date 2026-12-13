<?php
declare(strict_types=1);

/**
 * Domo - Modulo I: API Backup, Esportazione (JSON, SQL, CSV) e Importazione JSON (con anteprima).
 * Riservato esclusivamente al ruolo 'admin'.
 *
 * Sicurezza & Integrita (v1.0):
 * - Copre tutte le tabelle operative e di configurazione in ordine rispettoso delle FK
 *   (incluse mappatura reparto->dispensa, personal_care_schedules/delegations, ricette/pasti,
 *   bacheca/checklist/contatti, campi amministrativi/garanzie e ricorrenze).
 * - NON esporta mai segreti o API key in chiaro (esclude ai_settings e chiavi private VAPID;
 *   redige telegram_bot_token, whatsapp_api_key, webpush_subscription e calendar_token).
 * - Supporta sia MySQL 8 sia SQLite 3, incluse tabelle con chiave primaria non 'id'
 *   (app_settings.setting_key, user_theme_settings.user_id).
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$currentUser = domo_require_admin(true);
$pdo = domo_db();

// Garantisce l'allineamento idempotente di tutte le tabelle/colonne prima di export/import
domo_ensure_schedule_schema($pdo);
domo_ensure_lookup_mapping_schema($pdo);
domo_ensure_timer_schema($pdo);
domo_ensure_recurrence_schema($pdo);
domo_ensure_personal_care_schema($pdo);
domo_ensure_recipes_schema($pdo);
domo_ensure_household_board_schema($pdo);
domo_ensure_deadlines_schema($pdo);

// Ordine tabelle rispettoso delle foreign key (esclude deliberatamente ai_settings, login_attempts, active_timers)
$allTables = [
    'app_settings',
    'lookup_options',
    'users',
    'user_permissions',
    'user_theme_settings',
    'notification_settings',
    'notification_logs',
    'products',
    'pantry_items',
    'shopping_items',
    'cleaning_tasks',
    'maintenance_items',
    'pets',
    'pet_care_schedules',
    'garden_tasks',
    'personal_care_schedules',
    'personal_care_delegations',
    'task_occurrences',
    'recipes',
    'recipe_ingredients',
    'meal_plan_entries',
    'household_notes',
    'reusable_checklists',
    'reusable_checklist_items',
    'household_contacts',
    'attachments',
    'operational_history',
];

// Chiave primaria per tabella (default 'id')
$tablePrimaryKey = [
    'app_settings' => 'setting_key',
    'user_theme_settings' => 'user_id',
];

// Campi sensibili da redigere in fase di export (mai esposti in chiaro nei backup)
$redactedColumnsByTable = [
    'notification_settings' => ['telegram_bot_token', 'whatsapp_api_key', 'webpush_subscription'],
    'users' => ['calendar_token'],
];

// Chiavi segrete di app_settings da escludere totalmente dai backup
$excludedAppSettingKeys = [
    'webpush_vapid_private_key',
];

/**
 * Verifica se una tabella esiste nel database attivo (SQLite + MySQL).
 */
function domo_backup_table_exists(PDO $pdo, string $table): bool
{
    try {
        if (domo_db_driver() === 'sqlite') {
            $st = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :t LIMIT 1");
            $st->execute([':t' => $table]);
            return (bool) $st->fetchColumn();
        }
        $st = $pdo->prepare(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t LIMIT 1'
        );
        $st->execute([':t' => $table]);
        return (bool) $st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Restituisce le colonne reali della tabella (compatibile SQLite + MySQL).
 *
 * @return list<string>
 */
function domo_table_columns(PDO $pdo, string $table): array
{
    if (domo_db_driver() === 'sqlite') {
        $rows = $pdo->query("PRAGMA table_info({$table})")->fetchAll();
        return array_values(array_map(static fn (array $r): string => (string) $r['name'], $rows));
    }
    $rows = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll();
    return array_values(array_map(static fn (array $r): string => (string) $r['Field'], $rows));
}

/**
 * Legge le righe di una tabella applicando la sanitizzazione dei segreti/token.
 *
 * @param array<string, list<string>> $redactedMap
 * @param list<string> $excludedSettings
 * @return list<array<string, mixed>>
 */
function domo_backup_fetch_sanitized_rows(PDO $pdo, string $table, array $redactedMap, array $excludedSettings): array
{
    if (!domo_backup_table_exists($pdo, $table)) {
        return [];
    }
    $rows = $pdo->query("SELECT * FROM `{$table}`")->fetchAll();
    $out = [];
    $redactCols = $redactedMap[$table] ?? [];

    foreach ($rows as $row) {
        if ($table === 'app_settings' && in_array((string) ($row['setting_key'] ?? ''), $excludedSettings, true)) {
            continue;
        }
        foreach ($redactCols as $rc) {
            if (array_key_exists($rc, $row)) {
                $row[$rc] = null;
            }
        }
        $out[] = $row;
    }
    return $out;
}

/**
 * Restituisce mappa [pk_value => true] dei record esistenti nella tabella.
 *
 * @return array<string, bool>
 */
function domo_backup_existing_keys(PDO $pdo, string $table, string $pkCol): array
{
    $vals = $pdo->query("SELECT `{$pkCol}` FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN);
    $map = [];
    foreach ($vals as $v) {
        if ($v !== null && $v !== '') {
            $map[(string) $v] = true;
        }
    }
    return $map;
}

// ----------------------------------------------------------------------------
// GET: Download Backup JSON / SQL / CSV selettivo
// ----------------------------------------------------------------------------
if ($method === 'GET') {
    $format = strtolower(trim((string) ($_GET['format'] ?? 'json')));
    $stamp = date('Ymd_His');

    if ($format === 'json') {
        $payload = [
            'app' => 'Domo',
            'schema_version' => '1.0',
            'exported_at' => domo_now(),
            'driver' => domo_db_driver(),
            'secrets_redacted' => true,
            'tables' => [],
        ];

        foreach ($allTables as $table) {
            $payload['tables'][$table] = domo_backup_fetch_sanitized_rows(
                $pdo,
                $table,
                $redactedColumnsByTable,
                $excludedAppSettingKeys
            );
        }

        header('Content-Type: application/json; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"domo_backup_{$stamp}.json\"");
        echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($format === 'sql') {
        header('Content-Type: application/sql; charset=utf-8');
        header("Content-Disposition: attachment; filename=\"domo_dump_{$stamp}.sql\"");

        $driver = domo_db_driver();
        echo "-- Domo v1.0 SQL Backup ({$driver}) - " . domo_now() . "\n";
        echo "-- Nota sicurezza: API key AI, chiavi private VAPID e token/segreti notifiche sono esclusi/redatti.\n";
        if ($driver === 'mysql') {
            echo "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n";
        } else {
            echo "PRAGMA foreign_keys = OFF;\nBEGIN TRANSACTION;\n\n";
        }

        foreach ($allTables as $table) {
            $rows = domo_backup_fetch_sanitized_rows(
                $pdo,
                $table,
                $redactedColumnsByTable,
                $excludedAppSettingKeys
            );
            if (empty($rows)) {
                continue;
            }
            echo "-- Tabella: {$table} (" . count($rows) . " righe)\n";
            $cols = array_keys($rows[0]);
            $colSql = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $cols));

            foreach ($rows as $row) {
                $vals = [];
                foreach ($cols as $c) {
                    $v = $row[$c];
                    $vals[] = $v === null ? 'NULL' : $pdo->quote((string) $v);
                }
                echo "INSERT INTO `{$table}` ({$colSql}) VALUES (" . implode(', ', $vals) . ");\n";
            }
            echo "\n";
        }

        if ($driver === 'mysql') {
            echo "SET FOREIGN_KEY_CHECKS = 1;\n";
        } else {
            echo "COMMIT;\nPRAGMA foreign_keys = ON;\n";
        }
        exit;
    }

    if ($format === 'csv') {
        $entity = strtolower(trim((string) ($_GET['entity'] ?? 'shopping')));
        $uid = (int) ($currentUser['id'] ?? 0);

        $rows = [];
        $filename = '';

        if ($entity === 'shopping') {
            $filename = "domo_spesa_{$stamp}.csv";
            $rows = $pdo->query('SELECT id, item_name, category, quantity, unit, priority, status, source_type, notes, created_at, purchased_at FROM shopping_items ORDER BY id DESC')->fetchAll();
        } elseif ($entity === 'products') {
            $filename = "domo_catalogo_prodotti_{$stamp}.csv";
            $rows = $pdo->query('SELECT id, ean, name, brand, category, is_food, default_unit, default_min_threshold, default_location, lookup_source, notes FROM products ORDER BY name ASC')->fetchAll();
        } elseif ($entity === 'pantry') {
            $filename = "domo_dispensa_{$stamp}.csv";
            $rows = $pdo->query('SELECT id, custom_name, location, quantity, unit, min_threshold, auto_reorder, expiry_date, opened_at, notes FROM pantry_items ORDER BY location ASC, custom_name ASC')->fetchAll();
        } elseif ($entity === 'history') {
            $filename = "domo_storico_operativo_{$stamp}.csv";
            // Rispetta rigorosamente la privacy Cura Persona anche nell'export CSV
            $st = $pdo->prepare(
                'SELECT id, performed_at, domain, action_type, title, details, duration_minutes, performed_by_name
                 FROM operational_history
                 WHERE (COALESCE(is_private, 0) = 0 OR owner_user_id = :uid)
                 ORDER BY performed_at DESC'
            );
            $st->execute([':uid' => $uid]);
            $rows = $st->fetchAll();
        } elseif ($entity === 'maintenance') {
            $filename = "domo_scadenze_manutenzioni_{$stamp}.csv";
            $rows = $pdo->query('SELECT id, item_kind, title, category, room, reference_code, vendor_contact, estimated_cost, due_date, due_time, remind_days_before, status, description FROM maintenance_items ORDER BY due_date ASC')->fetchAll();
        } elseif ($entity === 'contacts') {
            $filename = "domo_rubrica_contatti_{$stamp}.csv";
            $rows = $pdo->query('SELECT id, name, role_category, phone, phone_alt, email, address, hours_or_notes, is_emergency FROM household_contacts WHERE is_active = 1 ORDER BY is_emergency DESC, name ASC')->fetchAll();
        } else {
            domo_json_error('Entita CSV non supportata.', 422);
        }

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $out = fopen('php://output', 'wb');
        // BOM UTF-8 per apertura corretta in Excel italiano
        fwrite($out, "\xEF\xBB\xBF");
        if (!empty($rows)) {
            fputcsv($out, array_keys($rows[0]), ';');
            foreach ($rows as $row) {
                fputcsv($out, array_values($row), ';');
            }
        }
        fclose($out);
        exit;
    }

    domo_json_error('Formato esportazione non valido.', 422);
}

// ----------------------------------------------------------------------------
// POST: Anteprima/Validazione Importazione JSON ed Esecuzione Importazione
// ----------------------------------------------------------------------------
if ($method === 'POST') {
    domo_require_csrf(true);
    $data = domo_request_data();
    $action = (string) ($data['action'] ?? '');

    $backupPayload = $data['backup'] ?? null;
    if (is_string($backupPayload)) {
        $backupPayload = json_decode($backupPayload, true);
    }

    if (!is_array($backupPayload) || empty($backupPayload['tables']) || !is_array($backupPayload['tables'])) {
        domo_json_error('File JSON non valido: struttura backup Domo ("tables") mancante.', 422);
    }

    $tablesData = $backupPayload['tables'];

    if ($action === 'preview_import') {
        $summary = [];
        $totalRows = 0;

        foreach ($allTables as $table) {
            if (!isset($tablesData[$table]) || !is_array($tablesData[$table])) {
                continue;
            }
            if (!domo_backup_table_exists($pdo, $table)) {
                continue;
            }
            $rows = $tablesData[$table];
            $pkCol = $tablePrimaryKey[$table] ?? 'id';
            $existingKeys = domo_backup_existing_keys($pdo, $table, $pkCol);

            $newCount = 0;
            $existingCount = 0;
            foreach ($rows as $r) {
                if (!is_array($r)) {
                    continue;
                }
                if ($table === 'app_settings' && in_array((string) ($r['setting_key'] ?? ''), $excludedAppSettingKeys, true)) {
                    continue;
                }
                $pkVal = isset($r[$pkCol]) ? (string) $r[$pkCol] : '';
                if ($pkVal !== '' && isset($existingKeys[$pkVal])) {
                    $existingCount++;
                } else {
                    $newCount++;
                }
            }
            $summary[] = [
                'table' => $table,
                'total' => $newCount + $existingCount,
                'new_records' => $newCount,
                'existing_records' => $existingCount,
            ];
            $totalRows += ($newCount + $existingCount);
        }

        domo_json_ok([
            'meta' => [
                'app' => (string) ($backupPayload['app'] ?? 'Domo'),
                'schema_version' => (string) ($backupPayload['schema_version'] ?? '1.0'),
                'exported_at' => (string) ($backupPayload['exported_at'] ?? 'n.d.'),
                'driver' => (string) ($backupPayload['driver'] ?? 'n.d.'),
            ],
            'total_rows' => $totalRows,
            'tables' => $summary,
        ]);
    }

    if ($action === 'execute_import') {
        domo_block_in_demo_mode('L\'importazione di backup nel database e disabilitata nella Modalita Demo Pubblica.');
        $mode = (string) ($data['mode'] ?? 'insert_only'); // 'insert_only' | 'upsert'
        if (!in_array($mode, ['insert_only', 'upsert'], true)) {
            $mode = 'insert_only';
        }

        $driver = domo_db_driver();
        $inserted = 0;
        $updated = 0;
        $skipped = 0;

        try {
            // PRAGMA foreign_keys va eseguito FUORI da una transazione attiva su SQLite
            if ($driver === 'mysql') {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
            } else {
                $pdo->exec('PRAGMA foreign_keys = OFF');
            }

            $pdo->beginTransaction();

            foreach ($allTables as $table) {
                if (!isset($tablesData[$table]) || !is_array($tablesData[$table]) || empty($tablesData[$table])) {
                    continue;
                }
                if (!domo_backup_table_exists($pdo, $table)) {
                    continue;
                }

                $pkCol = $tablePrimaryKey[$table] ?? 'id';
                $validCols = domo_table_columns($pdo, $table);
                $validColSet = array_flip($validCols);
                $existingKeys = domo_backup_existing_keys($pdo, $table, $pkCol);
                $redactCols = $redactedColumnsByTable[$table] ?? [];

                foreach ($tablesData[$table] as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    if ($table === 'app_settings' && in_array((string) ($row['setting_key'] ?? ''), $excludedAppSettingKeys, true)) {
                        $skipped++;
                        continue;
                    }

                    // Filtra solo colonne valide presenti nello schema reale
                    $filtered = [];
                    foreach ($row as $k => $v) {
                        if (isset($validColSet[$k])) {
                            $filtered[$k] = $v;
                        }
                    }
                    if (empty($filtered)) {
                        continue;
                    }

                    $pkRaw = $filtered[$pkCol] ?? null;
                    $pkKey = ($pkRaw !== null && $pkRaw !== '') ? (string) $pkRaw : '';
                    $exists = ($pkKey !== '' && isset($existingKeys[$pkKey]));

                    if ($exists && $mode === 'insert_only') {
                        $skipped++;
                        continue;
                    }

                    if ($exists && $mode === 'upsert') {
                        $setParts = [];
                        $params = [':_pk_val' => $pkRaw];
                        foreach ($filtered as $col => $val) {
                            if ($col === $pkCol) {
                                continue;
                            }
                            // Su upsert, non sovrascrivere segreti/token locali con NULL provenienti da backup redatti
                            if (in_array($col, $redactCols, true) && ($val === null || $val === '')) {
                                continue;
                            }
                            $setParts[] = "`{$col}` = :c_{$col}";
                            $params[":c_{$col}"] = $val;
                        }
                        if (!empty($setParts)) {
                            $upd = $pdo->prepare("UPDATE `{$table}` SET " . implode(', ', $setParts) . " WHERE `{$pkCol}` = :_pk_val");
                            $upd->execute($params);
                            $updated++;
                        }
                        continue;
                    }

                    // Genera nuovo calendar_token casuale se si importa un nuovo utente con token redatto
                    if ($table === 'users' && isset($validColSet['calendar_token']) && empty($filtered['calendar_token'])) {
                        $filtered['calendar_token'] = bin2hex(random_bytes(32));
                    }

                    $cols = array_keys($filtered);
                    $colList = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $cols));
                    $placeholders = implode(', ', array_map(static fn (string $c): string => ":c_{$c}", $cols));
                    $params = [];
                    foreach ($filtered as $col => $val) {
                        $params[":c_{$col}"] = $val;
                    }

                    try {
                        $ins = $pdo->prepare("INSERT INTO `{$table}` ({$colList}) VALUES ({$placeholders})");
                        $ins->execute($params);
                        $inserted++;
                        if ($pkKey !== '') {
                            $existingKeys[$pkKey] = true;
                        }
                    } catch (PDOException $ex) {
                        // Salta eventuali collisioni di chiavi univoche (es. username/EAN duplicati)
                        $skipped++;
                    }
                }
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if ($driver === 'mysql') {
                $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
            } else {
                $pdo->exec('PRAGMA foreign_keys = ON');
            }
            domo_json_error('Errore durante l\'importazione: ' . $e->getMessage(), 500);
        }

        if ($driver === 'mysql') {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        } else {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }

        domo_json_ok([
            'inserted' => $inserted,
            'updated' => $updated,
            'skipped' => $skipped,
        ]);
    }

    domo_json_error('Azione backup non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
