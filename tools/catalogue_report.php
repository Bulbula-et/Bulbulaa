<?php
declare(strict_types=1);

/**
 * Bulbula — why is the catalogue empty? (CLI only, read-only)
 *
 *     php tools/catalogue_report.php
 *
 * The public site only shows a branch when all three of these hold
 * (`BranchRepository::activeListingSql()`):
 *
 *     publication_status = 'PUBLISHED'
 *     availability_status IN ('AVAILABLE', 'RESERVED')
 *     expires_at IS NULL OR expires_at > NOW()
 *
 * A catalogue can be "empty" while the console is full of listings — every row
 * is simply failing one of those tests. This prints which one, per status, and
 * the reference data the home page needs. Nothing is written and no customer
 * data is read.
 */

use Bulbula\Core\Config;
use Bulbula\Core\Database;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BULBULA_ROOT', dirname(__DIR__));

require_once BULBULA_ROOT . '/vendor/autoload.php';
require_once BULBULA_ROOT . '/src/Core/Autoloader.php';
\Bulbula\Core\Autoloader::register(BULBULA_ROOT . '/src');
Config::load(BULBULA_ROOT . '/config/env.json');

function heading(string $text): void
{
    echo "\n" . $text . "\n" . str_repeat('-', min(96, max(24, strlen($text)))) . "\n";
}

function table(array $rows): void
{
    if ($rows === []) {
        echo "  (none)\n";
        return;
    }
    $headers = array_keys($rows[0]);
    $widths  = [];
    foreach ($headers as $h) {
        $widths[$h] = strlen((string) $h);
    }
    foreach ($rows as $row) {
        foreach ($headers as $h) {
            $widths[$h] = max($widths[$h], strlen((string) ($row[$h] ?? '')));
        }
    }
    foreach ($headers as $h) {
        printf('  %-' . $widths[$h] . 's', $h);
    }
    echo "\n";
    foreach ($headers as $h) {
        echo '  ' . str_repeat('-', $widths[$h]);
    }
    echo "\n";
    foreach ($rows as $row) {
        foreach ($headers as $h) {
            printf('  %-' . $widths[$h] . 's', (string) ($row[$h] ?? ''));
        }
        echo "\n";
    }
}

try {
    $pdo = Database::pdo();
} catch (Throwable $e) {
    fwrite(STDERR, 'database connection failed: ' . $e::class . ': ' . $e->getMessage() . "\n");
    exit(1);
}

echo 'Bulbula catalogue report — ' . date('Y-m-d H:i:s') . "\n";
echo 'database: ' . (string) Config::get('database.driver', 'mysql')
    . ' / ' . (string) Config::get('database.database', '') . "\n";

heading('1. Inventory');
table([[
    'branches'     => (int) Database::fetchOne('SELECT COUNT(*) AS c FROM branches')['c'],
    'businesses'   => (int) Database::fetchOne('SELECT COUNT(*) AS c FROM businesses')['c'],
    'categories'   => (int) Database::fetchOne('SELECT COUNT(*) AS c FROM categories')['c'],
    'areas'        => (int) Database::fetchOne('SELECT COUNT(*) AS c FROM areas')['c'],
    'media'        => (int) Database::fetchOne('SELECT COUNT(*) AS c FROM media_assets')['c'],
    'staff_users'  => (int) Database::fetchOne('SELECT COUNT(*) AS c FROM staff_users')['c'],
]]);

heading('2. Branches by publication / availability status');
table(Database::fetchAll(
    'SELECT publication_status, availability_status, COUNT(*) AS rows_count,
            SUM(CASE WHEN expires_at IS NOT NULL AND expires_at <= CURRENT_TIMESTAMP THEN 1 ELSE 0 END) AS expired_rows
       FROM branches
      GROUP BY publication_status, availability_status
      ORDER BY rows_count DESC'
));

heading('3. Why is each branch not public? (the three conditions)');
table(Database::fetchAll(
    "SELECT
        SUM(CASE WHEN publication_status = 'PUBLISHED' THEN 1 ELSE 0 END)                     AS published,
        SUM(CASE WHEN publication_status IS NULL
                   OR publication_status <> 'PUBLISHED' THEN 1 ELSE 0 END)                    AS not_published,
        SUM(CASE WHEN availability_status IN ('AVAILABLE','RESERVED') THEN 1 ELSE 0 END)      AS available,
        SUM(CASE WHEN availability_status IS NULL
                   OR availability_status NOT IN ('AVAILABLE','RESERVED') THEN 1 ELSE 0 END)  AS not_available,
        SUM(CASE WHEN expires_at IS NOT NULL AND expires_at <= CURRENT_TIMESTAMP THEN 1 ELSE 0 END) AS expired,
        SUM(CASE WHEN publication_status = 'PUBLISHED'
                  AND availability_status IN ('AVAILABLE','RESERVED')
                  AND (expires_at IS NULL OR expires_at > CURRENT_TIMESTAMP)
                 THEN 1 ELSE 0 END)                                                          AS public_now
       FROM branches"
));

heading('4. The rows themselves (newest 25)');
table(Database::fetchAll(
    'SELECT b.id, b.branch_name_en, b.publication_status, b.availability_status,
            b.expires_at, b.is_verified, b.published_at, bz.name_en AS business
       FROM branches b
       INNER JOIN businesses bz ON bz.id = b.business_id
      ORDER BY b.id DESC
      LIMIT 25'
));

heading('5. Reference data the home page needs');
table(Database::fetchAll('SELECT id, slug, name_en, parent_id, is_active FROM categories ORDER BY id LIMIT 25'));
table(Database::fetchAll('SELECT id, slug, name_en, is_active FROM areas ORDER BY id LIMIT 25'));

$public = (int) Database::fetchOne(
    "SELECT COUNT(*) AS c FROM branches
      WHERE publication_status = 'PUBLISHED'
        AND availability_status IN ('AVAILABLE','RESERVED')
        AND (expires_at IS NULL OR expires_at > CURRENT_TIMESTAMP)"
)['c'];

heading('Verdict');
if ($public > 0) {
    echo "  {$public} branch(es) are public right now — the catalogue has content.\n";
    echo "  If the home page still looks empty, the failure is in rendering, not data:\n";
    echo "  check the browser status with  curl -sS -o /dev/null -w '%{http_code}\\n' https://your-host/\n";
    exit(0);
}

echo "  No branch is public. The site is not broken — it has nothing to show.\n\n";
echo "  Fix one of these, in this order:\n";
echo "   1. If section 1 shows branches but section 4 shows them as DRAFT/PENDING_QC, publish them\n";
echo "      in the staff console (/staff/listings) or through quality control (/staff/qc).\n";
echo "   2. If section 1 shows 0 branches, the catalogue was never entered — start at /staff/listings.\n";
echo "   3. If section 5 shows no categories or areas, the reference data was never seeded:\n";
echo "      import database/seeds/seed_v1_pilot.sql (phpMyAdmin → Import).\n";
echo "   4. Only if 1–3 are already correct, publish in bulk (review the list from section 4 first):\n\n";
echo "        UPDATE branches\n";
echo "           SET publication_status = 'PUBLISHED',\n";
echo "               availability_status = 'AVAILABLE',\n";
echo "               published_at = COALESCE(published_at, CURRENT_TIMESTAMP)\n";
echo "         WHERE publication_status <> 'PUBLISHED';\n\n";
echo "      That is a data decision, not a code fix; nothing in this tool runs it.\n";
exit(1);
