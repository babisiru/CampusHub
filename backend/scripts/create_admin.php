<?php
/**
 * CLI: create the single System Administrator (spec §6).
 * Runs ONLY on the server shell — there is no web registration for admins.
 *
 *   php backend/scripts/create_admin.php                 # interactive
 *   php backend/scripts/create_admin.php --id=WCUXXXXXX # prompts for password
 *
 * Refuses to run if an Administrator already exists.
 * Enrolls an authenticator app (prints secret + otpauth:// URI) and issues
 * 10 one-time recovery codes (shown once).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

require_once dirname(__DIR__) . '/core/App.php';
require_once dirname(__DIR__) . '/core/HttpError.php';
require_once dirname(__DIR__) . '/core/Database.php';
require_once dirname(__DIR__) . '/core/Validator.php';
require_once dirname(__DIR__) . '/core/Tfa.php';
require_once dirname(__DIR__) . '/core/Audit.php';

App::boot();

function ask(string $prompt, bool $hidden = false): string
{
    echo $prompt;
    if (!$hidden) {
        $line = fgets(STDIN);
        return rtrim($line ?: '', "\r\n");
    }
    // Windows has no stty or /dev/null. Read from the console directly.
    if (PHP_OS_FAMILY === 'Windows') {
        fwrite(STDERR, "(Windows input is visible) ");
        return rtrim(fgets(STDIN) ?: '', "\r\n");
    }
    // hidden input on Unix terminals
    $st = shell_exec('stty -g 2>/dev/null');
    if ($st) shell_exec('stty -echo 2>/dev/null');
    $line = fgets(STDIN);
    if ($st) shell_exec('stty ' . trim($st) . ' 2>/dev/null');
    echo "\n";
    return rtrim($line ?: '', "\r\n");
}

// --- refuse when an admin already exists (spec §6) ---------------------
$existing = Database::value("SELECT login_id FROM users WHERE role = 'admin' LIMIT 1");
if ($existing !== null) {
    fwrite(STDERR, "Refusing to run: an Administrator already exists (ID: $existing).\n");
    fwrite(STDERR, "Use scripts/recover_admin.php to reset it.\n");
    exit(1);
}

// --- arguments ---------------------------------------------------------
$loginId = null;
$password = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--id=')) $loginId = strtoupper(trim(substr($arg, 5)));
    if (str_starts_with($arg, '--password=')) $password = substr($arg, 11);
}

echo "=== CampusHub · create System Administrator ===\n";
$pattern = App::setting('login_id_pattern', '^WCU[A-Z0-9]{6}$');
$hint = App::setting('login_id_pattern_hint', 'WCU + 6 characters');

while ($loginId === null || !preg_match('~' . $pattern . '~u', $loginId)) {
    if ($loginId !== null) {
        echo "Invalid ID format. ($hint)\n";
        $loginId = null;
    }
    $answer = ask("Administrator login ID ($hint): ");
    if ($answer === '' && feof(STDIN)) {
        fwrite(STDERR, "\nInput closed.\n");
        exit(1);
    }
    $loginId = strtoupper(trim($answer));
    if ($loginId === '' && feof(STDIN)) {
        fwrite(STDERR, "\nInput closed.\n");
        exit(1);
    }
}
if ($loginId === '') { fwrite(STDERR, "ID is required.\n"); exit(1); }

$min = 12; // admin password minimum (spec §6)
while ($password === null || strlen($password) < $min) {
    if ($password !== null) {
        echo "Password must be at least $min characters.\n";
        $password = null;
    }
    $password = ask("Password (min $min characters): ", hidden: true);
    $confirm = ask("Confirm password: ", hidden: true);
    if ($password !== $confirm) {
        echo "Passwords do not match.\n";
        $password = null;
    }
}
if ($password === null || strlen($password) < $min) { fwrite(STDERR, "Invalid password.\n"); exit(1); }

$fullName = trim(ask("Full name [System Administrator]: "));
if ($fullName === '') $fullName = 'System Administrator';

// --- create in one transaction ---------------------------------------
try {
    [$userId, $secret, $recoveryCodes] = Database::tx(function () use ($loginId, $password, $fullName) {
        Database::exec(
            'INSERT INTO users (login_id, password_hash, role, status, full_name, must_change_password)
             VALUES (?, ?, \'admin\', \'active\', ?, 0)',
            'sss',
            [$loginId, password_hash($password, PASSWORD_DEFAULT), $fullName]
        );
        $uid = Database::insertId();
        $secret = Tfa::generateSecret();
        Database::exec(
            'INSERT INTO admin_mfa (user_id, secret_encrypted, enrolled_at) VALUES (?, ?, NOW())',
            'is',
            [$uid, Tfa::encrypt($secret)]
        );
        $codes = Tfa::createRecoveryCodes($uid);
        return [$uid, $secret, $codes];
    });
} catch (mysqli_sql_exception $e) {
    if (str_contains($e->getMessage(), 'uq_users_admin_flag')) {
        fwrite(STDERR, "Refusing to run: an Administrator already exists.\n");
        exit(1);
    }
    fwrite(STDERR, "Database error: {$e->getMessage()}\n");
    exit(1);
}

Audit::system('admin.create', 'users', $userId, ['login_id' => $loginId]);

$uri = Tfa::otpauthUri($secret, $loginId, 'CampusHub');
echo "\n=== Administrator created ===\n";
echo "ID:        $loginId\n";
echo "Name:      $fullName\n\n";
echo "Authenticator enrollment — add this account to your authenticator app:\n";
echo "  Secret:   $secret\n";
echo "  URI:     $uri\n\n";
echo "One-time recovery codes (store them safely, shown ONCE):\n";
foreach ($recoveryCodes as $i => $c) {
    echo '  ' . str_pad((string) ($i + 1), 2, ' ', STR_PAD_LEFT) . ". $c\n";
}
echo "\nAdmin login page: /admin/login.html (not linked from the Home page)\n";
exit(0);
