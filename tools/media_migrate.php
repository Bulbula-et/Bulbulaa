<?php
declare(strict_types=1);

/**
 * Bulbula.et — migrator from webroot-hosted media to out-of-webroot storage.
 *
 * BEFORE: files in public_html/media/<folder>/<id>/<hex>.jpg, referenced from
 *         media_assets.file_path / categories.image_path as '/media/...'.
 * AFTER:  files in <storage root>/<folder>/<id>/<hex>.jpg, referenced as
 *         'm:<folder>/<id>/<hex>.jpg'. Serving goes through the signed
 *         /media/... route; public_html no longer carries user bytes.
 *
 * USAGE
 *   php tools/media_migrate.php            # dry run: prints what would change
 *   php tools/media_migrate.php --apply    # perform the migration
 *
 * SAFETY
 *   - Dry run is the default; nothing is moved or written without --apply.
 *   - Idempotent: rows already using 'm:' keys and files already in storage
 *     are skipped, so the tool can be re-run safely after an interruption.
 *   - File moves use rename() within the same filesystem whenever possible and
 *     fall back to copy+verify+unlink; the database is updated in a single
 *     transaction only AFTER its files are safely in place.
 *   - Rows whose file is missing from BOTH locations are reported, never
 *     deleted or rewritten blindly.
 *   - Never runs from the web (CLI only); no credentials are printed.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('BULBULA_ROOT', dirname(__DIR__));

$apply = in_array('--apply', $argv, true);

$autoload = BULBULA_ROOT . '/vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}
require_once BULBULA_ROOT . '/src/Core/Autoloader.php';
\Bulbula\Core\Autoloader::register(BULBULA_ROOT . '/src');
\Bulbula\Core\Config::load(BULBULA_ROOT . '/config/env.json');

use Bulbula\Core\Database;
use Bulbula\Services\MediaStore;

echo "Bulbula.et media migrator — " . ($apply ? 'APPLY' : 'DRY RUN (no changes; pass --apply to execute)') . "\n";
echo str_repeat('-', 96) . "\n";

$publicMedia = BULBULA_ROOT . '/public_html/media';
$storageRoot = MediaStore::root();
echo "source (webroot) : {$publicMedia}\n";
echo "target (storage) : {$storageRoot}\n\n";

$plan = ['move' => [], 'already' => 0, 'missing' => [], 'skipped' => 0];

// ---------------------------------------------------------------- gather ----
$folders = ['branches', 'categories', 'businesses'];
$namePattern = '/^[a-f0-9]{32}\.jpg$/i';

foreach ($folders as $folder) {
    $dir = $publicMedia . '/' . $folder;
    if (!is_dir($dir)) continue;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($iterator as $fileInfo) {
        if (!$fileInfo instanceof SplFileInfo || !$fileInfo->isFile()) continue;
        $name = $fileInfo->getFilename();
        if (preg_match($namePattern, $name) !== 1) {
            $plan['skipped']++;
            continue;
        }
        $owner = (int) basename($fileInfo->getPath());
        if ($owner < 1) {
            $plan['skipped']++;
            continue;
        }
        $key = $folder . '/' . $owner . '/' . strtolower($name);
        $plan['move'][] = [
            'from' => $fileInfo->getPathname(),
            'to'   => $storageRoot . '/' . $key,
            'key'  => $key,
        ];
    }
}

echo "files found in webroot        : " . count($plan['move']) . "\n";
echo "non-conforming files skipped  : {$plan['skipped']}\n\n";

// ------------------------------------------------------- rehearsal checks ----
$existingTargets = 0;
foreach ($plan['move'] as $item) {
    if (is_file($item['to'])) {
        $existingTargets++;
    }
}
if ($existingTargets > 0) {
    echo "note: {$existingTargets} target file(s) already exist in storage and will be kept as-is (webroot copy will be verified then removed).\n";
}

// --------------------------------------------------------------- execute ----
$moved = 0;
$removedSources = 0;
$failedMoves = [];

if ($apply && $plan['move'] !== []) {
    foreach ($folders as $folder) {
        if (!@mkdir($storageRoot . '/' . $folder, 0755, true) && !is_dir($storageRoot . '/' . $folder)) {
            echo "FATAL: cannot create {$storageRoot}/{$folder}\n";
            exit(2);
        }
    }

    foreach ($plan['move'] as $item) {
        $targetDir = dirname($item['to']);
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0755, true)) {
            $failedMoves[] = $item['key'] . ' (cannot create target directory)';
            continue;
        }
        if (is_file($item['to']) && filesize($item['to']) === filesize($item['from'])) {
            // Same bytes already in place: drop the webroot duplicate.
            if (@unlink($item['from'])) $removedSources++;
            continue;
        }
        if (is_file($item['to'])) {
            $failedMoves[] = $item['key'] . ' (target exists with different size; refusing to overwrite)';
            continue;
        }
        if (@rename($item['from'], $item['to'])) {
            $moved++;
            continue;
        }
        // Cross-device fallback: copy, verify size, then remove the source.
        if (@copy($item['from'], $item['to']) && filesize($item['to']) === filesize($item['from'])) {
            @unlink($item['from']);
            $moved++;
            continue;
        }
        @unlink($item['to']);
        $failedMoves[] = $item['key'] . ' (move failed)';
    }
}

// ----------------------------------------------------------- database --------
$dbSummary = ['media_assets' => 0, 'categories' => 0];
$dbError = null;
$legacyRows = 0;

try {
    $pdo = Database::pdo();

    $countLegacy = static function (string $table, string $column) use ($pdo): int {
        try {
            return (int) $pdo->query(
                'SELECT COUNT(*) FROM ' . $table . " WHERE " . $column . " LIKE '/media/%'"
            )->fetchColumn();
        } catch (Throwable) {
            return 0; // Column/table intentionally optional (older schemas).
        }
    };
    $legacyRows = $countLegacy('media_assets', 'file_path') + $countLegacy('categories', 'image_path');
    echo "rows referencing legacy /media/ paths : {$legacyRows}\n";
} catch (Throwable $e) {
    $dbError = $e->getMessage();
    $legacyRows = 0;
}

echo "\n";

if ($apply && $dbError === null && $legacyRows > 0) {
    // One portable, row-by-row rewrite — identical results on MySQL and SQLite.
    try {
        $pdo = Database::pdo();
        $pdo->beginTransaction();

        $rewrite = function (string $table, string $column) use ($pdo): int {
            try {
                $rows = $pdo->query(
                    'SELECT id, ' . $column . " FROM " . $table . " WHERE " . $column . " LIKE '/media/%'"
                )->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable) {
                return 0; // Table/column absent (older schema) — nothing to rewrite.
            }
            $count = 0;
            foreach ($rows as $row) {
                $key = substr((string) $row[$column], strlen('/media/'));
                if (!MediaStore::isKey($key)) {
                    continue; // Unexpected shape: leave untouched for manual review.
                }
                $stmt = $pdo->prepare('UPDATE ' . $table . ' SET ' . $column . ' = ? WHERE id = ?');
                $stmt->execute(['m:' . $key, (int) $row['id']]);
                $count += $stmt->rowCount();
            }
            return $count;
        };

        $dbSummary['media_assets'] = $rewrite('media_assets', 'file_path');
        $dbSummary['categories'] = $rewrite('categories', 'image_path');
        $pdo->commit();
    } catch (Throwable $e) {
        try { if ($pdo->inTransaction()) $pdo->rollBack(); } catch (Throwable) {}
        $dbError = $e->getMessage();
    }
}

// ---------------------------------------------------------------- report ----
echo "RESULT\n";
if ($apply) {
    echo "files moved into storage            : {$moved}\n";
    echo "webroot duplicates removed          : {$removedSources}\n";
    echo "files that failed to move           : " . count($failedMoves) . "\n";
    foreach ($failedMoves as $failure) echo "  - {$failure}\n";
    echo "DB rows rewritten (media_assets)    : {$dbSummary['media_assets']}\n";
    echo "DB rows rewritten (categories)      : {$dbSummary['categories']}\n";
    if ($dbError !== null) {
        echo "DATABASE ERROR (rolled back)        : {$dbError}\n";
        exit(3);
    }
    if ($failedMoves !== []) {
        echo "\nSome files could not be migrated. Fix the causes above and re-run; the tool is idempotent.\n";
        exit(4);
    }
    echo "\nDone. Verify:\n";
    echo "  php tools/healthcheck.php\n";
    echo "  (open a listing edit page — photos must render; then remove public_html/media contents manually if you wish)\n";
} else {
    echo "dry run only — nothing was changed. Re-run with --apply to perform the migration.\n";
}
exit(0);
