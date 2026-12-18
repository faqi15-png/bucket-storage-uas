<?php
declare(strict_types=1);

const STORAGE_MAX_UPLOAD_BYTES = 10485760;

function parse_storage_id(mixed $value): ?int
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

function expected_file_mime(string $extension): ?string
{
    return match ($extension) {
        'pdf' => 'application/pdf',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'jpg', 'jpeg' => 'image/jpeg',
        default => null,
    };
}

function file_mime_matches_extension(string $mimeType, string $extension): bool
{
    $expectedMime = expected_file_mime($extension);
    if ($expectedMime === null) {
        return false;
    }

    if (in_array($extension, ['docx', 'xlsx'], true)) {
        return in_array(
            $mimeType,
            [
                $expectedMime,
                'application/zip',
                'application/x-zip',
                'application/x-zip-compressed',
                'application/octet-stream',
            ],
            true
        );
    }

    return $mimeType === $expectedMime;
}

function ooxml_package_is_valid(string $path, string $extension): bool
{
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        return false;
    }
    $signature = fread($handle, 4);
    fclose($handle);
    if ($signature !== "PK\x03\x04" && $signature !== "PK\x05\x06") {
        return false;
    }

    $requiredEntries = $extension === 'docx'
        ? ['[Content_Types].xml', 'word/document.xml']
        : ['[Content_Types].xml', 'xl/workbook.xml'];
    if (!zip_contains_required_entries($path, $requiredEntries)) {
        return false;
    }

    if (class_exists('ZipArchive')) {
        $archive = new ZipArchive();
        if ($archive->open($path) !== true) {
            return false;
        }

        $contentTypes = $archive->getFromName('[Content_Types].xml');
        $archive->close();
        if (!is_string($contentTypes)) {
            return false;
        }

        $mainContentType = $extension === 'docx'
            ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml'
            : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml';
        return str_contains($contentTypes, $mainContentType);
    }

    return true;
}

function zip_contains_required_entries(string $path, array $requiredEntries): bool
{
    $fileSize = @filesize($path);
    if (!is_int($fileSize) || $fileSize < 22) {
        return false;
    }

    $handle = @fopen($path, 'rb');
    if ($handle === false) {
        return false;
    }

    try {
        $tailLength = min($fileSize, 65557);
        if (fseek($handle, $fileSize - $tailLength) !== 0) {
            return false;
        }

        $tail = fread($handle, $tailLength);
        if (!is_string($tail)) {
            return false;
        }

        $endRecordOffset = strrpos($tail, "PK\x05\x06");
        if ($endRecordOffset === false || $endRecordOffset + 22 > strlen($tail)) {
            return false;
        }

        $endRecord = unpack(
            'vdisk_number/vcentral_disk/ventries_on_disk/ventries_total/Vcentral_size/Vcentral_offset/vcomment_length',
            substr($tail, $endRecordOffset + 4, 18)
        );
        if (
            !is_array($endRecord)
            || $endRecord['disk_number'] !== 0
            || $endRecord['central_disk'] !== 0
            || $endRecord['entries_on_disk'] !== $endRecord['entries_total']
            || $endRecord['entries_total'] < 1
            || $endRecord['entries_total'] > 10000
            || $endRecordOffset + 22 + $endRecord['comment_length'] !== strlen($tail)
            || $endRecord['central_offset'] + $endRecord['central_size'] > $fileSize
        ) {
            return false;
        }

        if (fseek($handle, $endRecord['central_offset']) !== 0) {
            return false;
        }

        $foundEntries = [];
        for ($entryNumber = 0; $entryNumber < $endRecord['entries_total']; $entryNumber++) {
            $header = fread($handle, 46);
            if (!is_string($header) || strlen($header) !== 46 || substr($header, 0, 4) !== "PK\x01\x02") {
                return false;
            }

            $entry = unpack(
                'vversion_made/vversion_needed/vflags/vmethod/vmodified_time/vmodified_date/Vcrc/Vcompressed_size/Vuncompressed_size/vname_length/vextra_length/vcomment_length/vdisk_start/vinternal_attributes/Vexternal_attributes/Vlocal_header_offset',
                substr($header, 4)
            );
            if (!is_array($entry) || $entry['name_length'] < 1) {
                return false;
            }

            $name = fread($handle, $entry['name_length']);
            if (!is_string($name) || strlen($name) !== $entry['name_length']) {
                return false;
            }
            if (in_array($name, $requiredEntries, true)) {
                $foundEntries[$name] = true;
            }

            $skipLength = $entry['extra_length'] + $entry['comment_length'];
            if ($skipLength > 0 && fseek($handle, $skipLength, SEEK_CUR) !== 0) {
                return false;
            }
        }

        foreach ($requiredEntries as $requiredEntry) {
            if (!isset($foundEntries[$requiredEntry])) {
                return false;
            }
        }

        return true;
    } finally {
        fclose($handle);
    }
}

