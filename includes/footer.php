<?php
declare(strict_types=1);

/**
 * Domo - Footer condiviso, Bottom Navigation Mobile PWA e script.
 */
$extraScripts = $extraScripts ?? [];

if (!empty($activeThemeMeta['has_layout_override']) && !empty($activeThemeSlug)) {
    $themeLayoutFile = DOMO_ROOT . '/themes/' . $activeThemeSlug . '/layout.php';
    if (is_file($themeLayoutFile)) {
        $domoLayoutPhase = 'footer';
        require $themeLayoutFile;
        return;
    }
}
?>
        </main>
    </div>
</div>

<!-- Bottom Navigation Mobile PWA (5 voci grandi raggiungibili con una mano) -->
<?php if (!empty($mobileQuickNav)): ?>
<nav class="bottom-nav mobile-only" aria-label="Navigazione rapida">
    <?php foreach ($mobileQuickNav as $key => $item): ?>
        <?php
            $isActive = ($currentPage === $key);
            $isScan = !empty($item['scan']);
            $href = $isScan
                ? domo_url('index.php?page=products&scan=1')
                : domo_url('index.php?page=' . rawurlencode($key));
        ?>
        <a class="bottom-nav-item<?= $isActive ? ' is-active' : '' ?><?= $isScan ? ' is-scan' : '' ?>"
           data-mod="<?= domo_e($key) ?>"
           href="<?= domo_e($href) ?>"
           <?= $isActive ? 'aria-current="page"' : '' ?>>
            <?php if ($isScan): ?>
                <span class="scan-pill"><?= domo_icon($item['icon']) ?></span>
            <?php else: ?>
                <?= domo_icon($item['icon']) ?>
            <?php endif; ?>
            <span><?= domo_e($item['label']) ?></span>
        </a>
    <?php endforeach; ?>
    <button type="button" class="bottom-nav-item" id="bottomMoreBtn" aria-label="Tutti i moduli">
        <?= domo_icon('menu') ?>
        <span>Altro</span>
    </button>
</nav>
<?php endif; ?>

<!-- Contenitore Toast -->
<div class="toast-stack" id="toastStack" aria-live="polite" aria-atomic="true"></div>

<script src="<?= domo_e(domo_url('assets/js/app.js?v=' . (string) (@filemtime(DOMO_ROOT . '/assets/js/app.js') ?: '12'))) ?>" defer></script>
<script src="<?= domo_e(domo_url('assets/js/timers.js?v=' . (string) (@filemtime(DOMO_ROOT . '/assets/js/timers.js') ?: '1'))) ?>" defer></script>
<script src="<?= domo_e(domo_url('assets/js/offline-queue.js?v=' . (string) (@filemtime(DOMO_ROOT . '/assets/js/offline-queue.js') ?: '12'))) ?>" defer></script>
<?php foreach ($extraScripts as $scriptPath): ?>
    <?php $sp = (string) $scriptPath; $spVer = (string) (@filemtime(DOMO_ROOT . '/' . ltrim($sp, '/')) ?: '12'); ?>
    <script src="<?= domo_e(domo_url($sp . '?v=' . $spVer)) ?>" defer></script>
<?php endforeach; ?>
</body>
</html>
