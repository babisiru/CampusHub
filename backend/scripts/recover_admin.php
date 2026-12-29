<?php
/**
 * CLI: recover the System Administrator (spec §6). Runs ONLY on the server shell.
 *
 *   php backend/scripts/recover_admin.php --id=WCUADM001
 *
 * Replaces the Administrator's password, authenticator secret and recovery codes, clears the
 * login lockout for that ID, and writes an audit entry. The old authenticator stops working at once.
 * Existing browser sessions are not revoked by this script; they end after the admin idle timeout.
 * Refuses unless exactly one Administrator exists and --id matches it.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

require_once dirname(__DIR__) . '/core/App.php';
require_once dirname(__DIR__) . '/core/HttpError.php';
require_once dirname(__DIR__) . '/core/Database.php';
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
    if (PHP_OS_FAMILY === 'Windows') {
        fwrite(STDERR, "(Windows input is visible) ");
        return rtrim(fgets(STDIN) ?: '', "\r\n");
    }
    $st = shell_exec('stty -g 2>/dev/null');
    if ($st) shell_exec('stty -echo 2>/dev/null');
    $line = fgets(STDIN);
    if ($st) shell_exec('stty ' . trim($st) . ' 2>/dev/null');
    echo "\n";
    return rtrim($line ?: '', "\r\n");
}

$loginId = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--id=')) $loginId = strtoupper(trim(substr($arg, 5)));
}
if ($loginId === null || $loginId === '') {
    fwrite(STDERR, "Usage: php backend/scripts/recover_admin.php --id=<ADMIN_LOGIN_ID>\n");
    exit(2);
}

$admins = Database::rows("SELECT id, login_id, full_name FROM users WHERE role = 'admin'");
if (count($admins) !== 1) {
    fwrite(STDERR, 'Refusing: expected exactly one Administrator, found ' . count($admins) . ".\n");
    exit(1);
}
$admin = $admins[0];
if (strtoupper((string) $admin['login_id']) !== $loginId) {
    fwrite(STDERR, "Refusing: --id does not match the existing Administrator.\n");
    exit(1);
}
$uid = (int) $admin['id'];

echo "=== CampusHub · recover System Administrator {$admin['login_id']} ===\n";
echo "This replaces the password, the authenticator and all recovery codes.\n";

$min = 12;
$password = null;
while ($password === null) {
    $first = ask("New password (min $min characters): ", hidden: true);
    $confirm = ask('Confirm new password: ', hidden: true);
    if (strlen($first) < $min) {
        echo "Password must be at least $min characters.\n";
        continue;
    }
    if ($first !== $confirm) {
        echo "Passwords do not match.\n";
        continue;
    }
    $password = $first;
}

$secret = Tfa::generateSecret();
$codes = Database::tx(function () use ($uid, $password, $secret) {
    Database::exec(
        'UPDATE users SET password_hash = ? WHERE id = ?',
        'si',
        [password_hash($password, PASSWORD_DEFAULT), $uid]
    );
    Database::exec(
        'INSERT INTO admin_mfa (user_id, secret_encrypted, last_code_window, enrolled_at)
         VALUES (?, ?, NULL, NOW())
         ON DUPLICATE KEY UPDATE secret_encrypted = VALUES(secret_encrypted), last_code_window = NULL, enrolled_at = NOW()',
        'is',
        [$uid, Tfa::encrypt($secret)]
    );
    Database::exec('DELETE FROM admin_recovery_codes WHERE user_id = ?', 'i', [$uid]);
    Database::exec('DELETE FROM login_throttle_state WHERE login_id = ?', 's', [$admin['login_id']]);
    return Tfa::createRecoveryCodes($uid);
});

Audit::system('admin.recover', 'users', $uid, ['login_id' => $admin['login_id']]);

echo "\n=== Administrator recovered ===\n";
echo "ID:      {$admin['login_id']}\n";
echo "Secret:  $secret\n";
echo "URI:     " . Tfa::otpauthUri($secret, (string) $admin['login_id'], 'CampusHub') . "\n\n";
echo "New one-time recovery codes (shown ONCE; the old codes no longer work):\n";
foreach ($codes as $i => $c) {
    echo '  ' . str_pad((string) ($i + 1), 2, ' ', STR_PAD_LEFT) . ". $c\n";
}
echo "\nExisting browser sessions end after the Administrator idle timeout.\n";
exit(0);
