<?php
declare(strict_types=1);

/**
 * Domo - Header condiviso (Layout Desktop Sidebar + Mobile PWA Topbar).
 *
 * Variabili attese prima dell'inclusione:
 * - array  $currentUser   Utente autenticato corrente
 * - string $currentPage   Chiave modulo attivo (es. 'dashboard', 'shopping', ...)
 * - string $pageTitle     Titolo pagina visualizzato
 * - array  $visibleNav    Output di domo_visible_nav_modules($currentUser)
 */

$appName = (string) domo_config('app.name', 'Domo');
$pageTitle = $pageTitle ?? $appName;
$currentPage = $currentPage ?? 'dashboard';
$visibleNav = $visibleNav ?? domo_visible_nav_modules($currentUser ?? null);
$themeState = domo_get_user_theme_state($currentUser ?? null);
$activeThemeSlug = $themeState['slug'];
$activeThemeMeta = $themeState['theme'];
$activeThemeVariant = (string) ($activeThemeMeta['variant'] ?? 'light');
$themeOverrides = $themeState['overrides'];
$themeDensity = $themeOverrides['density'] ?? (string) ($activeThemeMeta['tokens']['density'] ?? 'normal');
$themeCardStyle = $themeOverrides['card_style'] ?? (string) ($activeThemeMeta['tokens']['card_style'] ?? 'bordered');
$themeSidebarStyle = $themeOverrides['sidebar_style'] ?? (string) ($activeThemeMeta['tokens']['sidebar_style'] ?? 'tinted');
$themeFileMtime = (string) (@filemtime(DOMO_ROOT . '/themes/' . $activeThemeSlug . '/theme.css') ?: '1');
$themeCssVer = substr(md5($activeThemeSlug . '|' . $themeState['updated_at'] . '|' . $themeFileMtime), 0, 10);
$themeColorHex = (string) ($themeOverrides['accent_primary'] ?? $activeThemeMeta['preview']['accent_primary'] ?? '#0f766e');
$csrfToken = domo_csrf_token();
$baseUrl = domo_base_path();
$flashes = domo_flash_consume();

$roleLabel = match ((string) ($currentUser['role'] ?? 'limited')) {
    'admin' => 'Admin',
    'standard' => 'Standard',
    default => 'Limitato',
};

// Costruisce le 4 voci rapide (+ "Menu" = 5 voci uniformi) per la bottom-bar mobile (< 992px):
// Oggi, Calendario, Spesa, Barcode, Menu (filtrate sui permessi reali e sui moduli attivi della casa)
$mobileSlots = [
    'dashboard' => ['label' => 'Oggi', 'icon' => 'home', 'scan' => false],
    'calendar' => ['label' => 'Calendario', 'icon' => 'calendar', 'scan' => false],
    'shopping' => ['label' => 'Spesa', 'icon' => 'cart', 'scan' => false],
    'products' => ['label' => 'Barcode', 'icon' => 'barcode', 'scan' => true],
];
$mobileQuickNav = [];
foreach ($mobileSlots as $key => $meta) {
    if (isset($visibleNav[$key])) {
        $mobileQuickNav[$key] = $meta;
    }
}
if (count($mobileQuickNav) < 4) {
    foreach ($visibleNav as $key => $item) {
        if (!isset($mobileQuickNav[$key]) && !in_array($key, ['users', 'settings', 'help'], true)) {
            $mobileQuickNav[$key] = ['label' => $item['label'], 'icon' => $item['icon'], 'scan' => false];
            if (count($mobileQuickNav) >= 4) {
                break;
            }
        }
    }
}
?>
<!doctype html>
<html lang="it"
      data-theme="<?= domo_e($activeThemeVariant) ?>"
      data-theme-slug="<?= domo_e($activeThemeSlug) ?>"
      data-density="<?= domo_e($themeDensity) ?>"
      data-card-style="<?= domo_e($themeCardStyle) ?>"
      data-sidebar-style="<?= domo_e($themeSidebarStyle) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="csrf-token" content="<?= domo_e($csrfToken) ?>">
    <meta name="domo-base" content="<?= domo_e($baseUrl) ?>">
    <meta name="theme-color" content="<?= domo_e($themeColorHex) ?>">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="<?= domo_e($appName) ?>">
    <title><?= domo_e($pageTitle) ?> · <?= domo_e($appName) ?></title>
    <link rel="manifest" href="<?= domo_e(domo_url('manifest.json')) ?>">
    <link rel="icon" type="image/svg+xml" href="<?= domo_e(domo_url('assets/icons/favicon.svg')) ?>">
    <link rel="icon" type="image/png" sizes="192x192" href="<?= domo_e(domo_url('assets/icons/icon-192.png')) ?>">
    <link rel="shortcut icon" href="<?= domo_e(domo_url('assets/icons/favicon.ico')) ?>">
    <link rel="apple-touch-icon" sizes="180x180" href="<?= domo_e(domo_url('assets/icons/apple-touch-icon.png')) ?>">
    <?php
        $appCssPath = DOMO_ROOT . '/assets/css/app.css';
        $appCssVer = ((string) (@filemtime($appCssPath) ?: '27')) . '-' . ((string) (@filesize($appCssPath) ?: '0'));
    ?>
    <link rel="stylesheet" href="<?= domo_e(domo_url('assets/css/app.css?v=' . $appCssVer)) ?>">
    <link rel="stylesheet" id="domoThemeCss" href="<?= domo_e(domo_url('themes/' . $activeThemeSlug . '/theme.css?v=' . $themeCssVer)) ?>">
    <link rel="stylesheet" id="domoCustomCss" href="<?= domo_e(domo_url('api/themes.php?action=custom_css&v=' . $themeCssVer)) ?>">
    <?php foreach (($extraStyles ?? []) as $cssPath): ?>
        <?php
            $cssClean = ltrim((string) $cssPath, '/');
            $cssFull = DOMO_ROOT . '/' . $cssClean;
            $cssVer = ((string) (@filemtime($cssFull) ?: '28')) . '-' . ((string) (@filesize($cssFull) ?: '0'));
        ?>
        <link rel="stylesheet" href="<?= domo_e(domo_url($cssClean . '?v=' . $cssVer)) ?>">
    <?php endforeach; ?>
