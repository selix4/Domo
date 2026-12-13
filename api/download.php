<?php
declare(strict_types=1);

/**
 * Domo - Gestione e Download Protetto Allegati (Manutenzioni Casa e Animali Domestici).
 *
 * - I file risiedono in uploads/ (protetta da .htaccess Deny from all) con nomi casuali.
 * - Verifica autenticazione, token CSRF (su upload/delete) e permessi reali sul modulo corrispondente.
 * - Tipi consentiti: JPG, PNG, WEBP, PDF (verificati lato server con finfo).
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$currentUser = domo_require_auth($method === 'POST' || !isset($_GET['id']));
$pdo = domo_db();

$uploadsDir = DOMO_ROOT . '/uploads';
$maxBytes = 8 * 1024 * 1024; // 8 MB

/**
 * Mappa entity_type -> modulo RBAC corrispondente.
 */
function domo_attachment_module(string $entityType): ?string
{
    return match ($entityType) {
        'maintenance' => 'maintenance',
        'pet', 'pet_care' => 'pets',
        'personal_care' => 'personal_care',
        'household_contact' => 'household_board',
        default => null,
    };
}

/**
 * Controllo privacy per singola voce allegato (obbligatorio su personal_care:
 * verifica is_private + owner_user_id / delega anche per Admin).
 *
 * @param array<string, mixed> $user
 */
function domo_attachment_entity_authorized(PDO $pdo, string $entityType, int $entityId, array $user, bool $requireOperate = false): bool
{
    if ($entityType !== 'personal_care') {
        return true;
    }
    domo_ensure_personal_care_schema($pdo);
    $st = $pdo->prepare('SELECT * FROM personal_care_schedules WHERE id = :id LIMIT 1');
    $st->execute([':id' => $entityId]);
    $row = $st->fetch();
    if (!$row) {
        return false;
    }
    return $requireOperate
        ? domo_personal_care_can_operate_item($pdo, $row, $user)
        : domo_personal_care_can_view_item($row, $user);
}

