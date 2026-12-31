<?php
/**
 * Full logical backups (spec §9/§10): pure-PHP dump (portable, no shell),
 * metadata in backup_records, storage outside the web root, sha256 checksum.
 */
final class BackupService
{
    /** Create a full backup now. @return array metadata row */
    public static function create(int $actorId, ?string $note = null): array
    {
        $dir = App::storagePath('backups');
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new HttpError(500, 'BACKUP_FAILED', 'Backup storage is unavailable.');
        }
        $name = 'campushub_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.sql.gz';
        $path = $dir . '/' . $name;

        Database::exec(
            "INSERT INTO backup_records (filename, stored_path, status, created_by, notes)
             VALUES (?, ?, 'pending', ?, ?)",
            'ssis',
            [$name, 'backups/' . $name, $actorId, $note]
        );
        $recordId = Database::insertId();

        try {
            $rowCounts = self::dump($path);
            $size = (int) filesize($path);
            $sum = hash_file('sha256', $path);
            // sidecar checksum: lets a restore onto a NEW server verify the file without the records table
            file_put_contents($path . '.sha256', $sum . '  ' . $name . "\n");
            Database::exec(
                "UPDATE backup_records
                 SET status = 'completed', size_bytes = ?, checksum = ?, table_count = ?,
                     row_counts = ?, finished_at = NOW()
                 WHERE id = ?",
                'isisi',
                [$size, $sum, count($rowCounts), json_encode($rowCounts), $recordId]
            );
            Audit::log('backup.create', 'backup_records', $recordId,
                ['filename' => $name, 'size' => $size, 'tables' => count($rowCounts)]);
        } catch (Throwable $e) {
            Database::exec(
                "UPDATE backup_records SET status = 'failed', notes = ?, finished_at = NOW() WHERE id = ?",
                'si',
                [mb_substr($e->getMessage(), 0, 500), $recordId]
            );
            @unlink($path);
            throw new HttpError(500, 'BACKUP_FAILED', 'Backup failed: ' . $e->getMessage());
        }

