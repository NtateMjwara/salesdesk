-- ============================================================
-- SalesDesk — 0059: Alpine Motor Group stock copy
--
-- SAFE TO RE-RUN. Code: includes/alpine.php (the nightly read and the dealership list),
-- includes/importers/AlpineImporter.php (a dealership's import), includes/alpine_dealerships.php and
-- app/admin/alpine-dealerships.php (adding Alpine's dealerships), cron/alpine-nightly.php.
-- Decision: docs/decisions/brand-importers.md, "Alpine Motor Group" (10 Dec 2026).
--
-- Alpine Motor Group's website (www.alpinemotors.co.za) is built by iX, like Alpine's, and its pages load the
-- group's cars from iX's stock service (engineapi.e5.ix.co.za), which returns every car with its dealership, VIN,
-- photos and specs. Sfiso, 10 Dec 2026: build it now, new, used and demo cars, cars with no photos not listed, same as
-- Alpine: one SalesDesk dealership per Alpine dealership, each with its own business account, offline by default,
-- commission set per dealership (one amount for new cars, one for used and demo).
--
-- alpine_stock holds one row per car. The service also returns Alpine's cost price, trade-in ("stand-in")
-- value, registration number and engine number: those are never stored. Rows are never deleted by the job: a car
-- that leaves the site gets gone_at (after two complete reads without it), and the dealerships' copies are marked
-- sold.
-- ============================================================

CREATE TABLE IF NOT EXISTS `alpine_stock` (
  `stock_id`          INT UNSIGNED  NOT NULL COMMENT 'iX vehicleStockID (the number at the end of the car''s page address)',
  `client_id`         INT UNSIGNED  NOT NULL COMMENT 'iX dealership id (clientID): which Alpine dealership has the car',
  `client_name`       VARCHAR(150)  NULL COMMENT 'Dealership name as Alpine shows it, e.g. "VW Northcliff"',
  `province`          VARCHAR(60)   NULL,
  `client_town`       VARCHAR(80)   NULL COMMENT 'The dealership''s town as iX gives it, e.g. "Pinetown"',
  `client_lat`        DECIMAL(9,6)  NULL COMMENT 'The dealership''s map position',
  `client_lng`        DECIMAL(9,6)  NULL,
  `department`        ENUM('new','used','demo') NOT NULL,
  `make`              VARCHAR(80)   NULL,
  `model`             VARCHAR(100)  NULL,
  `variant`           VARCHAR(150)  NULL,
  `year`              SMALLINT UNSIGNED NULL,
  `price`             DECIMAL(12,2) NULL COMMENT 'Selling price in rand, as shown on the site',
  `mileage`           INT UNSIGNED  NULL,
  `colour`            VARCHAR(60)   NULL,
  `fuel_type`         VARCHAR(40)   NULL,
  `transmission`      VARCHAR(40)   NULL,
  `drive`             VARCHAR(20)   NULL,
  `body_type`         VARCHAR(60)   NULL,
  `engine_cc`         SMALLINT UNSIGNED NULL,
  `doors`             TINYINT UNSIGNED NULL,
  `power_kw`          SMALLINT UNSIGNED NULL,
  `vin`               VARCHAR(20)   NULL,
  `stock_code`        VARCHAR(40)   NULL COMMENT 'The dealership''s own stock number',
  `service_history`   TINYINT(1)    NULL COMMENT '1 = full service history',
  `description`       TEXT          NULL COMMENT 'The car''s comments on the site, as written (cleaned on import)',
  `extras`            TEXT          NULL COMMENT 'The car''s extras on the site, as written',
  `image_urls`        JSON          NULL COMMENT 'Photo addresses on image.blob.ix.co.za, in order',
  `source_changed_at` DATETIME      NULL COMMENT 'When iX last changed the car (lastChangeDate)',
  `first_seen_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Last read that found it',
  `missed_reads`      TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Complete reads in a row without it; gone at 2',
  `gone_at`           DATETIME      NULL,
  `updated_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`stock_id`),
  KEY `idx_als_client` (`client_id`, `gone_at`),
  KEY `idx_als_gone` (`gone_at`, `last_seen_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per nightly read, so the pages can say how fresh the copy is, and so cars are only marked gone after
-- reads that got every page (complete = 1).
CREATE TABLE IF NOT EXISTS `alpine_crawls` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `started_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at`  DATETIME     NULL,
  `complete`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = every page of the stock was read',
  `reported`     INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'How many cars the service said it had',
  `new_found`    INT UNSIGNED NOT NULL DEFAULT 0,
  `used_found`   INT UNSIGNED NOT NULL DEFAULT 0,
  `demo_found`   INT UNSIGNED NOT NULL DEFAULT 0,
  `new_cars`     INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Cars seen for the first time',
  `gone_cars`    INT UNSIGNED NOT NULL DEFAULT 0,
  `requests`     INT UNSIGNED NOT NULL DEFAULT 0,
  `note`         VARCHAR(500) NULL,
  PRIMARY KEY (`id`),
  KEY `idx_alc_complete` (`complete`, `finished_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which Alpine dealership each SalesDesk dealership lists: one each way (each Alpine dealership is its own SalesDesk
-- dealership, with its own business account).
CREATE TABLE IF NOT EXISTS `alpine_dealer_branches` (
  `client_id`  INT UNSIGNED NOT NULL COMMENT 'iX dealership id (alpine_stock.client_id)',
  `dealer_id`  INT UNSIGNED NOT NULL,
  `added_by`   INT UNSIGNED NULL DEFAULT NULL COMMENT 'users.id; NULL for the nightly job',
  `added_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`client_id`),
  UNIQUE KEY `uq_aldb_dealer` (`dealer_id`),
  CONSTRAINT `fk_aldb_dealer` FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Which Alpine dealership each SalesDesk dealership imports (0059)';

-- Commission for a dealership's new imported cars. default_commission_* (added by 0045, added here too if 0045
-- hasn't run) is for used and demo cars; new_commission_* is for brand-new cars (Alpine sells new cars too).
SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealer_importers' AND COLUMN_NAME = 'default_commission_type') = 0,
    'ALTER TABLE `dealer_importers` ADD COLUMN `default_commission_type` ENUM(''fixed'',''percentage'') NULL DEFAULT NULL COMMENT ''Commission for new cars from this importer (0045)''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealer_importers' AND COLUMN_NAME = 'default_commission_value') = 0,
    'ALTER TABLE `dealer_importers` ADD COLUMN `default_commission_value` DECIMAL(12,2) NULL DEFAULT NULL COMMENT ''Amount (R) or percentage for new cars; NULL = from the newest car (0045)''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealer_importers' AND COLUMN_NAME = 'new_commission_type') = 0,
    'ALTER TABLE `dealer_importers` ADD COLUMN `new_commission_type` ENUM(''fixed'',''percentage'') NULL DEFAULT NULL COMMENT ''Commission for brand-new (condition new) cars from this importer (0046)''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealer_importers' AND COLUMN_NAME = 'new_commission_value') = 0,
    'ALTER TABLE `dealer_importers` ADD COLUMN `new_commission_value` DECIMAL(12,2) NULL DEFAULT NULL COMMENT ''Amount (R) or percentage for brand-new cars (0046)''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;
