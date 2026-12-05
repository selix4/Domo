<?php
declare(strict_types=1);

/**
 * Domo - Endpoint Dedicato e Hardened per Upload / Rimozione Allegati Protetti.
 *
 * Sicurezza applicata:
 * - Richiede autenticazione, token CSRF e permesso 'operate' sul modulo proprietario.
 * - Non si fida MAI di estensione o Content-Type del browser: verifica MIME reale con finfo_file()
 *   piu verifica firma file (getimagesize per immagini, header '%PDF-' per PDF).
 * - Limite massimo rigoroso: 5 MB.
 * - Rinomina sempre il file con bin2hex(random_bytes(16)) + estensione derivata dal MIME reale.
 * - Salva il nome originale sanitizzato esclusivamente nel database (attachments.original_name).
 */

require_once dirname(__DIR__) . '/includes/helpers.php';

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'POST') {
    domo_json_error('Metodo HTTP non consentito.', 405);
}

$currentUser = domo_require_auth(true);
domo_require_csrf(true);
domo_block_in_demo_mode('Il caricamento e la rimozione di allegati sono disabilitati nella Modalita Demo Pubblica.');

$pdo = domo_db();
$uploadsDir = DOMO_ROOT . '/uploads';
$maxBytes = 5 * 1024 * 1024; // 5 MB massimo rigoroso

$contentType = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? ''));
$data = str_contains($contentType, 'multipart/form-data') ? $_POST : domo_request_data();
$action = (string) ($data['action'] ?? 'upload');

function domo_upload_module_for_entity(string $entityType): ?string
{
    return match ($entityType) {
        'maintenance' => 'maintenance',
        'pet', 'pet_care' => 'pets',
        default => null,
    };
}

if ($action === 'delete') {
    $id = (int) ($data['id'] ?? 0);
    $stmt = $pdo->prepare('SELECT * FROM attachments WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $att = $stmt->fetch();
    if (!$att) {
        domo_json_error('Allegato non trovato.', 404);
    }

    $mod = domo_upload_module_for_entity((string) $att['entity_type']);
    if ($mod === null || !domo_can_operate($mod, $currentUser)) {
        domo_json_error('Permessi insufficienti per eliminare questo allegato.', 403);
    }

    $safeStored = basename((string) $att['stored_name']);
    $filePath = $uploadsDir . '/' . $safeStored;
    if (is_file($filePath)) {
        @unlink($filePath);
    }

    $pdo->prepare('DELETE FROM attachments WHERE id = :id')->execute([':id' => $id]);
    domo_json_ok(['deleted' => true]);
}

if ($action !== 'upload') {
    domo_json_error('Azione non supportata.', 400);
}

$entityType = trim((string) ($data['entity_type'] ?? ''));
$entityId = (int) ($data['entity_id'] ?? 0);
$notes = trim((string) ($data['notes'] ?? ''));
$mod = domo_upload_module_for_entity($entityType);

if ($mod === null || $entityId <= 0) {
    domo_json_error('Scheda di destinazione non valida.', 422);
}
if (!domo_can_operate($mod, $currentUser)) {
    domo_json_error('Permessi insufficienti per caricare allegati in questo modulo.', 403);
}

if (empty($_FILES['file']) || !is_array($_FILES['file']) || !is_uploaded_file((string) ($_FILES['file']['tmp_name'] ?? ''))) {
    domo_json_error('Seleziona un file valido (JPG, PNG, WEBP o PDF, massimo 5 MB).', 422);
}

$file = $_FILES['file'];
if ((int) ($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
    domo_json_error('Errore durante il caricamento del file.', 422);
}

$tmpPath = (string) $file['tmp_name'];
$realSize = (int) (@filesize($tmpPath) ?: 0);
if ($realSize <= 0 || $realSize > $maxBytes) {
    domo_json_error('Dimensione file non consentita: il limite massimo e 5 MB.', 422);
}

// Verifica MIME reale esclusivamente lato server tramite finfo_file()
if (!function_exists('finfo_open')) {
    domo_json_error('Estensione PHP fileinfo richiesta per verificare la sicurezza degli allegati.', 500);
}
$fi = finfo_open(FILEINFO_MIME_TYPE);
$detectedMime = ($fi !== false) ? (string) finfo_file($fi, $tmpPath) : '';
if ($fi !== false) {
    finfo_close($fi);
}

$allowedMimes = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
    'application/pdf' => 'pdf',
];

if (!isset($allowedMimes[$detectedMime])) {
    domo_json_error('Tipo file non consentito. Sono accettati solo JPG, PNG, WEBP e PDF autentici.', 422);
}

// Verifica firma binaria aggiuntiva (anti-polyglot / file mascherati)
if (str_starts_with($detectedMime, 'image/')) {
    $imgInfo = @getimagesize($tmpPath);
    if ($imgInfo === false || empty($imgInfo[0]) || empty($imgInfo[1])) {
        domo_json_error('Il file immagine risulta corrotto o non valido.', 422);
    }
} elseif ($detectedMime === 'application/pdf') {
    $head = @file_get_contents($tmpPath, false, null, 0, 5);
    if ($head !== '%PDF-') {
        domo_json_error('Il file PDF non ha una firma intestazione valida.', 422);
    }
}

if (!is_dir($uploadsDir) && !@mkdir($uploadsDir, 0750, true) && !is_dir($uploadsDir)) {
    domo_json_error('Impossibile preparare la directory uploads/ sul server.', 500);
}

// Rinomina obbligatoria con identificativo casuale 128-bit (32 hex) + estensione derivata dal MIME reale
$ext = $allowedMimes[$detectedMime];
$storedName = bin2hex(random_bytes(16)) . '.' . $ext;
$destPath = $uploadsDir . '/' . $storedName;

if (!move_uploaded_file($tmpPath, $destPath)) {
    domo_json_error('Impossibile salvare il file in uploads/. Verifica i permessi della cartella.', 500);
}
@chmod($destPath, 0640);

$rawOriginal = basename((string) ($file['name'] ?? ('documento.' . $ext)));
$safeOriginal = preg_replace('/[\x00-\x1F\x7F]+/', '', $rawOriginal) ?: ('documento.' . $ext);
$safeOriginal = mb_substr($safeOriginal, 0, 255);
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
    ':orig' => $safeOriginal,
    ':stored' => $storedName,
    ':mime' => $detectedMime,
    ':size' => $realSize,
    ':notes' => $notes !== '' ? mb_substr($notes, 0, 255) : null,
    ':uid' => (int) $currentUser['id'],
    ':now' => $now,
]);

domo_json_ok([
    'id' => (int) $pdo->lastInsertId(),
    'original_name' => $safeOriginal,
    'mime_type' => $detectedMime,
    'file_size' => $realSize,
], 201);
