<?php
declare(strict_types=1);

use Bulbula\Database\Migration;

/**
 * Permanent, append-only timeline of everything that happened to a listing:
 * creation, QC outcomes, publication changes, reservations, sale/rental
 * conclusion and re-listing.
 *
 * ON DELETE RESTRICT means a listing that has history can never be deleted —
 * the broker record outlives the advertisement by construction.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Create append-only listing status history timeline';
    }

    public function up(PDO $pdo, string $driver): void
    {
        if ($driver === 'mysql') {
            $pdo->exec(<<<SQL
                CREATE TABLE IF NOT EXISTS listing_status_history (
                    id                       BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    branch_id                BIGINT UNSIGNED NOT NULL,
                    event_type               VARCHAR(30) NOT NULL,
                    from_publication_status  VARCHAR(30) NULL,
                    to_publication_status    VARCHAR(30) NULL,
                    from_availability_status VARCHAR(20) NULL,
                    to_availability_status   VARCHAR(20) NULL,
                    price_amount             DECIMAL(14,2) NULL,
                    price_currency           CHAR(3) NULL,
                    actor_type               VARCHAR(12) NOT NULL,
                    actor_id                 BIGINT UNSIGNED NULL,
                    reason_code              VARCHAR(40) NULL,
                    notes                    VARCHAR(500) NULL,
                    created_at               DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    CONSTRAINT fk_lsh_branch FOREIGN KEY (branch_id) REFERENCES branches(id) ON DELETE RESTRICT,
                    INDEX idx_lsh_branch (branch_id, created_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
            return;
        }

        $pdo->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS listing_status_history (
                id                       INTEGER PRIMARY KEY AUTOINCREMENT,
                branch_id                INTEGER NOT NULL REFERENCES branches(id) ON DELETE RESTRICT,
                event_type               TEXT NOT NULL,
                from_publication_status  TEXT NULL,
                to_publication_status    TEXT NULL,
                from_availability_status TEXT NULL,
                to_availability_status   TEXT NULL,
                price_amount             REAL NULL,
                price_currency           TEXT NULL,
                actor_type               TEXT NOT NULL,
                actor_id                 INTEGER NULL,
                reason_code              TEXT NULL,
                notes                    TEXT NULL,
                created_at               TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        SQL);
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_lsh_branch ON listing_status_history(branch_id, created_at)');
    }

    public function down(PDO $pdo, string $driver): void
    {
        // The timeline is the retention record; it is never dropped automatically.
    }
};
