<?php
declare(strict_types=1);

/**
 * Domo - Modulo I: API Backup, Esportazione (JSON, SQL, CSV) e Importazione JSON (con anteprima).
 * Riservato esclusivamente al ruolo 'admin'.
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
domo_require_admin(true);
$pdo = domo_db();

// Ordine tabelle rispettoso delle foreign key
$allTables = [
    'lookup_options',
    'users',
    'user_permissions',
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
    'operational_history',
];

/**
 * Restituisce le colonne reali della tabella (compatibile SQLite + MySQL).
 *
 * @return list<string>
 */
function domo_table_columns(PDO $pdo, string $table): array
{
    if (domo_db_driver() === 'sqlite') {
        $rows = $pdo->query("PRAGMA table_info({$table})")->fetchAll();
        return array_values(array_map(static fn(array $r): string => (string) $r['name'], $rows));
    }
    $rows = $pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll();
    return array_values(array_map(static fn(array $r): string => (string) $r['Field'], $rows));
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
            'tables' => [],
        ];

        foreach ($allTables as $table) {
            $payload['tables'][$table] = $pdo->query("SELECT * FROM {$table}")->fetchAll();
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
        echo "-- Domo SQL Backup ({$driver}) - " . domo_now() . "\n";
        if ($driver === 'mysql') {
            echo "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n";
        } else {
            echo "PRAGMA foreign_keys = OFF;\nBEGIN TRANSACTION;\n\n";
        }

        foreach ($allTables as $table) {
            $rows = $pdo->query("SELECT * FROM {$table}")->fetchAll();
            if (empty($rows)) {
                continue;
            }
            echo "-- Tabella: {$table} (" . count($rows) . " righe)\n";
            $cols = array_keys($rows[0]);
            $colSql = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $cols));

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
        $queries = [
            'shopping' => [
                'filename' => "domo_spesa_{$stamp}.csv",
                'sql' => 'SELECT id, item_name, category, quantity, unit, priority, status, source_type, notes, created_at, purchased_at FROM shopping_items ORDER BY id DESC',
            ],
            'products' => [
                'filename' => "domo_catalogo_prodotti_{$stamp}.csv",
                'sql' => 'SELECT id, ean, name, brand, category, is_food, default_unit, default_min_threshold, default_location, lookup_source, notes FROM products ORDER BY name ASC',
            ],
            'pantry' => [
                'filename' => "domo_dispensa_{$stamp}.csv",
                'sql' => 'SELECT id, custom_name, location, quantity, unit, min_threshold, auto_reorder, expiry_date, opened_at, notes FROM pantry_items ORDER BY location ASC, custom_name ASC',
            ],
            'history' => [
                'filename' => "domo_storico_operativo_{$stamp}.csv",
                'sql' => 'SELECT id, performed_at, domain, action_type, title, details, performed_by_name FROM operational_history ORDER BY performed_at DESC',
            ],
        ];

        if (!isset($queries[$entity])) {
            domo_json_error('Entita CSV non supportata.', 422);
        }

        $cfg = $queries[$entity];
        $rows = $pdo->query($cfg['sql'])->fetchAll();

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $cfg['filename'] . '"');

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
            $rows = $tablesData[$table];
            $existingIds = array_flip(
                array_map('intval', $pdo->query("SELECT id FROM {$table}")->fetchAll(PDO::FETCH_COLUMN))
            );
            $newCount = 0;
            $existingCount = 0;
            foreach ($rows as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $rid = isset($r['id']) ? (int) $r['id'] : 0;
                if ($rid > 0 && isset($existingIds[$rid])) {
                    $existingCount++;
                } else {
                    $newCount++;
                }
            }
            $summary[] = [
                'table' => $table,
                'total' => count($rows),
                'new_records' => $newCount,
                'existing_records' => $existingCount,
            ];
            $totalRows += count($rows);
        }

        domo_json_ok([
            'meta' => [
                'app' => (string) ($backupPayload['app'] ?? 'Domo'),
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

                $validCols = domo_table_columns($pdo, $table);
                $validColSet = array_flip($validCols);
                $existingIds = array_flip(
                    array_map('intval', $pdo->query("SELECT id FROM {$table}")->fetchAll(PDO::FETCH_COLUMN))
                );

                foreach ($tablesData[$table] as $row) {
                    if (!is_array($row)) {
                        continue;
                    }

                    // Filtra solo colonne valide presenti nello schema
                    $filtered = [];
                    foreach ($row as $k => $v) {
                        if (isset($validColSet[$k])) {
                            $filtered[$k] = $v;
                        }
                    }
                    if (empty($filtered)) {
                        continue;
                    }

                    $rid = isset($filtered['id']) ? (int) $filtered['id'] : 0;
                    $exists = $rid > 0 && isset($existingIds[$rid]);

                    if ($exists && $mode === 'insert_only') {
                        $skipped++;
                        continue;
                    }

                    if ($exists && $mode === 'upsert') {
                        $setParts = [];
                        $params = [':_pk_id' => $rid];
                        foreach ($filtered as $col => $val) {
                            if ($col === 'id') {
                                continue;
                            }
                            $setParts[] = "`{$col}` = :c_{$col}";
                            $params[":c_{$col}"] = $val;
                        }
                        if (!empty($setParts)) {
                            $upd = $pdo->prepare("UPDATE `{$table}` SET " . implode(', ', $setParts) . ' WHERE id = :_pk_id');
                            $upd->execute($params);
                            $updated++;
                        }
                        continue;
                    }

                    // Inserimento nuovo record
                    $cols = array_keys($filtered);
                    $colList = implode(', ', array_map(static fn(string $c): string => "`{$c}`", $cols));
                    $placeholders = implode(', ', array_map(static fn(string $c): string => ":c_{$c}", $cols));
                    $params = [];
                    foreach ($filtered as $col => $val) {
                        $params[":c_{$col}"] = $val;
                    }

                    try {
                        $ins = $pdo->prepare("INSERT INTO `{$table}` ({$colList}) VALUES ({$placeholders})");
                        $ins->execute($params);
                        $inserted++;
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
