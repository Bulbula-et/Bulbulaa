<?php
declare(strict_types=1);

/**
 * Bulbula.et — deployment health check (CLI only).
 *
 *     php tools/healthcheck.php
 *
 * Answers the question behind a "Something went wrong / reference request …"
 * page: is this PHP build, this deployment and this database actually able to
 * serve the application? It never prints credentials.
 *
 * Exit code 0 = every check passed, 1 = at least one failure.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BULBULA_ROOT', dirname(__DIR__));

$failures = 0;
$warnings = 0;

function line(string $status, string $label, string $detail = ''): void
{
    $colour = match ($status) {
        'PASS' => "\033[32m", 'FAIL' => "\033[31m", 'WARN' => "\033[33m", default => '',
    };
    printf("%s%-4s\033[0m %-46s %s\n", $colour, $status, $label, $detail);
}

function check(string $label, bool $ok, string $detail = '', bool $warnOnly = false): void
{
    global $failures, $warnings;
    if ($ok) {
        line('PASS', $label, $detail);
        return;
    }
    if ($warnOnly) {
        $warnings++;
        line('WARN', $label, $detail);
        return;
    }
    $failures++;
    line('FAIL', $label, $detail);
}

echo "Bulbula.et health check — " . date('Y-m-d H:i:s') . "\n";
echo str_repeat('-', 96) . "\n";

/* 1. PHP runtime ----------------------------------------------------------- */
check('PHP version >= 8.2', PHP_VERSION_ID >= 80200, PHP_VERSION);
foreach (['pdo', 'mbstring', 'json', 'openssl', 'sodium', 'fileinfo', 'curl', 'gd'] as $ext) {
    check("extension: {$ext}", extension_loaded($ext), extension_loaded($ext) ? '' : 'not loaded');
}
check('pdo_mysql driver', in_array('mysql', PDO::getAvailableDrivers(), true), implode(',', PDO::getAvailableDrivers()));
check('pdo_sqlite driver', in_array('sqlite', PDO::getAvailableDrivers(), true), implode(',', PDO::getAvailableDrivers()), true);

/* 2. Dependencies ---------------------------------------------------------- */
$autoload = BULBULA_ROOT . '/vendor/autoload.php';
check('vendor/autoload.php', is_file($autoload), is_file($autoload) ? '' : 'run composer install');
if (is_file($autoload)) {
    require_once $autoload;
}
require_once BULBULA_ROOT . '/src/Core/Autoloader.php';
\Bulbula\Core\Autoloader::register(BULBULA_ROOT . '/src');

foreach (['Monolog\\Logger', 'PHPMailer\\PHPMailer\\PHPMailer', 'Google\\Client', 'RobThree\\Auth\\TwoFactorAuth'] as $class) {
    check("library: {$class}", class_exists($class), class_exists($class) ? '' : 'missing from vendor/');
}

/* 3. Configuration --------------------------------------------------------- */
$configFile = BULBULA_ROOT . '/config/env.json';
check('config/env.json', is_file($configFile));
$localFile = BULBULA_ROOT . '/config/env.local.json';
check('config/env.local.json', is_file($localFile), is_file($localFile) ? '' : 'using shipped defaults', true);

\Bulbula\Core\Config::load($configFile);

$env    = (string) \Bulbula\Core\Config::get('app.env', 'development');
$debug  = (bool) \Bulbula\Core\Config::get('app.debug', false);
$driver = (string) \Bulbula\Core\Config::get('database.driver', 'mysql');

line('INFO', 'app.env', $env);
line('INFO', 'app.debug', $debug ? 'true' : 'false');
line('INFO', 'app.url', (string) \Bulbula\Core\Config::get('app.url', ''));
line('INFO', 'database.driver', $driver);
line('INFO', 'database.database', (string) \Bulbula\Core\Config::get('database.database', ''));

check('production config is safe', $env !== 'production' || \Bulbula\Core\Config::productionProblems() === [],
    implode(' | ', \Bulbula\Core\Config::productionProblems()));
