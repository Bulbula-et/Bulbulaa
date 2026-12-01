<?php
declare(strict_types=1);

use Bulbula\Core\Database;
use Bulbula\Repositories\BranchRepository;
use PHPUnit\Framework\TestCase;

/**
 * The public listing select is assembled at runtime: a string constant plus a
 * schema probe that substitutes one column list. A mistake in that constant — a
 * missing comma, a stray token, a column that no longer exists — is invisible to
 * every static check and only surfaces when the database refuses to prepare the
 * statement, which in production is a 500 on the home page and on every
 * catalogue view.
 *
 * So this test prepares the real statement against the committed fixture.
 */
final class BranchQueryTest extends TestCase
{
    private string $dbPath = '';
    private ?PDO $pdo = null;

    protected function setUp(): void
    {
        $source = BULBULA_ROOT . '/storage/bulbula_v1.sqlite';
        if (!is_file($source)) {
            self::markTestSkipped('storage/bulbula_v1.sqlite is missing');
        }

        $this->dbPath = sys_get_temp_dir() . '/bulbula-branch-query-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.sqlite';
        copy($source, $this->dbPath);

        $this->pdo = new PDO('sqlite:' . $this->dbPath, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        // Production runs the category-image patch; the fixture predates it.
        $this->pdo->exec('ALTER TABLE categories ADD COLUMN image_path TEXT NULL');

        // Point the wrapper at this database without booting config or MySQL.
        $property = new ReflectionProperty(Database::class, 'pdo');
        $property->setAccessible(true);
        $property->setValue(null, $this->pdo);
    }

    protected function tearDown(): void
    {
        $property = new ReflectionProperty(Database::class, 'pdo');
        $property->setAccessible(true);
        $property->setValue(null, null);

        $this->pdo = null;
        if ($this->dbPath !== '' && is_file($this->dbPath)) {
            @unlink($this->dbPath);
        }
    }

    public function testPublicSelectPreparesAndRunsAgainstTheRealSchema(): void
    {
        $sql = (new ReflectionMethod(BranchRepository::class, 'publicSelect'))->invoke(null);

        self::assertIsString($sql);
        self::assertStringNotContainsString('%CATEGORY_IMAGE%', $sql, 'the schema token must be resolved');
        self::assertStringContainsString('primary_category_image', $sql);

        // The statement the listing pages actually run.
        $statement = $this->pdo->prepare($sql . " WHERE br.publication_status = 'PUBLISHED' LIMIT 5");
        $statement->execute();
        $rows = $statement->fetchAll();
        self::assertNotEmpty($rows, 'the fixture has published listings');
        self::assertArrayHasKey('cover_image_url', $rows[0]);
        self::assertArrayHasKey('primary_category_image', $rows[0]);
    }

    public function testCategoryImagePlaceholderIsAlwaysCommaTerminated(): void
    {
        $constant = (new ReflectionClass(BranchRepository::class))
            ->getReflectionConstant('BASE_PUBLIC_SELECT');
        self::assertNotFalse($constant);
        $raw = $constant->getValue();

        // Both substitutions (real column and NULL fallback) paste a single
        // expression in place, so the comma has to live in the constant.
        self::assertSame(1, substr_count($raw, '%CATEGORY_IMAGE%'));
        self::assertMatchesRegularExpression(
            '/^\s*%CATEGORY_IMAGE%,\s*$/m',
            $raw,
            'the schema token must be followed by a comma or the SELECT has no list separator'
        );
    }
}
