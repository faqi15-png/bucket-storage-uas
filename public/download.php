<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/includes/auth.php';
require_once __DIR__ . '/../app/includes/file_storage.php';

start_app_session();

header('Cache-Control: no-store, private');

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit('Metode permintaan tidak diizinkan.');
}

$fileId = parse_storage_id($_GET['id'] ?? null);
if ($fileId === null) {
    http_response_code(404);
    exit('File tidak ditemukan.');
}

$pdo = require __DIR__ . '/../app/config/database.php';
try {
    $statement = $pdo->prepare(
        'SELECT id, bucket_id, folder_id, original_name, stored_name,
                mime_type, extension, size_bytes
         FROM files
         WHERE id = :id
         LIMIT 1'
    );
    $statement->execute(['id' => $fileId]);
    $file = $statement->fetch();
    if (is_array($file) && $file['folder_id'] !== null) {
        $folderStatement = $pdo->prepare(
            'SELECT id FROM folders
             WHERE id = :folder_id AND bucket_id = :bucket_id
             LIMIT 1'
        );
        $folderStatement->execute([
            'folder_id' => $file['folder_id'],
            'bucket_id' => $file['bucket_id'],
        ]);
        if ($folderStatement->fetchColumn() === false) {
            $file = false;
        }
    }
} catch (PDOException) {
    error_log('File download lookup failed.');
    http_response_code(500);
    exit('File belum dapat diunduh. Silakan coba lagi nanti.');
}

if (!is_array($file)) {
    http_response_code(404);
    exit('File tidak ditemukan.');
}

$bucketId = (int) $file['bucket_id'];
$folderId = $file['folder_id'] === null ? null : (int) $file['folder_id'];
$extension = strtolower((string) $file['extension']);
$mimeType = (string) $file['mime_type'];
$expectedMimeType = expected_file_mime($extension);
$filePath = resolve_storage_file((string) $file['stored_name'], $bucketId, $folderId);

if (
    $filePath === null
    || !is_file($filePath)
    || !is_readable($filePath)
    || $expectedMimeType === null
    || !file_mime_matches_extension($mimeType, $extension)
) {
    http_response_code(404);
    exit('File tidak tersedia di penyimpanan.');
}

$originalName = (string) $file['original_name'];
if (preg_match('//u', $originalName) !== 1 || preg_match('/[\r\n\x00]/', $originalName) === 1) {
    http_response_code(404);
    exit('File tidak tersedia di penyimpanan.');
}

$fallbackName = preg_replace('/[^A-Za-z0-9._-]/', '_', $originalName);
if (!is_string($fallbackName) || $fallbackName === '') {
    $fallbackName = 'unduhan.' . $extension;
}

$contentLength = @filesize($filePath);
if (!is_int($contentLength)) {
    http_response_code(404);
    exit('File tidak tersedia di penyimpanan.');
}

while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Content-Type: ' . $expectedMimeType);
header(
    'Content-Disposition: attachment; filename="' . $fallbackName
    . '"; filename*=UTF-8\'\'' . rawurlencode($originalName)
);
header('Content-Length: ' . $contentLength);
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
readfile($filePath);
exit;
