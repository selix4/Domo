<?php
declare(strict_types=1);

/**
 * Domo - API Gestione Temi Modulari, Personalizzatore (Customizer) ed Export/Import .zip.
 *
 * Sicurezza pacchetti .zip:
 * - Solo estensioni consentite: .json, .css, .svg, .png, .woff2
 * - Blocco totale di qualsiasi file .php, .phtml, .js, .htaccess o path traversal.
 * - Verifica anti-CDN/XSS sui file .css e .svg prima della scrittura in themes/<slug>/.
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$actionGet = (string) ($_GET['action'] ?? '');

/**
 * Converte un colore #RRGGBB in rgba(..., alpha) per soft tint automatici.
 */
function domo_hex_to_rgba(string $hex, float $alpha): string
{
    $h = ltrim($hex, '#');
    if (strlen($h) !== 6) {
        return "rgba(15, 118, 110, {$alpha})";
    }
    $r = hexdec(substr($h, 0, 2));
    $g = hexdec(substr($h, 2, 2));
    $b = hexdec(substr($h, 4, 2));
    return sprintf('rgba(%d, %d, %d, %.2f)', $r, $g, $b, $alpha);
}

/**
 * Calcola se il testo sopra un colore hex deve essere bianco o scuro (contrasto WCAG).
 */
function domo_contrast_text_for_hex(string $hex): string
{
    $h = ltrim($hex, '#');
    if (strlen($h) !== 6) {
        return '#ffffff';
    }
    $r = hexdec(substr($h, 0, 2));
    $g = hexdec(substr($h, 2, 2));
    $b = hexdec(substr($h, 4, 2));
    $luma = (0.299 * $r + 0.587 * $g + 0.114 * $b) / 255;
    return $luma > 0.62 ? '#08151d' : '#ffffff';
}

/**
 * Risolve i font stack locali (zero CDN) per i preset del Customizer.
 *
 * @return array{heading: string, body: string}
 */
function domo_font_preset_stacks(string $preset): array
{
    return match ($preset) {
        'editorial' => [
            'heading' => 'Georgia, "Palatino Linotype", "Book Antiqua", serif',
            'body' => '"Segoe UI", system-ui, -apple-system, sans-serif',
        ],
        'geometric' => [
            'heading' => '"Trebuchet MS", "Segoe UI", system-ui, sans-serif',
            'body' => '"Segoe UI", system-ui, -apple-system, sans-serif',
        ],
        'humanist' => [
            'heading' => '"Segoe UI", "Calibri", system-ui, -apple-system, sans-serif',
            'body' => '"Segoe UI", "Calibri", system-ui, -apple-system, sans-serif',
        ],
        default => [
            'heading' => 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif',
            'body' => 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif',
        ],
    };
}

/**
 * Upsert sicuro di user_theme_settings (compatibile SQLite + MySQL).
 */
function domo_upsert_user_theme(PDO $pdo, int $userId, string $slug, ?string $overridesJson): void
{
    $now = domo_now();
    if (domo_db_driver() === 'sqlite') {
        $sql = 'INSERT INTO user_theme_settings (user_id, active_theme_slug, theme_overrides_json, updated_at)
                VALUES (:uid, :slug, :ov, :now)
                ON CONFLICT(user_id) DO UPDATE SET
                    active_theme_slug = excluded.active_theme_slug,
                    theme_overrides_json = excluded.theme_overrides_json,
                    updated_at = excluded.updated_at';
    } else {
        $sql = 'INSERT INTO user_theme_settings (user_id, active_theme_slug, theme_overrides_json, updated_at)
                VALUES (:uid, :slug, :ov, :now)
                ON DUPLICATE KEY UPDATE
                    active_theme_slug = VALUES(active_theme_slug),
                    theme_overrides_json = VALUES(theme_overrides_json),
                    updated_at = VALUES(updated_at)';
    }

    $pdo->prepare($sql)->execute([
        ':uid' => $userId,
        ':slug' => $slug,
        ':ov' => $overridesJson,
        ':now' => $now,
    ]);
}

