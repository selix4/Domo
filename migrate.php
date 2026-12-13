<?php
declare(strict_types=1);

/**
 * Domo - Runner Sicuro delle Migrazioni Database (sql/migrations/*.sql).
 *
 * - Eseguibile ESCLUSIVAMENTE dall'utente 'admin' autenticato (piu token CSRF su POST).
 * - Legge i file incrementali in sql/migrations/, confronta con schema_migrations,
 *   mostra le migrazioni in sospeso e le applica in transazione senza toccare i dati esistenti.
 * - Compatibile sia con MySQL (Aruba) sia con SQLite (locale).
 */

require_once __DIR__ . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
domo_require_admin(true);
$pdo = domo_db();
$driver = domo_db_driver();
$migrationsDir = DOMO_ROOT . '/sql/migrations';

/**
 * Assicura l'esistenza della tabella schema_migrations.
 */
function domo_ensure_migrations_table(PDO $pdo, string $driver): void
{
    if ($driver === 'sqlite') {
        $pdo->exec('
            CREATE TABLE IF NOT EXISTS schema_migrations (
                version TEXT PRIMARY KEY,
                description TEXT NOT NULL,
                applied_at TEXT NOT NULL
            );
        ');
        return;
    }

    $pdo->exec('
        CREATE TABLE IF NOT EXISTS `schema_migrations` (
            `version` VARCHAR(80) NOT NULL,
            `description` VARCHAR(255) NOT NULL,
            `applied_at` DATETIME NOT NULL,
            PRIMARY KEY (`version`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ');
}

/**
 * Scansiona sql/migrations/*.sql in ordine naturale.
 *
 * @return list<array{version: string, filename: string, description: string, path: string}>
 */
function domo_discover_migrations(string $dir): array
{
    if (!is_dir($dir)) {
        return [];
    }

    $files = glob($dir . '/*.sql') ?: [];
    natsort($files);

    $result = [];
    foreach ($files as $path) {
        $base = basename($path);
        $version = pathinfo($base, PATHINFO_FILENAME);
        $content = @file_get_contents($path) ?: '';
        $desc = $version;
        if (preg_match('/^\s*--\s*Description:\s*(.+)$/mi', $content, $m)) {
            $desc = trim($m[1]);
        }
        $result[] = [
            'version' => $version,
            'filename' => $base,
            'description' => mb_substr($desc, 0, 255),
            'path' => $path,
        ];
    }

    return $result;
}

/**
 * Adatta un file di migrazione portabile al driver attivo (SQLite o MySQL) e lo esegue.
 */
function domo_run_migration_sql(PDO $pdo, string $sql, string $driver): void
{
    $lines = preg_split('/\R/', $sql) ?: [];
    $cleanLines = [];
    foreach ($lines as $line) {
        if (preg_match('/^\s*--/', $line)) {
            continue;
        }
        $cleanLines[] = $line;
    }
    $cleanSql = trim(implode("\n", $cleanLines));
    if ($cleanSql === '') {
        return;
    }

    if ($driver === 'sqlite') {
        // Adatta sintassi MySQL -> SQLite portabile (AUTO_INCREMENT, UNSIGNED, INSERT IGNORE, ENGINE)
        $cleanSql = preg_replace('/\bAUTO_INCREMENT\b/i', 'AUTOINCREMENT', $cleanSql) ?? $cleanSql;
        $cleanSql = preg_replace('/\b(?:TINY|SMALL|MEDIUM|BIG)?INT(?:\(\d+\))?\s+UNSIGNED\b/i', 'INTEGER', $cleanSql) ?? $cleanSql;
        $cleanSql = preg_replace('/\bTINYINT\(\d+\)/i', 'INTEGER', $cleanSql) ?? $cleanSql;
        $cleanSql = preg_replace('/\bINSERT\s+IGNORE\s+INTO\b/i', 'INSERT OR IGNORE INTO', $cleanSql) ?? $cleanSql;
        $cleanSql = preg_replace('/\bENGINE\s*=\s*InnoDB[^;]*/i', '', $cleanSql) ?? $cleanSql;
        $statements = preg_split('/;\s*(?:\R|$)/', $cleanSql) ?: [];
        foreach ($statements as $stmt) {
            $stmt = trim($stmt);
            if ($stmt === '') {
                continue;
            }
            try {
                $pdo->exec($stmt);
            } catch (PDOException $e) {
                // Rende idempotenti gli ALTER TABLE ADD COLUMN e gli indici gia presenti
                if (stripos($stmt, 'ADD COLUMN') !== false && stripos($e->getMessage(), 'duplicate column') !== false) {
                    continue;
                }
                if (stripos($stmt, 'CREATE INDEX') !== false && stripos($e->getMessage(), 'already exists') !== false) {
                    continue;
                }
                throw $e;
            }
        }
        return;
    }

    // Su MySQL converte INTEGER PRIMARY KEY AUTO_INCREMENT e INSERT OR IGNORE
    $cleanSql = preg_replace('/\bINTEGER\s+PRIMARY\s+KEY\s+AUTO_INCREMENT\b/i', 'INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY', $cleanSql) ?? $cleanSql;
    $cleanSql = preg_replace('/\bINSERT\s+OR\s+IGNORE\s+INTO\b/i', 'INSERT IGNORE INTO', $cleanSql) ?? $cleanSql;
    $statements = preg_split('/;\s*(?:\R|$)/', $cleanSql) ?: [];
    foreach ($statements as $stmt) {
        $stmt = trim($stmt);
        if ($stmt === '') {
            continue;
        }
        try {
            $pdo->exec($stmt);
        } catch (PDOException $e) {
            if (stripos($stmt, 'ADD COLUMN') !== false && (stripos($e->getMessage(), 'Duplicate column') !== false || (string) $e->getCode() === '42S21')) {
                continue;
            }
            if (stripos($stmt, 'CREATE INDEX') !== false && (stripos($e->getMessage(), 'Duplicate key name') !== false || (string) $e->getCode() === '42000')) {
                continue;
            }
            throw $e;
        }
    }
}

domo_ensure_migrations_table($pdo, $driver);

$appliedRows = $pdo->query('SELECT version, description, applied_at FROM schema_migrations ORDER BY version ASC')->fetchAll();
$appliedMap = [];
foreach ($appliedRows as $r) {
    $appliedMap[(string) $r['version']] = $r;
}

$discovered = domo_discover_migrations($migrationsDir);
$pending = [];
foreach ($discovered as $m) {
    if (!isset($appliedMap[$m['version']])) {
        $pending[] = [
            'version' => $m['version'],
            'filename' => $m['filename'],
            'description' => $m['description'],
        ];
    }
}

if ($method === 'GET') {
    domo_json_ok([
        'driver' => $driver,
        'applied' => $appliedRows,
        'pending' => $pending,
    ]);
}

if ($method === 'POST') {
    domo_require_csrf(true);
    domo_block_in_demo_mode('Le migrazioni database sono disabilitate nella Modalita Demo Pubblica.');
    $data = domo_request_data();
    $action = (string) ($data['action'] ?? 'apply_all');
    $targetVersion = trim((string) ($data['version'] ?? ''));

    $toApply = [];
    foreach ($discovered as $m) {
        if (isset($appliedMap[$m['version']])) {
            continue;
        }
        if ($action === 'apply_one' && $targetVersion !== '' && $m['version'] !== $targetVersion) {
            continue;
        }
        $toApply[] = $m;
    }

    if (empty($toApply)) {
        domo_json_ok(['applied_now' => [], 'message' => 'Nessuna migrazione in sospeso da applicare.']);
    }

    $appliedNow = [];

    foreach ($toApply as $mig) {
        $sql = file_get_contents($mig['path']);
        if ($sql === false) {
            domo_json_error('Impossibile leggere il file di migrazione ' . $mig['filename'], 500);
        }

        try {
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }

            domo_run_migration_sql($pdo, $sql, $driver);

            $ins = $pdo->prepare(
                'INSERT INTO schema_migrations (version, description, applied_at) VALUES (:v, :d, :at)'
            );
            $ins->execute([
                ':v' => $mig['version'],
                ':d' => $mig['description'],
                ':at' => domo_now(),
            ]);

            if ($pdo->inTransaction()) {
                $pdo->commit();
            }

            $appliedNow[] = $mig['version'];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            domo_json_error(
                "Errore applicando la migrazione {$mig['filename']}: " . $e->getMessage(),
                500,
                ['applied_before_error' => $appliedNow]
            );
        }
    }

    domo_json_ok([
        'applied_now' => $appliedNow,
        'message' => count($appliedNow) . ' migrazioni applicate con successo.',
    ]);
}

domo_json_error('Metodo HTTP non consentito.', 405);
