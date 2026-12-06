<?php
declare(strict_types=1);

/**
 * Domo - Endpoint Sicuro Avatar (Upload con validazione/resize, Selezione Preset e Serving Protetto).
 *
 * - I file caricati risiedono in uploads/avatars/ (cartella blindata da uploads/.htaccess).
 * - GET  ?type=pet|user&id=<id>          : serve l'immagine caricata con verifica sessione e permessi.
 * - POST action=upload                   : valida JPG/PNG/WEBP (max 3 MB), ritaglia/ridimensiona a 384x384 se GD attivo.
 * - POST action=set_preset               : imposta un'icona preset (o 'initials' per utente) e rimuove l'eventuale foto precedente.
 * - POST action=remove                   : rimuove la foto e torna al preset predefinito per specie/utente.
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$currentUser = domo_require_auth($method === 'POST');
$pdo = domo_db();
domo_ensure_avatar_columns($pdo);

$avatarsDir = domo_avatars_dir();
$maxBytes = 3 * 1024 * 1024; // 3 MB

/**
 * Verifica che l'utente corrente possa modificare l'avatar dell'entita richiesta.
 *
 * @return array<string, mixed> Record target (pet o user)
 */
function domo_avatar_authorize_write(PDO $pdo, array $currentUser, string $type, int $id): array
{
    if ($id <= 0 || !in_array($type, ['pet', 'user'], true)) {
        domo_json_error('Entita avatar non valida.', 422);
    }

    if ($type === 'pet') {
        if (!domo_can_operate('pets', $currentUser)) {
            domo_json_error('Permessi insufficienti per modificare gli animali domestici.', 403);
        }
        $stmt = $pdo->prepare('SELECT * FROM pets WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if (!$row) {
            domo_json_error('Animale non trovato.', 404);
        }
        return $row;
    }

    // type === 'user'
    domo_block_in_demo_mode('Nella Modalita Demo Pubblica la modifica degli avatar utente e disabilitata.');
    $stmt = $pdo->prepare('SELECT * FROM users WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    if (!$row) {
        domo_json_error('Utente non trovato.', 404);
    }
    $isSelf = ((int) $row['id'] === (int) $currentUser['id']);
    if (!$isSelf && !domo_can_manage_target_user($currentUser, $row)) {
        domo_json_error('Non sei autorizzato a modificare l\'avatar di questo utente.', 403);
    }
    return $row;
}

/**
 * Elimina in sicurezza un vecchio file avatar caricato su disco.
 */
function domo_avatar_delete_file(string $avatarsDir, ?string $oldType, ?string $oldValue): void
{
    if ($oldType !== 'upload' || $oldValue === null || trim($oldValue) === '') {
        return;
    }
    $safe = basename(trim($oldValue));
    $path = $avatarsDir . '/' . $safe;
    if (is_file($path)) {
        @unlink($path);
    }
}

// ----------------------------------------------------------------------------
// GET: Serving protetto della foto profilo caricata
// ----------------------------------------------------------------------------
if ($method === 'GET') {
    $type = trim((string) ($_GET['type'] ?? ''));
    $id = (int) ($_GET['id'] ?? 0);

    if (!in_array($type, ['pet', 'user'], true) || $id <= 0) {
        http_response_code(400);
        exit('Richiesta non valida.');
    }

    if ($type === 'pet') {
        if (!domo_can_view('pets', $currentUser)) {
            http_response_code(403);
            exit('Accesso negato.');
        }
        $stmt = $pdo->prepare('SELECT avatar_type, avatar_value FROM pets WHERE id = :id LIMIT 1');
    } else {
        $stmt = $pdo->prepare('SELECT avatar_type, avatar_value FROM users WHERE id = :id LIMIT 1');
    }
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();

    if (!$row || ($row['avatar_type'] ?? '') !== 'upload' || empty($row['avatar_value'])) {
        http_response_code(404);
        exit('Avatar non trovato.');
    }

    $safe = basename((string) $row['avatar_value']);
    $filePath = $avatarsDir . '/' . $safe;
    if (!is_file($filePath) || !is_readable($filePath)) {
        http_response_code(404);
        exit('File avatar non presente.');
    }

    $ext = strtolower((string) pathinfo($safe, PATHINFO_EXTENSION));
    $mime = match ($ext) {
        'png' => 'image/png',
        'webp' => 'image/webp',
        default => 'image/jpeg',
    };

    $etag = '"' . md5($safe . '|' . (string) @filemtime($filePath) . '|' . (string) @filesize($filePath)) . '"';
    header('ETag: ' . $etag);
    header('Cache-Control: private, max-age=86400');
    header('X-Content-Type-Options: nosniff');

    if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }

    header('Content-Type: ' . $mime);
    header('Content-Length: ' . (string) filesize($filePath));
    readfile($filePath);
    exit;
}