// ----------------------------------------------------------------------------
// GET ?action=custom_css: foglio CSS esterno CSP-safe con gli override utente
// ----------------------------------------------------------------------------
if ($method === 'GET' && $actionGet === 'custom_css') {
    $user = domo_current_user();
    $state = domo_get_user_theme_state($user);
    $ov = $state['overrides'];

    header('Content-Type: text/css; charset=utf-8');
    header('Cache-Control: private, no-cache');
    header('X-Content-Type-Options: nosniff');

    if (empty($ov)) {
        echo "/* Domo Customizer: nessun override personalizzato attivo */\n";
        exit;
    }

    $rules = [];
    if (!empty($ov['accent_primary'])) {
        $p = $ov['accent_primary'];
        $rules[] = "  --accent-primary: {$p};";
        $rules[] = "  --domo-accent-primary: {$p};";
        $rules[] = "  --domo-accent-primary-hover: {$p};";
        $rules[] = '  --domo-accent-primary-soft: ' . domo_hex_to_rgba($p, 0.14) . ';';
        $rules[] = '  --domo-accent-primary-text: ' . domo_contrast_text_for_hex($p) . ';';
    }
    if (!empty($ov['accent_secondary'])) {
        $s = $ov['accent_secondary'];
        $rules[] = "  --accent-secondary: {$s};";
        $rules[] = "  --domo-accent-secondary: {$s};";
        $rules[] = '  --domo-accent-secondary-soft: ' . domo_hex_to_rgba($s, 0.15) . ';';
    }
    if (!empty($ov['bg_app'])) {
        $b = $ov['bg_app'];
        $rules[] = "  --bg-app: {$b};";
        $rules[] = "  --domo-bg-app: {$b};";
    }
    if (!empty($ov['bg_surface'])) {
        $sf = $ov['bg_surface'];
        $rules[] = "  --bg-surface: {$sf};";
        $rules[] = "  --domo-bg-surface: {$sf};";
    }
    if (isset($ov['radius_card'])) {
        $r = (int) $ov['radius_card'];
        $rSm = max(4, (int) round($r * 0.65));
        $rLg = min(30, $r + 4);
        $rules[] = "  --radius-card: {$r}px;";
        $rules[] = "  --domo-radius-card: {$r}px;";
        $rules[] = "  --domo-radius-sm: {$rSm}px;";
        $rules[] = "  --domo-radius-lg: {$rLg}px;";
    }
    if (!empty($ov['font_preset'])) {
        $fonts = domo_font_preset_stacks($ov['font_preset']);
        $rules[] = "  --font-heading: {$fonts['heading']};";
        $rules[] = "  --font-body: {$fonts['body']};";
        $rules[] = "  --domo-font-heading: {$fonts['heading']};";
        $rules[] = "  --domo-font-body: {$fonts['body']};";
    }

    echo ":root {\n" . implode("\n", $rules) . "\n}\n";
    exit;
}

// Da qui in poi e richiesta autenticazione
$currentUser = domo_require_auth($actionGet !== 'export');
$pdo = domo_db();
$userId = (int) $currentUser['id'];
$isAdmin = domo_is_admin($currentUser);

// ----------------------------------------------------------------------------
// GET ?action=export&slug=...: Esporta tema come pacchetto .zip pulito
// ----------------------------------------------------------------------------
if ($method === 'GET' && $actionGet === 'export') {
    if (!class_exists('ZipArchive')) {
        http_response_code(500);
        exit('Estensione PHP ZipArchive non disponibile su questo server.');
    }

    $slug = trim((string) ($_GET['slug'] ?? ''));
    $themes = domo_discover_themes();
    if (!isset($themes[$slug])) {
        http_response_code(404);
        exit('Tema non trovato.');
    }

    $themeDir = DOMO_ROOT . '/themes/' . $slug;
    $allowedExts = ['json', 'css', 'svg', 'png', 'woff2'];
    $tmpZip = tempnam(sys_get_temp_dir(), 'domo_theme_');
    if ($tmpZip === false) {
        http_response_code(500);
        exit('Impossibile creare archivio temporaneo.');
    }

    $zip = new ZipArchive();
    if ($zip->open($tmpZip, ZipArchive::OVERWRITE) !== true) {
        @unlink($tmpZip);
        http_response_code(500);
        exit('Impossibile aprire archivio ZIP.');
    }

    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($themeDir, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $fileInfo) {
        if (!$fileInfo->isFile()) {
            continue;
        }
        $ext = strtolower($fileInfo->getExtension());
        if (!in_array($ext, $allowedExts, true)) {
            continue; // Mai esportare .php o altri file non consentiti
        }
        $absPath = $fileInfo->getPathname();
        $relPath = str_replace('\\', '/', substr($absPath, strlen($themeDir) + 1));
        $zip->addFile($absPath, $slug . '/' . $relPath);
    }
    $zip->close();

    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="domo-theme-' . $slug . '.zip"');
    header('Content-Length: ' . (string) filesize($tmpZip));
    header('X-Content-Type-Options: nosniff');
    readfile($tmpZip);
    @unlink($tmpZip);
    exit;
}

