<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit('Tidak ditemukan.');
}

function read_cli_line(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    $value = fgets(STDIN);

    if ($value === false) {
        throw new RuntimeException('Input terminal tidak tersedia.');
    }

    return rtrim($value, "\r\n");
}

function read_cli_password(string $prompt): string
{
    if (PHP_OS_FAMILY !== 'Windows') {
        return read_cli_line($prompt);
    }

    $powerShellScript = str_replace(
        'PROMPT_B64',
        base64_encode($prompt),
        <<<'POWERSHELL'
$promptText = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String('PROMPT_B64'))
$secure = Read-Host -Prompt $promptText -AsSecureString
$pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
try {
    $plain = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer)
    [Console]::Out.Write([Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($plain)))
} finally {
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer)
}
POWERSHELL
);

    $pipes = [];
    $process = proc_open(
        ['powershell.exe', '-NoProfile', '-Command', $powerShellScript],
        [
            0 => ['file', 'php://stdin', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ],
        $pipes
    );

    if (!is_resource($process)) {
        throw new RuntimeException('Tidak dapat membuka prompt password aman.');
    }

    $encodedPassword = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    if ($exitCode !== 0 || !is_string($encodedPassword) || trim($encodedPassword) === '') {
        error_log('Secure admin password prompt failed.');
        throw new RuntimeException('Password tidak dapat dibaca dari prompt aman.');
    }

    $password = base64_decode(trim($encodedPassword), true);
    if (!is_string($password)) {
        throw new RuntimeException('Password dari prompt aman tidak valid.');
    }

    return $password;
}

try {
    $username = trim(read_cli_line('Username admin: '));
    if (preg_match('/\A.{1,100}\z/u', $username) !== 1) {
        throw new RuntimeException('Username wajib berisi 1 sampai 100 karakter.');
    }

    $password = read_cli_password('Password admin: ');
    $passwordConfirmation = read_cli_password('Ulangi password admin: ');

    if (!hash_equals($password, $passwordConfirmation)) {
        throw new RuntimeException('Kedua password tidak sama.');
    }

    if (strlen($password) < 12 || strlen($password) > 4096) {
        throw new RuntimeException('Password harus memiliki panjang 12 sampai 4096 byte.');
    }

    $passwordHash = password_hash($password, PASSWORD_DEFAULT);
    if (!is_string($passwordHash)) {
        throw new RuntimeException('Password tidak dapat diproses dengan aman.');
    }

    $pdo = require __DIR__ . '/../config/database.php';
    $statement = $pdo->prepare(
        'INSERT INTO admins (username, password_hash)
         VALUES (:username, :password_hash)'
    );
    $statement->execute([
        'username' => $username,
        'password_hash' => $passwordHash,
    ]);

    if (function_exists('sodium_memzero')) {
        sodium_memzero($password);
        sodium_memzero($passwordConfirmation);
    }

    fwrite(STDOUT, "Akun admin berhasil dibuat.\n");
} catch (PDOException) {
    error_log('Admin provisioning failed while saving credentials.');
    fwrite(STDERR, "Akun tidak dapat dibuat. Pastikan username belum digunakan dan database tersedia.\n");
    exit(1);
} catch (RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