// ----------------------------------------------------------------------------
// POST: Upload foto profilo, impostazione preset o rimozione
// ----------------------------------------------------------------------------
if ($method === 'POST') {
    domo_require_csrf(true);
    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    $data = str_contains($contentType, 'multipart/form-data') ? $_POST : domo_request_data();

    $action = trim((string) ($data['action'] ?? 'upload'));
    $type = trim((string) ($data['type'] ?? ''));
    $id = (int) ($data['id'] ?? 0);

    $target = domo_avatar_authorize_write($pdo, $currentUser, $type, $id);
    $table = $type === 'pet' ? 'pets' : 'users';
    $now = domo_now();

    if ($action === 'set_preset') {
        $presetKey = trim((string) ($data['preset'] ?? ''));
        $color = trim((string) ($data['color'] ?? ''));
        if ($color !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $color)) {
            $color = '';
        }

        $presets = domo_avatar_presets($type);
        if (!isset($presets[$presetKey])) {
            domo_json_error('Icona avatar preset non valida.', 422);
        }

        $newAvatarType = ($type === 'user' && $presetKey === 'initials') ? 'initials' : 'preset';

        domo_avatar_delete_file($avatarsDir, (string) ($target['avatar_type'] ?? ''), $target['avatar_value'] ?? null);

        $upd = $pdo->prepare(
            "UPDATE {$table}
             SET avatar_type = :at, avatar_value = :av, avatar_color = :ac, updated_at = :now
             WHERE id = :id"
        );
        $upd->execute([
            ':at' => $newAvatarType,
            ':av' => $presetKey,
            ':ac' => $color !== '' ? $color : null,
            ':now' => $now,
            ':id' => $id,
        ]);

        $target['avatar_type'] = $newAvatarType;
        $target['avatar_value'] = $presetKey;
        $target['avatar_color'] = $color !== '' ? $color : null;

        domo_json_ok(domo_avatar_payload($type, $target));
    }

    if ($action === 'remove') {
        domo_avatar_delete_file($avatarsDir, (string) ($target['avatar_type'] ?? ''), $target['avatar_value'] ?? null);

        $defaultType = $type === 'pet' ? 'preset' : 'initials';
        $defaultVal = $type === 'pet'
            ? domo_default_pet_preset((string) ($target['species'] ?? ''), (string) ($target['breed'] ?? ''))
            : 'initials';

        $upd = $pdo->prepare(
            "UPDATE {$table}
             SET avatar_type = :at, avatar_value = :av, avatar_color = NULL, updated_at = :now
             WHERE id = :id"
        );
        $upd->execute([
            ':at' => $defaultType,
            ':av' => $defaultVal,
            ':now' => $now,
            ':id' => $id,
        ]);

        $target['avatar_type'] = $defaultType;
        $target['avatar_value'] = $defaultVal;
        $target['avatar_color'] = null;

        domo_json_ok(domo_avatar_payload($type, $target));
    }

    if ($action === 'upload') {
        if (empty($_FILES['file']) || !is_array($_FILES['file'])) {
            domo_json_error('Nessuna immagine selezionata.', 422);
        }
        $file = $_FILES['file'];
        $errCode = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($errCode !== UPLOAD_ERR_OK) {
            domo_json_error('Errore durante il caricamento dell\'immagine (codice ' . $errCode . ').', 422);
        }
        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxBytes) {
            domo_json_error('L\'immagine supera il limite consentito di 3 MB.', 422);
        }

        $tmpPath = (string) ($file['tmp_name'] ?? '');
        if (!is_uploaded_file($tmpPath)) {
            domo_json_error('File temporaneo non valido.', 400);
        }

        $allowedMimes = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];
        $mime = '';
        if (function_exists('finfo_open')) {
            $fi = finfo_open(FILEINFO_MIME_TYPE);
            if ($fi !== false) {
                $mime = (string) finfo_file($fi, $tmpPath);
                finfo_close($fi);
            }
        }
        $imgInfo = @getimagesize($tmpPath);
        if (!is_array($imgInfo) || empty($imgInfo[0]) || empty($imgInfo[1])) {
            domo_json_error('Il file caricato non e un\'immagine valida.', 422);
        }
        if ($mime === '' && !empty($imgInfo['mime'])) {
            $mime = (string) $imgInfo['mime'];
        }
        if (!isset($allowedMimes[$mime])) {
            domo_json_error('Formato immagine non consentito. Usa JPG, PNG o WEBP.', 422);
        }

        if (!is_dir($avatarsDir) && !@mkdir($avatarsDir, 0755, true) && !is_dir($avatarsDir)) {
            domo_json_error('Impossibile creare la cartella uploads/avatars sul server.', 500);
        }

        $rand = bin2hex(random_bytes(8));
        $savedName = '';

        // Se PHP GD e disponibile, ri-codifica in quadrato 384x384 (rimuove EXIF e garantisce immagine pulita)
        $gdProcessed = false;
        if (function_exists('imagecreatetruecolor')) {
            $src = match ($mime) {
                'image/jpeg' => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($tmpPath) : false,
                'image/png' => function_exists('imagecreatefrompng') ? @imagecreatefrompng($tmpPath) : false,
                'image/webp' => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($tmpPath) : false,
                default => false,
            };
            if ($src !== false) {
                $sw = imagesx($src);
                $sh = imagesy($src);
                $side = min($sw, $sh);
                $sx = (int) floor(($sw - $side) / 2);
                $sy = (int) floor(($sh - $side) / 2);
                $targetDim = min(384, max(128, $side));

                $dst = imagecreatetruecolor($targetDim, $targetDim);
                if ($dst !== false) {
                    if ($mime === 'image/png' || $mime === 'image/webp') {
                        imagealphablending($dst, false);
                        imagesavealpha($dst, true);
                        $trans = imagecolorallocatealpha($dst, 0, 0, 0, 127);
                        imagefilledrectangle($dst, 0, 0, $targetDim, $targetDim, $trans);
                    }
                    imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $targetDim, $targetDim, $side, $side);

                    if (function_exists('imagewebp')) {
                        $savedName = "{$type}_{$id}_{$rand}.webp";
                        $gdProcessed = @imagewebp($dst, $avatarsDir . '/' . $savedName, 84);
                    } elseif ($mime === 'image/png' && function_exists('imagepng')) {
                        $savedName = "{$type}_{$id}_{$rand}.png";
                        $gdProcessed = @imagepng($dst, $avatarsDir . '/' . $savedName, 6);
                    } elseif (function_exists('imagejpeg')) {
                        $savedName = "{$type}_{$id}_{$rand}.jpg";
                        $gdProcessed = @imagejpeg($dst, $avatarsDir . '/' . $savedName, 86);
                    }
                    imagedestroy($dst);
                }
                imagedestroy($src);
            }
        }

        if (!$gdProcessed) {
            $ext = $allowedMimes[$mime];
            $savedName = "{$type}_{$id}_{$rand}.{$ext}";
            if (!move_uploaded_file($tmpPath, $avatarsDir . '/' . $savedName)) {
                domo_json_error('Impossibile salvare la foto sul server (verifica i permessi della cartella uploads/).', 500);
            }
        }

        // Rimuovi eventuale vecchia foto sostituita
        domo_avatar_delete_file($avatarsDir, (string) ($target['avatar_type'] ?? ''), $target['avatar_value'] ?? null);

        $upd = $pdo->prepare(
            "UPDATE {$table}
             SET avatar_type = 'upload', avatar_value = :av, updated_at = :now
             WHERE id = :id"
        );
        $upd->execute([
            ':av' => $savedName,
            ':now' => $now,
            ':id' => $id,
        ]);

        $target['avatar_type'] = 'upload';
        $target['avatar_value'] = $savedName;

        domo_json_ok(domo_avatar_payload($type, $target));
    }

    domo_json_error('Azione avatar non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
