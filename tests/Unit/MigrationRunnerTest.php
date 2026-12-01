<?php
declare(strict_types=1);

use Bulbula\Database\MigrationRunner;
use PHPUnit\Framework\TestCase;

final class MigrationRunnerTest extends TestCase
{
    private string $dbFile;
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->dbFile = tempnam(sys_get_temp_dir(), 'bulbula-migration-');
        $this->pdo = new PDO('sqlite:' . $this->dbFile, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach (['staff_users','categories','areas','businesses','branches','business_permissions','media_assets','customers','reviews','audit_logs'] as $table) {
            // branches carries publication_status because the listing migrations
            // index it; the rest of the columns are added by the migrations.
            $extra = $table === 'branches' ? ", publication_status TEXT NOT NULL DEFAULT 'DRAFT'" : '';
            $this->pdo->exec("CREATE TABLE {$table} (id INTEGER PRIMARY KEY{$extra})");
        }
        $this->pdo->exec("ALTER TABLE customers ADD COLUMN account_status TEXT NOT NULL DEFAULT 'ACTIVE'");
        $this->pdo->exec('CREATE TABLE customer_otp_tokens (id INTEGER PRIMARY KEY, email TEXT NOT NULL, expires_at DATETIME NOT NULL)');
        @unlink(BULBULA_ROOT . '/storage/migration.lock');
    }

    protected function tearDown(): void
    {
        @unlink($this->dbFile);
        @unlink(BULBULA_ROOT . '/storage/migration.lock');
    }

    public function testBaselineAppliesOnceAndRollbackIsNonDestructive(): void
    {
        $runner = new MigrationRunner($this->pdo, BULBULA_ROOT . '/database/migrations');
        self::assertSame('PENDING', $runner->status()[0]['status']);
        // Expected order comes from the shipped files, not a hand-maintained list:
        // adding a migration must not require editing this test.
        $shipped = $this->shippedVersions();
        self::assertSame($shipped, $runner->migrate());
        self::assertSame('APPLIED', $runner->status()[0]['status']);
        self::assertSame([], $runner->migrate());
        self::assertSame(array_reverse($shipped), $runner->rollbackLastBatch());
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='branches'")->fetchColumn());
    }

    /** @return string[] every migration file currently shipped, in apply order */
    private function shippedVersions(): array
    {
        $versions = array_map(
            static fn (string $file): string => basename($file, '.php'),
            glob(BULBULA_ROOT . '/database/migrations/*.php') ?: []
        );
        sort($versions, SORT_STRING);
        return $versions;
    }

    public function testBaselineRefusesIncompleteDatabase(): void
    {
        $this->pdo->exec('DROP TABLE reviews');
        $runner = new MigrationRunner($this->pdo, BULBULA_ROOT . '/database/migrations');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('required table reviews is missing');
        $runner->migrate();
    }
}
