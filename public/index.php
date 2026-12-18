<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/includes/auth.php';
require_once __DIR__ . '/../app/includes/file_storage.php';
start_app_session();
header('Cache-Control: no-store, private');

function request_id(mixed $value): ?int
{
    if (!is_string($value) && !is_int($value)) {
        return null;
    }

    $validated = filter_var(
        $value,
        FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 4294967295]]
    );

    return $validated === false ? null : $validated;
}

function set_storage_flash(string $type, string $message): void
{
    $_SESSION['storage_flash'] = ['type' => $type, 'message' => $message];
}

function redirect_to_storage(?int $bucketId = null, ?int $folderId = null): never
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

function rollback_if_active(PDO $pdo): void
{
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

function is_duplicate_entry(PDOException $exception): bool
{
    return ($exception->errorInfo[1] ?? null) === 1062
        || $exception->getCode() === '23000';
}

$pdo = require __DIR__ . '/../app/config/database.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? null;
    $postedBucketId = request_id($_POST['bucket_id'] ?? null);
    $redirectBucketId = $postedBucketId;
    $redirectFolderId = null;

    if (!csrf_token_is_valid($_POST['csrf_token'] ?? null)) {
        set_storage_flash('danger', 'Permintaan tidak valid atau sesi telah berakhir. Silakan coba lagi.');
        redirect_to_storage($redirectBucketId);
    }

    if (!is_string($action)) {
        set_storage_flash('danger', 'Aksi tidak dikenali.');
        redirect_to_storage($redirectBucketId);
    }

    if ($action === 'create_bucket') {
        $name = $_POST['bucket_name'] ?? null;
        if (
            !is_string($name)
            || preg_match('/\A[a-z0-9](?:[a-z0-9-]{0,98}[a-z0-9])?\z/D', $name) !== 1
        ) {
            set_storage_flash(
                'danger',
                'Nama bucket wajib 1–100 karakter: gunakan huruf kecil, angka, dan tanda hubung; awal dan akhir harus berupa huruf atau angka.'
            );
            redirect_to_storage($redirectBucketId);
        }

        try {
            $statement = $pdo->prepare(
                'INSERT INTO buckets (name, is_required) VALUES (:name, 0)'
            );
            $statement->execute(['name' => $name]);
            $redirectBucketId = (int) $pdo->lastInsertId();
            set_storage_flash('success', 'Bucket berhasil dibuat.');
        } catch (PDOException $exception) {
            if (is_duplicate_entry($exception)) {
                set_storage_flash('danger', 'Nama bucket tersebut sudah digunakan.');
            } else {
                error_log('Bucket creation failed.');
                set_storage_flash('danger', 'Bucket belum dapat dibuat. Silakan coba lagi.');
            }
        }

        redirect_to_storage($redirectBucketId);
    }

    if ($action === 'create_folder') {
        $name = $_POST['folder_name'] ?? null;
        $parentFolderValue = $_POST['parent_folder_id'] ?? '';
        $parentFolderId = $parentFolderValue === '' ? null : request_id($parentFolderValue);
        if ($parentFolderValue !== '' && $parentFolderId === null) {
            set_storage_flash('danger', 'Folder induk tidak valid.');
            redirect_to_storage($postedBucketId);
        }
        if ($postedBucketId === null) {
            set_storage_flash('danger', 'Bucket yang dipilih tidak valid.');
            redirect_to_storage();
        }

        if (
            !is_string($name)
            || trim($name) === ''
            || preg_match('//u', $name) !== 1
            || preg_match('/\A[^\x00-\x1F\x7F\/\\\\]{1,190}\z/u', trim($name)) !== 1
        ) {
            set_storage_flash(
                'danger',
                'Nama folder wajib diisi, maksimal 190 karakter, dan tidak boleh memuat garis miring atau karakter kontrol.'
            );
            redirect_to_storage($postedBucketId);
        }
        $name = trim($name);

        try {
            $pdo->beginTransaction();
            $bucketStatement = $pdo->prepare('SELECT id FROM buckets WHERE id = :id FOR UPDATE');
            $bucketStatement->execute(['id' => $postedBucketId]);

            if ($bucketStatement->fetchColumn() === false) {
                rollback_if_active($pdo);
                set_storage_flash('danger', 'Bucket tidak ditemukan.');
                redirect_to_storage();
            }

            $fullName = $name;
            if ($parentFolderId !== null) {
                $parentStatement = $pdo->prepare(
                    'SELECT name FROM folders
                     WHERE id = :folder_id AND bucket_id = :bucket_id
                     FOR UPDATE'
                );
                $parentStatement->execute([
                    'folder_id' => $parentFolderId,
                    'bucket_id' => $postedBucketId,
                ]);
                $parentName = $parentStatement->fetchColumn();
                if (!is_string($parentName)) {
                    rollback_if_active($pdo);
                    set_storage_flash('danger', 'Folder induk tidak ditemukan.');
                    redirect_to_storage($postedBucketId);
                }
                $fullName = rtrim($parentName, '/') . '/' . $name;
                if (strlen($fullName) > 190) {
                    rollback_if_active($pdo);
                    set_storage_flash('danger', 'Nama jalur folder terlalu panjang.');
                    redirect_to_storage($postedBucketId, $parentFolderId);
                }
            }

            $statement = $pdo->prepare(
                'INSERT INTO folders (bucket_id, name) VALUES (:bucket_id, :name)'
            );
            $statement->execute([
                'bucket_id' => $postedBucketId,
                'name' => $fullName,
            ]);
            $pdo->commit();
            set_storage_flash('success', 'Folder berhasil dibuat.');
        } catch (PDOException $exception) {
            rollback_if_active($pdo);
            if (is_duplicate_entry($exception)) {
                set_storage_flash('danger', 'Nama folder tersebut sudah digunakan di bucket ini.');
            } else {
                error_log('Folder creation failed.');
                set_storage_flash('danger', 'Folder belum dapat dibuat. Silakan coba lagi.');
            }
        }

        redirect_to_storage($postedBucketId, $parentFolderId);
    }

    if ($action === 'delete_bucket') {
        if ($postedBucketId === null) {
            set_storage_flash('danger', 'Bucket yang dipilih tidak valid.');
            redirect_to_storage();
        }

        try {
            $pdo->beginTransaction();
            $bucketStatement = $pdo->prepare(
                'SELECT id, is_required FROM buckets WHERE id = :id FOR UPDATE'
            );
            $bucketStatement->execute(['id' => $postedBucketId]);
            $bucket = $bucketStatement->fetch();

            if (!is_array($bucket)) {
                rollback_if_active($pdo);
                set_storage_flash('danger', 'Bucket tidak ditemukan.');
                redirect_to_storage();
            }

            if ((int) $bucket['is_required'] === 1) {
                rollback_if_active($pdo);
                set_storage_flash('danger', 'Bucket wajib tidak dapat dihapus.');
                redirect_to_storage($postedBucketId);
            }

            $folderCountStatement = $pdo->prepare(
                'SELECT COUNT(*) FROM folders WHERE bucket_id = :bucket_id'
            );
            $folderCountStatement->execute(['bucket_id' => $postedBucketId]);
            $folderCount = (int) $folderCountStatement->fetchColumn();

            $fileCountStatement = $pdo->prepare(
                'SELECT COUNT(*) FROM files WHERE bucket_id = :bucket_id'
            );
            $fileCountStatement->execute(['bucket_id' => $postedBucketId]);
            $fileCount = (int) $fileCountStatement->fetchColumn();

            if ($folderCount > 0 || $fileCount > 0) {
                rollback_if_active($pdo);
                if ($folderCount > 0) {
                    set_storage_flash('danger', 'Hapus seluruh folder di bucket ini terlebih dahulu sebelum menghapus bucket.');
                } else {
                    set_storage_flash('danger', 'Bucket masih berisi file dan tidak dapat dihapus.');
                }
                redirect_to_storage($postedBucketId);
            }

            $deleteStatement = $pdo->prepare('DELETE FROM buckets WHERE id = :id');
            $deleteStatement->execute(['id' => $postedBucketId]);
            $pdo->commit();
            set_storage_flash('success', 'Bucket berhasil dihapus.');
        } catch (PDOException) {
            rollback_if_active($pdo);
            error_log('Bucket deletion failed.');
            set_storage_flash('danger', 'Bucket belum dapat dihapus. Periksa isi bucket lalu coba lagi.');
        }

        redirect_to_storage();
    }

    if ($action === 'delete_folder') {
        $postedFolderId = request_id($_POST['folder_id'] ?? null);
        if ($postedBucketId === null || $postedFolderId === null) {
            set_storage_flash('danger', 'Bucket atau folder yang dipilih tidak valid.');
            redirect_to_storage($postedBucketId);
        }

        $quarantinedFiles = [];
        try {
            $pdo->beginTransaction();
            $bucketStatement = $pdo->prepare('SELECT id FROM buckets WHERE id = :id FOR UPDATE');
            $bucketStatement->execute(['id' => $postedBucketId]);
            if ($bucketStatement->fetchColumn() === false) {
                rollback_if_active($pdo);
                set_storage_flash('danger', 'Bucket tidak ditemukan.');
                redirect_to_storage();
            }

            $folderStatement = $pdo->prepare(
                'SELECT id, name FROM folders
                 WHERE id = :folder_id AND bucket_id = :bucket_id
                 FOR UPDATE'
            );
            $folderStatement->execute([
                'folder_id' => $postedFolderId,
                'bucket_id' => $postedBucketId,
            ]);
            $folderToDelete = $folderStatement->fetch();
            if (!is_array($folderToDelete)) {
                rollback_if_active($pdo);
                set_storage_flash('danger', 'Folder tidak ditemukan di bucket yang dipilih.');
                redirect_to_storage($postedBucketId);
            }

            $folderRowsStatement = $pdo->prepare(
                'SELECT id, name FROM folders WHERE bucket_id = :bucket_id'
            );
            $folderRowsStatement->execute(['bucket_id' => $postedBucketId]);
            $folderRows = $folderRowsStatement->fetchAll();

            $folderName = rtrim((string) $folderToDelete['name'], '/');
            $folderPrefix = $folderName . '/';
            $folderIds = [];
            foreach ($folderRows as $folderRow) {
                $rowName = rtrim((string) $folderRow['name'], '/');
                if ((int) $folderRow['id'] === $postedFolderId || $rowName === $folderName || str_starts_with($rowName, $folderPrefix)) {
                    $folderIds[] = (int) $folderRow['id'];
                }
            }

            $placeholders = implode(',', array_fill(0, count($folderIds), '?'));
            $filesStatement = $pdo->prepare(
                'SELECT id, stored_name, folder_id FROM files
                 WHERE bucket_id = ? AND folder_id IN (' . $placeholders . ')'
            );
            $filesStatement->execute(array_merge([$postedBucketId], $folderIds));
            $filesToDelete = $filesStatement->fetchAll();

            foreach ($filesToDelete as $fileToDelete) {
                $fileFolderId = (int) $fileToDelete['folder_id'];
                $filePath = resolve_storage_file(
                    (string) $fileToDelete['stored_name'],
                    $postedBucketId,
                    $fileFolderId
                );
                if ($filePath !== null && is_file($filePath)) {
                    if (is_link($filePath)) {
                        throw new RuntimeException('File fisik folder tidak aman.');
                    }
                    $quarantinePath = dirname($filePath)
                        . DIRECTORY_SEPARATOR . '.pending-delete-' . bin2hex(random_bytes(16));
                    if (!@rename($filePath, $quarantinePath)) {
                        throw new RuntimeException('File fisik folder belum dapat dipindahkan.');
                    }
                    $quarantinedFiles[] = [
                        'original' => $filePath,
                        'quarantine' => $quarantinePath,
                    ];
                }
            }

            $deleteFilesStatement = $pdo->prepare(
                'DELETE FROM files WHERE bucket_id = ? AND folder_id IN (' . $placeholders . ')'
            );
            $deleteFilesStatement->execute(array_merge([$postedBucketId], $folderIds));

            $folderPlaceholders = implode(',', array_fill(0, count($folderIds), '?'));
            $deleteFoldersStatement = $pdo->prepare(
                'DELETE FROM folders WHERE bucket_id = ? AND id IN (' . $folderPlaceholders . ')'
            );
            $deleteFoldersStatement->execute(array_merge([$postedBucketId], $folderIds));
            $pdo->commit();
            foreach ($quarantinedFiles as $quarantinedFile) {
                if (!@unlink($quarantinedFile['quarantine'])) {
                    error_log('Quarantined folder file could not be removed.');
                }
            }
            set_storage_flash('success', 'Folder beserta seluruh isi berhasil dihapus.');
        } catch (PDOException | RuntimeException) {
            rollback_if_active($pdo);
            foreach ($quarantinedFiles as $quarantinedFile) {
                if (is_file($quarantinedFile['quarantine']) && !file_exists($quarantinedFile['original'])) {
                    @rename($quarantinedFile['quarantine'], $quarantinedFile['original']);
                }
            }
            error_log('Folder deletion failed.');
            set_storage_flash('danger', 'Folder beserta isinya belum dapat dihapus. Silakan coba lagi.');
        }

        redirect_to_storage($postedBucketId);
    }

    set_storage_flash('danger', 'Aksi tidak dikenali.');
    redirect_to_storage($redirectBucketId);
}