function validate_uploaded_file(array $upload): array
{
    $error = $upload['error'] ?? UPLOAD_ERR_NO_FILE;
    if (!is_int($error) || $error !== UPLOAD_ERR_OK) {
        $message = match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Ukuran file melebihi batas yang diizinkan.',
            UPLOAD_ERR_PARTIAL => 'File hanya terunggah sebagian. Silakan coba lagi.',
            UPLOAD_ERR_NO_FILE => 'Pilih file yang akan diunggah.',
            UPLOAD_ERR_NO_TMP_DIR => 'Folder sementara server tidak tersedia.',
            UPLOAD_ERR_CANT_WRITE => 'Server tidak dapat menulis file sementara.',
            UPLOAD_ERR_EXTENSION => 'Ekstensi server menghentikan proses upload.',
            default => 'Upload gagal. Silakan coba lagi.',
        };

        return ['error' => $message];
    }

    $temporaryPath = $upload['tmp_name'] ?? null;
    $submittedName = $upload['name'] ?? null;
    if (
        !is_string($temporaryPath)
        || !is_uploaded_file($temporaryPath)
        || !is_string($submittedName)
    ) {
        return ['error' => 'File unggahan tidak valid. Silakan pilih ulang file.'];
    }

    $originalName = basename(str_replace('\\', '/', $submittedName));
    if (
        preg_match('//u', $originalName) !== 1
        || preg_match('/\A[^\x00-\x1F\x7F]{1,255}\z/u', $originalName) !== 1
    ) {
        return ['error' => 'Nama file tidak valid atau terlalu panjang.'];
    }

    $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    if (expected_file_mime($extension) === null) {
        return ['error' => 'Format file tidak didukung. Gunakan PDF, DOCX, XLSX, JPG, atau JPEG.'];
    }

    $size = @filesize($temporaryPath);
    if (!is_int($size) || $size < 1) {
        return ['error' => 'File kosong atau tidak dapat dibaca.'];
    }
    if ($size > STORAGE_MAX_UPLOAD_BYTES) {
        return ['error' => 'Ukuran maksimal setiap file adalah 10 MB.'];
    }

    if (!class_exists('finfo')) {
        return ['error' => 'Validasi tipe file belum tersedia pada server.'];
    }

    $fileInfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $fileInfo->file($temporaryPath);
    if (!is_string($mimeType) || !file_mime_matches_extension($mimeType, $extension)) {
        return ['error' => 'Tipe isi file tidak sesuai dengan ekstensi yang dipilih.'];
    }

    if (in_array($extension, ['docx', 'xlsx'], true) && !ooxml_package_is_valid($temporaryPath, $extension)) {
        return ['error' => 'Isi file bukan dokumen ' . strtoupper($extension) . ' yang valid.'];
    }

    return [
        'original_name' => $originalName,
        'extension' => $extension,
        'mime_type' => $mimeType,
        'size_bytes' => $size,
        'temporary_path' => $temporaryPath,
    ];
}

function storage_root_path(): string
{
    return dirname(__DIR__, 2)
        . DIRECTORY_SEPARATOR . 'storage'
        . DIRECTORY_SEPARATOR . 'uploads';
}

