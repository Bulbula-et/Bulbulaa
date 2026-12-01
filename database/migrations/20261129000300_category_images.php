<?php
declare(strict_types=1);

use Bulbula\Database\Migration;

/**
 * Every category carries an optional cover image. Until now the public site
 * borrowed stock photography by slug, which meant a category could show a
 * picture nobody in the brokerage had chosen.
 *
 * Idempotent: the column may already exist if it was added by importing
 * database/patches/2026_11_29_category_image.sql in phpMyAdmin, which is the
 * only route available on hosts without a shell.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Add an optional uploaded cover image to categories';
    }

    public function up(PDO $pdo, string $driver): void
    {
        if ($driver === 'mysql') {
            $exists = (int) $pdo->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS
                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'categories' AND COLUMN_NAME = 'image_path'"
            )->fetchColumn();
            if ($exists > 0) return;

            $pdo->exec("ALTER TABLE categories ADD COLUMN image_path VARCHAR(300) NULL COMMENT 'Uploaded cover image, relative to the public root'");
            return;
        }

        foreach ($pdo->query('PRAGMA table_info(categories)')->fetchAll(PDO::FETCH_ASSOC) as $column) {
            if (strcasecmp((string) ($column['name'] ?? ''), 'image_path') === 0) return;
        }
        $pdo->exec('ALTER TABLE categories ADD COLUMN image_path TEXT NULL');
    }

    public function down(PDO $pdo, string $driver): void
    {
        // The cover image is operator-selected content, so a rollback keeps the
        // column and its values, exactly like the other recordings in this batch.
    }
};
