<?php
declare(strict_types=1);

/**
 * Bulbula.et — create the first Staff administrator (CLI only).
 *
 *     php tools/create_staff.php --list
 *     php tools/create_staff.php --email=you@example.com --name="Your Name" --role=ADMINISTRATOR
 *
 * Passwords are never echoed and never printed. When the account is created the
 * tool explains the two-factor enrollment that happens at first sign-in.
 *
 * The same job can be done from the console (/staff/users) once an
 * administrator exists — this tool exists so the *first* administrator can be
 * created on a fresh deployment.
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
\Bulbula\Core\Config::load(BULBULA_ROOT . '/config/env.json');

/** @return array<string,string> */
function parseArguments(array $argv): array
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

function promptHidden(string $label): string
{
    echo $label;
    $hidden = false;
    if (PHP_OS_FAMILY !== 'Windows' && function_exists('shell_exec')) {
        @shell_exec('stty -echo 2>/dev/null');
        $hidden = true;
    }
    $value = (string) fgets(STDIN);
    if ($hidden) {
        @shell_exec('stty echo 2>/dev/null');
        echo "\n";
    }
    return rtrim($value, "\r\n");
}

function fail(string $message): never
{
    fwrite(STDERR, "\n  ERROR  {$message}\n\n");
    exit(1);
}

$options = parseArguments($argv);

if (isset($options['help'])) {
    echo <<<TXT
    Usage:
      php tools/create_staff.php --list
      php tools/create_staff.php --email=you@example.com --name="Your Name" [--role=ADMINISTRATOR]
                                 [--reset-password] [--password-stdin]

    Options:
      --list             show existing staff accounts and whether 2FA is enrolled
      --email            staff email (login name)
      --name             full name shown in the console
      --role             ADMINISTRATOR (default) or OPERATOR
      --reset-password   replace the password of an existing account
      --password-stdin   read the password from standard input instead of prompting

    TXT;
    exit(0);
}

try {
    $pdo = Database::pdo();
} catch (Throwable $e) {
    fail('Cannot connect to the database: ' . $e->getMessage());
}

$driver = (string) Config::get('database.driver', 'mysql');
echo "Database: {$driver} / " . (string) Config::get('database.database', '') . "\n\n";

if (isset($options['list'])) {
    $rows = $pdo->query(
        'SELECT id, email, full_name, role, is_active, totp_enabled,
                CASE WHEN totp_secret_enc IS NULL OR totp_secret_enc = \'\' THEN 0 ELSE 1 END AS has_secret
         FROM staff_users ORDER BY id'
    )->fetchAll();
    printf("%-4s %-32s %-26s %-14s %-7s %s\n", 'ID', 'EMAIL', 'NAME', 'ROLE', 'ACTIVE', '2FA');
    foreach ($rows as $row) {
        printf(
            "%-4d %-32s %-26s %-14s %-7s %s\n",
            (int) $row['id'],
            (string) $row['email'],
            mb_substr((string) $row['full_name'], 0, 26),
            (string) $row['role'],
            !empty($row['is_active']) ? 'yes' : 'no',
            !empty($row['has_secret']) ? 'enrolled' : 'not enrolled (set up at first sign-in)'
        );
    }
    echo "\n" . count($rows) . " staff account(s).\n";
    exit(0);
}

$email = mb_strtolower(trim((string) ($options['email'] ?? '')), 'UTF-8');
$name  = trim((string) ($options['name'] ?? ''));
$role  = strtoupper(trim((string) ($options['role'] ?? 'ADMINISTRATOR')));
$resetPassword = array_key_exists('reset-password', $options);

if ($email === '') {
    fail('--email is required (see --help).');
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fail('That email address is not valid.');
}
if (!in_array($role, ['ADMINISTRATOR', 'OPERATOR'], true)) {
    fail('--role must be ADMINISTRATOR or OPERATOR.');
}

$existing = $pdo->prepare('SELECT id, email, full_name, role, is_active FROM staff_users WHERE email = :email');
$existing->execute([':email' => $email]);
$record = $existing->fetch(PDO::FETCH_ASSOC);