function path_is_within(string $path, string $parent): bool
{
    $normalizedPath = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path), DIRECTORY_SEPARATOR);
    $normalizedParent = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $parent), DIRECTORY_SEPARATOR);
    if (DIRECTORY_SEPARATOR === '\\') {
        $normalizedPath = strtolower($normalizedPath);
        $normalizedParent = strtolower($normalizedParent);
    }

    return $normalizedPath === $normalizedParent
        || str_starts_with($normalizedPath, $normalizedParent . DIRECTORY_SEPARATOR);
}

function ensure_private_directory(string $path): void
{
    if (is_link($path) || (file_exists($path) && !is_dir($path))) {
        throw new RuntimeException('Direktori penyimpanan tidak aman.');
    }

    if (!is_dir($path) && !@mkdir($path, 0700)) {
        if (!is_dir($path) || is_link($path)) {
            throw new RuntimeException('Direktori penyimpanan tidak dapat dibuat.');
        }
    }

    @chmod($path, 0700);
}

function ensure_storage_directory(int $bucketId, ?int $folderId): string
{
    $projectRoot = realpath(dirname(__DIR__, 2));
    $publicRoot = realpath(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'public');
    if ($projectRoot === false || $publicRoot === false) {
        throw new RuntimeException('Direktori aplikasi tidak dapat diverifikasi.');
    }

    $storageDirectory = $projectRoot . DIRECTORY_SEPARATOR . 'storage';
    $rootDirectory = $storageDirectory . DIRECTORY_SEPARATOR . 'uploads';
    $bucketRoot = $rootDirectory . DIRECTORY_SEPARATOR . 'buckets';
    $bucketDirectory = $bucketRoot . DIRECTORY_SEPARATOR . $bucketId;
    $directories = [$storageDirectory, $rootDirectory, $bucketRoot, $bucketDirectory];
    if ($folderId !== null) {
        $directories[] = $bucketDirectory . DIRECTORY_SEPARATOR . 'folders';
        $directories[] = $bucketDirectory . DIRECTORY_SEPARATOR . 'folders' . DIRECTORY_SEPARATOR . $folderId;
    }

    foreach ($directories as $directory) {
        ensure_private_directory($directory);
    }

    $realRoot = realpath($rootDirectory);
    $targetDirectory = $directories[count($directories) - 1];
    $realTarget = realpath($targetDirectory);
    if (
        $realRoot === false
        || $realTarget === false
        || path_is_within($realRoot, $publicRoot)
        || !path_is_within($realTarget, $realRoot)
    ) {
        throw new RuntimeException('Lokasi penyimpanan berada di luar area yang diizinkan.');
    }

    return $realTarget;
}

function storage_relative_name(int $bucketId, ?int $folderId, string $randomName): string
{
    $relativeDirectory = 'buckets/' . $bucketId;
    if ($folderId !== null) {
        $relativeDirectory .= '/folders/' . $folderId;
    }

    return $relativeDirectory . '/' . $randomName;
}

function resolve_storage_file(string $storedName, int $bucketId, ?int $folderId): ?string
{
    $prefix = 'buckets/' . $bucketId . '/';
    if ($folderId !== null) {
        $prefix .= 'folders/' . $folderId . '/';
    }
    $pattern = '~\A' . preg_quote($prefix, '~') . '[a-f0-9]{32}\.(?:pdf|docx|xlsx|jpe?g)\z~D';
    if (preg_match($pattern, $storedName) !== 1) {
        return null;
    }

    $rootDirectory = storage_root_path();
    if (is_link($rootDirectory)) {
        return null;
    }

    $realRoot = realpath($rootDirectory);
    $publicRoot = realpath(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'public');
    if ($realRoot === false || $publicRoot === false || path_is_within($realRoot, $publicRoot)) {
        return null;
    }

    $filePath = $realRoot . DIRECTORY_SEPARATOR
        . str_replace('/', DIRECTORY_SEPARATOR, $storedName);
    $expectedParent = dirname($filePath);
    $parentDirectory = realpath($expectedParent);
    if (
        $parentDirectory === false
        || !path_is_within($parentDirectory, $realRoot)
        || !path_is_within($expectedParent, $parentDirectory)
        || is_link($filePath)
    ) {
        return null;
    }

    return $filePath;
}

function format_file_size(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1048576) {
        return number_format($bytes / 1024, 1, ',', '.') . ' KB';
    }

    return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
}
