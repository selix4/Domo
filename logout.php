<?php
declare(strict_types=1);

/**
 * Domo - Logout sicuro (richiede POST + token CSRF).
 */

require_once __DIR__ . '/includes/helpers.php';

domo_start_session();
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    domo_require_csrf(false);
    domo_logout_user();
}

header('Location: ' . domo_url('login.php'));
exit;