if ($name === '') {
    if ($record === false) {
        fail('--name is required when creating a new account.');
    }
    $name = trim((string) ($record['full_name'] ?? '')) ?: (string) $record['email'];
}

if ($record !== false && !$resetPassword) {
    // Refuse to silently rewrite an existing credential set.
    $update = $pdo->prepare('UPDATE staff_users SET full_name = :name, role = :role, is_active = 1, updated_at = CURRENT_TIMESTAMP WHERE id = :id');
    $update->execute([':name' => $name, ':role' => $role, ':id' => (int) $record['id']]);
    echo "Account already existed — name/role/active flag updated, password left unchanged.\n";
    echo "Use --reset-password to set a new password for {$email}.\n";
    exit(0);
}

// ---- password -----------------------------------------------------------------
$password = '';
if (array_key_exists('password-stdin', $options)) {
    $password = rtrim((string) fgets(STDIN), "\r\n");
} else {
    $password = promptHidden('Password: ');
    if ($password !== '') {
        $again = promptHidden('Repeat password: ');
        if ($again !== $password) {
            fail('The two passwords do not match.');
        }
    }
}

if (strlen($password) < 12) {
    fail('Use at least 12 characters for a staff password.');
}
if (in_array($password, ['password', 'BulbulaStaff2026!'], true)) {
    fail('That is a known pilot password and is refused in production.');
}
if (strcasecmp($password, $email) === 0) {
    fail('The password must not be the email address.');
}

$hash = password_hash($password, PASSWORD_DEFAULT);
if (!is_string($hash) || $hash === '') {
    fail('Password hashing failed on this PHP build.');
}

// ---- write --------------------------------------------------------------------
try {
    $pdo->beginTransaction();

    if ($record === false) {
        $insert = $pdo->prepare(
            'INSERT INTO staff_users (email, full_name, role, password_hash, totp_enabled, is_active, created_at, updated_at)
             VALUES (:email, :name, :role, :hash, 0, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)'
        );
        $insert->execute([':email' => $email, ':name' => $name, ':role' => $role, ':hash' => $hash]);
        $staffId = (int) $pdo->lastInsertId();
        $action  = 'STAFF_ACCOUNT_CREATED';
    } else {
        $staffId = (int) $record['id'];
        $update = $pdo->prepare(
            'UPDATE staff_users SET full_name = :name, role = :role, password_hash = :hash,
                    is_active = 1, updated_at = CURRENT_TIMESTAMP WHERE id = :id'
        );
        $update->execute([':name' => $name, ':role' => $role, ':hash' => $hash, ':id' => $staffId]);
        $action = 'STAFF_PASSWORD_RESET';
    }

    $audit = $pdo->prepare(
        'INSERT INTO audit_logs (actor_type, actor_staff_id, actor_customer_id, action_code, entity_type, entity_id, after_state_json, reason_notes)
         VALUES (\'SYSTEM\', NULL, NULL, :action, \'staff_user\', :id, :after, :note)'
    );
    $audit->execute([
        ':action' => $action,
        ':id'     => $staffId,
        ':after'  => json_encode(['email' => $email, 'role' => $role, 'active' => true], JSON_UNESCAPED_SLASHES),
        ':note'   => 'Created from the deployment CLI (tools/create_staff.php)',
    ]);

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fail('The account was not saved: ' . $e->getMessage());
}

$baseUrl = rtrim((string) Config::get('app.url', ''), '/');

echo "\n";
echo $record === false ? "Created staff account #{$staffId}.\n" : "Password reset for staff account #{$staffId}.\n";
echo "  Email: {$email}\n";
echo "  Name:  {$name}\n";
echo "  Role:  {$role}\n";
echo "\nNext steps\n";
echo "  1. Open " . ($baseUrl !== '' ? $baseUrl : 'https://your-site') . "/staff/login\n";
echo "  2. Sign in with the email and password you just entered.\n";
echo "  3. The console asks for a two-factor code and shows a QR code / secret.\n";
echo "     Scan it with Google Authenticator, Authy or 1Password, then enter the 6-digit code.\n";
echo "     That enrollment is required once per account (gate D-45).\n";
exit(0);
