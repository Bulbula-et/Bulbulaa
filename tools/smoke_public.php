<?php
declare(strict_types=1);

/**
 * Bulbula — run the public read paths without a browser (CLI only).
 *
 *     php tools/smoke_public.php
 *
 * Why this exists: a "Something went wrong" page means an exception escaped the
 * request, and the browser is told nothing but a request id. The log has the
 * cause, but on a host without shell access reading it is awkward — and the
 * health check cannot see it either, because a health check inspects the
 * deployment while this reproduces the request.
 *
 * Every step below is a query the public site really runs. The first failing
 * step prints the exception class, its message, the file and line, and — for
 * database errors — the SQLSTATE, the driver code (1054 unknown column, 1064
 * syntax error, 1146 missing table) and the first 400 characters of the
 * statement that failed. That is the whole diagnosis.
 *
 * Nothing is written and no customer data is printed. Exit 0 = every public
 * path works, 1 = at least one failed.
 */

use Bulbula\Core\Config;
use Bulbula\Repositories\AreaRepository;
use Bulbula\Repositories\BranchRepository;
use Bulbula\Repositories\TaxonomyRepository;
use Bulbula\Services\DiscoveryService;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BULBULA_ROOT', dirname(__DIR__));

require_once BULBULA_ROOT . '/vendor/autoload.php';
require_once BULBULA_ROOT . '/src/Core/Autoloader.php';
\Bulbula\Core\Autoloader::register(BULBULA_ROOT . '/src');
Config::load(BULBULA_ROOT . '/config/env.json');

$failures = 0;

/**
 * @param callable():mixed $step
 */
function probe(string $label, callable $step): mixed
{
    global $failures;
    $started = microtime(true);
    try {
        $value = $step();
        $took  = number_format((microtime(true) - $started) * 1000, 1);
        $count = is_array($value) ? count($value) : null;
        printf("\033[32mPASS\033[0m %-46s %8s ms%s\n", $label, $took, $count === null ? '' : "  ({$count} rows)");
        return $value;
    } catch (Throwable $e) {
        $failures++;
        printf("\033[31mFAIL\033[0m %-46s %8s ms\n", $label, number_format((microtime(true) - $started) * 1000, 1));
        printf("       %s: %s\n", $e::class, $e->getMessage());
        printf("       at %s:%d\n", $e->getFile(), $e->getLine());

        if ($e instanceof PDOException) {
            $info = $e->errorInfo ?? [];
            printf("       SQLSTATE %s, driver code %s\n", (string) ($info[0] ?? '?'), (string) ($info[1] ?? '?'));
            foreach (['1054' => 'unknown column — the database is older than the deployed code, run the patches in database/patches',
                      '1064' => 'syntax error — this file is not the one that was tested; check the deployment',
                      '1146' => 'missing table — the schema was never imported into this database',
                      '1045' => 'access denied — database user or password',
                      '1049' => 'unknown database — database.database is wrong'] as $code => $hint) {
                if ((string) ($info[1] ?? '') === $code) {
                    printf("       -> %s\n", $hint);
                }
            }
        }
        return null;
    }
}

echo 'Bulbula public smoke test — ' . date('Y-m-d H:i:s') . "\n";
echo 'database: ' . (string) Config::get('database.driver', 'mysql')
    . ' / ' . (string) Config::get('database.database', '') . "\n";
echo str_repeat('-', 96) . "\n";

$repo = new BranchRepository();

probe('connect to the database', static fn (): array => [
    \Bulbula\Core\Database::fetchOne('SELECT 1 AS ok') ?? [],
]);

probe('taxonomy tree (home sidebar)', static fn (): array => (new TaxonomyRepository())->getFullTree(true));
probe('areas (home sidebar)', static fn (): array => (new AreaRepository())->listAll(true));

$home = probe('home listings, 9 rows (the listing SELECT)', static fn (): array => $repo->listPublishedForHome(9));
probe('home listings, SALE', static fn (): array => $repo->listPublishedForHome(6, 'SALE'));
probe('home listings, RENT', static fn (): array => $repo->listPublishedForHome(6, 'RENT'));

// A working query over an empty catalogue is green and useless: the page renders
// with nothing on it. Say so instead of letting PASS imply a healthy site.
if (is_array($home) && $home === []) {
    printf("\033[33mWARN\033[0m %-46s %s\n", 'catalogue is empty', 'no public listings — run php tools/catalogue_report.php');
}

probe('full home payload', static fn (): array => (new DiscoveryService())->getHomePayload('WEB', null));
probe('search "house"', static fn (): array => $repo->searchOrganic('house'));
probe('autocomplete "a"', static fn (): array => $repo->autocompleteSuggestions('a'));

if (is_array($home) && isset($home[0]['business_slug'], $home[0]['branch_slug'])) {
    $businessSlug = (string) $home[0]['business_slug'];
    $branchSlug   = (string) $home[0]['branch_slug'];
    probe('branch profile page', static fn (): array => (new DiscoveryService())
        ->getBranchProfilePayload($businessSlug, $branchSlug, 'WEB', null) ?? []);
} else {
    printf("\033[33mSKIP\033[0m %-46s %s\n", 'branch profile page', 'no published listing to open');
}

probe('sitemap query', static fn (): array => $repo->listForSitemap(2000));

echo str_repeat('-', 96) . "\n";
if ($failures === 0) {
    echo "OK — every public read path answered.\n";
    exit(0);
}

echo "{$failures} step(s) failed. The first pile of output above is the cause of the\n"
    . "\"Something went wrong\" page; the request id in the browser points at the same\n"
    . "exception in storage/logs (php tools/log_lookup.php <request-id>).\n";
exit(1);
