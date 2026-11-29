<?php
declare(strict_types=1);

use Bulbula\Database\Migration;

/**
 * Every category carries an optional cover image. Until now the public site
 * borrowed stock photography by slug, which meant a category could show a
 * picture nobody in the brokerage had chosen.
 */
return new class implements Migration {
    public function description(): string
    {
        return 'Add an optional uploaded cover image to categories';
    }

    public function up(PDO $pdo, string $driver): void
    {
        if ($driver === 'mysql') {
            $pdo->exec("ALTER TABLE categories ADD COLUMN image_path VARCHAR(300) NULL COMMENT 'Uploaded cover image, relative to the public root' AFTER icon_key");
            return;
        }

        $pdo->exec('ALTER TABLE categories ADD COLUMN image_path TEXT NULL');
    }
};