$flash = $_SESSION['storage_flash'] ?? null;
unset($_SESSION['storage_flash']);
if (!is_array($flash) || !isset($flash['type'], $flash['message'])) {
    $flash = null;
}

$pageError = null;
try {
    $bucketStatement = $pdo->prepare(
        'SELECT buckets.id, buckets.name, buckets.is_required,
                COUNT(files.id) AS file_count,
                (SELECT COUNT(*) FROM folders WHERE folders.bucket_id = buckets.id) AS folder_count
         FROM buckets
         LEFT JOIN files ON files.bucket_id = buckets.id
         GROUP BY buckets.id, buckets.name, buckets.is_required
         ORDER BY buckets.is_required DESC, buckets.id ASC'
    );
    $bucketStatement->execute();
    $buckets = $bucketStatement->fetchAll();

    foreach ($buckets as &$bucket) {
        $bucket['id'] = (int) $bucket['id'];
        $bucket['is_required'] = (int) $bucket['is_required'];
        $bucket['file_count'] = (int) $bucket['file_count'];
        $bucket['folder_count'] = (int) $bucket['folder_count'];
    }
    unset($bucket);
} catch (PDOException) {
    error_log('Admin dashboard bucket query failed.');
    http_response_code(500);
    exit('Data bucket belum dapat dimuat. Silakan coba lagi nanti.');
}