// ----------------------------------------------------------------------------
// GET: Download protetto (?id=...) OPPURE elenco allegati (?entity_type=...&entity_id=...)
// ----------------------------------------------------------------------------
if ($method === 'GET') {
    $id = (int) ($_GET['id'] ?? 0);

    if ($id > 0) {
        $stmt = $pdo->prepare('SELECT * FROM attachments WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $att = $stmt->fetch();

        if (!$att) {
            http_response_code(404);
            exit('Allegato non trovato.');
        }

        $mod = domo_attachment_module((string) $att['entity_type']);
        if (
            $mod === null
            || !domo_can_view($mod, $currentUser)
            || !domo_attachment_entity_authorized($pdo, (string) $att['entity_type'], (int) $att['entity_id'], $currentUser, false)
        ) {
            http_response_code(403);
            exit('Accesso negato a questo allegato.');
        }

        $safeStored = basename((string) $att['stored_name']);
        $filePath = $uploadsDir . '/' . $safeStored;
        if (!is_file($filePath) || !is_readable($filePath)) {
            http_response_code(404);
            exit('File allegato non presente sul server.');
        }

        $disposition = ((int) ($_GET['download'] ?? 0) === 1) ? 'attachment' : 'inline';
        $safeOriginal = preg_replace('/[^\w.\- ]+/u', '_', (string) $att['original_name']) ?: 'allegato';

        header('Content-Type: ' . (string) $att['mime_type']);
        header('Content-Length: ' . (string) filesize($filePath));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=3600');
        header('Content-Disposition: ' . $disposition . '; filename="' . $safeOriginal . '"');

        readfile($filePath);
        exit;
    }

    // Elenco allegati per scheda
    $entityType = trim((string) ($_GET['entity_type'] ?? ''));
    $entityId = (int) ($_GET['entity_id'] ?? 0);
    $mod = domo_attachment_module($entityType);

    if ($mod === null || $entityId <= 0) {
        domo_json_error('Parametri scheda allegati non validi.', 422);
    }
    if (!domo_can_view($mod, $currentUser) || !domo_attachment_entity_authorized($pdo, $entityType, $entityId, $currentUser, false)) {
        domo_json_error('Permessi insufficienti per visualizzare questi allegati.', 403);
    }

    $stmt = $pdo->prepare(
        'SELECT a.id, a.entity_type, a.entity_id, a.original_name, a.mime_type, a.file_size,
                a.notes, a.created_at, COALESCE(u.display_name, u.username) AS uploaded_by_name
         FROM attachments a
         LEFT JOIN users u ON u.id = a.uploaded_by
         WHERE a.entity_type = :et AND a.entity_id = :eid
         ORDER BY a.created_at DESC, a.id DESC'
    );
    $stmt->execute([':et' => $entityType, ':eid' => $entityId]);

    domo_json_ok([
        'items' => $stmt->fetchAll(),
    ]);
}

// ----------------------------------------------------------------------------
// POST: Upload protetto o Eliminazione allegato
// ----------------------------------------------------------------------------
if ($method === 'POST') {
    domo_require_csrf(true);
    $contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
    $data = str_contains($contentType, 'multipart/form-data') ? $_POST : domo_request_data();
    $action = (string) ($data['action'] ?? 'upload');

    if ($action === 'upload') {
        $entityType = trim((string) ($data['entity_type'] ?? ''));
        $entityId = (int) ($data['entity_id'] ?? 0);
        $notes = trim((string) ($data['notes'] ?? ''));
        $mod = domo_attachment_module($entityType);

        if ($mod === null || $entityId <= 0) {
            domo_json_error('Scheda di destinazione non valida.', 422);
        }
        if (!domo_can_operate($mod, $currentUser) || !domo_attachment_entity_authorized($pdo, $entityType, $entityId, $currentUser, true)) {
            domo_json_error('Permessi insufficienti per caricare allegati in questo modulo.', 403);
        }

        if (empty($_FILES['file']) || !is_uploaded_file((string) $_FILES['file']['tmp_name'])) {
            domo_json_error('Seleziona un file valido da caricare (JPG, PNG, WEBP o PDF).', 422);
        }

        $file = $_FILES['file'];
        if ((int) ($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            domo_json_error('Errore durante il caricamento del file.', 422);
        }

        $size = (int) ($file['size'] ?? 0);
        if ($size <= 0 || $size > $maxBytes) {
            domo_json_error('Dimensione file non consentita (massimo 8 MB).', 422);
        }

        $allowedMimes = [
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'application/pdf' => 'pdf',
        ];

        $tmpPath = (string) $file['tmp_name'];
        $detectedMime = '';
        if (function_exists('finfo_open')) {
            $fi = finfo_open(FILEINFO_MIME_TYPE);
            if ($fi !== false) {
                $detectedMime = (string) finfo_file($fi, $tmpPath);
                finfo_close($fi);
            }
        } elseif (function_exists('mime_content_type')) {
            $detectedMime = (string) mime_content_type($tmpPath);
        }

        if (!isset($allowedMimes[$detectedMime])) {
            domo_json_error('Formato file non consentito. Sono accettati solo JPG, PNG, WEBP e PDF.', 422);
        }

        if (!is_dir($uploadsDir) && !@mkdir($uploadsDir, 0750, true) && !is_dir($uploadsDir)) {
            domo_json_error('Impossibile creare la cartella uploads/ sul server.', 500);
        }

        $ext = $allowedMimes[$detectedMime];
        $storedName = bin2hex(random_bytes(18)) . '.' . $ext;
        $destPath = $uploadsDir . '/' . $storedName;

        if (!move_uploaded_file($tmpPath, $destPath)) {
            domo_json_error('Impossibile salvare il file in uploads/. Verifica i permessi della cartella.', 500);
        }

        $originalName = mb_substr(basename((string) ($file['name'] ?? ('documento.' . $ext))), 0, 255);
        $now = domo_now();

        $ins = $pdo->prepare(
            'INSERT INTO attachments
                (entity_type, entity_id, original_name, stored_name, mime_type, file_size, notes, uploaded_by, created_at)
             VALUES
                (:et, :eid, :orig, :stored, :mime, :size, :notes, :uid, :now)'
        );
        $ins->execute([
            ':et' => $entityType,
            ':eid' => $entityId,
            ':orig' => $originalName,
            ':stored' => $storedName,
            ':mime' => $detectedMime,
            ':size' => $size,
            ':notes' => $notes !== '' ? mb_substr($notes, 0, 255) : null,
            ':uid' => (int) $currentUser['id'],
            ':now' => $now,
        ]);

        domo_json_ok([
            'id' => (int) $pdo->lastInsertId(),
            'original_name' => $originalName,
            'mime_type' => $detectedMime,
            'file_size' => $size,
        ], 201);
    }

    if ($action === 'delete') {
        $id = (int) ($data['id'] ?? 0);
        $stmt = $pdo->prepare('SELECT * FROM attachments WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $att = $stmt->fetch();
        if (!$att) {
            domo_json_error('Allegato non trovato.', 404);
        }

        $mod = domo_attachment_module((string) $att['entity_type']);
        if (
            $mod === null
            || !domo_can_operate($mod, $currentUser)
            || !domo_attachment_entity_authorized($pdo, (string) $att['entity_type'], (int) $att['entity_id'], $currentUser, true)
        ) {
            domo_json_error('Permessi insufficienti per eliminare questo allegato.', 403);
        }

        $filePath = $uploadsDir . '/' . basename((string) $att['stored_name']);
        if (is_file($filePath)) {
            @unlink($filePath);
        }

        $del = $pdo->prepare('DELETE FROM attachments WHERE id = :id');
        $del->execute([':id' => $id]);

        domo_json_ok(['deleted' => true]);
    }

    domo_json_error('Azione non supportata.', 400);
}

domo_json_error('Metodo HTTP non consentito.', 405);
