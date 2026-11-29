<?php
declare(strict_types=1);

/**
 * Bulbula.et — explain one "Something went wrong" page (CLI only).
 *
 *     php tools/log_lookup.php <request-id>
 *     php tools/log_lookup.php              (last failure in the log)
 *
 * The public error page shows a request id and nothing else, deliberately:
 * stack traces and SQL must never reach a browser. This prints the part that
 * actually identifies the fault — exception class, file, line, HTTP path and,
 * for database errors, the SQLSTATE and driver code (1054 = unknown column,
 * 1146 = missing table). No credentials, no row data.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BULBULA_ROOT', dirname(__DIR__));

$requestId = trim((string) ($argv[1] ?? ''));
if ($requestId !== '' && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $requestId) !== 1) {
    fwrite(STDERR, "That does not look like a request id.\n");
    exit(2);
}

$logDir = BULBULA_ROOT . '/storage/logs';
$files = glob($logDir . '/bulbula*.log') ?: [];
if ($files === []) {
    fwrite(STDERR, "No log files found in {$logDir}.\n");
    exit(1);
}
sort($files);

$matches = [];
foreach ($files as $file) {
    $handle = @fopen($file, 'rb');
    if ($handle === false) continue;
    while (($line = fgets($handle)) !== false) {
        $line = trim($line);
        if ($line === '' || !str_contains($line, '"exception"')) continue;
        $entry = json_decode($line, true);
        if (!is_array($entry)) continue;
        // Monolog keeps our context in its own object; older lines wrote the id
        // at the top level. Accept either.
        $entryId = (string) ($entry['request_id'] ?? $entry['context']['request_id'] ?? '');
        if ($requestId !== '' && $entryId !== $requestId) continue;
        if ($requestId === '' && strtolower((string) ($entry['level_name'] ?? $entry['level'] ?? '')) !== 'error') continue;
        $matches[] = $entry;
    }
    fclose($handle);
}

if ($matches === []) {
    echo $requestId === ''
        ? "No error entries in the log yet.\n"
        : "No entry with request id {$requestId}. It may have been rotated away, or the failure happened before logging started.\n";
    exit(1);
}
if ($requestId === '') $matches = [end($matches)];

$codes = [
    1054 => 'unknown column — the database is older than the code; run php database/migrate.php migrate',
    1146 => 'missing table — run php database/migrate.php migrate',
    1452 => 'foreign key constraint failed — a referenced row is missing',
    1451 => 'row is still referenced by other records',
    2002 => 'database server unreachable',
    1045 => 'database credentials rejected',
];

foreach ($matches as $entry) {
    $exception = (array) ($entry['exception'] ?? []);
    $context   = (array) ($entry['context'] ?? $entry);
    printf("request   %s\n", (string) ($entry['request_id'] ?? $context['request_id'] ?? '?'));
    printf("when      %s\n", (string) ($entry['datetime'] ?? $entry['timestamp'] ?? '?'));
    printf("where     %s %s\n", (string) ($context['method'] ?? '?'), (string) ($context['path'] ?? '?'));
    printf("class     %s\n", (string) ($exception['class'] ?? '?'));
    printf("file      %s:%s\n", (string) ($exception['file'] ?? '?'), (string) ($exception['line'] ?? '?'));
    $state = (string) ($exception['sqlstate'] ?? '');
    $code  = (int) ($exception['driver_code'] ?? 0);
    if ($state !== '' || $code !== 0) {
        printf("database  SQLSTATE %s · driver %d%s\n", $state === '' ? '-' : $state, $code,
            isset($codes[$code]) ? ' — ' . $codes[$code] : '');
    }
    $trace = array_slice((array) ($exception['trace'] ?? []), 0, 12);
    if ($trace !== []) {
        echo "trace\n";
        foreach ($trace as $frame) {
            printf("          %s%s%s()  %s:%s\n",
                (string) ($frame['class'] ?? ''), (string) ($frame['class'] ?? '') === '' ? '' : '::',
                (string) ($frame['function'] ?? ''), (string) ($frame['file'] ?? ''), (string) ($frame['line'] ?? ''));
        }
    }
    echo str_repeat('-', 78), "\n";
}

exit(0);
