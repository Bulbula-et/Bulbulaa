-- ============================================================================
-- Bulbula.et — remove the abandoned legacy prototype tables
--
-- The database on the server still contains a 15-table prototype from an
-- earlier codebase: `branches.label`, `branches.status`, `categories.name`,
-- `permission_records`, `audit_entries`, `sub_cities`, … Those table names
-- collide with the real V1 schema (26 tables). With `CREATE TABLE IF NOT
-- EXISTS`, MySQL silently keeps the old tables, and the new child tables then
-- fail with:
--     #1005 - Can't create table ... (errno: 150 "Foreign key constraint is
--             incorrectly formed")
-- because e.g. `categories.id` is BIGINT in the prototype but INT UNSIGNED in
-- the V1 schema.
--
-- The prototype holds NO business data (only 16 rows in `migrations`), but
-- take a backup first: phpMyAdmin → Export → Quick → Go.
--
-- HOW TO RUN: paste this whole file into the SQL tab and press Go once.
-- Run it as one script — not line by line — so the FOREIGN_KEY_CHECKS wrapper
-- applies. Tables are also listed children-first, so it works even if the
-- wrapper is lost.
-- ============================================================================

SET FOREIGN_KEY_CHECKS = 0;

-- Child tables first (they point at the tables dropped further down).
DROP TABLE IF EXISTS `branches`;
DROP TABLE IF EXISTS `permission_records`;
DROP TABLE IF EXISTS `business_categories`;
DROP TABLE IF EXISTS `areas`;
DROP TABLE IF EXISTS `businesses`;
DROP TABLE IF EXISTS `categories`;
DROP TABLE IF EXISTS `provider_identities`;
DROP TABLE IF EXISTS `otp_requests`;
DROP TABLE IF EXISTS `sessions`;
DROP TABLE IF EXISTS `rate_limits`;
DROP TABLE IF EXISTS `redirects`;
DROP TABLE IF EXISTS `audit_entries`;
DROP TABLE IF EXISTS `customers`;
DROP TABLE IF EXISTS `sub_cities`;
DROP TABLE IF EXISTS `migrations`;

SET FOREIGN_KEY_CHECKS = 1;

-- Confirm the prototype is gone. After this script the database should contain
-- NO tables at all, then you import database/schema_v1_mysql.sql.
-- SELECT TABLE_NAME FROM information_schema.tables WHERE table_schema = DATABASE();
