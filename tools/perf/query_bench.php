<?php
declare(strict_types=1);

/**
 * Bulbula — hot-path query bench against the configured database (CLI only).
 *
 *     php tools/perf/query_bench.php [--runs=150]
 *
 * The companion tools/perf/query_bench.mjs measures the same statements in
 * SQLite-in-WebAssembly without a PHP runtime. That is enough to see the shape
 * of a query, not the cost of it: production is MySQL, with the indexes the
 * schema declares. This script runs the numbers on the real host.
 *
 * It reads the listing SELECT out of BranchRepository itself (via the private
 * `publicSelect()`), so the bench cannot drift away from the code it judges.
 *
 * Read-only: every statement is a SELECT / EXPLAIN, and the script refuses
 * anything but a CLI call. Exit code 0 = bench ran, 1 = it could not.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BULBULA_ROOT', dirname(__DIR__, 2));

require BULBULA_ROOT . '/vendor/autoload.php';
require BULBULA_ROOT . '/src/Core/Autoloader.php';
\Bulbula\Core\Autoloader::register(BULBULA_ROOT . '/src');
\Bulbula\Core\Config::load(BULBULA_ROOT . '/config/env.json');

use Bulbula\Core\Database;
use Bulbula\Repositories\BranchRepository;

$options = getopt('', ['runs::']);
$runs    = max(10, (int) ($options['runs'] ?? 150));

function ms(int $nanoseconds): string
{
    return number_format($nanoseconds / 1e6, 3);
}

function percentile(array $samples, float $p): int
{
    sort($samples);
    $index = (int) floor((count($samples) - 1) * $p);
    return $samples[$index];
}

$pdo    = Database::pdo();
$driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

$base = (new ReflectionMethod(BranchRepository::class, 'publicSelect'))->invoke(null);
if (!is_string($base) || $base === '') {
    fwrite(STDERR, "could not read the listing select from BranchRepository\n");
    exit(1);
}

$withoutCover = preg_replace('/\(\s*SELECT m\.file_path[\s\S]*?\) AS cover_image_url/', 'NULL AS cover_image_url', $base, 1);
if (!is_string($withoutCover) || $withoutCover === $base) {
    fwrite(STDERR, "cover-image subquery not located — the bench would lie\n");
    exit(1);
}

$active = "(br.publication_status = 'PUBLISHED'"
    . " AND br.availability_status IN ('AVAILABLE','RESERVED')"
    . " AND (br.expires_at IS NULL OR br.expires_at > CURRENT_TIMESTAMP))";

$queries = [
    'listing page (24 rows, with cover)'      => $base . " WHERE {$active} ORDER BY br.published_at DESC, br.id DESC LIMIT 24",
    'listing page (24 rows, no cover)'        => $withoutCover . " WHERE {$active} ORDER BY br.published_at DESC, br.id DESC LIMIT 24",
    'home featured (9 rows, with cover)'      => $base . " WHERE {$active} ORDER BY br.published_at DESC, br.id DESC LIMIT 9",
    'column probe (schema introspection)'     => $driver === 'sqlite' ? 'PRAGMA table_info(categories)' : 'SHOW COLUMNS FROM `categories` LIKE \'image_path\'',
    'production guard (staff scan)'           => 'SELECT email, role, password_hash, totp_enabled, totp_secret_enc FROM staff_users WHERE is_active = 1',
    'dashboard totals (7 scalar subqueries)'  => "SELECT
      (SELECT COUNT(*) FROM branches WHERE publication_status = 'PUBLISHED') AS published_branches,
      (SELECT COUNT(*) FROM branches WHERE publication_status = 'PUBLISHED' AND is_verified = 1) AS verified_branches,
      (SELECT COUNT(*) FROM branches WHERE publication_status IN ('DRAFT', 'PENDING_QC')) AS draft_or_qc_branches,
      (SELECT COUNT(*) FROM reviews WHERE status = 'PENDING_MODERATION') AS pending_reviews,
      (SELECT COUNT(*) FROM public_reports WHERE workflow_status = 'OPEN') AS open_reports,
      (SELECT COALESCE(SUM(profile_views), 0) FROM branch_daily_analytics) AS total_profile_views,
      (SELECT COALESCE(SUM(action_call_clicks + action_map_clicks + action_website_clicks), 0) FROM branch_daily_analytics) AS total_contact_actions",
    'dashboard top branches (group by)'       => "SELECT br.branch_name_en, bz.name_en AS business_name_en,
      SUM(bda.profile_views) AS views, SUM(bda.action_call_clicks) AS calls, SUM(bda.action_map_clicks) AS directions
    FROM branch_daily_analytics bda
    INNER JOIN branches br ON br.id = bda.branch_id
    INNER JOIN businesses bz ON bz.id = br.business_id
    GROUP BY bda.branch_id, br.branch_name_en, bz.name_en ORDER BY views DESC LIMIT 10",
];

$counts = [];
foreach (['branches', 'businesses', 'media_assets', 'branch_daily_analytics'] as $table) {
    $counts[$table] = (int) Database::fetchOne('SELECT COUNT(*) AS c FROM ' . $table)['c'];
}

printf("driver: %s   runs: %d\n", $driver, $runs);
printf(
    "rows: branches %d, businesses %d, media_assets %d, analytics %d\n\n",
    $counts['branches'], $counts['businesses'], $counts['media_assets'], $counts['branch_daily_analytics']
);
printf("%-42s %12s %12s\n", 'query', 'median ms', 'p95 ms');
printf("%s\n", str_repeat('-', 68));

$results = [];
foreach ($queries as $label => $sql) {
    $statement = $pdo->prepare($sql);
    if ($statement === false) {
        printf("%-42s %12s\n", $label, 'PREPARE FAILED');
        continue;
    }
    // Warm the statement cache and the buffer pool before timing.
    for ($i = 0; $i < 10; $i++) {
        $statement->execute();
        $statement->fetchAll();
    }

    $samples = [];
    for ($i = 0; $i < $runs; $i++) {
        $start = hrtime(true);
        $statement->execute();
        $statement->fetchAll();
        $samples[] = hrtime(true) - $start;
    }

    $median = percentile($samples, 0.5);
    $p95    = percentile($samples, 0.95);
    $results[$label] = $median;
    printf("%-42s %12s %12s\n", $label, ms($median), ms($p95));
}

if (isset($results['listing page (24 rows, with cover)'], $results['listing page (24 rows, no cover)'])) {
    $with    = $results['listing page (24 rows, with cover)'];
    $without = $results['listing page (24 rows, no cover)'];
    $delta   = $with - $without;
    printf(
        "\ncover subquery cost: %s ms per 24-row page (%.2fx)\n",
        ms($delta),
        $without > 0 ? $with / $without : 0.0
    );
}

echo "\nplans:\n";
foreach (['listing page (24 rows, with cover)', 'dashboard totals (7 scalar subqueries)'] as $label) {
    $sql   = $queries[$label];
    $plan  = $driver === 'sqlite' ? 'EXPLAIN QUERY PLAN ' . $sql : 'EXPLAIN ' . $sql;
    echo '- ' . $label . ":\n";
    foreach (Database::fetchAll($plan) as $row) {
        $flat = array_map(static fn ($v) => is_scalar($v) ? (string) $v : json_encode($v), $row);
        echo '    ' . implode(' | ', $flat) . "\n";
    }
}

exit(0);
