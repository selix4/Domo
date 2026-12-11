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
    <button type="button" class="bottom-nav-item" id="bottomMoreBtn" aria-label="Menu completo">
        <?= domo_icon('menu') ?>
        <span>Menu</span>
    </button>
</nav>
<?php endif; ?>

<!-- Contenitore Toast -->
<div class="toast-stack" id="toastStack" aria-live="polite" aria-atomic="true"></div>

<?php
$domoScriptUrl = static function (string $relPath): string {
    $clean = ltrim($relPath, '/');
    $full = DOMO_ROOT . '/' . $clean;
    $ver = ((string) (@filemtime($full) ?: '28')) . '-' . ((string) (@filesize($full) ?: '0'));
    return domo_url($clean . '?v=' . $ver);
};
?>
<script src="<?= domo_e($domoScriptUrl('assets/js/app.js')) ?>" defer></script>
<script src="<?= domo_e($domoScriptUrl('assets/js/timers.js')) ?>" defer></script>
<script src="<?= domo_e($domoScriptUrl('assets/js/offline-queue.js')) ?>" defer></script>
<?php foreach ($extraScripts as $scriptPath): ?>
    <script src="<?= domo_e($domoScriptUrl((string) $scriptPath)) ?>" defer></script>
<?php endforeach; ?>
</body>
</html>
