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
    'cleaning' => ['title' => 'Pulizie e Turni', 'file' => __DIR__ . '/modules/cleaning.php'],
    'maintenance' => ['title' => 'Manutenzioni Casa', 'file' => __DIR__ . '/modules/maintenance.php'],
    'pets' => ['title' => 'Animali Domestici', 'file' => __DIR__ . '/modules/pets.php'],
    'garden' => ['title' => 'Giardino e Piante', 'file' => __DIR__ . '/modules/garden.php'],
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
$extraScripts = [];

if ($currentPage === 'products' || $currentPage === 'shopping' || $currentPage === 'pantry') {
    if (is_file(__DIR__ . '/assets/js/barcode-scanner.js')) {
        $extraScripts[] = 'assets/js/barcode-scanner.js';
    }
    if (is_file(__DIR__ . '/assets/js/product-search.js')) {
        $extraScripts[] = 'assets/js/product-search.js';
    }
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