if ($env === 'production') {
    check('production uses MySQL', $driver === 'mysql', $driver);
    check('production debug off', !$debug, $debug ? 'app.debug must be false in production' : '');
}

// A public address served with a development profile means preview features are
// live: one-time sign-in codes are printed on screen and debug detail is exposed.
$publicHost = strtolower((string) parse_url((string) \Bulbula\Core\Config::get('app.url', ''), PHP_URL_HOST));
$localHosts = ['', 'localhost', '127.0.0.1', '::1', '[::1]'];
$isLocalHost = in_array($publicHost, $localHosts, true)
    || str_ends_with($publicHost, '.test')
    || str_ends_with($publicHost, '.local')
    || preg_match('/^10\.|^192\.168\.|^172\.(1[6-9]|2[0-9]|3[01])\./', $publicHost) === 1;
if ($env !== 'production' && !$isLocalHost) {
    check('deployment profile', false,
        'app.env is "' . $env . '" while app.url is ' . $publicHost . ' — the public site would run with preview features '
        . '(verification codes on screen). Set BULBULA_APP_ENV=production.', true);
} else {
    check('deployment profile', true, $env);
}

/* 3b. Media storage -------------------------------------------------------- */
// User-uploaded media lives outside the webroot and is streamed through the
// signed /media route; a writable storage root is mandatory for uploads.
$mediaRoot = \Bulbula\Services\MediaStore::root();
check('media storage root writable',
    (is_dir($mediaRoot) && is_writable($mediaRoot)) || (@mkdir($mediaRoot, 0755, true) && is_writable($mediaRoot)),
    $mediaRoot);

