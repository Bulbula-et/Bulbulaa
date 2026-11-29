<?php
declare(strict_types=1);

/**
 * Bulbula Brokers — clear the catalogue (CLI only).
 *
 * Removes every listing and every category, plus everything that hangs off them
 * (brokers/agencies, authority records, media, reviews, sponsorships, saved
 * items, analytics). Staff accounts, customers, audit history, email templates
 * and — unless asked — the areas stay exactly as they are.
 *
 *     php tools/reset_catalogue.php                 # dry run: what would be removed
 *     php tools/reset_catalogue.php --force         # do it
 *     php tools/reset_catalogue.php --force --with-areas
 *
 * Deletion runs in one transaction, children first, so the foreign keys that
 * use ON DELETE RESTRICT are satisfied without disabling checks.
 */

use Bulbula\Core\Config;
use Bulbula\Core\Database;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BULBULA_ROOT', dirname(__DIR__));

require_once BULBULA_ROOT . '/src/Core/Autoloader.php';
\Bulbula\Core\Autoloader::register(BULBULA_ROOT . '/src');
Config::load(BULBULA_ROOT . '/config/env.json');

/** @return array<string,string> */
function resetArguments(array $argv): array
{
    $options = [];
    foreach (array_slice($argv, 1) as $argument) {
        if (str_starts_with($argument, '--')) {
            $argument = substr($argument, 2);
            $parts = explode('=', $argument, 2);
            $options[$parts[0]] = $parts[1] ?? '';
        }
    }
    return $options;
}

/**
 * Ordered exactly as the foreign keys allow: dependants first, then listings,
 * then the brokers they belong to, then categories (subcategories before
 * parents, because categories.parent_id is ON DELETE RESTRICT).
 *
 * @return list<array{0:string,1:string,2:string}> [table, label, where]
 */
function resetPlan(bool $withAreas): array
{
    $plan = [
        ['review_appeal_decisions', 'Review appeal decisions', ''],
        ['review_appeals', 'Review appeals', ''],
        ['public_reports', 'Public reports', ''],
        ['reviews', 'Customer reviews', ''],
        ['verification_reviews', 'Verification / QC reviews', ''],
        ['media_assets', 'Photos and media', ''],
        ['listing_status_history', 'Listing history', ''],
        ['branch_daily_analytics', 'Listing analytics', ''],
        ['sponsorship_daily_metrics', 'Sponsored metrics', ''],
        ['sponsorship_campaigns', 'Sponsored campaigns', ''],
        ['customer_saved_businesses', 'Saved listings', ''],
        ['branches', 'Listings', ''],
        ['business_permissions', 'Authority records', ''],
        ['business_secondary_categories', 'Secondary categories', ''],
        ['businesses', 'Brokers / agencies', ''],
        ['category_aliases', 'Category aliases', ''],
        ['categories', 'Subcategories', 'WHERE parent_id IS NOT NULL'],
        ['categories', 'Primary categories', 'WHERE parent_id IS NULL'],
        ['search_query_logs', 'Search query log', ''],
    ];

    if ($withAreas) {
        $plan[] = ['area_aliases', 'Area aliases', ''];
        $plan[] = ['areas', 'Areas / corridors', ''];
    }

    return $plan;
}

function countRows(string $table, string $where = ''): int
{
    return (int) (Database::fetchOne("SELECT COUNT(*) AS n FROM {$table} {$where}")['n'] ?? 0);
}

$options = resetArguments($argv);
$force = array_key_exists('force', $options);
$withAreas = array_key_exists('with-areas', $options);
$plan = resetPlan($withAreas);

echo "Bulbula Brokers — catalogue reset\n";
echo str_repeat('=', 34) . "\n";

$counts = [];
$total = 0;
foreach ($plan as [$table, $label, $where]) {
    $count = countRows($table, $where);
    $counts[] = [$label, $table, $count];
    $total += $count;
}

foreach ($counts as [$label, $table, $count]) {
    printf("  %-28s %-32s %6d\n", $label, $table, $count);
}
printf("  %-28s %-32s %6d\n", 'TOTAL ROWS', '', $total);

echo "\nKept untouched: staff users, customers, audit log, privacy requests,\n";
echo "email templates, sessions.";
echo $withAreas ? "\nAreas will ALSO be removed (re-seed them afterwards).\n" : "\nAreas (locations) are kept — pass --with-areas to clear them too.\n";

if (!$force) {
    echo "\nDry run. Nothing was deleted.\n";
    echo "Run again with --force to delete the rows listed above.\n";
    exit(0);
}

if ($total === 0) {
    echo "\nNothing to delete.\n";
    exit(0);
}

$pdo = Database::pdo();
$pdo->beginTransaction();

try {
    $deleted = 0;
    foreach ($plan as [$table, $label, $where]) {
        $before = countRows($table, $where);
        Database::execute("DELETE FROM {$table} {$where}");
        $deleted += $before;
    }
    $pdo->commit();
} catch (\Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "\nReset aborted, nothing was deleted: " . $exception->getMessage() . "\n");
    exit(1);
}

echo "\nDeleted {$deleted} rows across " . count($plan) . " steps.\n";

\Bulbula\Core\Cache::invalidateTags(['categories', 'branches', 'areas', 'reviews', 'campaigns']);
echo "Caches invalidated.\n";
echo "\nNext: create the property / vehicle / land categories, then add listings.\n";
