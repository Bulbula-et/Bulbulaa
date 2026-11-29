<?php
declare(strict_types=1);

use Bulbula\Database\Migration;

/**
 * Inventory axis and closure record: available → reserved → sold/rented,
 * withdrawal, and the fields describing how a listing finished.
 *
 * Publication status is deliberately untouched here: a sold listing is
 * unpublished (never publicly discoverable) but its record stays intact.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Add listing availability, reservation and closure record fields';
    }

    public function up(PDO $pdo, string $driver): void
    {
        $columns = $driver === 'mysql'
            ? [
                'availability_status'  => "VARCHAR(12) NOT NULL DEFAULT 'AVAILABLE'",
                'reserved_at'          => 'DATETIME NULL',
                'closed_at'            => 'DATETIME NULL',
                'closed_by_staff_id'   => 'BIGINT UNSIGNED NULL',
                'close_reason_code'    => 'VARCHAR(40) NULL',
                'close_notes'          => 'VARCHAR(500) NULL',
                'final_price_amount'   => 'DECIMAL(14,2) NULL',
                'final_price_currency' => 'CHAR(3) NULL',
            ]
            : [
                'availability_status'  => "TEXT NOT NULL DEFAULT 'AVAILABLE'",
                'reserved_at'          => 'TEXT NULL',
                'closed_at'            => 'TEXT NULL',
                'closed_by_staff_id'   => 'INTEGER NULL',
                'close_reason_code'    => 'TEXT NULL',
                'close_notes'          => 'TEXT NULL',
                'final_price_amount'   => 'REAL NULL',
                'final_price_currency' => 'TEXT NULL',
            ];

        foreach ($columns as $name => $definition) {
            if ($driver === 'mysql') {
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c');
                $stmt->execute([':t' => 'branches', ':c' => $name]);
                if ((int) $stmt->fetchColumn() === 0) {
                    $pdo->exec("ALTER TABLE branches ADD COLUMN {$name} {$definition}");
                }
            } else {
                $existing = array_column($pdo->query('PRAGMA table_info(branches)')->fetchAll(PDO::FETCH_ASSOC), 'name');
                if (!in_array($name, $existing, true)) {
                    $pdo->exec("ALTER TABLE branches ADD COLUMN {$name} {$definition}");
                }
            }
        }

        if ($driver === 'mysql') {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = :t AND index_name = :i');
            $stmt->execute([':t' => 'branches', ':i' => 'idx_listing_browse']);
            if ((int) $stmt->fetchColumn() === 0) {
                $pdo->exec('CREATE INDEX idx_listing_browse ON branches(publication_status, availability_status, offer_type, price_amount)');
            }
            return;
        }
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_listing_browse ON branches(publication_status, availability_status, offer_type, price_amount)');
    }

    public function down(PDO $pdo, string $driver): void
    {
        // Availability and closure evidence are retained permanently.
    }
};
