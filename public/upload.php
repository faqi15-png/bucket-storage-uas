<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/includes/helpers.php';
require_once __DIR__ . '/../app/includes/auth.php';
require_once __DIR__ . '/../app/includes/file_storage.php';

function respond_upload(int $statusCode, bool $success, string $message, array $data = []): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, private');
    echo json_encode(
        ['success' => $success, 'message' => $message] + $data,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

function configured_size_bytes(string $value): int
{
    $value = trim($value);
    if ($value === '') {
        return 0;
    }

    $unit = strtolower(substr($value, -1));
    $number = (float) $value;
    $multiplier = match ($unit) {
        'g' => 1073741824,
        'm' => 1048576,
        'k' => 1024,
        default => 1,
    };

    return (int) ($number * $multiplier);
}

function rollback_upload_transaction(PDO $pdo): void
{
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

start_app_session();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    respond_upload(405, false, 'Metode permintaan tidak diizinkan.');
}

$postLimit = configured_size_bytes((string) ini_get('post_max_size'));
$requestSize = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($postLimit > 0 && $requestSize > $postLimit) {
    respond_upload(413, false, 'Ukuran permintaan melebihi batas server. Unggah file satu per satu atau sesuaikan batas PHP.');
}

if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
    respond_upload(403, false, 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.');
}

$bucketId = parse_storage_id($_POST['bucket_id'] ?? null);
$folderValue = $_POST['folder_id'] ?? '';
$folderId = $folderValue === '' ? null : parse_storage_id($folderValue);
if ($bucketId === null || ($folderValue !== '' && $folderId === null)) {
    respond_upload(422, false, 'Bucket atau folder yang dipilih tidak valid.');
}

$uploadedFile = $_FILES['file'] ?? null;
if (!is_array($uploadedFile)) {
    respond_upload(400, false, 'Pilih file yang akan diunggah.');
}

$validatedFile = validate_uploaded_file($uploadedFile);
if (isset($validatedFile['error'])) {
    $uploadError = $uploadedFile['error'] ?? null;
    $statusCode = in_array($uploadError, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
        ? 413
        : 422;
    respond_upload($statusCode, false, (string) $validatedFile['error']);
}

$pdo = require __DIR__ . '/../app/config/database.php';
$movedPath = null;
try {
    $pdo->beginTransaction();

    $bucketStatement = $pdo->prepare('SELECT id FROM buckets WHERE id = :id FOR UPDATE');
    $bucketStatement->execute(['id' => $bucketId]);
    if ($bucketStatement->fetchColumn() === false) {
        rollback_upload_transaction($pdo);
        respond_upload(404, false, 'Bucket yang dipilih tidak ditemukan.');
    }

    if ($folderId !== null) {
        $folderStatement = $pdo->prepare(
            'SELECT id FROM folders
             WHERE id = :folder_id AND bucket_id = :bucket_id
             FOR UPDATE'
        );
        $folderStatement->execute([
            'folder_id' => $folderId,
            'bucket_id' => $bucketId,
        ]);
        if ($folderStatement->fetchColumn() === false) {
            rollback_upload_transaction($pdo);
            respond_upload(404, false, 'Folder tidak ditemukan di dalam bucket yang dipilih.');
        }
    }

    $targetDirectory = ensure_storage_directory($bucketId, $folderId);
    $storedFileName = bin2hex(random_bytes(16)) . '.' . $validatedFile['extension'];
    $storedName = storage_relative_name($bucketId, $folderId, $storedFileName);
    $movedPath = $targetDirectory . DIRECTORY_SEPARATOR . $storedFileName;

    if (file_exists($movedPath) || !move_uploaded_file($validatedFile['temporary_path'], $movedPath)) {
        $movedPath = null;
        rollback_upload_transaction($pdo);
        respond_upload(500, false, 'File belum dapat disimpan. Silakan coba lagi.');
    }
    @chmod($movedPath, 0600);

    $insertStatement = $pdo->prepare(
        'INSERT INTO files (
            bucket_id, folder_id, original_name, stored_name,
            mime_type, extension, size_bytes
         ) VALUES (
            :bucket_id, :folder_id, :original_name, :stored_name,
            :mime_type, :extension, :size_bytes
         )'
    );
    $insertStatement->execute([
        'bucket_id' => $bucketId,
        'folder_id' => $folderId,
        'original_name' => $validatedFile['original_name'],
        'stored_name' => $storedName,
        'mime_type' => $validatedFile['mime_type'],
        'extension' => $validatedFile['extension'],
        'size_bytes' => $validatedFile['size_bytes'],
    ]);

    $fileId = (int) $pdo->lastInsertId();
    $pdo->commit();
    respond_upload(201, true, 'File berhasil diunggah.', [
        'file' => [
            'id' => $fileId,
            'original_name' => $validatedFile['original_name'],
            'extension' => $validatedFile['extension'],
            'mime_type' => $validatedFile['mime_type'],
            'size_bytes' => $validatedFile['size_bytes'],
        ],
    ]);
} catch (PDOException) {
    rollback_upload_transaction($pdo);
    if ($movedPath !== null && is_file($movedPath) && !@unlink($movedPath)) {
        error_log('Uploaded file could not be removed after a database failure.');
    }
    error_log('File upload database operation failed.');
    respond_upload(500, false, 'Metadata file belum dapat disimpan. Silakan coba lagi.');
} catch (RuntimeException) {
    rollback_upload_transaction($pdo);
    if ($movedPath !== null && is_file($movedPath) && !@unlink($movedPath)) {
        error_log('Uploaded file could not be removed after a storage failure.');
    }
    error_log('File upload storage operation failed.');
    respond_upload(500, false, 'Penyimpanan server belum dapat digunakan. Silakan coba lagi.');
}
