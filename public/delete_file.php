<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/includes/auth.php';
require_once __DIR__ . '/../app/includes/file_storage.php';

start_app_session();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    exit('Metode permintaan tidak diizinkan.');
}

$bucketId = parse_storage_id($_POST['bucket_id'] ?? null);
$fileId = parse_storage_id($_POST['file_id'] ?? null);
$folderValue = $_POST['folder_id'] ?? '';
$folderId = $folderValue === '' ? null : parse_storage_id($folderValue);
$redirectBucketId = $bucketId;
$redirectFolderId = $folderId;
$flashType = 'danger';
$flashMessage = 'Permintaan penghapusan tidak valid.';

if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
    $flashMessage = 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.';
} elseif (
    $bucketId !== null
    && $fileId !== null
    && ($folderValue === '' || $folderId !== null)
) {
    $pdo = require __DIR__ . '/../app/config/database.php';
    $quarantinePath = null;
    $filePath = null;

    try {
        $pdo->beginTransaction();

        $bucketStatement = $pdo->prepare('SELECT id FROM buckets WHERE id = :id FOR UPDATE');
        $bucketStatement->execute(['id' => $bucketId]);
        if ($bucketStatement->fetchColumn() === false) {
            $pdo->rollBack();
            $flashMessage = 'Bucket tidak ditemukan.';
        } else {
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
                    $pdo->rollBack();
                    $_SESSION['storage_flash'] = [
                        'type' => 'danger',
                        'message' => 'Folder tidak ditemukan di dalam bucket yang dipilih.',
                    ];
                    redirect_to_file_context($redirectBucketId, $redirectFolderId);
                }
            }

            $fileStatement = $pdo->prepare(
                'SELECT id, bucket_id, folder_id, stored_name
                 FROM files
                 WHERE id = :file_id AND bucket_id = :bucket_id
                 FOR UPDATE'
            );
            $fileStatement->execute([
                'file_id' => $fileId,
                'bucket_id' => $bucketId,
            ]);
            $file = $fileStatement->fetch();

            if (
                !is_array($file)
                || ($file['folder_id'] === null ? null : (int) $file['folder_id']) !== $folderId
            ) {
                $pdo->rollBack();
                $flashMessage = 'File tidak ditemukan di lokasi yang dipilih.';
            } else {
                $filePath = resolve_storage_file(
                    (string) $file['stored_name'],
                    $bucketId,
                    $folderId
                );
                if ($filePath === null || !is_file($filePath) || is_link($filePath)) {
                    $pdo->rollBack();
                    $flashMessage = 'File fisik tidak ditemukan. Metadata tetap disimpan agar dapat diperiksa.';
                } else {
                    $quarantinePath = dirname($filePath)
                        . DIRECTORY_SEPARATOR . '.pending-delete-' . bin2hex(random_bytes(16));
                    if (!@rename($filePath, $quarantinePath)) {
                        $pdo->rollBack();
                        $quarantinePath = null;
                        $flashMessage = 'File fisik belum dapat dihapus. Metadata tetap disimpan.';
                    } else {
                        $deleteStatement = $pdo->prepare(
                            'DELETE FROM files
                             WHERE id = :file_id AND bucket_id = :bucket_id
                               AND folder_id <=> :folder_id'
                        );
                        $deleteStatement->execute([
                            'file_id' => $fileId,
                            'bucket_id' => $bucketId,
                            'folder_id' => $folderId,
                        ]);
                        if ($deleteStatement->rowCount() !== 1) {
                            throw new RuntimeException('Metadata file berubah saat penghapusan.');
                        }

                        $pdo->commit();
                        if (!@unlink($quarantinePath)) {
                            error_log('Deleted file could not be removed from quarantine storage.');
                            $flashType = 'warning';
                            $flashMessage = 'Metadata file dihapus, tetapi berkas fisik sementara belum dapat dibersihkan.';
                        } else {
                            $flashType = 'success';
                            $flashMessage = 'File berhasil dihapus.';
                        }
                        $quarantinePath = null;
                    }
                }
            }
        }
    } catch (PDOException) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (
            $quarantinePath !== null
            && is_file($quarantinePath)
            && $filePath !== null
            && !file_exists($filePath)
            && !@rename($quarantinePath, $filePath)
        ) {
            error_log('File could not be restored after a database deletion failure.');
        }
        error_log('File deletion database operation failed.');
        $flashMessage = 'File belum dapat dihapus. Metadata tetap dipertahankan.';
    } catch (RuntimeException) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (
            $quarantinePath !== null
            && is_file($quarantinePath)
            && $filePath !== null
            && !file_exists($filePath)
            && !@rename($quarantinePath, $filePath)
        ) {
            error_log('File could not be restored after a deletion failure.');
        }
        error_log('File deletion operation failed.');
        $flashMessage = 'File belum dapat dihapus. Metadata tetap dipertahankan.';
    }
}

$_SESSION['storage_flash'] = [
    'type' => $flashType,
    'message' => $flashMessage,
];
redirect_to_file_context($redirectBucketId, $redirectFolderId);

function redirect_to_file_context(?int $bucketId, ?int $folderId): never
{
    $query = [];
    if ($bucketId !== null) {
        $query['bucket_id'] = $bucketId;
    }
    if ($folderId !== null) {
        $query['folder_id'] = $folderId;
    }

    $location = 'index.php';
    if ($query !== []) {
        $location .= '?' . http_build_query($query);
    }

    header('Location: ' . $location, true, 303);
    exit;
}
