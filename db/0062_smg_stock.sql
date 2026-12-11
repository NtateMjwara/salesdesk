-- ============================================================
-- SalesDesk — 0062: SMG stock copy
--
-- SAFE TO RE-RUN. Code: includes/smg.php (the nightly read and the dealership list), includes/importers/SmgImporter.php
-- (a dealership's import), includes/smg_dealerships.php and app/admin/smg-dealerships.php (adding SMG's dealerships),
-- cron/smg-nightly.php. Decision: docs/decisions/brand-importers.md, "SMG" (11 Dec 2026).
--
-- SMG's website (smg.co.za) is WordPress with WooCommerce; its robots.txt allows everything but admin and cart pages.
-- WooCommerce's public product feed (/wp-json/wc/store/v1/products) lists every vehicle with its price and photos (on
-- smg.co.za, permanent addresses); WordPress's feed lists SMG's branches (/wp-json/wp/v2/branch); each vehicle's page
-- adds its branch, new or used, make, model, year, mileage, specs, features and comments. Sfiso, 11 Dec 2026: build it
-- now, new and used, cars only (no boats or motorbikes), same as Alpine: one SalesDesk dealership per SMG dealership,
-- each with its own business account, two commissions per dealership (new; used and demo), offline by default, cars with
-- no photos not listed.
--
-- smg_branches: SMG's branches (dealerships) by SMG's own id. smg_stock: one row per vehicle (boats and motorbikes are
-- kept in the copy but never imported). Rows are never deleted by the job: a vehicle that leaves the site gets gone_at
-- (after two complete reads without it), and the dealerships' copies are marked sold. Never stored: phone numbers.
-- ============================================================

CREATE TABLE IF NOT EXISTS `smg_branches` (
  `branch_id`     INT UNSIGNED NOT NULL COMMENT 'SMG''s id for the branch (the branch post id, data-branch_id on car pages)',
  `name`          VARCHAR(150) NOT NULL COMMENT 'As SMG shows it, e.g. "BMW Umhlanga"',
  `slug`          VARCHAR(150) NULL,
  `first_seen_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`branch_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `smg_stock` (
  `product_id`        INT UNSIGNED  NOT NULL COMMENT 'WooCommerce product id',
  `stock_code`        VARCHAR(40)   NULL COMMENT 'SMG''s stock system id (the end of the car''s address), e.g. "28866196"',
  `stock_no`          VARCHAR(40)   NULL COMMENT 'The dealership''s own stock number, e.g. "USE506808"',
  `branch_id`         INT UNSIGNED  NULL COMMENT 'smg_branches.branch_id, from the car''s page',
  `url`               VARCHAR(500)  NOT NULL,
  `title`             VARCHAR(255)  NULL COMMENT 'Name in the product feed, e.g. "BMW iX3 M Sport"',
  `department`        ENUM('new','used','demo') NULL COMMENT 'From the car''s page (New/Used)',
  `classification`    VARCHAR(30)   NULL COMMENT 'From the car''s page: car, bike, boat…; only cars are imported',
  `make`              VARCHAR(80)   NULL,
  `model`             VARCHAR(150)  NULL COMMENT 'Model and variant as written (split by the vehicle names on import)',
  `year`              SMALLINT UNSIGNED NULL,
  `price`             DECIMAL(12,2) NULL COMMENT 'From the product feed, every night',
  `mileage`           INT UNSIGNED  NULL,
  `colour`            VARCHAR(80)   NULL,
  `fuel_type`         VARCHAR(40)   NULL,
  `transmission`      VARCHAR(40)   NULL,
  `body_type`         VARCHAR(60)   NULL,
  `mm_code`           VARCHAR(20)   NULL,
  `service_history`   VARCHAR(60)   NULL,
  `features`          TEXT          NULL,
  `description`       TEXT          NULL COMMENT 'The car''s comments, as written (cleaned on import)',
  `image_urls`        JSON          NULL COMMENT 'Photo addresses on smg.co.za, in order (from the product feed)',
  `first_seen_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Last product feed read that had it',
  `missed_reads`      TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Complete reads in a row without it; gone at 2',
  `gone_at`           DATETIME      NULL,
  `detail_fetched_at` DATETIME      NULL COMMENT 'Last time the car''s page was read',
  `detail_attempts`   TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Failed page reads in a row',
  `detail_error`      VARCHAR(255)  NULL,
  `updated_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`product_id`),
  KEY `idx_smgs_branch` (`branch_id`, `gone_at`),
  KEY `idx_smgs_gone` (`gone_at`, `last_seen_at`),
  KEY `idx_smgs_detail` (`gone_at`, `detail_fetched_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per nightly read, so the pages can say how fresh the copy is, and so cars are only marked gone after
-- reads that got the whole product feed (complete = 1).
CREATE TABLE IF NOT EXISTS `smg_crawls` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `started_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at`  DATETIME     NULL,
  `complete`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = the whole product feed was read',
  `listed`       INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Vehicles in the product feed',
  `reported`     INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'How many the feed said it had',
  `new_cars`     INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Vehicles seen for the first time',
  `gone_cars`    INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_read`   INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Car pages read',
  `pages_failed` INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_left`   INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Car pages due but left for the next run',
  `note`         VARCHAR(500) NULL,
  PRIMARY KEY (`id`),
  KEY `idx_smgc_complete` (`complete`, `finished_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which SMG branch each SalesDesk dealership lists: one each way.
CREATE TABLE IF NOT EXISTS `smg_dealer_branches` (
  `branch_id`  INT UNSIGNED NOT NULL COMMENT 'smg_branches.branch_id',
  `dealer_id`  INT UNSIGNED NOT NULL,
  `added_by`   INT UNSIGNED NULL DEFAULT NULL COMMENT 'users.id; NULL for the nightly job',
  `added_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`branch_id`),
  UNIQUE KEY `uq_smgdb_dealer` (`dealer_id`),
  CONSTRAINT `fk_smgdb_dealer` FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Which SMG branch each SalesDesk dealership imports (0062)';

-- Commission for a dealership's new imported cars. default_commission_* (added by 0045, added here too if 0045
-- hasn't run) is for used and demo cars; new_commission_* is for brand-new cars.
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