</head>
<body class="app-body" data-module="<?= domo_e($currentPage) ?>">
<?php
// Supporto opzionale a themes/<slug>/layout.php (solo per temi core verificati, mai da ZIP importati)
if (!empty($activeThemeMeta['has_layout_override'])) {
    $themeLayoutFile = DOMO_ROOT . '/themes/' . $activeThemeSlug . '/layout.php';
    if (is_file($themeLayoutFile)) {
        $domoLayoutPhase = 'header';
        require $themeLayoutFile;
        return;
    }
}
?>
<div class="app-shell">
    <!-- Sidebar Desktop + Drawer Mobile -->
    <aside class="sidebar" id="domoSidebar" aria-label="Navigazione principale">
        <div class="sidebar-header">
            <a class="brand" href="<?= domo_e(domo_url('index.php')) ?>">
                <span class="brand-mark" aria-hidden="true">
                    <img src="<?= domo_e(domo_url('assets/icon.svg')) ?>" alt="" width="32" height="32">
                </span>
                <span class="brand-text">
                    <strong><?= domo_e($appName) ?></strong>
                    <small>Casa organizzata</small>
                </span>
            </a>
            <button type="button" class="icon-btn mobile-only" id="closeSidebarBtn" aria-label="Chiudi menu">
                <?= domo_icon('x') ?>
            </button>
        </div>

        <nav class="sidebar-nav">
            <?php foreach ($visibleNav as $key => $item): ?>
                <?php
                    $isActive = ($currentPage === $key);
                    $openNewTab = ($key === 'help');
                ?>
                <a class="nav-link<?= $isActive ? ' is-active' : '' ?>"
                   data-mod="<?= domo_e($key) ?>"
                   href="<?= domo_e(domo_url('index.php?page=' . rawurlencode($key))) ?>"
                   <?= $isActive ? 'aria-current="page"' : '' ?>
                   <?= $openNewTab ? 'target="_blank" rel="noopener noreferrer" title="Apri la guida in una nuova scheda"' : '' ?>>
                    <?= domo_icon($item['icon']) ?>
                    <span><?= domo_e($item['label']) ?></span>
                    <?php if ($openNewTab): ?>
                        <span class="nav-pill" aria-hidden="true">&#8599;</span>
                    <?php elseif (($item['level'] ?? '') === 'view' && ($currentUser['role'] ?? '') === 'limited'): ?>
                        <span class="nav-pill" title="Sola lettura">Vista</span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </nav>

        <div class="sidebar-footer">
            <div class="user-chip">
                <?= renderAvatar($currentUser ?? [], ['type' => 'user', 'size' => 'sm']) ?>
                <div class="user-meta">
                    <div class="user-name"><?= domo_e($currentUser['display_name'] ?? '') ?></div>
                    <div class="user-role">
                        <span class="badge badge-role-<?= domo_e($currentUser['role'] ?? 'limited') ?>"><?= domo_e($roleLabel) ?></span>
                    </div>
                </div>
            </div>

            <div class="sidebar-actions">
                <button type="button" class="btn btn-ghost btn-sm" id="themeToggleBtn" title="Cambia tema chiaro/scuro">
                    <span class="theme-icon-light"><?= domo_icon('moon') ?></span>
                    <span class="theme-icon-dark"><?= domo_icon('sun') ?></span>
                    <span class="theme-label">Tema</span>
                </button>
                <form method="post" action="<?= domo_e(domo_url('logout.php')) ?>" class="inline-form">
                    <?= domo_csrf_field() ?>
                    <button type="submit" class="btn btn-ghost btn-sm" title="Esci da Domo">
                        <?= domo_icon('logout') ?>
                        <span>Esci</span>
                    </button>
                </form>
            </div>
        </div>
    </aside>

    <div class="sidebar-backdrop" id="sidebarBackdrop" hidden></div>

    <!-- Area Contenuti -->
    <div class="app-main">
        <header class="topbar">
            <div class="topbar-left">
                <button type="button" class="icon-btn mobile-only" id="openSidebarBtn" aria-label="Apri menu">
                    <?= domo_icon('menu') ?>
                </button>
                <?php
                    $modBadgeIcons = [
                        'shopping' => 'cart',
                        'pantry' => 'box',
                        'cleaning' => 'sparkles',
                        'calendar' => 'calendar',
                        'maintenance' => 'wrench',
                        'pets' => 'paw',
                        'garden' => 'leaf',
                        'personal_care' => 'heart',
                        'recipes' => 'utensils',
                        'household_board' => 'clipboard',
                    ];
                ?>
                <h1 class="topbar-title">
                    <?php if (isset($modBadgeIcons[$currentPage])): ?>
                        <span class="topbar-mod-badge mod-<?= domo_e(str_replace('_', '-', $currentPage)) ?>" aria-hidden="true"><?= domo_icon($modBadgeIcons[$currentPage]) ?></span>
                    <?php endif; ?>
                    <span class="topbar-title-text"><?= domo_e($pageTitle) ?></span>
                </h1>
            </div>
            <div class="topbar-right">
                <?php if ($currentPage === 'dashboard'): ?>
                    <button type="button" class="icon-btn mobile-only" id="dashTopSearchToggle" aria-label="Cerca nella dashboard" aria-expanded="false" title="Cerca nella dashboard">
                        <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/>
                        </svg>
                    </button>
                <?php endif; ?>
                <button type="button" class="offline-pill" id="domoOfflinePill" hidden title="Clicca per sincronizzare la coda offline">
                    <span id="domoOfflinePillText">Offline</span>
                </button>
                <button type="button" class="btn btn-soft btn-sm" id="pwaInstallBtn" hidden>
                    Installa app
                </button>
                <button type="button" class="icon-btn" id="themeToggleTopBtn" aria-label="Cambia tema" title="Cambia tema chiaro/scuro">
                    <span class="theme-icon-light"><?= domo_icon('moon') ?></span>
                    <span class="theme-icon-dark"><?= domo_icon('sun') ?></span>
                </button>
            </div>
        </header>

        <?php if (domo_is_demo_mode()): ?>
            <div class="demo-mode-bar" role="status">
                <span>
                    <strong>Modalita Demo Pubblica</strong> — i dati vengono ripristinati automaticamente ogni <?= domo_demo_reset_hours() ?> ore (operazioni di sistema disabilitate).
                </span>
                <?php if (domo_donation_url() !== ''): ?>
                    <?= domo_donation_link_html('Supporta Domo / Dona ora', 'btn btn-soft btn-sm') ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <main class="content-wrap">
            <?php if (!empty($currentUser['must_change_password'])): ?>
                <div class="alert alert-warning">
                    <?= domo_icon('alert') ?>
                    <div>
                        <strong>Password temporanea:</strong> ti consigliamo di aggiornarla dalla sezione
                        <a href="<?= domo_e(domo_url('index.php?page=settings&tab=general#password')) ?>">Impostazioni</a>.
                    </div>
                </div>
            <?php endif; ?>

            <?php foreach ($flashes as $flash): ?>
                <div class="alert alert-<?= domo_e($flash['type']) ?>">
                    <span><?= domo_e($flash['message']) ?></span>
                </div>
            <?php endforeach; ?>
