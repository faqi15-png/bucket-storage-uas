<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/includes/helpers.php';
require_once __DIR__ . '/../app/includes/file_storage.php';

function folder_upload_response(int $statusCode, bool $success, string $message, array $data = []): never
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

function rollback_folder_upload(PDO $pdo): void
{
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

start_app_session();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    folder_upload_response(405, false, 'Metode permintaan tidak diizinkan.');
}

if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
    folder_upload_response(403, false, 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.');
}

$bucketId = parse_storage_id($_POST['bucket_id'] ?? null);
if ($bucketId === null) {
    folder_upload_response(422, false, 'Bucket yang dipilih tidak valid.');
}
$folderIdValue = $_POST['folder_id'] ?? '';
$baseFolderId = $folderIdValue === '' ? null : parse_storage_id($folderIdValue);
if ($folderIdValue !== '' && $baseFolderId === null) {
    folder_upload_response(422, false, 'Folder tujuan tidak valid.');
}

$files = $_FILES['files'] ?? null;
$paths = $_POST['paths'] ?? null;
if (!is_array($files) || !isset($files['name']) || !is_array($files['name']) || !is_array($paths)) {
    folder_upload_response(400, false, 'Pilih folder yang akan diunggah.');
}

$fileCount = count($files['name']);
if ($fileCount < 1 || $fileCount > 500 || count($paths) !== $fileCount) {
    folder_upload_response(422, false, 'Jumlah file folder harus antara 1 dan 500.');
}

$pdo = require __DIR__ . '/../app/config/database.php';
$successful = 0;
$failed = 0;

try {
    $bucketStatement = $pdo->prepare('SELECT id FROM buckets WHERE id = :id');
    $bucketStatement->execute(['id' => $bucketId]);
    if ($bucketStatement->fetchColumn() === false) {
        folder_upload_response(404, false, 'Bucket tidak ditemukan.');
    }

    $baseFolderParts = [];
    if ($baseFolderId !== null) {
        $baseFolderStatement = $pdo->prepare(
            'SELECT name FROM folders WHERE id = :id AND bucket_id = :bucket_id LIMIT 1'
        );
        $baseFolderStatement->execute(['id' => $baseFolderId, 'bucket_id' => $bucketId]);
        $baseFolderName = $baseFolderStatement->fetchColumn();
        if (!is_string($baseFolderName)) {
            folder_upload_response(404, false, 'Folder tujuan tidak ditemukan.');
        }
        $baseFolderParts = array_values(array_filter(explode('/', str_replace('\\', '/', $baseFolderName)), static fn(string $part): bool => $part !== '' ));
    }

    for ($index = 0; $index < $fileCount; $index++) {
        $upload = [
            'name' => $files['name'][$index] ?? null,
            'type' => $files['type'][$index] ?? null,
            'tmp_name' => $files['tmp_name'][$index] ?? null,
            'error' => $files['error'][$index] ?? UPLOAD_ERR_NO_FILE,
            'size' => $files['size'][$index] ?? 0,
        ];
        $relativePath = $paths[$index] ?? null;
        if (!is_string($relativePath)) {
            $failed++;
            continue;
        }

        $relativePath = str_replace('\\', '/', $relativePath);
        if (
            str_starts_with($relativePath, '/')
            || preg_match('/(^|\/)\.{1,2}(\/|$)/', $relativePath) === 1
            || preg_match('/[\x00-\x1F\x7F]/', $relativePath) === 1
        ) {
            $failed++;
            continue;
        }

        $parts = array_values(array_filter(explode('/', $relativePath), static fn(string $part): bool => $part !== '' ));
        if (count($parts) < 2) {
            $failed++;
            continue;
        }
        array_pop($parts);
        $parts = array_merge($baseFolderParts, $parts);
        foreach ($parts as $part) {
            if (
                trim($part) === ''
                || preg_match('/\A[^\x00-\x1F\x7F\/\\\\]{1,190}\z/u', trim($part)) !== 1
            ) {
                $failed++;
                continue 2;
            }
        }

        $validated = validate_uploaded_file($upload);
        if (isset($validated['error'])) {
            $failed++;
            continue;
        }

        $movedPath = null;
        try {
            $pdo->beginTransaction();

            $folderId = null;
            $folderPathParts = [];
            foreach ($parts as $part) {
                $folderPathParts[] = trim($part);
                $folderName = implode('/', $folderPathParts);
                if (strlen($folderName) > 190) {
                    throw new RuntimeException('Nama jalur folder terlalu panjang.');
                }

                $folderStatement = $pdo->prepare(
                    'SELECT id FROM folders WHERE bucket_id = :bucket_id AND name = :name LIMIT 1'
                );
                $folderStatement->execute([
                    'bucket_id' => $bucketId,
                    'name' => $folderName,
                ]);
                $existingFolderId = $folderStatement->fetchColumn();
                if ($existingFolderId !== false) {
                    $folderId = (int) $existingFolderId;
                    continue;
                }

                $insertFolder = $pdo->prepare(
                    'INSERT INTO folders (bucket_id, name) VALUES (:bucket_id, :name)'
                );
                $insertFolder->execute([
                    'bucket_id' => $bucketId,
                    'name' => $folderName,
                ]);
                $folderId = (int) $pdo->lastInsertId();
            }

            $targetDirectory = ensure_storage_directory($bucketId, $folderId);
            $storedFileName = bin2hex(random_bytes(16)) . '.' . $validated['extension'];
            $storedName = storage_relative_name($bucketId, $folderId, $storedFileName);
            $movedPath = $targetDirectory . DIRECTORY_SEPARATOR . $storedFileName;

            if (file_exists($movedPath) || !@copy($validated['temporary_path'], $movedPath)) {
                throw new RuntimeException('File fisik belum dapat disimpan.');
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
                'original_name' => $validated['original_name'],
                'stored_name' => $storedName,
                'mime_type' => $validated['mime_type'],
                'extension' => $validated['extension'],
                'size_bytes' => $validated['size_bytes'],
            ]);

            $pdo->commit();
            $successful++;
        } catch (PDOException | RuntimeException) {
            rollback_folder_upload($pdo);
            if ($movedPath !== null && is_file($movedPath)) {
                @unlink($movedPath);
            }
            $failed++;
        }
    }
} catch (Throwable) {
    error_log('Folder upload operation failed.');
    folder_upload_response(500, false, 'Unggah folder belum dapat diproses.');
}

folder_upload_response(200, true, 'Unggah folder selesai.', [
    'successful' => $successful,
    'failed' => $failed,
]);