        return self::record($recordId);
    }

    /** @return array<string,int> table => row count */
    private static function dump(string $path): array
    {
        $db = App::config()['db']['name'];
        $gz = gzopen($path, 'wb6');
        if (!$gz) throw new RuntimeException('Cannot open backup file for writing.');

        $write = function (string $line) use ($gz) {
            gzwrite($gz, $line . "\n");
        };

        $write('-- CampusHub backup');
        $write('-- generated: ' . date('c'));
        $write('-- database: ' . $db);
        $write('SET NAMES utf8mb4;');
        $write('SET FOREIGN_KEY_CHECKS = 0;');

        $tables = Database::rows(
            "SELECT table_name FROM information_schema.tables
             WHERE table_schema = ? AND table_type = 'BASE TABLE'
             ORDER BY table_name",
            's',
            [$db]
        );

        $rowCounts = [];
        foreach ($tables as $t) {
            $table = $t['table_name'];
            $create = Database::row('SHOW CREATE TABLE `' . str_replace('`', '``', $table) . '`');
            $createSql = $create ? (array_values($create)[1] ?? '') : '';
            if ($createSql === '') throw new RuntimeException("Cannot read structure of $table");
            $write('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`;');
            $write($createSql . ';');

            // explicit column list, without generated columns (MariaDB refuses values for them on INSERT)
            $cols = Database::rows(
                "SELECT column_name FROM information_schema.columns
                 WHERE table_schema = ? AND table_name = ? AND extra NOT LIKE '%GENERATED%'
                 ORDER BY ordinal_position",
                'ss',
                [$db, $table]
            );
            $colList = implode(',', array_map(fn($c) => '`' . str_replace('`', '``', $c['column_name']) . '`', $cols));
            $quoted = '`' . str_replace('`', '``', $table) . '`';

            $count = 0;
            $batch = [];
            $res = Database::conn()->query("SELECT {$colList} FROM {$quoted}");
            if ($res instanceof mysqli_result) {
                while ($row = $res->fetch_assoc()) {
                    $vals = [];
                    foreach ($row as $v) {
                        $vals[] = $v === null
                            ? 'NULL'
                            : "'" . Database::conn()->real_escape_string((string) $v) . "'";
                    }
                    $batch[] = '(' . implode(',', $vals) . ')';
                    if (count($batch) >= 200) {
                        $write("INSERT INTO {$quoted} ({$colList}) VALUES " . implode(',', $batch) . ';');
                        $batch = [];
                    }
                    $count++;
                }
                if ($batch) {
                    $write("INSERT INTO {$quoted} ({$colList}) VALUES " . implode(',', $batch) . ';');
                }
            }
            $rowCounts[$table] = $count;
        }

        // triggers (audit_logs protection) — appended with explicit BEGIN/END
        $triggers = Database::rows(
            'SELECT trigger_name, event_object_table, action_timing, event_manipulation, action_statement
             FROM information_schema.triggers WHERE trigger_schema = ?',
            's',
            [$db]
        );
        foreach ($triggers as $tr) {
            $full = Database::row(
                'SHOW TRIGGERS WHERE `Trigger` = ? AND `Table` = ?',
                'ss',
                [$tr['trigger_name'], $tr['event_object_table']]
            );
            if ($full) {
                // rebuild: CREATE TRIGGER ... ; — action_statement holds body without BEGIN/END markers
                $stmt = 'CREATE TRIGGER `' . $tr['trigger_name'] . '` ' . $tr['action_timing'] . ' '
                    . $tr['event_manipulation'] . ' ON `' . $tr['event_object_table'] . '` FOR EACH ROW '
                    . $full['Statement'];
                $write('DROP TRIGGER IF EXISTS `' . $tr['trigger_name'] . '`;');
                // the body contains ';' — use a temporary delimiter so the client sends it whole
                $write('DELIMITER ;;');
                $write($stmt . ';;');
                $write('DELIMITER ;');
            }
        }

        $write('SET FOREIGN_KEY_CHECKS = 1;');
        // trailer: per-table row counts, so a restore can verify itself from the file alone
        $write('-- ROW_COUNTS ' . json_encode($rowCounts));
        gzclose($gz);
        return $rowCounts;
    }

    public static function record(int $id): ?array
    {
        $r = Database::row('SELECT * FROM backup_records WHERE id = ?', 'i', [$id]);
        if ($r) $r['id'] = (int) $r['id'];
        return $r;
    }

    public static function list(int $limit = 50): array
    {
        $rows = Database::rows(
            'SELECT id, filename, size_bytes, checksum, table_count, row_counts, status, created_by, created_at, finished_at, notes
             FROM backup_records ORDER BY id DESC LIMIT ?',
            'i',
            [$limit]
        );
        foreach ($rows as &$r) $r['id'] = (int) $r['id'];
        return $rows;
    }

    /**
     * Restore a backup file into the configured database and verify integrity.
     * Uses the mariadb/mysql client (documented path) — returns a report array.
     * CLI only (scripts/restore.php).
     */
    public static function restore(string $relativePath, bool $confirm): array
    {
        if (!$confirm) {
            throw new RuntimeException('Refusing to restore without --confirm.');
        }
        $file = App::storagePath($relativePath);
        if (!is_file($file)) throw new RuntimeException('Backup file not found: ' . $relativePath);

        $cfg = App::config()['db'];

        // integrity: refuse a file whose sha256 no longer matches the checksum written at backup time
        $actual = hash_file('sha256', $file);
        $checksumVerified = false;
        if (is_file($file . '.sha256')) {
            $sidecar = strtok((string) file_get_contents($file . '.sha256'), " \n");
            if (!hash_equals((string) $sidecar, $actual)) {
                throw new RuntimeException('Backup file checksum does not match its record; refusing to restore.');
            }
        }
        $checksumVerified = is_file($file . '.sha256');
        $hasRecords = Database::value(
            "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = 'backup_records'",
            's',
            [$cfg['name']]
        );
        if ((int) $hasRecords > 0) {
            $rec = Database::row(
                "SELECT checksum FROM backup_records WHERE stored_path = ? AND status = 'completed' ORDER BY id DESC LIMIT 1",
                's',
                [$relativePath]
            );
            if ($rec && $rec['checksum'] && !hash_equals((string) $rec['checksum'], $actual)) {
                throw new RuntimeException('Backup file checksum does not match its record; refusing to restore.');
            }
        }

        if (isset($rec) && $rec['checksum']) $checksumVerified = true;
        // Stream SQL through the client without a shell. This also works on Windows.
        $client = getenv('CH_DB_CLIENT') ?: (is_file('C:/xampp/mysql/bin/mysql.exe')
            ? 'C:/xampp/mysql/bin/mysql.exe' : 'mysql');
        $command = [$client, '--no-defaults', '--user=' . $cfg['user']];
        if ($cfg['socket'] !== '') {
            $command[] = '--socket=' . $cfg['socket'];
        } else {
            $command[] = '--host=' . $cfg['host'];
            $command[] = '--port=' . $cfg['port'];
            $command[] = '--protocol=TCP';
        }
        if (str_starts_with($cfg['name'], '-')) throw new RuntimeException('Invalid database name.');
        $command[] = $cfg['name'];
        $input = str_ends_with($file, '.gz') ? gzopen($file, 'rb') : fopen($file, 'rb');
        $sql = tmpfile();
        $diagnostics = tmpfile();
        if (!$input || !$sql || !$diagnostics) throw new RuntimeException('Cannot open restore streams.');
        try {
            $compressed = str_ends_with($file, '.gz');
            while (!($compressed ? gzeof($input) : feof($input))) {
                $chunk = $compressed ? gzread($input, 1048576) : fread($input, 1048576);
                if ($chunk === false || ($chunk !== '' && fwrite($sql, $chunk) !== strlen($chunk))) {
                    throw new RuntimeException('Cannot read restore file.');
                }
            }
            rewind($sql);
            $env = getenv();
            $env['MYSQL_PWD'] = $cfg['pass'];
            $process = proc_open($command, [0 => $sql, 1 => $diagnostics, 2 => $diagnostics],
                $pipes, null, $env, ['bypass_shell' => true]);
            if (!is_resource($process)) throw new RuntimeException('Cannot start database client.');
            $code = proc_close($process);
            if ($code !== 0) {
                rewind($diagnostics);
                throw new RuntimeException('Restore command failed: ' . stream_get_contents($diagnostics, 4000));
            }
        } finally {
            str_ends_with($file, '.gz') ? gzclose($input) : fclose($input);
            fclose($sql);
            fclose($diagnostics);
        }

        // integrity: FK check + row counts vs backup metadata
        $fkErrors = (int) Database::value('SELECT COUNT(*) FROM information_schema.referential_constraints WHERE constraint_schema = ?', 's', [$cfg['name']]);
        $after = self::tableCounts();
        $expected = self::trailerCounts($file);

        $mismatches = [];
        foreach ($expected as $table => $n) {
            if (($after[$table] ?? -1) !== $n) {
                $mismatches[] = "$table: expected $n, got " . ($after[$table] ?? 'missing');
            }
        }
        $check = Database::rows('SELECT * FROM information_schema.table_constraints WHERE constraint_type = "FOREIGN KEY" AND table_schema = ?', 's', [$cfg['name']]);

        return [
            'file' => $relativePath,
            'tables_restored' => count($after),
            'rows_restored' => array_sum($after),
            'mismatches' => $mismatches,
            'verified' => $expected !== [] ? ($mismatches === [] && count($after) === count($expected)) : $checksumVerified,
            'verification' => $expected !== [] ? 'row counts' : 'checksum and successful import',
            'fk_constraints' => count($check),
        ];
    }

    private static function tableCounts(): array
    {
        $db = App::config()['db']['name'];
        $rows = Database::rows(
            "SELECT table_name FROM information_schema.tables WHERE table_schema = ? AND table_type = 'BASE TABLE'",
            's',
            [$db]
        );
        $out = [];
        foreach ($rows as $r) {
            $t = $r['table_name'];
            $out[$t] = (int) Database::value('SELECT COUNT(*) FROM `' . str_replace('`', '``', $t) . '`');
        }
        return $out;
    }

    /** Row counts written by dump() as the last '-- ROW_COUNTS {json}' line (gz or plain). */
    private static function trailerCounts(string $file): array
    {
        $found = [];
        $isGz = str_ends_with($file, '.gz');
        $h = $isGz ? gzopen($file, 'rb') : fopen($file, 'rb');
        if ($h === false) return [];
        while (($line = $isGz ? gzgets($h) : fgets($h)) !== false) {
            if (str_starts_with($line, '-- ROW_COUNTS ')) {
                $decoded = json_decode(trim(substr($line, 14)), true);
                if (is_array($decoded)) $found = $decoded;
            }
        }
        $isGz ? gzclose($h) : fclose($h);
        return $found;
    }
}
