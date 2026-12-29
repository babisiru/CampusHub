<?php
/**
 * mysqli connection + helpers. Prepared statements only — no PDO (spec §3).
 */
final class Database
{
    private static ?mysqli $conn = null;

    public static function conn(): mysqli
    {
        if (self::$conn instanceof mysqli) {
            return self::$conn;
        }
        $cfg = App::config()['db'];
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $c = new mysqli();
        $c->options(MYSQLI_OPT_CONNECT_TIMEOUT, 10);
        if ($cfg['socket'] !== '') {
            // socket mode (local XAMPP / sandbox)
            $c->real_connect('localhost', $cfg['user'], $cfg['pass'], $cfg['name'], 0, $cfg['socket']);
        } else {
            $c->real_connect($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['name'], (int) $cfg['port']);
        }
        $c->set_charset($cfg['charset']);
        self::$conn = $c;
        return self::$conn;
    }

    /** Run a prepared statement; returns mysqli_result for SELECTs. */
    public static function run(string $sql, string $types = "", array $params = []): mysqli_result
    {
        $stmt = self::conn()->prepare($sql);
        if ($types) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        if ($result === false) {
            $result = true; // non-SELECT
        }
        return $result;
    }

    /** Prepared SELECT → all rows as assoc arrays. */
    public static function rows(string $sql, string $types = "", array $params = []): array
    {
        $res = self::run($sql, $types, $params);
        if ($res === true) return [];
        return $res->fetch_all(MYSQLI_ASSOC);
    }

    /** Prepared SELECT → first row or null. */
    public static function row(string $sql, string $types = "", array $params = []): ?array
    {
        $res = self::run($sql, $types, $params);
        if ($res === true) return null;
        $r = $res->fetch_assoc();
        return $r === null ? null : $r;
    }

    /** Prepared SELECT → single scalar value. */
    public static function value(string $sql, string $types = "", array $params = []): mixed
    {
        $row = self::row($sql, $types, $params);
        if ($row === null) return null;
        return reset($row);
    }

    /** Prepared INSERT/UPDATE/DELETE → affected rows. */
    public static function exec(string $sql, string $types = "", array $params = []): int
    {
        $stmt = self::conn()->prepare($sql);
        if ($types) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $n = $stmt->affected_rows;
        $stmt->close();
        return $n;
    }

    public static function insertId(): int
    {
        return (int) self::conn()->insert_id;
    }

    public static function begin(): void  { self::conn()->begin_transaction(); }
    public static function commit(): void { self::conn()->commit(); }
    public static function rollback(): void
    {
        try { self::conn()->rollback(); } catch (Throwable) { /* already closed */ }
    }

    /**
     * Run $fn inside a transaction; rollback + rethrow on any exception.
     * @template T @param callable():T $fn @return T
     */
    public static function tx(callable $fn): mixed
    {
        self::begin();
        try {
            $out = $fn();
            self::commit();
            return $out;
        } catch (Throwable $e) {
            self::rollback();
            throw $e;
        }
    }

    public static function lastError(): string
    {
        return self::conn()->error;
    }
}