$requestedBucketId = null;
if (array_key_exists('bucket_id', $_GET)) {
    $requestedBucketId = request_id($_GET['bucket_id']);
    if ($requestedBucketId === null) {
        $pageError = 'Pilihan bucket tidak valid.';
    }
}

$searchTerm = '';
if (array_key_exists('q', $_GET)) {
    $queryValue = $_GET['q'];
    if (
        !is_string($queryValue)
        || strlen($queryValue) > 1020
        || preg_match('//u', $queryValue) !== 1
        || preg_match('/[\x00-\x1F\x7F]/', $queryValue) === 1
    ) {
        $pageError = 'Kata pencarian tidak valid.';
    } else {
        $searchTerm = trim($queryValue);
    }
}

$activeBucket = null;
foreach ($buckets as $bucket) {
    if ($requestedBucketId !== null && $bucket['id'] === $requestedBucketId) {
        $activeBucket = $bucket;
        break;
    }
}

if ($requestedBucketId !== null && $activeBucket === null && $pageError === null) {
    $pageError = 'Bucket tidak ditemukan.';
}
if ($activeBucket === null) {
    $activeBucket = $buckets[0] ?? null;
}

$foldersAll = [];
$activeFolder = null;
if ($activeBucket !== null) {
    try {
        $folderListStatement = $pdo->prepare(
            'SELECT folders.id, folders.name, COUNT(files.id) AS file_count
             FROM folders
             LEFT JOIN files
               ON files.folder_id = folders.id
             WHERE folders.bucket_id = :bucket_id
             GROUP BY folders.id, folders.name
             ORDER BY folders.name ASC, folders.id ASC'
        );
        $folderListStatement->execute(['bucket_id' => $activeBucket['id']]);
        $foldersAll = $folderListStatement->fetchAll();
        foreach ($foldersAll as &$folder) {
            $folder['id'] = (int) $folder['id'];
            $folder['file_count'] = (int) $folder['file_count'];
        }
        unset($folder);
    } catch (PDOException) {
        error_log('Admin dashboard folder query failed.');
        http_response_code(500);
        exit('Data folder belum dapat dimuat. Silakan coba lagi nanti.');
    }
}

if (array_key_exists('folder_id', $_GET)) {
    $requestedFolderId = request_id($_GET['folder_id']);
    if ($requestedFolderId === null) {
        $pageError = 'Pilihan folder tidak valid.';
    } elseif ($activeBucket === null) {
        $pageError = 'Pilih bucket yang valid sebelum membuka folder.';
    } else {
        foreach ($foldersAll as $folder) {
            if ($folder['id'] === $requestedFolderId) {
                $activeFolder = $folder;
                break;
            }
        }
        if ($activeFolder === null) {
            $pageError = 'Folder tidak ditemukan di bucket yang dipilih.';
        }
    }
}

$folders = [];
foreach ($foldersAll as $folder) {
    $folderName = (string) $folder['name'];
    $folder['has_children'] = false;
    foreach ($foldersAll as $possibleChild) {
        if (str_starts_with((string) $possibleChild['name'], rtrim($folderName, '/') . '/')) {
            $folder['has_children'] = true;
            break;
        }
    }
    if ($activeFolder !== null && $activeFolder['id'] === $folder['id']) {
        $activeFolder = $folder;
    }
    if ($activeFolder === null) {
        if (!str_contains($folderName, '/')) {
            $folders[] = $folder;
        }
    } else {
        $parentPrefix = rtrim((string) $activeFolder['name'], '/') . '/';
        if (str_starts_with($folderName, $parentPrefix)) {
            $remainingName = substr($folderName, strlen($parentPrefix));
            if ($remainingName !== '' && !str_contains($remainingName, '/')) {
                $folders[] = $folder;
            }
        }
    }
}

