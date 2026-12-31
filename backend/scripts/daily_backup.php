<?php
/** Run from Windows Task Scheduler. No web session is required. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once dirname(__DIR__) . '/core/cli_bootstrap.php';
App::boot();

function runDailyBackup(string $dump): array
{
    if (!is_file($dump)) throw new RuntimeException('mysqldump executable was not found.');
    $cfg = App::config()['db'];
    if ($cfg['name'] === '' || str_starts_with($cfg['name'], '-')) {
        throw new RuntimeException('Invalid database name.');
    }
    $dir = App::storagePath('backups');
    if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
        throw new RuntimeException('Cannot create backup directory.');
    }
    $lock = fopen($dir . '/.daily.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Another daily backup is running or the lock is unavailable.');
    }
    $name = 'campushub_daily_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.sql.gz';
    $target = $dir . '/' . $name;
    $raw = $target . '.sql.tmp';
    $part = $target . '.tmp';
    $recordId = null;
    $complete = false;
    try {
        Database::exec(
            "INSERT INTO backup_records (filename, stored_path, status, created_by, notes)
             VALUES (?, ?, 'pending', NULL, ?)",
            'sss', [$name, 'backups/' . $name, 'Scheduled daily mysqldump']
        );
        $recordId = Database::insertId();
        $command = [$dump, '--no-defaults', '--single-transaction', '--routines', '--events',
            '--triggers', '--hex-blob', '--default-character-set=utf8mb4', '--user=' . $cfg['user']];
        if ($cfg['socket'] !== '') {
            $command[] = '--socket=' . $cfg['socket'];
        } else {
            $command[] = '--host=' . $cfg['host'];
            $command[] = '--port=' . $cfg['port'];
            $command[] = '--protocol=TCP';
        }
        $command[] = $cfg['name'];
        $env = getenv();
        $env['MYSQL_PWD'] = $cfg['pass'];
        $errors = tmpfile();
        if (!$errors) throw new RuntimeException('Cannot create diagnostic stream.');
        $process = proc_open($command, [
            0 => ['pipe', 'r'], 1 => ['file', $raw, 'wb'], 2 => $errors
        ], $pipes, null, $env, ['bypass_shell' => true]);
        if (!is_resource($process)) {
            fclose($errors);
            throw new RuntimeException('Cannot start mysqldump.');
        }
        fclose($pipes[0]);
        $exit = proc_close($process);
        rewind($errors);
        $diagnostic = trim(stream_get_contents($errors, 2000));
        fclose($errors);
        if ($exit !== 0 || !is_file($raw) || filesize($raw) === 0) {
            throw new RuntimeException('mysqldump failed (exit ' . $exit . '): ' . $diagnostic);
        }
        $input = fopen($raw, 'rb');
        $output = gzopen($part, 'wb6');
        if (!$input || !$output) throw new RuntimeException('Cannot compress backup.');
        try {
            while (!feof($input)) {
                $chunk = fread($input, 1048576);
                if ($chunk === false || ($chunk !== '' && gzwrite($output, $chunk) !== strlen($chunk))) {
                    throw new RuntimeException('Backup compression failed.');
                }
            }
        } finally {
            fclose($input);
            gzclose($output);
        }
        if (!rename($part, $target)) throw new RuntimeException('Cannot publish backup.');
        $sum = hash_file('sha256', $target);
        if ($sum === false || file_put_contents($target . '.sha256', $sum . '  ' . $name . "\n") === false) {
            throw new RuntimeException('Cannot write backup checksum.');
        }
        $tables = (int) Database::value(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_type = 'BASE TABLE'",
            's', [$cfg['name']]
        );
        Database::exec(
            "UPDATE backup_records SET status = 'completed', size_bytes = ?, checksum = ?,
             table_count = ?, finished_at = NOW() WHERE id = ?",
            'isii', [(int) filesize($target), $sum, $tables, $recordId]
        );
        $complete = true;
        try {
            Audit::system('backup.create', 'backup_records', $recordId, ['filename' => $name, 'scheduled' => true]);
        } catch (Throwable $e) {
            fwrite(STDERR, "Backup completed; audit logging failed.\n");
        }
        return ['filename' => $name, 'sha256' => $sum, 'bytes' => filesize($target)];
    } catch (Throwable $e) {
        if ($recordId !== null && !$complete) {
            try {
                Database::exec("UPDATE backup_records SET status = 'failed', notes = ?, finished_at = NOW() WHERE id = ?",
                    'si', [mb_substr($e->getMessage(), 0, 500), $recordId]);
            } catch (Throwable $ignored) {}
        }
        if (!$complete) {
            @unlink($target);
            @unlink($target . '.sha256');
        }
        throw $e;
    } finally {
        @unlink($raw);
        @unlink($part);
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

$options = getopt('', ['mysqldump:']);
$dump = $options['mysqldump'] ?? (getenv('CH_MYSQLDUMP') ?: 'C:/xampp/mysql/bin/mysqldump.exe');
try {
    echo json_encode(runDailyBackup($dump), JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Daily backup failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
