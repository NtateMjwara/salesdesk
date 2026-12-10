-- ============================================================
-- SalesDesk — 0060: BB Motor Group stock copy
--
-- SAFE TO RE-RUN. Code: includes/bb.php (the nightly read and the branch list), includes/importers/BbImporter.php
-- (a dealership's import), includes/bb_dealerships.php and app/admin/bb-dealerships.php (adding BB's branches),
-- cron/bb-nightly.php. Decision: docs/decisions/brand-importers.md, "BB Motor Group" (10 Dec 2026).
--
-- BB Motor Group (bbgroup.co.za) has no group-wide stock list: each of its ~75 dealership websites (bbsinoville.co.za,
-- bbgwmmontana.co.za, …) has its own used-car section (WordPress, the "Motors" listings theme) under /used/. Their
-- robots.txt allows the car pages. Neighbouring sites belong to one BB branch and show the same used cars (e.g. the
-- four Hatfield sites are all branch 6210): ~1 050 listings, ~520 different cars, 30 branches (10 Dec 2026).
-- Sfiso, 10 Dec 2026: build it now; every car labelled used; cars with no photos not listed; one SalesDesk dealership
-- per BB branch, each with its own business account, each car listed once; one commission typed in per dealership;
-- offline by default.
--
-- bb_sites: BB's dealership sites (from the branches page on bbgroup.co.za) with each one's branch code.
-- bb_listings: one row per car per site (a car shown on four sites has four rows), from each site's sitemap.
-- bb_stock: one row per car (keyed by the end of its page address, the same on every site), with its owner branch
-- (the branch whose sites show it most) and the details read from its page. Never stored: the sites' phone numbers.
-- ============================================================

CREATE TABLE IF NOT EXISTS `bb_sites` (
  `host`          VARCHAR(100) NOT NULL COMMENT 'e.g. bbsinoville.co.za',
  `name`          VARCHAR(150) NULL COMMENT 'The site''s own name, e.g. "BB Nissan Sinoville"',
  `branch_code`   INT UNSIGNED NULL COMMENT 'BB''s branch code (the Motors "branch" term), e.g. 5787',
  `listed_cars`   INT UNSIGNED NOT NULL DEFAULT 0,
  `has_used`      TINYINT(1)   NULL COMMENT '1 = has a used-car section; 0 = none (trucks, parts…); NULL = not checked yet',
  `branch_read_at` DATETIME    NULL,
  `last_read_at`  DATETIME     NULL COMMENT 'Last complete read of its used-car sitemap',
  `last_error`    VARCHAR(255) NULL,
  `found_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`host`),
  KEY `idx_bbs_branch` (`branch_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_listings` (
  `host`          VARCHAR(100) NOT NULL,
  `car_key`       VARCHAR(160) NOT NULL COMMENT 'End of the car''s page address, e.g. "ford-fiesta-1-0-ecoboost-ambiente-2017"',
  `url`           VARCHAR(500) NOT NULL,
  `source_modified` DATETIME   NULL COMMENT 'The sitemap''s last change date (UTC)',
  `last_seen_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `missed_reads`  TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Complete reads of the site in a row without it; gone at 2',
  `gone_at`       DATETIME     NULL,
  PRIMARY KEY (`host`, `car_key`),
  KEY `idx_bbl_car` (`car_key`, `gone_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_stock` (
  `car_key`           VARCHAR(160)  NOT NULL,
  `branch_code`       INT UNSIGNED  NULL COMMENT 'Owner branch: the branch whose sites show the car most',
  `url`               VARCHAR(500)  NOT NULL COMMENT 'The page read (on one of the owner branch''s sites)',
  `source_modified`   DATETIME      NULL,
  `title`             VARCHAR(255)  NULL,
  `make`              VARCHAR(80)   NULL,
  `model`             VARCHAR(150)  NULL COMMENT 'Model and variant as written after the make (split by the vehicle names on import)',
  `year`              SMALLINT UNSIGNED NULL,
  `price`             DECIMAL(12,2) NULL,
  `mileage`           INT UNSIGNED  NULL,
  `colour`            VARCHAR(80)   NULL,
  `fuel_type`         VARCHAR(40)   NULL,
  `transmission`      VARCHAR(40)   NULL,
  `body_type`         VARCHAR(60)   NULL,
  `mm_code`           VARCHAR(20)   NULL,
  `stock_number`      VARCHAR(40)   NULL,
  `vin`               VARCHAR(20)   NULL,
  `service_history`   VARCHAR(60)   NULL,
  `description`       TEXT          NULL,
  `image_urls`        JSON          NULL COMMENT 'Photo addresses on the BB site, in order',
  `first_seen_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `gone_at`           DATETIME      NULL COMMENT 'Set when no BB site lists it any more',
  `detail_fetched_at` DATETIME      NULL,
  `detail_modified`   DATETIME      NULL,
  `detail_attempts`   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `detail_error`      VARCHAR(255)  NULL,
  `updated_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`car_key`),
  KEY `idx_bbk_branch` (`branch_code`, `gone_at`),
  KEY `idx_bbk_detail` (`gone_at`, `detail_fetched_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bb_crawls` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `started_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at`  DATETIME     NULL,
  `complete`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = at most a tenth of the sites failed (a failed site keeps its cars)',
  `sites_read`   INT UNSIGNED NOT NULL DEFAULT 0,
  `sites_failed` INT UNSIGNED NOT NULL DEFAULT 0,
  `listed`       INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Different cars listed',
  `new_cars`     INT UNSIGNED NOT NULL DEFAULT 0,
  `gone_cars`    INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_read`   INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_failed` INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_left`   INT UNSIGNED NOT NULL DEFAULT 0,
  `note`         VARCHAR(500) NULL,
  PRIMARY KEY (`id`),
  KEY `idx_bbc_complete` (`complete`, `finished_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which BB branch each SalesDesk dealership lists: one each way.
CREATE TABLE IF NOT EXISTS `bb_dealer_branches` (
  `branch_code` INT UNSIGNED NOT NULL,
  `dealer_id`   INT UNSIGNED NOT NULL,
  `added_by`    INT UNSIGNED NULL DEFAULT NULL,
  `added_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`branch_code`),
  UNIQUE KEY `uq_bbdb_dealer` (`dealer_id`),
  CONSTRAINT `fk_bbdb_dealer` FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Which BB branch each SalesDesk dealership imports (0060)';

-- The commission per dealership (also added by 0045; added here if that hasn't run). Every BB car is used, so BB uses
-- only the used-car commission columns.
SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealer_importers' AND COLUMN_NAME = 'default_commission_type') = 0,
    'ALTER TABLE `dealer_importers` ADD COLUMN `default_commission_type` ENUM(''fixed'',''percentage'') NULL DEFAULT NULL COMMENT ''Commission for new cars from this importer (0045)''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealer_importers' AND COLUMN_NAME = 'default_commission_value') = 0,
    'ALTER TABLE `dealer_importers` ADD COLUMN `default_commission_value` DECIMAL(12,2) NULL DEFAULT NULL COMMENT ''Amount (R) or percentage for new cars; NULL = from the newest car (0045)''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;