$isSearching = $searchTerm !== '' && $pageError === null;
$searchResults = [];
$files = [];
if ($isSearching) {
    try {
        $searchSql = "
            SELECT files.id, files.bucket_id, files.folder_id, files.original_name,
                    files.extension, files.mime_type, files.size_bytes, files.uploaded_at,
                    buckets.name AS bucket_name, folders.name AS folder_name
             FROM files
             INNER JOIN buckets ON buckets.id = files.bucket_id
             LEFT JOIN folders
               ON folders.id = files.folder_id AND folders.bucket_id = files.bucket_id
             WHERE files.original_name LIKE :search_pattern ESCAPE '!'";
        $searchParameters = [
            'search_pattern' => '%' . strtr($searchTerm, [
                '!' => '!!',
                '%' => '!%',
                '_' => '!_',
            ]) . '%',
        ];

        if ($requestedBucketId !== null) {
            $searchSql .= ' AND files.bucket_id = :bucket_id';
            $searchParameters['bucket_id'] = $requestedBucketId;
        }

        $searchSql .= ' ORDER BY files.uploaded_at DESC, files.id DESC';
        $searchStatement = $pdo->prepare($searchSql);
        $searchStatement->execute($searchParameters);
        $searchResults = $searchStatement->fetchAll();
        foreach ($searchResults as &$file) {
            $file['id'] = (int) $file['id'];
            $file['bucket_id'] = (int) $file['bucket_id'];
            $file['folder_id'] = $file['folder_id'] === null ? null : (int) $file['folder_id'];
            $file['size_bytes'] = (int) $file['size_bytes'];
            $file['extension'] = strtoupper((string) $file['extension']);
        }
        unset($file);
    } catch (PDOException) {
        error_log('Admin dashboard file search query failed.');
        http_response_code(500);
        exit('Pencarian file belum dapat dilakukan. Silakan coba lagi nanti.');
    }
} elseif ($activeBucket !== null) {
    try {
        if ($activeFolder !== null) {
            $fileListStatement = $pdo->prepare(
                'SELECT id, original_name, extension, mime_type, size_bytes, uploaded_at
                 FROM files
                 WHERE bucket_id = :bucket_id AND folder_id = :folder_id
                 ORDER BY uploaded_at DESC, id DESC'
            );
            $fileListStatement->execute([
                'bucket_id' => $activeBucket['id'],
                'folder_id' => $activeFolder['id'],
            ]);
        } else {
            $fileListStatement = $pdo->prepare(
                'SELECT id, original_name, extension, mime_type, size_bytes, uploaded_at
                 FROM files
                 WHERE bucket_id = :bucket_id AND folder_id IS NULL
                 ORDER BY uploaded_at DESC, id DESC'
            );
            $fileListStatement->execute(['bucket_id' => $activeBucket['id']]);
        }
        $files = $fileListStatement->fetchAll();
        foreach ($files as &$file) {
            $file['id'] = (int) $file['id'];
            $file['size_bytes'] = (int) $file['size_bytes'];
            $file['extension'] = strtoupper((string) $file['extension']);
        }
        unset($file);
    } catch (PDOException) {
        error_log('Admin dashboard file list query failed.');
        http_response_code(500);
        exit('Daftar file belum dapat dimuat. Silakan coba lagi nanti.');
    }
}

$displayFiles = $isSearching ? $searchResults : $files;
$hasStorageItems = $activeFolder !== null
    ? $files !== []
    : ($folders !== [] || $files !== []);
$totalFileCount = array_sum(array_column($buckets, 'file_count'));
$totalBucketCount = count($buckets);
$csrfToken = csrf_token();
$deleteBucketBlocked = $activeBucket !== null
    && ($activeBucket['is_required'] === 1 || $activeBucket['folder_count'] > 0 || $activeBucket['file_count'] > 0);
$deleteBucketTitle = $activeBucket === null
    ? 'Tidak ada bucket yang dipilih'
    : ($activeBucket['is_required'] === 1
        ? 'Bucket wajib tidak dapat dihapus'
        : (($activeBucket['folder_count'] > 0 || $activeBucket['file_count'] > 0)
            ? 'Hapus seluruh folder dan pastikan tidak ada file terlebih dahulu'
            : 'Hapus bucket ini'));
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f5f8f7">
    <title>Bucket Storage | Penyimpanan Publik</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="assets/css/app.css" rel="stylesheet">
