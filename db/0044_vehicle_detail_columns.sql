-- ============================================================
-- SalesDesk — 0044: the vehicle detail and import columns that no migration in this repo creates
--
-- SAFE TO RE-RUN, and a no-op on the live database (Dec 2026 speed audit, P3).
--
-- Migrations 0010 and 0011 (vehicle details, inventory import) were run on the server in 2026 but never committed;
-- db/schema_consolidated.sql has their result. A database built from db/0002–0043 alone was missing these, so the
-- car page, the car form and the importers failed on it (e.g. "Unknown column fuel_consumption_l100km"). This adds
-- each one only if it isn't there:
--
--   vehicle_imports   one row per import run (CSV, Motus, Westvaal); its history shows on the Import page
--   cars              variant, VIN, M&M code, engine and economy figures, history and warranty details, VAT scheme,
--                     import keys (source_platform + source_external_id, dealer_stock_no, import_id) and the import's
--                     raw row / source photo URLs; with their unique keys and indexes
--
-- Types and defaults match schema_consolidated.sql (0011's per-dealer VIN key included).
-- ============================================================

CREATE TABLE IF NOT EXISTS vehicle_imports (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    uuid            CHAR(36) NOT NULL,
    dealer_id       INT UNSIGNED NOT NULL,
    initiated_by    INT UNSIGNED NULL DEFAULT NULL COMMENT 'users.id who started the run; NULL for a scheduled job',
    source_platform VARCHAR(40) NOT NULL COMMENT 'csv, motus, westvaal … (matches cars.source_platform)',
    source_ref      VARCHAR(255) NULL DEFAULT NULL COMMENT 'What was imported: file name, feed or page URL (audit only)',
    status          ENUM('processing','completed','failed') NOT NULL DEFAULT 'processing',
    total_rows      INT UNSIGNED NULL DEFAULT NULL,
    imported_count  INT UNSIGNED NOT NULL DEFAULT 0,
    updated_count   INT UNSIGNED NOT NULL DEFAULT 0,
    skipped_count   INT UNSIGNED NOT NULL DEFAULT 0,
    failed_count    INT UNSIGNED NOT NULL DEFAULT 0,
    row_errors      LONGTEXT NULL COMMENT 'JSON list of {row, message}',
    error_message   TEXT NULL COMMENT 'Set when the whole run failed',
    started_at      DATETIME NOT NULL,
    completed_at    DATETIME NULL DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uuid (uuid),
    KEY fk_vimport_actor (initiated_by),
    KEY idx_vimport_dealer (dealer_id),
    KEY idx_vimport_status (status),
    KEY idx_vimport_source (source_platform),
    CONSTRAINT fk_vimport_actor  FOREIGN KEY (initiated_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT fk_vimport_dealer FOREIGN KEY (dealer_id) REFERENCES dealers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='One row per inventory import run (0010, restored in 0044)';

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'variant') = 0,
    'ALTER TABLE `cars` ADD COLUMN `variant` VARCHAR(150) NULL DEFAULT NULL COMMENT ''Trim/derivative, e.g. 1.4T Comfortline DSG''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'vin') = 0,
    'ALTER TABLE `cars` ADD COLUMN `vin` VARCHAR(17) NULL DEFAULT NULL COMMENT ''17-character VIN: de-duplication and buyer verification''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'mm_code') = 0,
    'ALTER TABLE `cars` ADD COLUMN `mm_code` VARCHAR(20) NULL DEFAULT NULL COMMENT ''TransUnion / M&M vehicle code''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'engine_capacity_cc') = 0,
    'ALTER TABLE `cars` ADD COLUMN `engine_capacity_cc` SMALLINT UNSIGNED NULL DEFAULT NULL COMMENT ''Engine displacement in cc''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'cylinders') = 0,
    'ALTER TABLE `cars` ADD COLUMN `cylinders` TINYINT UNSIGNED NULL DEFAULT NULL', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'induction') = 0,
    'ALTER TABLE `cars` ADD COLUMN `induction` ENUM(''na'',''turbo'',''twin_turbo'',''supercharged'') NULL DEFAULT NULL', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'power_kw') = 0,
    'ALTER TABLE `cars` ADD COLUMN `power_kw` SMALLINT UNSIGNED NULL DEFAULT NULL COMMENT ''Peak power in kW''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'torque_nm') = 0,
    'ALTER TABLE `cars` ADD COLUMN `torque_nm` SMALLINT UNSIGNED NULL DEFAULT NULL COMMENT ''Peak torque in Nm''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'gears') = 0,
    'ALTER TABLE `cars` ADD COLUMN `gears` TINYINT UNSIGNED NULL DEFAULT NULL COMMENT ''Number of forward gears''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'fuel_consumption_l100km') = 0,
    'ALTER TABLE `cars` ADD COLUMN `fuel_consumption_l100km` DECIMAL(4,1) UNSIGNED NULL DEFAULT NULL COMMENT ''Combined-cycle claimed consumption, L/100km''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'co2_emissions_gkm') = 0,
    'ALTER TABLE `cars` ADD COLUMN `co2_emissions_gkm` SMALLINT UNSIGNED NULL DEFAULT NULL COMMENT ''CO2 emissions, g/km''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'previous_owners') = 0,
    'ALTER TABLE `cars` ADD COLUMN `previous_owners` TINYINT UNSIGNED NULL DEFAULT NULL', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'service_history') = 0,
    'ALTER TABLE `cars` ADD COLUMN `service_history` ENUM(''full'',''partial'',''none'',''unknown'') NOT NULL DEFAULT ''unknown''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'has_service_book') = 0,
    'ALTER TABLE `cars` ADD COLUMN `has_service_book` TINYINT(1) NOT NULL DEFAULT 0', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'is_written_off') = 0,
    'ALTER TABLE `cars` ADD COLUMN `is_written_off` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''Insurance write-off / accident-damaged: a legally significant disclosure''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'interior_colour') = 0,
    'ALTER TABLE `cars` ADD COLUMN `interior_colour` VARCHAR(40) NULL DEFAULT NULL', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'doors') = 0,
    'ALTER TABLE `cars` ADD COLUMN `doors` TINYINT UNSIGNED NULL DEFAULT NULL', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'seats') = 0,
    'ALTER TABLE `cars` ADD COLUMN `seats` TINYINT UNSIGNED NULL DEFAULT NULL', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'warranty_type') = 0,
    'ALTER TABLE `cars` ADD COLUMN `warranty_type` ENUM(''none'',''manufacturer'',''extended'',''dealer'') NOT NULL DEFAULT ''none''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'warranty_expiry_date') = 0,
    'ALTER TABLE `cars` ADD COLUMN `warranty_expiry_date` DATE NULL DEFAULT NULL', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'warranty_expiry_km') = 0,
    'ALTER TABLE `cars` ADD COLUMN `warranty_expiry_km` INT UNSIGNED NULL DEFAULT NULL', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'service_plan_expiry_date') = 0,
    'ALTER TABLE `cars` ADD COLUMN `service_plan_expiry_date` DATE NULL DEFAULT NULL', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'service_plan_expiry_km') = 0,
    'ALTER TABLE `cars` ADD COLUMN `service_plan_expiry_km` INT UNSIGNED NULL DEFAULT NULL', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'vat_inclusive') = 0,
    'ALTER TABLE `cars` ADD COLUMN `vat_inclusive` TINYINT(1) NOT NULL DEFAULT 1 COMMENT ''1 = standard VAT, 0 = second-hand goods / margin scheme''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'source_platform') = 0,
    'ALTER TABLE `cars` ADD COLUMN `source_platform` VARCHAR(40) NOT NULL DEFAULT ''manual'' COMMENT ''Where the listing came from: manual, csv, motus, westvaal …''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'source_external_id') = 0,
    'ALTER TABLE `cars` ADD COLUMN `source_external_id` VARCHAR(100) NULL DEFAULT NULL COMMENT ''The listing id on the source platform (upsert key with source_platform)''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'import_id') = 0,
    'ALTER TABLE `cars` ADD COLUMN `import_id` INT UNSIGNED NULL DEFAULT NULL COMMENT ''vehicle_imports run that created or last updated this car''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'dealer_stock_no') = 0,
    'ALTER TABLE `cars` ADD COLUMN `dealer_stock_no` VARCHAR(60) NULL DEFAULT NULL COMMENT ''The dealer''''s own stock number''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'last_imported_at') = 0,
    'ALTER TABLE `cars` ADD COLUMN `last_imported_at` DATETIME NULL DEFAULT NULL', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'import_raw_payload') = 0,
    'ALTER TABLE `cars` ADD COLUMN `import_raw_payload` LONGTEXT NULL DEFAULT NULL COMMENT ''Original import row as JSON, for debugging''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'source_image_urls') = 0,
    'ALTER TABLE `cars` ADD COLUMN `source_image_urls` LONGTEXT NULL DEFAULT NULL COMMENT ''Image URLs at the source before re-hosting''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND INDEX_NAME = 'uq_car_vin_dealer') = 0,
    'ALTER TABLE `cars` ADD UNIQUE KEY `uq_car_vin_dealer` (`dealer_id`,`vin`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND INDEX_NAME = 'uq_car_source') = 0,
    'ALTER TABLE `cars` ADD UNIQUE KEY `uq_car_source` (`source_platform`,`source_external_id`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND INDEX_NAME = 'uq_car_dealer_stockno') = 0,
    'ALTER TABLE `cars` ADD UNIQUE KEY `uq_car_dealer_stockno` (`dealer_id`,`dealer_stock_no`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND INDEX_NAME = 'idx_car_mmcode') = 0,
    'ALTER TABLE `cars` ADD KEY `idx_car_mmcode` (`mm_code`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND INDEX_NAME = 'idx_car_variant') = 0,
    'ALTER TABLE `cars` ADD KEY `idx_car_variant` (`variant`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND INDEX_NAME = 'idx_car_import') = 0,
    'ALTER TABLE `cars` ADD KEY `idx_car_import` (`import_id`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND CONSTRAINT_NAME = 'fk_car_import') = 0,
    'ALTER TABLE `cars` ADD CONSTRAINT `fk_car_import` FOREIGN KEY (`import_id`) REFERENCES `vehicle_imports` (`id`) ON DELETE SET NULL', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SELECT '0044 applied — every vehicle detail and import column is in place' AS result;
