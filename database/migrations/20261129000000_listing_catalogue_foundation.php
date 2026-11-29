<?php
declare(strict_types=1);

use Bulbula\Database\Migration;

/**
 * Listing catalogue foundation: item families live on the category tree, and a
 * branch row becomes an advertised item with an offer type, price and typed
 * attributes. Purely additive — every existing query keeps working.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Add category listing profiles plus offer type, price and item attributes to listings';
    }

    public function up(PDO $pdo, string $driver): void
    {
        if ($driver === 'mysql') {
            $this->addMysqlColumnIfMissing($pdo, 'categories', 'listing_profile', "VARCHAR(20) NOT NULL DEFAULT 'GENERIC'");

            $columns = [
                'offer_type'       => "VARCHAR(10) NOT NULL DEFAULT 'SALE'",
                'price_amount'     => 'DECIMAL(14,2) NULL',
                'price_currency'   => "CHAR(3) NOT NULL DEFAULT 'ETB'",
                'price_period'     => "VARCHAR(10) NOT NULL DEFAULT 'ONE_TIME'",
                'price_negotiable' => 'TINYINT(1) NOT NULL DEFAULT 0',
                'available_from'   => 'DATE NULL',
                'expires_at'       => 'DATETIME NULL',
                'attributes_json'  => 'JSON NULL',
                'bedrooms'         => 'TINYINT UNSIGNED NULL',
                'bathrooms'        => 'TINYINT UNSIGNED NULL',
                'size_sqm'         => 'DECIMAL(10,2) NULL',
                'furnishing'       => 'VARCHAR(20) NULL',
                'vehicle_year'     => 'SMALLINT UNSIGNED NULL',
                'mileage_km'       => 'INT UNSIGNED NULL',
                'transmission'     => 'VARCHAR(12) NULL',
                'fuel_type'        => 'VARCHAR(12) NULL',
                'item_condition'   => 'VARCHAR(12) NULL',
            ];
            foreach ($columns as $name => $definition) {
                $this->addMysqlColumnIfMissing($pdo, 'branches', $name, $definition);
            }
            $this->addMysqlIndexIfMissing($pdo, 'branches', 'idx_listing_offer_price', '(offer_type, price_amount)');
            $this->addMysqlIndexIfMissing($pdo, 'branches', 'idx_listing_expiry', '(publication_status, expires_at)');
            return;
        }

        $this->addSqliteColumnIfMissing($pdo, 'categories', 'listing_profile', "TEXT NOT NULL DEFAULT 'GENERIC'");

        $columns = [
            'offer_type'       => "TEXT NOT NULL DEFAULT 'SALE'",
            'price_amount'     => 'REAL NULL',
            'price_currency'   => "TEXT NOT NULL DEFAULT 'ETB'",
            'price_period'     => "TEXT NOT NULL DEFAULT 'ONE_TIME'",
            'price_negotiable' => 'INTEGER NOT NULL DEFAULT 0',
            'available_from'   => 'TEXT NULL',
            'expires_at'       => 'TEXT NULL',
            'attributes_json'  => 'TEXT NULL',
            'bedrooms'         => 'INTEGER NULL',
            'bathrooms'        => 'INTEGER NULL',
            'size_sqm'         => 'REAL NULL',
            'furnishing'       => 'TEXT NULL',
            'vehicle_year'     => 'INTEGER NULL',
            'mileage_km'       => 'INTEGER NULL',
            'transmission'     => 'TEXT NULL',
            'fuel_type'        => 'TEXT NULL',
            'item_condition'   => 'TEXT NULL',
        ];
        foreach ($columns as $name => $type) {
            $this->addSqliteColumnIfMissing($pdo, 'branches', $name, $type);
        }
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_listing_offer_price ON branches(offer_type, price_amount)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_listing_expiry ON branches(publication_status, expires_at)');
    }

    public function down(PDO $pdo, string $driver): void
    {
        // Columns are retained: dropping them would destroy listing records.
    }

    private function addMysqlColumnIfMissing(PDO $pdo, string $table, string $column, string $definition): void
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c');
        $stmt->execute([':t' => $table, ':c' => $column]);
        if ((int) $stmt->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
        }
    }

    private function addMysqlIndexIfMissing(PDO $pdo, string $table, string $index, string $columns): void
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = :t AND index_name = :i');
        $stmt->execute([':t' => $table, ':i' => $index]);
        if ((int) $stmt->fetchColumn() === 0) {
            $pdo->exec("CREATE INDEX {$index} ON {$table} {$columns}");
        }
    }

    private function addSqliteColumnIfMissing(PDO $pdo, string $table, string $column, string $type): void
    {
        $existing = array_column($pdo->query("PRAGMA table_info({$table})")->fetchAll(PDO::FETCH_ASSOC), 'name');
        if (!in_array($column, $existing, true)) {
            $pdo->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$type}");
        }
    }
};
