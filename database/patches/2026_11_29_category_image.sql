-- ---------------------------------------------------------------------------
-- Bulbula Brokers — categories.image_path (category cover images)
--
-- For hosts without shell access: import this file in phpMyAdmin instead of
-- running `php database/migrate.php migrate`. Safe to run more than once;
-- the migration runner also skips the column if it already exists.
--
-- IMPORTANT: run it against the database the application actually uses —
-- the value of "database" in config/env.json on the server. A dump of an
-- older or differently named database will change nothing on the site.
-- ---------------------------------------------------------------------------

SET @has_image_path := (
  SELECT COUNT(*)
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'categories'
    AND COLUMN_NAME = 'image_path'
);

SET @ddl := IF(
  @has_image_path = 0,
  'ALTER TABLE `categories` ADD COLUMN `image_path` VARCHAR(300) NULL COMMENT ''Uploaded cover image, relative to the public root''',
  'SELECT ''categories.image_path already present — nothing to do'' AS result'
);

PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