</head>
<body class="admin-page">
    <div class="storage-app">
        <aside class="storage-sidebar" aria-label="Navigasi penyimpanan">
            <a class="brand-lockup sidebar-brand" href="index.php">
                <span class="brand-symbol" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none">
                        <path d="M4 8.5 12 4l8 4.5-8 4.5L4 8.5Z" />
                        <path d="M4 12.5 12 17l8-4.5M4 16.5 12 21l8-4.5" />
                    </svg>
                </span>
                <span>Bucket<span class="brand-light">Storage</span></span>
            </a>

            <div class="sidebar-section-heading">
                <span>BUCKET ANDA</span>
                <span class="bucket-total"><?= number_format($totalBucketCount) ?></span>
            </div>

            <button type="button" class="btn btn-primary create-bucket-button" data-bs-toggle="modal" data-bs-target="#createBucketModal">
                <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
                Buat bucket
            </button>

            <nav class="bucket-list" aria-label="Daftar bucket">
                <?php foreach ($buckets as $bucket): ?>
                    <a
                        class="bucket-link<?= $activeBucket !== null
                            && $activeBucket['id'] === $bucket['id']
                            && (!$isSearching || $requestedBucketId !== null)
                            ? ' is-active'
                            : '' ?>"
                        href="index.php?bucket_id=<?= $bucket['id'] ?>"
                        <?= $activeBucket !== null
                            && $activeBucket['id'] === $bucket['id']
                            && (!$isSearching || $requestedBucketId !== null)
                            ? 'aria-current="page"'
                            : '' ?>
                    >
                        <span class="bucket-link-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none"><path d="M4 7.5h16v12H4zM4 7.5l2-3h12l2 3M8 11h8" /></svg>
                        </span>
                        <span class="bucket-link-name"><?= escape_html((string) $bucket['name']) ?></span>
                        <span class="bucket-file-count"><?= number_format($bucket['file_count']) ?></span>
                    </a>
                <?php endforeach; ?>

                <?php if ($buckets === []): ?>
                    <p class="sidebar-empty">Belum ada bucket.</p>
                <?php endif; ?>
            </nav>

            <div class="sidebar-bottom">
                <div class="storage-summary">
                    <span class="summary-label">Total file tersimpan</span>
                    <strong><?= number_format($totalFileCount) ?> <span>file</span></strong>
                    <span class="summary-caption">di <?= number_format($totalBucketCount) ?> bucket</span>
                </div>

            </div>
        </aside>

        <main class="storage-main">
            <header class="topbar">
                <div class="breadcrumb-line">
                    <a class="breadcrumb-muted" href="index.php">Penyimpanan</a>
                    <?php if ($isSearching && $requestedBucketId !== null && $activeBucket !== null): ?>
                        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m9 18 6-6-6-6" /></svg>
                        <a href="index.php?bucket_id=<?= $activeBucket['id'] ?>"><?= escape_html((string) $activeBucket['name']) ?></a>
                    <?php elseif (!$isSearching && $activeBucket !== null): ?>
                        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m9 18 6-6-6-6" /></svg>
                        <a href="index.php?bucket_id=<?= $activeBucket['id'] ?>"><?= escape_html((string) $activeBucket['name']) ?></a>
                    <?php endif; ?>
                    <?php if ($isSearching): ?>
                        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m9 18 6-6-6-6" /></svg>
                        <span>Hasil pencarian</span>
                    <?php elseif ($activeFolder !== null): ?>
                        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m9 18 6-6-6-6" /></svg>
                        <span><?= escape_html((string) $activeFolder['name']) ?></span>
                    <?php endif; ?>
                </div>
            </header>

            <div class="storage-content">
                <?php if ($flash !== null): ?>
                    <div class="alert alert-<?= escape_html((string) $flash['type']) ?> storage-alert" role="status">
                        <?= escape_html((string) $flash['message']) ?>
                    </div>
                <?php endif; ?>
                <?php if ($pageError !== null): ?>
                    <div class="alert alert-warning storage-alert" role="alert"><?= escape_html($pageError) ?></div>
                <?php endif; ?>

                <section class="bucket-heading">
                    <div>
                        <p class="eyebrow">RUANG PENYIMPANAN</p>
                        <h1><?= $isSearching
                            ? 'Hasil pencarian'
                            : ($activeFolder !== null
                                ? escape_html((string) $activeFolder['name'])
                                : ($activeBucket !== null ? escape_html((string) $activeBucket['name']) : 'Semua bucket')) ?></h1>
                        <p class="bucket-description">
                            <?php if ($isSearching): ?>
                                Hasil untuk “<?= escape_html($searchTerm) ?>” di
                                <?= $requestedBucketId !== null && $activeBucket !== null
                                    ? escape_html((string) $activeBucket['name'])
                                    : 'seluruh bucket' ?>.
                            <?php elseif ($activeFolder !== null): ?>
                                Folder di <?= escape_html((string) $activeBucket['name']) ?> · <?= number_format($activeFolder['file_count']) ?> file
                            <?php elseif ($activeBucket !== null): ?>
                                <?= number_format($activeBucket['file_count']) ?> file · <?= number_format($activeBucket['folder_count']) ?> folder
                            <?php else: ?>
                                Buat bucket pertama untuk memulai penyimpanan.
                            <?php endif; ?>
                        </p>
                    </div>
                    <span class="bucket-heading-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none"><path d="M4 7.5h16v12H4zM4 7.5l2-3h12l2 3M8 11h8" /></svg>
                    </span>
                </section>

                <section class="storage-stats" aria-label="Ringkasan penyimpanan">
                    <article class="storage-stat-card">
                        <span class="stat-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none"><path d="M4 7.5h16v12H4zM4 7.5l2-3h12l2 3" /></svg>
                        </span>
                        <span class="stat-copy"><small>Total bucket</small><strong><?= number_format($totalBucketCount) ?></strong></span>
                    </article>
                    <article class="storage-stat-card">
                        <span class="stat-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none"><path d="M3.5 7.5h7l2 2h8v9h-17z" /></svg>
                        </span>
                        <span class="stat-copy">
                            <small><?= $isSearching ? 'Cakupan pencarian' : 'Folder di bucket ini' ?></small>
                            <strong><?= $isSearching
                                ? ($requestedBucketId !== null ? '1 bucket' : 'Semua')
                                : number_format($activeBucket['folder_count'] ?? 0) ?></strong>
                        </span>
                    </article>
                    <article class="storage-stat-card">
                        <span class="stat-icon" aria-hidden="true">
                            <svg viewBox="0 0 24 24" fill="none"><path d="M6 3.5h8l4 4V20a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V4.5a1 1 0 0 1 1-1Z" /><path d="M14 3.5v5h5" /></svg>
                        </span>
                        <span class="stat-copy">
                            <small><?= $isSearching ? 'Hasil ditemukan' : 'File di bucket ini' ?></small>
                            <strong><?= number_format($isSearching ? count($searchResults) : ($activeBucket['file_count'] ?? 0)) ?></strong>
                        </span>
                    </article>
                </section>

                <section class="storage-toolbar" aria-label="Aksi bucket">
                    <form class="search-control" method="get" action="index.php" role="search">
                        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="10.8" cy="10.8" r="6.8" /><path d="m16 16 4 4" /></svg>
                        <?php if ($requestedBucketId !== null): ?>
                            <input type="hidden" name="bucket_id" value="<?= $requestedBucketId ?>">
                        <?php endif; ?>
                        <input
                            type="search"
                            name="q"
                            value="<?= escape_html($searchTerm) ?>"
                            maxlength="1020"
                            placeholder="Cari nama file..."
                            aria-label="Cari nama file"
                        >
                    </form>

                    <div class="toolbar-actions">
                        <button type="button" class="btn btn-outline-primary action-button" id="folderUploadButton">
                            <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M3.5 7.5h7l2 2h8v9h-17zM12 11v5M9.5 13.5h5" /></svg>
                            Unggah Folder
                        </button>
                        <input
                            type="file"
                            id="folderUploadInput"
                            class="visually-hidden"
                            accept=".pdf,.docx,.xlsx,.jpg,.jpeg"
                            webkitdirectory
                            directory
                            data-csrf-token="<?= escape_html($csrfToken) ?>"
                        >
                        <?php if ($activeFolder !== null): ?>
                            <a class="btn btn-outline-secondary action-button" href="index.php?bucket_id=<?= $activeBucket['id'] ?>">
                                <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m14 18-6-6 6-6M8 12h12" /></svg>
                                Kembali ke folder
                            </a>
                            <button type="button" class="btn btn-outline-secondary action-button" data-bs-toggle="modal" data-bs-target="#createFolderModal">
                                <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M3 7a2 2 0 0 1 2-2h5l2 2h7a2 2 0 0 1 2 2v10H3zM12 11v5M9.5 13.5h5" /></svg>
                                Subfolder baru
                            </button>
                            <button type="button" class="btn btn-primary action-button" id="uploadButton">
                                <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 16V4m0 0L7 9m5-5 5 5M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3" /></svg>
                                Unggah file
                            </button>
                            <form method="post" class="confirm-action" data-confirm="Hapus folder <?= escape_html((string) $activeFolder['name']) ?> beserta seluruh isi dan subfoldernya?">
                                <input type="hidden" name="csrf_token" value="<?= escape_html($csrfToken) ?>">
                                <input type="hidden" name="action" value="delete_folder">
                                <input type="hidden" name="bucket_id" value="<?= $activeBucket['id'] ?>">
                                <input type="hidden" name="folder_id" value="<?= $activeFolder['id'] ?>">
                                <button type="submit" class="btn btn-outline-danger action-button">
                                    <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7h16M10 11v6m4-6v6M6 7l1 14h10l1-14M9 7V4h6v3" /></svg>
                                    Hapus folder
                                </button>
                            </form>
                        <?php else: ?>
                            <button
                                type="button"
                                class="btn btn-outline-secondary action-button"
                                data-bs-toggle="modal"
                                data-bs-target="#createFolderModal"
                                <?= $activeBucket === null ? 'disabled title="Buat bucket terlebih dahulu"' : '' ?>
                            >
                                <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M3 7a2 2 0 0 1 2-2h5l2 2h7a2 2 0 0 1 2 2v10H3zM12 11v5M9.5 13.5h5" /></svg>
                                Folder baru
                            </button>
                            <button
                                type="button"
                                class="btn btn-primary action-button"
                                id="uploadButton"
                                <?= $activeBucket === null ? 'disabled title="Buat bucket terlebih dahulu"' : '' ?>
                            >
                                <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 16V4m0 0L7 9m5-5 5 5M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3" /></svg>
                                Unggah file
                            </button>
                            <?php if ($activeBucket !== null && !$deleteBucketBlocked): ?>
                                <form method="post" class="confirm-action" data-confirm="Hapus bucket ini? Bucket yang memiliki folder atau file tidak dapat dihapus.">
                                    <input type="hidden" name="csrf_token" value="<?= escape_html($csrfToken) ?>">
                                    <input type="hidden" name="action" value="delete_bucket">
                                    <input type="hidden" name="bucket_id" value="<?= $activeBucket['id'] ?>">
                                    <button type="submit" class="btn btn-outline-danger action-button">
                                        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7h16M10 11v6m4-6v6M6 7l1 14h10l1-14M9 7V4h6v3" /></svg>
                                        Hapus bucket
                                    </button>
                                </form>
                            <?php else: ?>
                                <button type="button" class="btn btn-outline-danger action-button" disabled title="<?= escape_html($deleteBucketTitle) ?>">
                                    <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7h16M10 11v6m4-6v6M6 7l1 14h10l1-14M9 7V4h6v3" /></svg>
                                    Hapus bucket
                                </button>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>
                </section>

                <section
                    class="drop-area upload-drop-area"
                    id="uploadDropArea"
                    aria-label="Area unggah file"
                    aria-disabled="<?= $activeBucket === null ? 'true' : 'false' ?>"
                    tabindex="<?= $activeBucket === null ? '-1' : '0' ?>"
                    data-bucket-id="<?= $activeBucket['id'] ?? '' ?>"
                    data-folder-id="<?= $activeFolder['id'] ?? '' ?>"
                    data-csrf-token="<?= escape_html($csrfToken) ?>"
                >
                    <span class="drop-icon" aria-hidden="true">
                        <svg viewBox="0 0 24 24" fill="none"><path d="M12 16V4m0 0L7 9m5-5 5 5M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3" /></svg>
                    </span>
                    <p>Tarik file ke sini untuk mengunggah</p>
                    <span>PDF, DOCX, XLSX, JPG, atau JPEG · Maksimal 10 MB per file</span>
                    <button type="button" class="drop-select-button" id="chooseFilesButton" <?= $activeBucket === null ? 'disabled' : '' ?>>
                        Pilih file dari perangkat
                    </button>
                </section>

                <div id="folderUploadNotice" class="alert upload-notice" role="status" aria-live="polite" hidden></div>
                <section id="folderUploadQueue" class="upload-queue" aria-label="Folder yang dipilih" hidden>
                    <div class="upload-queue-heading">
                        <div>
                            <strong>File dalam folder siap diunggah</strong>
                            <span id="folderUploadCount"></span>
                        </div>
                        <span id="folderUploadStatus" role="status" aria-live="polite"></span>
                    </div>
                    <ol id="folderSelectedFiles" class="selected-file-list"></ol>
                    <div class="upload-queue-actions">
                        <button type="button" class="btn btn-outline-secondary modal-action" id="clearFolderUpload">Batalkan pilihan</button>
                        <button type="button" class="btn btn-primary modal-action" id="startFolderUpload">Unggah folder</button>
                    </div>
                </section>

                <input
                    type="file"
                    id="fileInput"
                    class="visually-hidden"
                    accept=".pdf,.docx,.xlsx,.jpg,.jpeg"
                    multiple
                    <?= $activeBucket === null ? 'disabled' : '' ?>
                >
                <div id="uploadNotice" class="alert upload-notice" role="status" aria-live="polite" hidden></div>
                <section id="uploadQueue" class="upload-queue" aria-label="File yang dipilih" hidden>
                    <div class="upload-queue-heading">
                        <div>
                            <strong>File siap diunggah</strong>
                            <span id="uploadQueueCount"></span>
                        </div>
                        <span id="uploadStatus" role="status" aria-live="polite"></span>
                    </div>
                    <ol id="selectedFiles" class="selected-file-list"></ol>
                    <div class="upload-progress-track" id="uploadProgressTrack" hidden>
                        <div id="uploadProgressBar" class="upload-progress-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0"></div>
                    </div>
                    <div class="upload-queue-actions">
                        <button type="button" class="btn btn-outline-secondary modal-action" id="clearUploadQueue">Batalkan pilihan</button>
                        <button type="button" class="btn btn-primary modal-action" id="startUpload">Unggah file</button>
                    </div>
                </section>

                <section class="bucket-content-panel<?= $isSearching || $hasStorageItems ? ' has-listing' : '' ?>" aria-live="polite">
                    <?php if ($isSearching || ($activeBucket !== null && $hasStorageItems)): ?>
                        <div class="storage-listing">
                            <?php if (!$isSearching): ?>
                                <section class="listing-section" aria-labelledby="folder-list-title">
                                    <div class="listing-section-heading">
                                        <h2 id="folder-list-title">Folder</h2>
                                        <span><?= number_format(count($folders)) ?> folder</span>
                                    </div>
                                    <?php if ($folders === []): ?>
                                        <p class="listing-empty">Belum ada folder di bucket ini.</p>
                                    <?php else: ?>
                                        <div class="folder-grid">
                                            <?php foreach ($folders as $folder): ?>
                                                <?php
                                                $folderDisplayName = (string) $folder['name'];
                                                if ($activeFolder !== null) {
                                                    $folderDisplayPrefix = rtrim((string) $activeFolder['name'], '/') . '/';
                                                    if (str_starts_with($folderDisplayName, $folderDisplayPrefix)) {
                                                        $folderDisplayName = substr($folderDisplayName, strlen($folderDisplayPrefix));
                                                    }
                                                }
                                                ?>
                                                <article class="folder-card">
                                                    <a class="folder-card-main" href="index.php?bucket_id=<?= $activeBucket['id'] ?>&amp;folder_id=<?= $folder['id'] ?>">
                                                        <span class="folder-card-icon" aria-hidden="true">
                                                            <svg viewBox="0 0 24 24" fill="none"><path d="M3.5 7.5h7l2 2h8v9h-17z" /><path d="M3.5 9.5h17" /></svg>
                                                        </span>
                                                        <span class="folder-card-copy">
                                                            <strong><?= escape_html($folderDisplayName) ?></strong>
                                                            <small><?= number_format($folder['file_count']) ?> file</small>
                                                        </span>
                                                        <svg class="folder-open-icon" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="m9 18 6-6-6-6" /></svg>
                                                    </a>
                                                    <div class="folder-card-footer">
                                                        <span>Folder</span>
                                                        <form method="post" class="confirm-action" data-confirm="Hapus folder <?= escape_html($folderDisplayName) ?> beserta seluruh isi dan subfoldernya?">
                                                            <input type="hidden" name="csrf_token" value="<?= escape_html($csrfToken) ?>">
                                                            <input type="hidden" name="action" value="delete_folder">
                                                            <input type="hidden" name="bucket_id" value="<?= $activeBucket['id'] ?>">
                                                            <input type="hidden" name="folder_id" value="<?= $folder['id'] ?>">
                                                            <button type="submit" class="folder-delete-button" aria-label="Hapus folder <?= escape_html($folderDisplayName) ?>" title="Hapus folder beserta isinya">
                                                                <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7h16M10 11v6m4-6v6M6 7l1 14h10l1-14M9 7V4h6v3" /></svg>
                                                            </button>
                                                        </form>
                                                    </div>
                                                </article>
                                            <?php endforeach; ?>
                                        </div>
                                    <?php endif; ?>
                                </section>
                            <?php endif; ?>

                            <section class="listing-section" aria-labelledby="file-list-title">
                                <div class="listing-section-heading">
                                    <h2 id="file-list-title"><?= $isSearching ? 'Hasil pencarian' : 'File' ?></h2>
                                    <span><?= number_format(count($displayFiles)) ?> file</span>
                                </div>
                                <?php if ($displayFiles === []): ?>
                                    <p class="listing-empty"><?= $isSearching
                                        ? 'File tidak ditemukan.'
                                        : ($activeFolder === null ? 'Belum ada file di root bucket ini.' : 'Folder ini belum memiliki file.') ?></p>
                                <?php else: ?>
                                    <div class="file-list">
                                        <?php foreach ($displayFiles as $file): ?>
                                            <?php
                                            $fileExtension = strtolower((string) $file['extension']);
                                            $fileIconClass = $fileExtension === 'pdf'
                                                ? 'file-type-pdf'
                                                : (in_array($fileExtension, ['jpg', 'jpeg'], true) ? 'file-type-image' : 'file-type-office');
                                            $fileBucketId = $isSearching ? $file['bucket_id'] : $activeBucket['id'];
                                            $fileFolderId = $isSearching ? $file['folder_id'] : ($activeFolder['id'] ?? null);
                                            ?>
                                            <article class="file-card">
                                                <span class="file-type-icon <?= $fileIconClass ?>" aria-hidden="true">
                                                    <?php if (in_array($fileExtension, ['jpg', 'jpeg'], true)): ?>
                                                        <svg viewBox="0 0 24 24" fill="none"><rect x="3.5" y="4.5" width="17" height="15" rx="2" /><circle cx="9" cy="10" r="1.5" /><path d="m5 17 5-5 3 3 2-2 4 4" /></svg>
                                                    <?php else: ?>
                                                        <svg viewBox="0 0 24 24" fill="none"><path d="M6 3.5h8l4 4V20a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V4.5a1 1 0 0 1 1-1Z" /><path d="M14 3.5v5h5M8 13h8M8 16h8" /></svg>
                                                    <?php endif; ?>
                                                    <small><?= escape_html(strtoupper($fileExtension)) ?></small>
                                                </span>
                                                <span class="file-card-copy">
                                                    <strong title="<?= escape_html((string) $file['original_name']) ?>"><?= escape_html((string) $file['original_name']) ?></strong>
                                                    <small><?= escape_html(strtoupper($fileExtension)) ?> · <?= escape_html(format_file_size($file['size_bytes'])) ?> · <?= escape_html(date('d/m/Y H:i', strtotime((string) $file['uploaded_at']))) ?></small>
                                                    <?php if ($isSearching): ?>
                                                        <small class="file-card-location">
                                                            <?= escape_html((string) $file['bucket_name']) ?>
                                                            · <?= $file['folder_name'] !== null
                                                                ? escape_html((string) $file['folder_name'])
                                                                : 'Root bucket' ?>
                                                        </small>
                                                    <?php endif; ?>
                                                </span>
                                                <div class="file-card-actions">
                                                    <a class="file-action-button" href="download.php?id=<?= $file['id'] ?>" aria-label="Unduh <?= escape_html((string) $file['original_name']) ?>" title="Unduh">
                                                        <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 4v12m0 0 5-5m-5 5-5-5M4 19h16" /></svg>
                                                    </a>
                                                    <form method="post" action="delete_file.php" class="confirm-action" data-confirm="Hapus file <?= escape_html((string) $file['original_name']) ?>? File yang dihapus tidak dapat dipulihkan.">
                                                        <input type="hidden" name="csrf_token" value="<?= escape_html($csrfToken) ?>">
                                                        <input type="hidden" name="bucket_id" value="<?= $fileBucketId ?>">
                                                        <input type="hidden" name="folder_id" value="<?= $fileFolderId ?? '' ?>">
                                                        <input type="hidden" name="file_id" value="<?= $file['id'] ?>">
                                                        <button type="submit" class="file-action-button file-delete-button" aria-label="Hapus <?= escape_html((string) $file['original_name']) ?>" title="Hapus">
                                                            <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M4 7h16M10 11v6m4-6v6M6 7l1 14h10l1-14M9 7V4h6v3" /></svg>
                                                        </button>
                                                    </form>
                                                </div>
                                            </article>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </section>
                        </div>
                    <?php elseif ($activeBucket === null): ?>
                        <div class="empty-state">
                            <span class="empty-state-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M4 7.5h16v12H4zM4 7.5l2-3h12l2 3M8 11h8" /></svg></span>
                            <h2>Belum ada bucket</h2>
                            <p>Buat bucket untuk mulai mengatur ruang penyimpanan.</p>
                            <button type="button" class="btn btn-primary empty-state-button" data-bs-toggle="modal" data-bs-target="#createBucketModal">Buat bucket</button>
                        </div>
                    <?php else: ?>
                        <div class="empty-state">
                            <span class="empty-state-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M3.5 7.5h7l2 2h8v9h-17z" /><path d="M8 13h8M8 16h5" /></svg></span>
                            <?php if ($activeFolder !== null): ?>
                                <h2>Folder ini belum memiliki file</h2>
                                <p>Unggah file untuk menyimpannya di folder ini.</p>
                            <?php else: ?>
                                <h2>Bucket ini belum memiliki folder atau file</h2>
                                <p>Buat folder atau unggah file untuk mulai mengatur dokumen.</p>
                                <button type="button" class="btn btn-primary empty-state-button" data-bs-toggle="modal" data-bs-target="#createFolderModal">Folder baru</button>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </section>
            </div>
        </main>
    </div>

    <div class="modal fade" id="createBucketModal" tabindex="-1" aria-labelledby="createBucketTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content storage-modal">
                <form method="post">
                    <div class="modal-header">
                        <div>
                            <p class="eyebrow">PENYIMPANAN</p>
                            <h2 class="modal-title" id="createBucketTitle">Buat bucket</h2>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" name="csrf_token" value="<?= escape_html($csrfToken) ?>">
                        <input type="hidden" name="action" value="create_bucket">
                        <label for="bucketName" class="form-label">Nama bucket</label>
                        <input id="bucketName" name="bucket_name" class="form-control" type="text" maxlength="100" pattern="[a-z0-9][a-z0-9\-]{0,98}[a-z0-9]?" placeholder="contoh: bucket-penelitian" required>
                        <div class="form-text">Gunakan huruf kecil, angka, dan tanda hubung.</div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-outline-secondary modal-action" data-bs-dismiss="modal">Batal</button>
                        <button type="submit" class="btn btn-primary modal-action">Buat bucket</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <?php if ($activeBucket !== null): ?>
        <div class="modal fade" id="createFolderModal" tabindex="-1" aria-labelledby="createFolderTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content storage-modal">
                    <form method="post">
                        <div class="modal-header">
                            <div>
                                <p class="eyebrow"><?= escape_html((string) $activeBucket['name']) ?></p>
                                <h2 class="modal-title" id="createFolderTitle"><?= $activeFolder !== null ? 'Subfolder baru' : 'Folder baru' ?></h2>
                            </div>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
                        </div>
                        <div class="modal-body">
                            <input type="hidden" name="csrf_token" value="<?= escape_html($csrfToken) ?>">
                            <input type="hidden" name="action" value="create_folder">
                            <input type="hidden" name="bucket_id" value="<?= $activeBucket['id'] ?>">
                            <?php if ($activeFolder !== null): ?>
                                <input type="hidden" name="parent_folder_id" value="<?= $activeFolder['id'] ?>">
                            <?php endif; ?>
                            <label for="folderName" class="form-label">Nama folder</label>
                            <input id="folderName" name="folder_name" class="form-control" type="text" maxlength="190" placeholder="contoh: Data_Mahasiswa" required>
                            <div class="form-text"><?= $activeFolder !== null
                                ? 'Subfolder akan dibuat di dalam ' . escape_html((string) $activeFolder['name']) . '.'
                                : 'Folder akan dibuat di bucket yang sedang dipilih.' ?></div>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-outline-secondary modal-action" data-bs-dismiss="modal">Batal</button>
                            <button type="submit" class="btn btn-primary modal-action"><?= $activeFolder !== null ? 'Buat subfolder' : 'Buat folder' ?></button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="assets/js/app.js"></script>
</body>
</html>