// ----------------------------------------------------------------------------
// GET: Galleria temi + stato attivo e personalizzazioni utente
// ----------------------------------------------------------------------------
if ($method === 'GET') {
    $themes = domo_discover_themes(true);
    $state = domo_get_user_theme_state($currentUser, true);

    domo_json_ok([
        'themes' => array_values($themes),
        'active_slug' => $state['slug'],
        'active_theme' => $state['theme'],
        'overrides' => $state['overrides'],
        'system_default_slug' => domo_get_system_default_theme(),
        'can_manage_system_themes' => $isAdmin,
        'zip_supported' => class_exists('ZipArchive'),
    ]);
}

// ----------------------------------------------------------------------------
// POST: Attiva tema, Salva/Ripristina Customizer, Importa .zip, Elimina custom
// ----------------------------------------------------------------------------
if ($method === 'POST') {
    domo_require_csrf(true);
    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    $data = str_contains($contentType, 'multipart/form-data') ? $_POST : domo_request_data();
    $action = (string) ($data['action'] ?? '');

    $themes = domo_discover_themes(true);

    if ($action === 'activate') {
        $slug = trim((string) ($data['slug'] ?? ''));
        if (!isset($themes[$slug])) {
            domo_json_error('Tema selezionato non trovato.', 404);
        }

        $keepOverrides = (int) ($data['keep_overrides'] ?? 0) === 1;
        $currentState = domo_get_user_theme_state($currentUser, true);
        $ovJson = $keepOverrides && !empty($currentState['overrides'])
            ? json_encode($currentState['overrides'], JSON_UNESCAPED_UNICODE)
            : null;

        domo_upsert_user_theme($pdo, $userId, $slug, $ovJson);

        // Aggiorna anche users.theme_preference per coerenza light/dark
        $variant = (string) ($themes[$slug]['variant'] ?? 'light');
        $pdo->prepare('UPDATE users SET theme_preference = :v, updated_at = :now WHERE id = :id')
            ->execute([':v' => $variant, ':now' => domo_now(), ':id' => $userId]);

        if ($isAdmin && (int) ($data['set_as_system_default'] ?? 0) === 1) {
            $now = domo_now();
            if (domo_db_driver() === 'sqlite') {
                $pdo->prepare(
                    "INSERT INTO app_settings (setting_key, setting_value, updated_at)
                     VALUES ('default_theme_slug', :v, :now)
                     ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, updated_at = excluded.updated_at"
                )->execute([':v' => $slug, ':now' => $now]);
            } else {
                $pdo->prepare(
                    "INSERT INTO app_settings (setting_key, setting_value, updated_at)
                     VALUES ('default_theme_slug', :v, :now)
                     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)"
                )->execute([':v' => $slug, ':now' => $now]);
            }
        }

        domo_json_ok([
            'active_slug' => $slug,
            'theme' => $themes[$slug],
        ]);
    }

    if ($action === 'save_overrides') {
        $currentState = domo_get_user_theme_state($currentUser, true);
        $slug = trim((string) ($data['slug'] ?? $currentState['slug']));
        if (!isset($themes[$slug])) {
            $slug = $currentState['slug'];
        }

        $rawOv = is_array($data['overrides'] ?? null) ? $data['overrides'] : $data;
        $clean = domo_sanitize_theme_overrides($rawOv);
        $json = !empty($clean) ? json_encode($clean, JSON_UNESCAPED_UNICODE) : null;

        domo_upsert_user_theme($pdo, $userId, $slug, $json);
        domo_json_ok([
            'saved' => true,
            'overrides' => $clean,
        ]);
    }

    if ($action === 'reset_overrides') {
        $currentState = domo_get_user_theme_state($currentUser, true);
        domo_upsert_user_theme($pdo, $userId, $currentState['slug'], null);
        domo_json_ok(['reset' => true]);
    }

    if ($action === 'set_system_default') {
        if (!$isAdmin) {
            domo_json_error('Solo un amministratore puo impostare il tema predefinito della casa.', 403);
        }
        $slug = trim((string) ($data['slug'] ?? ''));
        if (!isset($themes[$slug])) {
            domo_json_error('Tema non trovato.', 404);
        }
        $now = domo_now();
        if (domo_db_driver() === 'sqlite') {
            $pdo->prepare(
                "INSERT INTO app_settings (setting_key, setting_value, updated_at)
                 VALUES ('default_theme_slug', :v, :now)
                 ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, updated_at = excluded.updated_at"
            )->execute([':v' => $slug, ':now' => $now]);
        } else {
            $pdo->prepare(
                "INSERT INTO app_settings (setting_key, setting_value, updated_at)
                 VALUES ('default_theme_slug', :v, :now)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)"
            )->execute([':v' => $slug, ':now' => $now]);
        }
        domo_json_ok(['system_default_slug' => $slug]);
    }

    // ------------------------------------------------------------------------
    // Importazione sicura pacchetto tema .zip (SOLO ADMIN, ZERO .php)
    // ------------------------------------------------------------------------
    if ($action === 'import_zip') {
        domo_block_in_demo_mode('L\'importazione di pacchetti tema .zip e disabilitata nella Modalita Demo Pubblica.');
        if (!$isAdmin) {
            domo_json_error('Solo gli amministratori possono importare nuovi temi.', 403);
        }
        if (!class_exists('ZipArchive')) {
            domo_json_error('Estensione PHP ZipArchive non disponibile su questo server.', 500);
        }
        if (empty($_FILES['theme_zip']) || !is_uploaded_file((string) ($_FILES['theme_zip']['tmp_name'] ?? ''))) {
            domo_json_error('Seleziona un file pacchetto tema .zip valido.', 422);
        }

        $tmpPath = (string) $_FILES['theme_zip']['tmp_name'];
        $size = (int) (@filesize($tmpPath) ?: 0);
        if ($size <= 0 || $size > 3 * 1024 * 1024) {
            domo_json_error('Dimensione pacchetto non valida (massimo 3 MB).', 422);
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpPath) !== true) {
            domo_json_error('Archivio ZIP non valido o corrotto.', 422);
        }

        $numFiles = $zip->numFiles;
        if ($numFiles <= 0 || $numFiles > 30) {
            $zip->close();
            domo_json_error('Numero di file nel pacchetto non consentito (max 30 file).', 422);
        }

        $allowedExts = ['json', 'css', 'svg', 'png', 'woff2'];
        $extractedFiles = [];
        $themeJsonContent = null;
        $hasThemeCss = false;

        for ($i = 0; $i < $numFiles; $i++) {
            $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));
            if (str_ends_with($name, '/')) {
                continue; // Directory entry
            }

            // Blocca path traversal, percorsi assoluti, file nascosti
            if (
                str_contains($name, '..') ||
                str_starts_with($name, '/') ||
                preg_match('/^[a-zA-Z]:/', $name) ||
                str_contains($name, '/.') ||
                str_starts_with($name, '.')
            ) {
                $zip->close();
                domo_json_error("Percorso non sicuro rilevato nel pacchetto: {$name}", 422);
            }

            $parts = array_values(array_filter(explode('/', $name), static fn(string $p): bool => $p !== ''));
            // Rimuove eventuale cartella radice unica del tema
            $relPath = count($parts) > 1 ? implode('/', array_slice($parts, 1)) : $parts[0];
            $ext = strtolower(pathinfo($relPath, PATHINFO_EXTENSION));

            // Blocco totale di qualsiasi file .php o estensione non in whitelist
            if (!in_array($ext, $allowedExts, true) || preg_match('/\.php/i', $relPath)) {
                $zip->close();
                domo_json_error("File non autorizzato nel pacchetto tema ({$relPath}). Sono consentiti solo .json, .css, .svg, .png, .woff2 (blocco totale .php).", 422);
            }

            $content = $zip->getFromIndex($i);
            if (!is_string($content)) {
                $zip->close();
                domo_json_error("Impossibile leggere il file {$relPath} dall'archivio.", 422);
            }

            // Validazioni contenuto CSS e SVG (anti-CDN e anti-XSS)
            if ($ext === 'css' && preg_match('/(@import\s+url\s*\(\s*[\'"]?(https?:)?\/\/|javascript:|expression\s*\()/i', $content)) {
                $zip->close();
                domo_json_error("Il file CSS {$relPath} contiene riferimenti esterni o espressioni non consentite dalla CSP di Domo.", 422);
            }
            if ($ext === 'svg' && preg_match('/(<script|on[a-z]+\s*=|javascript:)/i', $content)) {
                $zip->close();
                domo_json_error("Il file SVG {$relPath} contiene script o gestori eventi non sicuri.", 422);
            }

            if ($relPath === 'theme.json') {
                $themeJsonContent = $content;
            }
            if ($relPath === 'theme.css') {
                $hasThemeCss = true;
            }

            $extractedFiles[$relPath] = $content;
        }
        $zip->close();

        if ($themeJsonContent === null || !$hasThemeCss) {
            domo_json_error('Il pacchetto tema deve contenere almeno theme.json e theme.css.', 422);
        }

        $meta = json_decode($themeJsonContent, true);
        if (!is_array($meta) || empty($meta['slug']) || empty($meta['name'])) {
            domo_json_error('theme.json non valido: i campi "slug" e "name" sono obbligatori.', 422);
        }

        $slug = strtolower(trim((string) $meta['slug']));
        if (!preg_match('/^[a-z0-9-]{2,50}$/', $slug)) {
            domo_json_error('Slug tema non valido (usa solo lettere minuscole, numeri e trattini).', 422);
        }
        if (in_array($slug, domo_core_theme_slugs(), true)) {
            domo_json_error('Impossibile sovrascrivere uno dei 4 temi preinstallati. Usa uno slug personalizzato in theme.json.', 409);
        }

        $targetDir = DOMO_ROOT . '/themes/' . $slug;
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0750, true) && !is_dir($targetDir)) {
            domo_json_error('Impossibile creare la cartella del tema in themes/.', 500);
        }

        foreach ($extractedFiles as $relPath => $bytes) {
            $dest = $targetDir . '/' . $relPath;
            $parent = dirname($dest);
            if (!is_dir($parent)) {
                @mkdir($parent, 0750, true);
            }
            if (file_put_contents($dest, $bytes, LOCK_EX) === false) {
                domo_json_error("Errore scrittura file {$relPath} durante l'estrazione del tema.", 500);
            }
        }

        domo_json_ok([
            'imported' => true,
            'slug' => $slug,
            'name' => (string) $meta['name'],
        ], 201);
    }

    if ($action === 'delete_theme') {
        domo_block_in_demo_mode('L\'eliminazione di temi e disabilitata nella Modalita Demo Pubblica.');
        if (!$isAdmin) {
            domo_json_error('Solo gli amministratori possono rimuovere temi.', 403);
        }
        $slug = trim((string) ($data['slug'] ?? ''));
        if (!isset($themes[$slug])) {
            domo_json_error('Tema non trovato.', 404);
        }
        if (in_array($slug, domo_core_theme_slugs(), true)) {
            domo_json_error('I 4 temi preinstallati di Domo non possono essere eliminati.', 422);
        }

        $dir = DOMO_ROOT . '/themes/' . $slug;
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);

        // Riporta eventuali utenti che lo usavano al tema predefinito
        $fallback = domo_get_system_default_theme();
        $pdo->prepare('UPDATE user_theme_settings SET active_theme_slug = :fb WHERE active_theme_slug = :old')
            ->execute([':fb' => $fallback, ':old' => $slug]);

        domo_json_ok(['deleted' => true]);
    }

    domo_json_error('Azione temi non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
