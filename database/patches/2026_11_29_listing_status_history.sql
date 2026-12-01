-- ---------------------------------------------------------------------------
-- Bulbula Brokers — append-only listing status history
--
-- For hosts without shell access: import this file in phpMyAdmin instead of
-- running `php database/migrate.php migrate`. It is the SQL equivalent of the
-- PHP migration `20261129000200_listing_status_history` and is safe to re-run.
--
-- ON DELETE RESTRICT means a listing that has history can never be deleted:
-- the broker record outlives the advertisement by construction. Apply this
-- after the catalogue and availability patches.
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `listing_status_history` (
  `id`                       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `branch_id`                BIGINT UNSIGNED NOT NULL,
  `event_type`               VARCHAR(30) NOT NULL,
  `from_publication_status`  VARCHAR(30) NULL,
  `to_publication_status`    VARCHAR(30) NULL,
  `from_availability_status` VARCHAR(20) NULL,
  `to_availability_status`   VARCHAR(20) NULL,
  `price_amount`             DECIMAL(14,2) NULL,
  `price_currency`           CHAR(3) NULL,
  `actor_type`               VARCHAR(12) NOT NULL,
  `actor_id`                 BIGINT UNSIGNED NULL,
  `reason_code`              VARCHAR(40) NULL,
  `notes`                    VARCHAR(500) NULL,
  `created_at`               DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_lsh_branch` (`branch_id`, `created_at`),
  CONSTRAINT `fk_lsh_branch` FOREIGN KEY (`branch_id`) REFERENCES `branches` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
