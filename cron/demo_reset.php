<?php
declare(strict_types=1);

/**
 * Domo - Script Cron di Auto-Reset per la Modalita Demo Pubblica (DEMO_MODE).
 *
 * Eseguibile via Cron Job Aruba (CLI):
 *   php /web/htdocs/www.tuodominio.it/home/domo/cron/demo_reset.php
 *
 * Oppure via trigger HTTP protetto da token segreto:
 *   https://tuodominio.it/domo/cron/demo_reset.php?key=<security.cron_secret>
 *
 * SICUREZZA:
 * Si rifiuta di eseguire se DEMO_MODE !== true, impedendo qualsiasi reset accidentale
 * su un'installazione domestica di produzione.
 */

require_once dirname(__DIR__) . '/includes/helpers.php';
require_once dirname(__DIR__) . '/includes/demo_dataset.php';

$isCli = (PHP_SAPI === 'cli');

if (!domo_is_demo_mode()) {
    $msg = 'Reset demo bloccato: DEMO_MODE non e attivo in config/config.php.';
    if ($isCli) {
        fwrite(STDERR, $msg . PHP_EOL);
        exit(1);
    }
    domo_json_error($msg, 403);
}

if (!$isCli) {
    if (!(bool) domo_config('security.allow_http_cron', true)) {
        domo_json_error('Trigger HTTP cron disabilitato.', 403);
    }
    $expected = (string) domo_config('security.cron_secret', '');
    $provided = (string) ($_GET['key'] ?? $_SERVER['HTTP_X_CRON_KEY'] ?? '');
    if (
        $expected === '' ||
        $expected === 'SOSTITUISCI_CON_CHIAVE_SEGRETA_CASUALE_LUNGA' ||
        $provided === '' ||
        !hash_equals($expected, $provided)
    ) {
        domo_json_error('Chiave cron non valida o non configurata.', 403);
    }
}

$pdo = domo_db();
$driver = domo_db_driver();
$now = domo_now();

try {
    // Allinea tutti gli schemi PRIMA della transazione (evita implicit commit DDL su MySQL)
    domo_ensure_schedule_schema($pdo);
    domo_ensure_lookup_mapping_schema($pdo);
    domo_ensure_timer_schema($pdo);
    domo_ensure_recurrence_schema($pdo);
    domo_ensure_personal_care_schema($pdo);
    domo_ensure_recipes_schema($pdo);
    domo_ensure_household_board_schema($pdo);
    domo_ensure_deadlines_schema($pdo);
    domo_ensure_is_demo_columns($pdo, $driver);

    // 1. Pulisce file fisici caricati in uploads/ preservando .htaccess e .gitkeep
    $uploadsDir = DOMO_ROOT . '/uploads';
    if (is_dir($uploadsDir)) {
        foreach (scandir($uploadsDir) ?: [] as $f) {
            if ($f === '.' || $f === '..' || $f === '.htaccess' || $f === '.gitkeep') {
                continue;
            }
            $full = $uploadsDir . '/' . $f;
            if (is_file($full)) {
                @unlink($full);
            }
        }
    }

    // 2. Pulisce tabelle operative, allegati, log notifiche e login_attempts
    $pdo->beginTransaction();

    $wipeTables = [
        'attachments',
        'webpush_pending',
        'webpush_snoozes',
        'active_timers',
        'task_occurrences',
        'notification_logs',
        'login_attempts',
        'meal_plan_entries',
        'recipe_ingredients',
        'recipes',
        'reusable_checklist_items',
        'reusable_checklists',
        'household_notes',
        'household_contacts',
        'personal_care_delegations',
        'personal_care_schedules',
        'shopping_items',
        'pantry_items',
        'pet_care_schedules',
        'pets',
        'cleaning_tasks',
        'maintenance_items',
        'garden_tasks',
        'operational_history',
        'products',
        'ai_settings',
        'user_theme_settings',
    ];
    foreach ($wipeTables as $tbl) {
        try {
            $pdo->exec("DELETE FROM {$tbl}");
        } catch (Throwable $e) {
            // Ignora se tabella opzionale non presente
        }
    }

    // 3. Ripristina i 2 account Demo puliti (demo_admin e demo_familiare) rimuovendo eventuali account estranei
    $pdo->exec("DELETE FROM users WHERE username NOT IN ('demo_admin', 'demo_familiare')");

    $ensureDemoUser = static function (
        PDO $pdo,
        string $username,
        string $displayName,
        string $role,
        string $plainPassword,
        string $now
    ): int {
        $stmt = $pdo->prepare('SELECT id FROM users WHERE username = :u LIMIT 1');
        $stmt->execute([':u' => $username]);
        $uid = (int) $stmt->fetchColumn();
        $hash = password_hash($plainPassword, PASSWORD_DEFAULT);
        $calTok = bin2hex(random_bytes(32));

        if ($uid > 0) {
            $upd = $pdo->prepare(
                'UPDATE users
                 SET display_name = :dn, role = :role, password_hash = :ph, is_active = 1,
                     must_change_password = 0, theme_preference = \'system\', updated_at = :now
                 WHERE id = :id'
            );
            $upd->execute([
                ':dn' => $displayName,
                ':role' => $role,
                ':ph' => $hash,
                ':now' => $now,
                ':id' => $uid,
            ]);
            return $uid;
        }

        $ins = $pdo->prepare(
            'INSERT INTO users
                (username, display_name, email, password_hash, role, is_active, must_change_password,
                 theme_preference, calendar_token, created_at, updated_at)
             VALUES
                (:u, :dn, NULL, :ph, :role, 1, 0, \'system\', :ct, :c, :up)'
        );
        $ins->execute([
            ':u' => $username,
            ':dn' => $displayName,
            ':ph' => $hash,
            ':role' => $role,
            ':ct' => $calTok,
            ':c' => $now,
            ':up' => $now,
        ]);
        $newId = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO notification_settings (user_id, created_at, updated_at) VALUES (:uid, :c, :u)')
            ->execute([':uid' => $newId, ':c' => $now, ':u' => $now]);
        return $newId;
    };

    $demoAdminId = $ensureDemoUser($pdo, 'demo_admin', 'Admin Demo', 'admin', 'DemoAdmin2026!', $now);
    $ensureDemoUser($pdo, 'demo_familiare', 'Familiare Demo', 'standard', 'DemoCasa2026!', $now);

    // 4. Ricarica il dataset dimostrativo italiano fresco con date calcolate su oggi
    $loadRes = domo_demo_load($pdo, $demoAdminId, 'Admin Demo', $driver);

    $pdo->commit();

    // 5. Registra timestamp ultimo reset demo
    $stateDir = DOMO_ROOT . '/data';
    if (!is_dir($stateDir)) {
        @mkdir($stateDir, 0750, true);
    }
    $resetInfo = [
        'reset_at' => $now,
        'mode' => $isCli ? 'cli' : 'http',
        'driver' => $driver,
        'inserted_total' => $loadRes['inserted_total'],
        'summary' => $loadRes['summary'],
    ];
    @file_put_contents($stateDir . '/demo_last_reset.json', json_encode($resetInfo, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);

    if ($isCli) {
        echo "[Domo Demo Reset] Ripristino completato ({$now}): {$loadRes['inserted_total']} record demo caricati." . PHP_EOL;
        exit(0);
    }

    domo_json_ok($resetInfo);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[Domo Demo Reset] Errore: ' . $e->getMessage());
    if ($isCli) {
        fwrite(STDERR, 'Errore reset demo: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
    domo_json_error('Errore durante il reset demo: ' . $e->getMessage(), 500);
}
