<?php
declare(strict_types=1);

/**
 * Domo - Generatore Zero-Dipendenze di Chiavi VAPID (RFC 8292, P-256 / prime256v1).
 *
 * Usa esclusivamente l'estensione PHP OpenSSL nativa (nessun Node.js, nessun Composer).
 *
 * Utilizzo da terminale (Windows CMD / Linux / macOS):
 *   php scripts/generate_vapid.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo 'Questo script puo essere eseguito solo da riga di comando (CLI).';
    exit(1);
}

if (!function_exists('openssl_pkey_new')) {
    fwrite(STDERR, "Errore: estensione PHP OpenSSL non attiva.\n");
    fwrite(STDERR, "Su Windows CMD esegui: php -d extension_dir=\"%PHPDIR%ext\" -d extension=openssl scripts\\generate_vapid.php\n");
    exit(1);
}

function domo_b64url(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

$key = @openssl_pkey_new([
    'curve_name' => 'prime256v1',
    'private_key_type' => OPENSSL_KEYTYPE_EC,
]);

if ($key === false) {
    fwrite(STDERR, "Impossibile generare la coppia EC prime256v1 con OpenSSL.\n");
    while ($err = openssl_error_string()) {
        fwrite(STDERR, "OpenSSL: {$err}\n");
    }
    exit(1);
}

$details = openssl_pkey_get_details($key);
if (!is_array($details) || empty($details['ec']['x']) || empty($details['ec']['y']) || empty($details['ec']['d'])) {
    fwrite(STDERR, "Impossibile estrarre i parametri EC della chiave VAPID.\n");
    exit(1);
}

// Chiave pubblica VAPID non compressa: 0x04 || X (32 byte) || Y (32 byte) = 65 byte
$x = str_pad((string) $details['ec']['x'], 32, "\0", STR_PAD_LEFT);
$y = str_pad((string) $details['ec']['y'], 32, "\0", STR_PAD_LEFT);
$d = str_pad((string) $details['ec']['d'], 32, "\0", STR_PAD_LEFT);

$publicKey = domo_b64url("\x04" . $x . $y);
$privateKey = domo_b64url($d);

echo "\n=== Chiavi VAPID generate per Domo (Web Push PWA) ===\n\n";
echo "Copia questo blocco dentro config/config.php nella sezione 'notifications' => ['webpush' => ...]:\n\n";
echo "'webpush' => [\n";
echo "    'vapid_subject' => 'mailto:tua-email@tuodominio.it',\n";
echo "    'vapid_public_key' => '{$publicKey}',\n";
echo "    'vapid_private_key' => '{$privateKey}',\n";
echo "],\n\n";
echo "NOTA: mantieni segreta 'vapid_private_key' e non committare mai config/config.php su Git.\n";
