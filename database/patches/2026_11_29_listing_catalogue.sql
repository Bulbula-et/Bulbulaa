-- ---------------------------------------------------------------------------
-- Bulbula Brokers — listing catalogue (offer type, price, item attributes)
--
-- For hosts without shell access: import this file in phpMyAdmin instead of
-- running `php database/migrate.php migrate`.
--
-- Safe to run more than once: every statement first asks information_schema
-- whether the column or index already exists. It is the SQL equivalent of the
-- PHP migration `20261129000000_listing_catalogue_foundation`, and the migration stays runnable afterwards
-- because it checks the same things.
--
-- Apply the patches in filename order — availability references columns that
-- the catalogue patch creates.
--
-- IMPORTANT: run it against the database the application actually uses (the
-- `database.database` value in config/env.json on the server).
-- ---------------------------------------------------------------------------

-- categories.listing_profile — item family for the listing UI
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'categories' AND COLUMN_NAME = 'listing_profile');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `categories` ADD COLUMN `listing_profile` VARCHAR(20) NOT NULL DEFAULT ''GENERIC''', 'SELECT ''categories.listing_profile already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.offer_type — SALE or RENT
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'offer_type');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `offer_type` VARCHAR(10) NOT NULL DEFAULT ''SALE''', 'SELECT ''branches.offer_type already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.price_amount
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'price_amount');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `price_amount` DECIMAL(14,2) NULL', 'SELECT ''branches.price_amount already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.price_currency
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'price_currency');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `price_currency` CHAR(3) NOT NULL DEFAULT ''ETB''', 'SELECT ''branches.price_currency already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.price_period
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'price_period');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `price_period` VARCHAR(10) NOT NULL DEFAULT ''ONE_TIME''', 'SELECT ''branches.price_period already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.price_negotiable
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'price_negotiable');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `price_negotiable` TINYINT(1) NOT NULL DEFAULT 0', 'SELECT ''branches.price_negotiable already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.available_from
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'available_from');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `available_from` DATE NULL', 'SELECT ''branches.available_from already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.expires_at
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'expires_at');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `expires_at` DATETIME NULL', 'SELECT ''branches.expires_at already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.attributes_json
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'attributes_json');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `attributes_json` JSON NULL', 'SELECT ''branches.attributes_json already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.bedrooms
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'bedrooms');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `bedrooms` TINYINT UNSIGNED NULL', 'SELECT ''branches.bedrooms already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.bathrooms
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'bathrooms');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `bathrooms` TINYINT UNSIGNED NULL', 'SELECT ''branches.bathrooms already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.size_sqm
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'size_sqm');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `size_sqm` DECIMAL(10,2) NULL', 'SELECT ''branches.size_sqm already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.furnishing
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'furnishing');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `furnishing` VARCHAR(20) NULL', 'SELECT ''branches.furnishing already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.vehicle_year
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'vehicle_year');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `vehicle_year` SMALLINT UNSIGNED NULL', 'SELECT ''branches.vehicle_year already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.mileage_km
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'mileage_km');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `mileage_km` INT UNSIGNED NULL', 'SELECT ''branches.mileage_km already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.transmission
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'transmission');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `transmission` VARCHAR(12) NULL', 'SELECT ''branches.transmission already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.fuel_type
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'fuel_type');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `fuel_type` VARCHAR(12) NULL', 'SELECT ''branches.fuel_type already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- branches.item_condition
SET @has_column := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND COLUMN_NAME = 'item_condition');
SET @ddl := IF(@has_column = 0, 'ALTER TABLE `branches` ADD COLUMN `item_condition` VARCHAR(12) NULL', 'SELECT ''branches.item_condition already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- index idx_listing_offer_price
SET @has_index := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND INDEX_NAME = 'idx_listing_offer_price');
SET @ddl := IF(@has_index = 0, 'CREATE INDEX `idx_listing_offer_price` ON `branches` (`offer_type`, `price_amount`)', 'SELECT ''idx_listing_offer_price already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- index idx_listing_expiry
SET @has_index := (SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'branches' AND INDEX_NAME = 'idx_listing_expiry');
SET @ddl := IF(@has_index = 0, 'CREATE INDEX `idx_listing_expiry` ON `branches` (`publication_status`, `expires_at`)', 'SELECT ''idx_listing_expiry already present - nothing to do'' AS result');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

