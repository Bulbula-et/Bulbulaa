<?php
declare(strict_types=1);

namespace Bulbula\Core;

use Bulbula\Repositories\GateRepository;
use PDO;
use Throwable;

/** Production-only runtime integrity checks that require the live database. */
final class ProductionGuard
{
    /** @return string[] */
    public static function problems(): array
    {
        if ((string) Config::get('app.env', 'development') !== 'production') return [];
        try {
            $rows = Database::pdo()->query(
                'SELECT email, role, password_hash, totp_enabled, totp_secret_enc FROM staff_users WHERE is_active = 1'
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable) {
            return ['Production staff credential readiness could not be verified.'];
        }
        if ($rows === []) return ['Production requires at least one active Staff administrator.'];
        $hasAdministrator = false;
        foreach ($rows as $row) $hasAdministrator = $hasAdministrator || ($row['role'] ?? '') === 'ADMINISTRATOR';
        $problems = $hasAdministrator ? [] : ['Production requires at least one active Staff administrator.'];
        foreach ($rows as $row) {
            $email = (string) ($row['email'] ?? 'unknown');
            $hash = (string) ($row['password_hash'] ?? '');
            if (self::isKnownPilotPassword($hash)) {
                $problems[] = "Active Staff account {$email} still uses a known pilot password.";
            }
            // An active Staff account may be awaiting first enrollment or an administrator-led
            // authenticator reset. StaffAuthService requires password + verified TOTP enrollment
            // before granting a staff session; this pending state must not take the public site
            // offline.
        }

        // D-45 is enforced at sign-in from the gate register, so the deployment
        // guard reads the same source; an operator who disables it in the console
        // cannot keep serving production without two-factor.
        if (!(new GateRepository())->isEnabled('D_45_STAFF_2FA_REQUIRED', true)) {
            $problems[] = 'Production requires Staff two-factor enrollment.';
        }

        return $problems;
    }

    public static function isKnownPilotPassword(string $hash): bool
    {
        if ($hash === '') return true;
        foreach (['password', 'BulbulaStaff2026!'] as $known) {
            if (password_verify($known, $hash)) return true;
        }
        return false;
    }
}
