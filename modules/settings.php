<?php
declare(strict_types=1);

/**
 * Domo - Contenitore Modulare Impostazioni con navigazione a schede (?tab=...).
 * Ogni scheda risiede nel proprio file dedicato dentro modules/settings/.
 */

$isAdmin = domo_is_admin($currentUser);
$canManageLookups = domo_is_standard_or_admin($currentUser);
$aiActive = domo_ai_is_available($currentUser);
$userThemeState = domo_get_user_theme_state($currentUser);

// Conta eventuali migrazioni in sospeso per mostrare il badge sulla scheda Sistema (solo admin)
$pendingMigrationsCount = 0;
if ($isAdmin) {
    try {
        $migFiles = glob(DOMO_ROOT . '/sql/migrations/*.sql') ?: [];
        $applied = [];
        try {
            $applied = domo_db()->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable $e) {
            $applied = [];
        }
        $appliedSet = array_flip(array_map('strval', $applied));
        foreach ($migFiles as $mf) {
            $ver = pathinfo(basename($mf), PATHINFO_FILENAME);
            if (!isset($appliedSet[$ver])) {
                $pendingMigrationsCount++;
            }
        }
    } catch (Throwable $e) {
        $pendingMigrationsCount = 0;
    }
}

$settingsTabs = [
    'general' => [
        'label' => 'Profilo & Calendario',
        'icon' => 'user',
        'file' => __DIR__ . '/settings/general.php',
        'allowed' => true,
        'badge' => !empty($currentUser['must_change_password']) ? ['text' => 'Password', 'class' => 'badge-warning'] : null,
    ],
    'house' => [
        'label' => 'La Mia Casa & Categorie',
        'icon' => 'home',
        'file' => __DIR__ . '/settings/house.php',
        'allowed' => $canManageLookups,
        'badge' => null,
    ],
    'appearance' => [
        'label' => 'Aspetto & Temi',
        'icon' => 'palette',
        'file' => __DIR__ . '/settings/appearance.php',
        'allowed' => true,
        'badge' => ['text' => (string) ($userThemeState['theme']['variant'] === 'dark' ? 'Scuro' : 'Chiaro'), 'class' => 'badge-neutral'],
    ],
    'notifications' => [
        'label' => 'Alert & Notifiche',
        'icon' => 'bell',
        'file' => __DIR__ . '/settings/notifications.php',
        'allowed' => true,
        'badge' => null,
    ],
    'ai' => [
        'label' => 'Assistente AI',
        'icon' => 'sparkles',
        'file' => __DIR__ . '/settings/ai.php',
        'allowed' => true,
        'badge' => $aiActive
            ? ['text' => 'Attiva', 'class' => 'badge-success']
            : ['text' => 'Off', 'class' => 'badge-neutral'],
    ],
    'system' => [
        'label' => 'Sistema & Backup',
        'icon' => 'shield',
        'file' => __DIR__ . '/settings/system.php',
        'allowed' => $isAdmin,
        'badge' => $pendingMigrationsCount > 0
            ? ['text' => $pendingMigrationsCount . ' mig.', 'class' => 'badge-warning']
            : null,
    ],
];

$requestedTab = trim((string) ($_GET['tab'] ?? 'general'));
if (!isset($settingsTabs[$requestedTab]) || !$settingsTabs[$requestedTab]['allowed']) {
    $activeTab = 'general';
} else {
    $activeTab = $requestedTab;
}
?>

<div class="settings-layout">
    <nav class="settings-nav" aria-label="Sezioni impostazioni">
        <?php foreach ($settingsTabs as $tabKey => $tab): ?>
            <?php if (!$tab['allowed']) { continue; } ?>
            <?php $isCurrent = ($activeTab === $tabKey); ?>
            <a class="settings-tab<?= $isCurrent ? ' is-active' : '' ?>"
               href="<?= domo_e(domo_url('index.php?page=settings&tab=' . rawurlencode($tabKey))) ?>"
               <?= $isCurrent ? 'aria-current="page"' : '' ?>>
                <?= domo_icon($tab['icon']) ?>
                <span><?= domo_e($tab['label']) ?></span>
                <?php if (!empty($tab['badge'])): ?>
                    <span class="settings-tab-badge <?= domo_e($tab['badge']['class']) ?>">
                        <?= domo_e($tab['badge']['text']) ?>
                    </span>
                <?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="settings-pane">
        <?php
        $partialFile = $settingsTabs[$activeTab]['file'];
        if (is_file($partialFile)) {
            require $partialFile;
        }
        ?>
        <?php if (domo_donation_url() !== ''): ?>
            <footer class="settings-support-footer">
                <span class="muted">Domo e software libero e gratuito per la gestione domestica. Se ti e utile, puoi sostenere lo sviluppo:</span>
                <?= domo_donation_link_html('Supporta Domo · Dona ora', 'btn btn-ghost btn-sm') ?>
            </footer>
        <?php endif; ?>
    </div>
</div>
