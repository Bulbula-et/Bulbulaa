<?php
declare(strict_types=1);

use Bulbula\Core\Config;
use Bulbula\Core\Database;
use Bulbula\Services\StaffAuthService;
use PHPUnit\Framework\TestCase;

/**
 * Regression guard for the removed development password backdoor.
 *
 * Until 2026-12-01, StaffAuthService::authenticate() accepted the seeded pilot
 * password for any staff account whenever preview features were on, and rewrote
 * that account's stored hash to match — a permanent credential change triggered
 * by a development-mode sign-in. These tests fail if that behaviour returns.
 */
final class StaffPasswordBackdoorTest extends TestCase
{
    private ReflectionProperty $connection;
    private PDO $pdo;

    protected function setUp(): void
    {
        $this->connection = new ReflectionProperty(Database::class, 'pdo');
        $this->pdo = new PDO('sqlite::memory:', null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec(
            "CREATE TABLE staff_users (id INTEGER PRIMARY KEY, email TEXT NOT NULL, role TEXT NOT NULL, full_name TEXT,
                password_hash TEXT NOT NULL, totp_enabled INTEGER NOT NULL DEFAULT 0, totp_secret_enc TEXT NULL,
                is_active INTEGER NOT NULL DEFAULT 1, last_login_at DATETIME NULL, updated_at DATETIME NULL);
             CREATE TABLE audit_logs (id INTEGER PRIMARY KEY, actor_type TEXT, actor_staff_id INTEGER, actor_customer_id INTEGER,
                action_code TEXT, entity_type TEXT, entity_id INTEGER, before_state_json TEXT, after_state_json TEXT, reason_notes TEXT);"
        );
        $this->connection->setValue(null, $this->pdo);
        $_SESSION = [];
        Config::setRuntime('app.env', 'development');
        Config::setRuntime('app.preview_features', true);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
        $this->connection->setValue(null, null);
        Config::load(BULBULA_ROOT . '/config/env.json');
    }

    private function staff(string $email, string $password): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO staff_users (id, email, role, full_name, password_hash, totp_enabled, totp_secret_enc, is_active)
             VALUES (1, :email, :role, :name, :hash, 1, :secret, 1)'
        );
        $stmt->execute([
            ':email' => $email,
            ':role' => 'ADMINISTRATOR',
            ':name' => 'Pilot Administrator',
            ':hash' => password_hash($password, PASSWORD_BCRYPT),
            ':secret' => 'encrypted-test-secret',
        ]);
    }

    private function storedHash(string $email): string
    {
        $stmt = $this->pdo->prepare('SELECT password_hash FROM staff_users WHERE email = :email');
        $stmt->execute([':email' => $email]);
        return (string) $stmt->fetchColumn();
    }

    public function testSeededPilotPasswordIsNotAcceptedInPreviewMode(): void
    {
        $this->staff('admin@example.test', 'unique-production-passphrase');

        $result = (new StaffAuthService())->authenticate('admin@example.test', 'BulbulaStaff2026!', 'test-ip-hash');

        self::assertFalse($result['ok'], 'the seeded pilot password must not authenticate an account with a different password');
    }

    public function testFailedAttemptNeverRewritesTheStoredCredential(): void
    {
        $this->staff('admin@example.test', 'unique-production-passphrase');

        (new StaffAuthService())->authenticate('admin@example.test', 'BulbulaStaff2026!', 'test-ip-hash-2');

        $hash = $this->storedHash('admin@example.test');
        self::assertTrue(password_verify('unique-production-passphrase', $hash), 'the operator password must remain valid');
        self::assertFalse(password_verify('BulbulaStaff2026!', $hash), 'a failed sign-in must never install the pilot password');
    }

    public function testUnknownAccountAndWrongPasswordGiveTheSameAnswer(): void
    {
        $this->staff('admin@example.test', 'unique-production-passphrase');
        $service = new StaffAuthService();

        $wrongPassword = $service->authenticate('admin@example.test', 'not-the-password', 'test-ip-hash-3');
        $unknownEmail  = $service->authenticate('nobody@example.test', 'not-the-password', 'test-ip-hash-4');

        self::assertFalse($wrongPassword['ok']);
        self::assertSame($wrongPassword['error'], $unknownEmail['error'], 'no account enumeration through error text');
    }
}
