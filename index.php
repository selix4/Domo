<?php
declare(strict_types=1);

/**
 * Domo - Front Controller modulare.
 */

require_once __DIR__ . '/includes/helpers.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$currentUser = domo_require_auth(false);

// Endpoint interno leggero per salvare la preferenza tema chiaro/scuro dell'utente
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'set_theme') {
    domo_require_csrf(true);
    $payload = domo_request_data();
    $theme = (string) ($payload['theme'] ?? 'system');
    if (!in_array($theme, ['system', 'light', 'dark'], true)) {
        domo_json_error('Preferenza tema non valida.', 422);
    }

    $stmt = domo_db()->prepare(
        'UPDATE users SET theme_preference = :theme, updated_at = :now WHERE id = :id'
    );
    $stmt->execute([
        ':theme' => $theme,
        ':now' => domo_now(),
        ':id' => (int) $currentUser['id'],
    ]);

    domo_json_ok(['theme' => $theme]);
}

$visibleNav = domo_visible_nav_modules($currentUser);

$allowedPages = [
    'dashboard' => ['title' => 'Dashboard', 'file' => __DIR__ . '/modules/dashboard.php'],
    'shopping' => ['title' => 'Lista della Spesa', 'file' => __DIR__ . '/modules/shopping.php'],
    'pantry' => ['title' => 'Dispensa e Scorte', 'file' => __DIR__ . '/modules/pantry.php'],
    'products' => ['title' => 'Catalogo Prodotti', 'file' => __DIR__ . '/modules/products.php'],
    'recipes' => ['title' => 'Ricettario & Pasti', 'file' => __DIR__ . '/modules/recipes.php'],
    'cleaning' => ['title' => 'Pulizie & Attivita Casa', 'file' => __DIR__ . '/modules/cleaning.php'],
    'calendar' => ['title' => 'Calendario', 'file' => __DIR__ . '/modules/calendar.php'],
    'maintenance' => ['title' => 'Manutenzioni & Scadenze', 'file' => __DIR__ . '/modules/maintenance.php'],
    'pets' => ['title' => 'Animali Domestici', 'file' => __DIR__ . '/modules/pets.php'],
    'garden' => ['title' => 'Giardino e Piante', 'file' => __DIR__ . '/modules/garden.php'],
    'personal_care' => ['title' => 'Cura Persona', 'file' => __DIR__ . '/modules/personal_care.php'],
    'household_board' => ['title' => 'Bacheca & Rubrica Casa', 'file' => __DIR__ . '/modules/household_board.php'],
    'history' => ['title' => 'Storico Operativo', 'file' => __DIR__ . '/modules/history.php'],
    'users' => ['title' => 'Gestione Utenti', 'file' => __DIR__ . '/modules/users.php'],
    'settings' => ['title' => 'Impostazioni', 'file' => __DIR__ . '/modules/settings.php'],
    'help' => ['title' => 'Guida & Aiuto', 'file' => __DIR__ . '/modules/help.php'],
];

$requestedPage = trim((string) ($_GET['page'] ?? ''));
if ($requestedPage === '') {
    $currentPage = domo_default_module_for_user($currentUser);
} else {
    $currentPage = $requestedPage;
}

if (!isset($allowedPages[$currentPage])) {
    http_response_code(404);
    $pageTitle = 'Pagina non trovata';
    require __DIR__ . '/includes/header.php';
    echo '<section class="card empty-state"><h2>Modulo non trovato</h2><p>La sezione richiesta non esiste.</p>';
    echo '<a class="btn btn-primary" href="' . domo_e(domo_url('index.php')) . '">Torna alla home</a></section>';
    require __DIR__ . '/includes/footer.php';
    exit;
}

// Verifica autorizzazione sul modulo richiesto
$isAuthorized = match ($currentPage) {
    'users' => domo_can_manage_users($currentUser),
    'help' => true,
    'calendar' => domo_can_view('cleaning', $currentUser)
        || domo_can_view('maintenance', $currentUser)
        || domo_can_view('garden', $currentUser)
        || domo_can_view('pets', $currentUser)
        || domo_can_view('personal_care', $currentUser)
        || domo_can_view('recipes', $currentUser),
    default => domo_can_view($currentPage, $currentUser),
};

if (!$isAuthorized) {
    http_response_code(403);
    $pageTitle = 'Accesso negato';
    require __DIR__ . '/includes/header.php';
    echo '<section class="card empty-state"><h2>Accesso non autorizzato</h2>';
    echo '<p>Il tuo profilo non dispone dei permessi necessari per accedere a questa sezione.</p>';
    echo '<a class="btn btn-primary" href="' . domo_e(domo_url('index.php')) . '">Torna ai tuoi moduli</a></section>';
    require __DIR__ . '/includes/footer.php';
    exit;
}

$pageTitle = $allowedPages[$currentPage]['title'];
$moduleFile = $allowedPages[$currentPage]['file'];

