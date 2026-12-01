-- ---------------------------------------------------------------------------
-- Bulbula Brokers — listing availability and closure record
--
-- For hosts without shell access: import this file in phpMyAdmin instead of
-- running `php database/migrate.php migrate`.
--
-- Safe to run more than once: every statement first asks information_schema
-- whether the column or index already exists. It is the SQL equivalent of the
-- PHP migration `20261129000100_listing_availability_closure`, and the migration stays runnable afterwards
-- because it checks the same things.
--
-- Apply the patches in filename order — availability references columns that
-- the catalogue patch creates.
--
-- IMPORTANT: run it against the database the application actually uses (the
-- `database.database` value in config/env.json on the server).
-- ---------------------------------------------------------------------------

-- branches.availability_status — AVAILABLE / RESERVED / SOLD / RENTED / WITHDRAWN
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'availability_status');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `availability_status` VARCHAR(12) NOT NULL DEFAULT ''AVAILABLE''', 'SELECT ''branches.availability_status already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.reserved_at
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'reserved_at');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `reserved_at` DATETIME NULL', 'SELECT ''branches.reserved_at already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.closed_at
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'closed_at');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `closed_at` DATETIME NULL', 'SELECT ''branches.closed_at already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.closed_by_staff_id
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'closed_by_staff_id');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `closed_by_staff_id` BIGINT UNSIGNED NULL', 'SELECT ''branches.closed_by_staff_id already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.close_reason_code
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'close_reason_code');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `close_reason_code` VARCHAR(40) NULL', 'SELECT ''branches.close_reason_code already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.close_notes
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'close_notes');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `close_notes` VARCHAR(500) NULL', 'SELECT ''branches.close_notes already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.final_price_amount
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'final_price_amount');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `final_price_amount` DECIMAL(14,2) NULL', 'SELECT ''branches.final_price_amount already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.final_price_currency
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'final_price_currency');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `final_price_currency` CHAR(3) NULL', 'SELECT ''branches.final_price_currency already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- index idx_listing_browse
SET @has_index := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND INDEX_NAME = 'idx_listing_browse');
SET @ddl := IF(@has_index = 0, 'CREATE INDEX `idx_listing_browse` ON `branches` (`publication_status`, `availability_status`, `offer_type`, `price_amount`)', 'SELECT ''idx_listing_browse already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

