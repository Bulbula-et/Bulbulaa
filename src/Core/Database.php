<?php
declare(strict_types=1);

namespace Bulbula\Core;

use PDO;
use PDOException;

/**
 * Shared-Hosting Safe PDO Database Wrapper.
 * - Uses non-persistent connections (`PDO::ATTR_PERSISTENT => false`) so shared hosting
 *   `max_user_connections` is never exhausted by hung idle processes.
 * - Disables emulated prepares (`PDO::ATTR_EMULATE_PREPARES => false`) for true SQLi defense.
 */
final class Database
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        return self::connection();
    }

    public static function connection(): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        $driver   = (string) Config::get('database.driver', 'mysql');
        $host     = (string) Config::get('database.host', '127.0.0.1');
        $port     = (int) Config::get('database.port', 3306);
        $dbName   = (string) Config::get('database.database', 'bulbula_v1');
        $username = (string) Config::get('database.username', 'root');
        $password = (string) Config::get('database.password', '');
        $charset  = (string) Config::get('database.charset', 'utf8mb4');

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_PERSISTENT         => false, // CRITICAL on shared hosting: never hold open connections
        ];

        if ($driver === 'sqlite') {
            $sqlitePath = BULBULA_ROOT . '/' . ltrim((string) Config::get('database.sqlite_fallback_path', 'storage/bulbula_v1.sqlite'), '/');
            if (!is_file($sqlitePath) && is_file(BULBULA_ROOT . '/database/init_sqlite.php')) {
                require BULBULA_ROOT . '/database/init_sqlite.php';
            }
            self::$pdo = new PDO('sqlite:' . $sqlitePath, null, null, $options);
            self::$pdo->exec('PRAGMA foreign_keys = ON; PRAGMA journal_mode = WAL;');
            return self::$pdo;
        }

        try {
            $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $dbName, $charset);
            self::$pdo = new PDO($dsn, $username, $password, $options);
        } catch (PDOException $e) {
            // Automatic fallback to local SQLite in dev/preview if MySQL daemon is not running
            if ((string) Config::get('app.env', 'production') !== 'production') {
                $sqlitePath = BULBULA_ROOT . '/' . ltrim((string) Config::get('database.sqlite_fallback_path', 'storage/bulbula_v1.sqlite'), '/');
                if (!is_file($sqlitePath) && is_file(BULBULA_ROOT . '/database/init_sqlite.php')) {
                    require BULBULA_ROOT . '/database/init_sqlite.php';
                }
                self::$pdo = new PDO('sqlite:' . $sqlitePath, null, null, $options);
                self::$pdo->exec('PRAGMA foreign_keys = ON; PRAGMA journal_mode = WAL;');
                return self::$pdo;
            }
            throw $e;
        }

        return self::$pdo;
    }

    /**
     * True only when the live schema really has the column. Code can ship ahead
     * of a migration (shared hosting is not always upgraded in the same breath
     * as the files), so anything that names a fresh column asks first instead of
     * turning the whole page into "Something went wrong".
     */
    public static function columnExists(string $table, string $column): bool
    {
        static $memo = [];
        $table  = (string) preg_replace('/[^A-Za-z0-9_]/', '', $table);
        $column = (string) preg_replace('/[^A-Za-z0-9_]/', '', $column);
        if ($table === '' || $column === '') return false;
        $key = strtolower($table) . '.' . strtolower($column);
        if (array_key_exists($key, $memo)) return $memo[$key];

        try {
            $connection = self::connection();
            if ((string) $connection->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                foreach (self::fetchAll('PRAGMA table_info(' . $table . ')') as $row) {
                    if (strcasecmp((string) ($row['name'] ?? ''), $column) === 0) return $memo[$key] = true;
                }
                return $memo[$key] = false;
            }
            // SHOW is issued directly (not as a prepared statement) and the
            // identifier is whitelisted above, so nothing user-supplied is
            // concatenated here.
            $found = $connection->query('SHOW COLUMNS FROM `' . $table . '` LIKE ' . $connection->quote($column))->fetchColumn();
            return $memo[$key] = $found !== false && $found !== null;
        } catch (\Throwable $e) {
            // Introspection must never be the reason a page fails.
            return $memo[$key] = false;
        }
    }

    public static function fetchAll(string $sql, array $params = []): array
    {
        $stmt = self::connection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public static function fetchOne(string $sql, array $params = []): ?array
    {
        $stmt = self::connection()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public static function execute(string $sql, array $params = []): int
    {
        $stmt = self::connection()->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    public static function insert(string $sql, array $params = []): int
    {
        $pdo = self::connection();
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return (int) $pdo->lastInsertId();
    }

    public static function transaction(callable $callback): mixed
    {
        $pdo = self::connection();
        $pdo->beginTransaction();
        try {
            $result = $callback($pdo);
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    public static function disconnect(): void
    {
        self::$pdo = null;
    }
}
