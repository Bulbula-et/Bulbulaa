<?php
declare(strict_types=1);

namespace Bulbula\Services;

use Bulbula\Core\Config;
use Bulbula\Core\Database;
use Throwable;

/**
 * Read-only answers to "why did that page fail?" for the Administrator console.
 *
 * The public error page deliberately reveals nothing but a reference id. Until
 * now the only way to turn that id into a cause was a shell command over
 * storage/logs/bulbula.log, which is not available on every shared host. This
 * service exposes the same facts — schema state and recent error entries —
 * inside /staff/settings, and never reads anything but this application's own
 * log.
 */
final class DiagnosticsService
{
    /** Tables and columns the current code reads; a missing one is a pending migration. */
    private const EXPECTED = [
        ['table', 'staff_users', 'Staff authentication'],
        ['table', 'businesses', 'Businesses'],
        ['table', 'branches', 'Listings'],
        ['table', 'areas', 'Areas'],
        ['table', 'business_permissions', 'Authority to list'],
        ['table', 'verification_reviews', 'Quality-control records'],
        ['table', 'media_assets', 'Listing photographs'],
        ['table', 'reviews', 'Customer reviews'],
        ['table', 'public_reports', 'Report queue'],
        ['table', 'audit_logs', 'Audit trail'],
        ['table', 'branch_daily_analytics', 'Dashboard activity figures'],
        ['table', 'search_query_logs', 'Search demand figures'],
        ['column', 'categories.listing_profile', 'Category profile selector'],
        ['column', 'categories.image_path', 'Category cover image'],
        ['column', 'branches.offer_type', 'Listing offer type'],
        ['column', 'branches.publication_status', 'Publication state'],
        ['column', 'branches.availability_status', 'Inventory state'],
    ];

    /** @return array{database:string,server:string,driver:string,checks:array<int,array{label:string,ok:bool,detail:string}>,pending:int} */
    public function schemaStatus(): array
    {
        $database = (string) Config::get('database.database', '');
        $server = '';
        $driver = (string) Config::get('database.driver', 'mysql');

        try {
            $pdo = Database::pdo();
            $driver = (string) $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
            $server = (string) $pdo->getAttribute(\PDO::ATTR_SERVER_VERSION);
        } catch (Throwable $e) {
            $server = 'unavailable';
        }

        $checks = [];
        $pending = 0;
        foreach (self::EXPECTED as [$kind, $target, $label]) {
            if ($kind === 'table') {
                $ok = $this->tableExists($target);
                $detail = $ok ? 'table present' : 'table missing';
            } else {
                [$table, $column] = explode('.', $target, 2);
                $ok = Database::columnExists($table, $column);
                $detail = $ok ? 'column present' : 'column missing — run pending migrations';
            }
            if (!$ok) $pending++;
            $checks[] = ['label' => $label, 'ok' => $ok, 'detail' => $detail];
        }

        return ['database' => $database, 'server' => $server, 'driver' => $driver, 'checks' => $checks, 'pending' => $pending];
    }

    /**
     * Most recent exception entries, newest first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function recentErrors(int $limit = 8): array
    {
        $entries = [];
        foreach ($this->logLines() as $line) {
            $entry = $this->parseLine($line);
            if ($entry !== null) $entries[] = $entry;
        }

        return array_slice(array_reverse($entries), 0, max(1, min(50, $limit)));
    }

    /** @return array<string, mixed>|null */
    public function findError(string $requestId): ?array
    {
        $requestId = trim($requestId);
        if ($requestId === '' || preg_match('/^[A-Za-z0-9_-]{8,64}$/', $requestId) !== 1) return null;

        $found = null;
        foreach ($this->logLines() as $line) {
            $entry = $this->parseLine($line);
            if ($entry !== null && (string) ($entry['request_id'] ?? '') === $requestId) $found = $entry;
        }

        return $found;
    }

    /**
     * Last chunk of the current log file, one JSON entry per line.
     *
     * @return array<int, string>
     */
    private function logLines(): array
    {
        $root = defined('BULBULA_ROOT') ? BULBULA_ROOT : dirname(__DIR__, 2);
        $path = $root . '/storage/logs/bulbula.log';
        if (!is_file($path) || !is_readable($path)) return [];

        $size = (int) filesize($path);
        $window = 512 * 1024;
        $handle = @fopen($path, 'rb');
        if ($handle === false) return [];

        if ($size > $window) {
            fseek($handle, $size - $window);
            fgets($handle); // drop the partial first line
        }

        $lines = [];
        while (($line = fgets($handle)) !== false) {
            $line = trim($line);
            if ($line !== '' && str_contains($line, '"exception"')) $lines[] = $line;
        }
        fclose($handle);

        return $lines;
    }

    /** @return array<string, mixed>|null */
    private function parseLine(string $line): ?array
    {
        $entry = json_decode($line, true);
        if (!is_array($entry) || !isset($entry['exception']) || !is_array($entry['exception'])) return null;

        $context = is_array($entry['context'] ?? null) ? $entry['context'] : [];
        $exception = $entry['exception'];

        // Only these fields leave the log: no row data, no messages, no tokens.
        return [
            'request_id' => (string) ($context['request_id'] ?? $entry['request_id'] ?? ''),
            'datetime'   => (string) ($entry['datetime'] ?? ''),
            'method'     => (string) ($context['method'] ?? ''),
            'path'       => (string) ($context['path'] ?? ''),
            'class'      => (string) ($exception['class'] ?? ''),
            'file'       => (string) ($exception['file'] ?? ''),
            'line'       => (int) ($exception['line'] ?? 0),
            'sqlstate'   => (string) ($exception['sqlstate'] ?? ''),
            'driver_code'=> (int) ($exception['driver_code'] ?? 0),
            'reading'    => $this->explain((int) ($exception['driver_code'] ?? 0)),
        ];
    }

    private function explain(int $driverCode): string
    {
        return match ($driverCode) {
            1054 => 'Unknown column: the database is older than the deployed code. Run php database/migrate.php migrate (or import database/patches/*.sql).',
            1146 => 'Missing table: run pending migrations.',
            1452 => 'A referenced record does not exist.',
            1451 => 'The record is still referenced by other data.',
            1045 => 'The database rejected the configured credentials.',
            2002 => 'The database server could not be reached.',
            default => '',
        };
    }

    /** @return array<string, bool> lower-cased table name => present */
    private function tableNames(): array
    {
        static $cache = null;
        if ($cache !== null) return $cache;

        $cache = [];
        try {
            $pdo = Database::pdo();
            $sql = (string) $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'sqlite'
                ? "SELECT name FROM sqlite_master WHERE type='table'"
                : 'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()';
            foreach (Database::fetchAll($sql) as $row) {
                $name = (string) ($row['name'] ?? $row['table_name'] ?? $row['TABLE_NAME'] ?? '');
                if ($name !== '') $cache[strtolower($name)] = true;
            }
        } catch (Throwable $e) {
            $cache = [];
        }

        return $cache;
    }

    private function tableExists(string $table): bool
    {
        return isset($this->tableNames()[strtolower($table)]);
    }
}
