-- ============================================================================
-- Bulbula.et — remove the abandoned legacy prototype tables
--
-- The database you sent (arkeonet_bulbulaet) contains a 15-table prototype
-- from an earlier codebase: `branches.label`, `branches.status`,
-- `categories.name`, `permission_records`, `audit_entries`, … Its table names
-- collide with the real V1 schema (26 tables), so `CREATE TABLE IF NOT EXISTS`
-- would silently keep the old shapes and the site would fail at runtime.
--
-- The dump contains NO business data: the only rows are 16 bookkeeping rows in
-- `migrations`. Take a backup anyway (phpMyAdmin → Export → Go) before running.
--
-- Run this ONLY against the database that still has the old prototype tables.
-- If you create a fresh empty database instead, skip this file entirely.
-- ============================================================================

SET FOREIGN_KEY_CHECKS = 0;

DROP TABLE IF EXISTS `migrations`;
DROP TABLE IF EXISTS `redirects`;
DROP TABLE IF EXISTS `permission_records`;
DROP TABLE IF EXISTS `business_categories`;
DROP TABLE IF EXISTS `audit_entries`;
DROP TABLE IF EXISTS `provider_identities`;
DROP TABLE IF EXISTS `otp_requests`;
DROP TABLE IF EXISTS `rate_limits`;
DROP TABLE IF EXISTS `sessions`;
DROP TABLE IF EXISTS `sub_cities`;

-- These five also exist in the V1 schema with a different structure, so they
-- must go too before the schema file is imported.
DROP TABLE IF EXISTS `branches`;
DROP TABLE IF EXISTS `businesses`;
DROP TABLE IF EXISTS `categories`;
DROP TABLE IF EXISTS `areas`;
DROP TABLE IF EXISTS `customers`;

SET FOREIGN_KEY_CHECKS = 1;

-- After this, import database/schema_v1_mysql.sql, then (optionally) the pilot
-- seed. See database/INSTALL_MYSQL.md for the full sequence.
