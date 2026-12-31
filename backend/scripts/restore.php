<?php
/**
 * CLI: restore a full backup into the configured database (spec §9/§14 restore test).
 * Runs ONLY on the server shell. It replaces every table in the dump, so it needs --confirm.
 *
 *   php backend/scripts/restore.php --file=backups/campushub_YYYYmmdd_HHMMSS.sql.gz --confirm
 *
 * Prints a JSON report. Exit 0 only when every table's row count matches the file trailer.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

require_once dirname(__DIR__) . '/core/cli_bootstrap.php';

App::boot();

$opts = getopt('', ['file:', 'confirm']);
$file = $opts['file'] ?? '';
if ($file === '') {
    fwrite(STDERR, "Usage: php backend/scripts/restore.php --file=backups/<name>.sql.gz --confirm\n");
    exit(2);
}
if (!array_key_exists('confirm', $opts)) {
    fwrite(STDERR, "Refusing to restore without --confirm (this replaces the tables in the dump).\n");
    exit(2);
}

try {
    $report = BackupService::restore($file, true);
} catch (Throwable $e) {
    fwrite(STDERR, 'Restore failed: ' . $e->getMessage() . "\n");
    exit(1);
}

echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
exit($report['verified'] ? 0 : 1);