/* 4. Database -------------------------------------------------------------- */
$pdo = null;
try {
    $pdo = \Bulbula\Core\Database::pdo();
    $version = (string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
    check('database connection', true, "server {$version}");
} catch (Throwable $e) {
    check('database connection', false, $e::class . ': ' . substr($e->getMessage(), 0, 160));
}

if ($pdo !== null) {
    $requiredTables = [
        'system_gates', 'staff_users', 'categories', 'category_aliases', 'areas', 'area_aliases',
        'businesses', 'business_secondary_categories', 'business_permissions', 'branches', 'listing_status_history', 'verification_reviews',
        'media_assets', 'customers', 'customer_otp_tokens', 'customer_saved_businesses', 'reviews', 'review_appeals',
        'review_appeal_decisions', 'public_reports', 'privacy_requests', 'sponsorship_campaigns', 'branch_daily_analytics', 'sponsorship_daily_metrics',
        'search_query_logs', 'audit_logs',
    ];
    $present = [];
    try {
        $stmt = $pdo->query($driver === 'sqlite'
            ? "SELECT name FROM sqlite_master WHERE type='table'"
            : 'SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()');
        $present = array_map('strtolower', array_column($stmt->fetchAll(PDO::FETCH_ASSOC), $driver === 'sqlite' ? 'name' : 'table_name'));
    } catch (Throwable $e) {
        check('read table list', false, $e->getMessage());
    }
    $missing = array_values(array_diff($requiredTables, $present));
    check('all ' . count($requiredTables) . ' application tables', $missing === [],
        $missing === [] ? count($present) . ' tables found' : 'missing: ' . implode(', ', $missing));

    $legacyMedia = 0;
    try {
        $legacyMedia += (int) $pdo->query("SELECT COUNT(*) FROM media_assets WHERE file_path LIKE '/media/%'")->fetchColumn();
    } catch (Throwable $e) { /* table may differ on an older schema */ }
    try {
        $legacyMedia += (int) $pdo->query("SELECT COUNT(*) FROM categories WHERE image_path LIKE '/media/%'")->fetchColumn();
    } catch (Throwable $e) { /* categories.image_path may not exist yet */ }
    check('media paths migrated to storage keys', $legacyMedia === 0,
        $legacyMedia === 0
            ? 'all references use m: keys'
            : $legacyMedia . ' row(s) still reference legacy /media/ paths — run: php tools/media_migrate.php --apply',
        true);

    // Schema truth: the applied set is compared with the shipped files. This is
    // the check that would have caught the unloadable category-image migration,
    // and it is why a deployed code change can no longer outrun the schema
    // silently.
    try {
        $runner = new \Bulbula\Database\MigrationRunner($pdo);
        $rows = $runner->status();
        $pending = array_values(array_filter($rows, static fn (array $row): bool => $row['status'] !== 'APPLIED'));
        check('all ' . count($rows) . ' migrations applied', $pending === [],
            $pending === [] ? 'schema is current' : 'not applied: ' . implode(', ', array_column($pending, 'version')));
    } catch (Throwable $e) {
        check('migration set loads', false, $e::class . ': ' . substr($e->getMessage(), 0, 160));
    }

    // The live guard needs the database (staff credentials and the D-45 gate),
    // so it can only run here, after the connection is proven.
    if ($env === 'production') {
        $guardProblems = \Bulbula\Core\ProductionGuard::problems();
        check('production guard', $guardProblems === [], implode(' | ', $guardProblems));
    }

    foreach ([
        ['categories', 'listing_profile'],
        ['categories', 'image_path'],
        ['branches', 'offer_type'],
        ['branches', 'price_amount'],
        ['branches', 'availability_status'],
        ['branches', 'final_price_amount'],
    ] as [$table, $column]) {
        if (!in_array($table, $present, true)) {
            check("column {$table}.{$column}", false, 'table missing');
            continue;
        }
        try {
            $found = $driver === 'sqlite'
                ? in_array($column, array_column($pdo->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC), 'name'), true)
                : (bool) $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE " . $pdo->quote($column))->fetchColumn();
            check("column {$table}.{$column}", $found, $found ? '' : 'schema is older than this code');
        } catch (Throwable $e) {
            check("column {$table}.{$column}", false, $e->getMessage());
        }
    }

    // The listing statement is assembled from a string constant plus a schema
    // probe. A mistake in that assembly is a 500 on the home page and on every
    // catalogue view while every other check here still passes, so run it.
    try {
        $listingRows = (new \Bulbula\Repositories\BranchRepository())->listPublishedForHome(1);
        check('public listing query executes', true, count($listingRows) . ' row(s)');
    } catch (Throwable $e) {
        $driverCode = $e instanceof PDOException ? (string) ($e->errorInfo[1] ?? '') : '';
        check(
            'public listing query executes',
            false,
            $e::class . ($driverCode !== '' ? " [{$driverCode}]" : '') . ': '
            . substr($e->getMessage(), 0, 120) . ' — run php tools/smoke_public.php'
        );
    }

    foreach (['branches', 'staff_users', 'categories'] as $table) {
        if (!in_array($table, $present, true)) {
            continue;
        }
        try {
            $count = (int) $pdo->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
            line('INFO', "rows in {$table}", (string) $count);
            if ($table === 'staff_users' && $count === 0) {
                check('staff users exist', false, 'no staff account — the staff console cannot be used', true);
            }
        } catch (Throwable $e) {
            check("count {$table}", false, $e->getMessage());
        }
    }
}

/* 5. Writable storage ------------------------------------------------------ */
foreach (['storage/logs', 'storage/cache', 'storage/sessions', 'storage/rate_limits'] as $dir) {
    $path = BULBULA_ROOT . '/' . $dir;
    $ok = is_dir($path) && is_writable($path);
    check("writable {$dir}", $ok, $ok ? '' : 'chmod 0750 and correct owner');
}
check('storage/logs/bulbula.log readable', is_file(BULBULA_ROOT . '/storage/logs/bulbula.log'),
    'no log yet — the failure may predate logging', true);

echo str_repeat('-', 96) . "\n";
printf("%d failure(s), %d warning(s)\n", $failures, $warnings);
if ($failures > 0) {
    echo "\nFix the FAIL lines above, then reload the site.\n";
    echo "For a “Something went wrong” page, find the request id in storage/logs/bulbula.log:\n";
    echo "  grep -o '\"request_id\":\"[a-f0-9]*\"' storage/logs/bulbula.log | tail\n";
}
exit($failures > 0 ? 1 : 0);