// La pagina Guida & Aiuto si apre in una scheda pulita dedicata (solo guida, senza sidebar/topbar/bottom-bar)
if ($currentPage === 'help') {
    $appName = (string) domo_config('app.name', 'Domo');
    $themeState = domo_get_user_theme_state($currentUser);
    $activeThemeSlug = $themeState['slug'];
    $activeThemeMeta = $themeState['theme'];
    $activeThemeVariant = (string) ($activeThemeMeta['variant'] ?? 'light');
    $themeOverrides = $themeState['overrides'];
    $themeDensity = $themeOverrides['density'] ?? (string) ($activeThemeMeta['tokens']['density'] ?? 'normal');
    $themeCardStyle = $themeOverrides['card_style'] ?? (string) ($activeThemeMeta['tokens']['card_style'] ?? 'bordered');
    $themeCssVer = substr(md5($activeThemeSlug . '|' . $themeState['updated_at']), 0, 10);
    $appCssVer = (string) (@filemtime(__DIR__ . '/assets/css/app.css') ?: '13');
    ?>
<!doctype html>
<html lang="it"
      data-theme="<?= domo_e($activeThemeVariant) ?>"
      data-theme-slug="<?= domo_e($activeThemeSlug) ?>"
      data-density="<?= domo_e($themeDensity) ?>"
      data-card-style="<?= domo_e($themeCardStyle) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= domo_e($pageTitle) ?> · <?= domo_e($appName) ?></title>
    <link rel="icon" type="image/svg+xml" href="<?= domo_e(domo_url('assets/icons/favicon.svg')) ?>">
    <link rel="icon" type="image/png" sizes="192x192" href="<?= domo_e(domo_url('assets/icons/icon-192.png')) ?>">
    <link rel="shortcut icon" href="<?= domo_e(domo_url('assets/icons/favicon.ico')) ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= domo_e(domo_url('assets/icons/apple-touch-icon.png')) ?>">
    <link rel="stylesheet" href="<?= domo_e(domo_url('assets/css/app.css?v=' . $appCssVer)) ?>">
    <link rel="stylesheet" href="<?= domo_e(domo_url('themes/' . $activeThemeSlug . '/theme.css?v=' . $themeCssVer)) ?>">
    <link rel="stylesheet" href="<?= domo_e(domo_url('api/themes.php?action=custom_css&v=' . $themeCssVer)) ?>">
</head>
<body class="app-body">
<main style="max-width:920px;margin:0 auto;padding:1.25rem 1rem 2.5rem;display:flex;flex-direction:column;gap:var(--domo-space-gap);">
    <div class="toolbar" style="padding:0 0.15rem;">
        <div style="display:flex;align-items:center;gap:0.65rem;">
            <img src="<?= domo_e(domo_url('assets/icons/favicon.svg')) ?>" alt="Domo" width="32" height="32" style="border-radius:8px;display:block;">
            <strong><?= domo_e($appName) ?> · <?= domo_e($pageTitle) ?></strong>
        </div>
        <button type="button" class="btn btn-ghost btn-sm" id="btnCloseHelpTab">Chiudi guida</button>
    </div>
    <?php
    if (is_file($moduleFile)) {
        require $moduleFile;
    }
    ?>
</main>
<script>
document.getElementById('btnCloseHelpTab').addEventListener('click', () => {
    window.close();
    if (!window.closed) {
        window.location.href = <?= json_encode(domo_url('index.php'), JSON_UNESCAPED_SLASHES) ?>;
    }
});
</script>
</body>
</html>
    <?php
    exit;
}

$extraStyles = [];
$extraScripts = [];

if ($currentPage === 'calendar') {
    if (is_file(__DIR__ . '/assets/css/calendar-view.css')) {
        $extraStyles[] = 'assets/css/calendar-view.css';
    }
    if (is_file(__DIR__ . '/assets/js/calendar-view.js')) {
        $extraScripts[] = 'assets/js/calendar-view.js';
    }
}
if ($currentPage === 'products' || $currentPage === 'shopping' || $currentPage === 'pantry') {
    if (is_file(__DIR__ . '/assets/js/barcode-scanner.js')) {
        $extraScripts[] = 'assets/js/barcode-scanner.js';
    }
    if (is_file(__DIR__ . '/assets/js/product-search.js')) {
        $extraScripts[] = 'assets/js/product-search.js';
    }
}
if (in_array($currentPage, ['pets', 'personal_care', 'users', 'settings', 'dashboard'], true) && is_file(__DIR__ . '/assets/js/avatars.js')) {
    $extraScripts[] = 'assets/js/avatars.js';
}
if ($currentPage === 'settings' && is_file(__DIR__ . '/assets/js/push.js')) {
    $extraScripts[] = 'assets/js/push.js';
}
if ((domo_ai_is_available($currentUser) || $currentPage === 'settings') && is_file(__DIR__ . '/assets/js/ai-helper.js')) {
    $extraScripts[] = 'assets/js/ai-helper.js';
}

require __DIR__ . '/includes/header.php';

if (is_file($moduleFile)) {
    require $moduleFile;
} else {
    echo '<section class="card empty-state">';
    echo '<h2>' . domo_e($pageTitle) . '</h2>';
    echo '<p>Questo modulo e pronto nella struttura di Domo e verra attivato nei prossimi step incrementali.</p>';
    echo '<a class="btn btn-soft" href="' . domo_e(domo_url('index.php?page=dashboard')) . '">Torna alla Dashboard</a>';
    echo '</section>';
}

require __DIR__ . '/includes/footer.php';
