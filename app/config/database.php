<?php
declare(strict_types=1);

$databaseHost = getenv('DB_HOST');
$databasePort = getenv('DB_PORT');
$databaseName = getenv('DB_NAME');
$databaseUser = getenv('DB_USER');
$databasePassword = getenv('DB_PASSWORD');

$databaseHost = $databaseHost !== false && $databaseHost !== '' ? $databaseHost : 'localhost';
$databasePort = $databasePort !== false && $databasePort !== '' ? $databasePort : '3306';
$databaseName = $databaseName !== false && $databaseName !== '' ? $databaseName : 'bucket_storage';
$databaseUser = $databaseUser !== false && $databaseUser !== '' ? $databaseUser : 'root';
$databasePassword = $databasePassword !== false ? $databasePassword : '';

if (!preg_match('/\A[0-9]{1,5}\z/D', $databasePort)) {
    error_log('Database configuration failed: DB_PORT must be a numeric port.');
    http_response_code(500);
    exit('Terjadi kesalahan pada server. Silakan coba lagi nanti.');
}

$databasePortNumber = (int) $databasePort;
if ($databasePortNumber < 1 || $databasePortNumber > 65535) {
    error_log('Database configuration failed: DB_PORT is outside the valid range.');
    http_response_code(500);
    exit('Terjadi kesalahan pada server. Silakan coba lagi nanti.');
}

$dsn = "mysql:host={$databaseHost};port={$databasePortNumber};dbname={$databaseName};charset=utf8mb4";

try {
    $pdo = new PDO($dsn, $databaseUser, $databasePassword, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
} catch (PDOException) {
    error_log('Database connection failed. Check the server-side database configuration.');
    http_response_code(500);
    exit('Terjadi kesalahan pada server. Silakan coba lagi nanti.');
}
