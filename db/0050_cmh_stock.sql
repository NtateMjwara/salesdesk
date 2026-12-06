-- ============================================================
-- SalesDesk — 0050: CMH Group stock copy
--
-- SAFE TO RE-RUN. Code: includes/cmh.php (the nightly read and the dealership list),
-- includes/importers/CmhImporter.php (a dealership's import), includes/cmh_dealerships.php and
-- app/admin/cmh-dealerships.php (adding CMH's dealerships), cron/cmh-nightly.php.
-- Decision: docs/decisions/brand-importers.md, "CMH Group" (6 Dec 2026).
--
-- CMH Group's site (cmh.co.za, WordPress with WooCommerce) lists about 1 900 used and demo cars ("CMH Pre-Owned
-- Cars") at about 32 CMH dealerships in Gauteng and KwaZulu-Natal. Its robots.txt allows the car pages. SalesDesk
-- reads WordPress's public feed for the car list (each car's dealership, labels and when it last changed),
-- WooCommerce's public store feed for every car's current price, and each car's own page for the mileage, specs,
-- description and photos (on www.carshophub.co.za, the stock service CMH uses). Sfiso, 6 Dec 2026: build it now,
-- used and demo, same as NTT: one SalesDesk dealership per CMH dealership with its own business account, two
-- commissions typed in per dealership, offline by default.
--
-- cmh_stock holds one row per car, keyed by CMH's stock code (the car's SKU, e.g. "10bmdemu04555", the end of its
-- page address). cmh_dealers holds CMH's dealerships (WordPress "dealers" terms) with the address CMH's dealer list
-- shows. Never stored: the dealerships' phone numbers and lead email addresses.
-- ============================================================

CREATE TABLE IF NOT EXISTS `cmh_stock` (
  `stock_key`         VARCHAR(40)   NOT NULL COMMENT 'CMH stock code (SKU), lower case',
  `post_id`           INT UNSIGNED  NULL COMMENT 'CMH''s WordPress id for the car',
  `url`               VARCHAR(500)  NOT NULL COMMENT 'The car''s page on cmh.co.za',
  `title`             VARCHAR(255)  NULL COMMENT 'e.g. "2026 Ford Ranger 2.0D SIT XLT 4x4 Auto Double Cab"',
  `source_modified`   DATETIME      NULL COMMENT 'When CMH last changed the car (UTC)',
  `dealer_term_id`    INT UNSIGNED  NULL COMMENT 'Which CMH dealership has the car (cmh_dealers)',
  `status_label`      VARCHAR(40)   NULL COMMENT 'CMH''s own label: retail, special-demo, used-special, retail-2, special-new',
  `condition_type`    ENUM('new','used','demo') NULL COMMENT 'Worked out when the page is read (see includes/cmh.php)',
  `make`              VARCHAR(80)   NULL,
  `model`             VARCHAR(100)  NULL,
  `variant`           VARCHAR(150)  NULL,
  `year`              SMALLINT UNSIGNED NULL,
  `price`             DECIMAL(12,2) NULL COMMENT 'Current price from the store feed (the "Now" price of a special)',
  `price_read_at`     DATETIME      NULL,
  `mileage`           INT UNSIGNED  NULL,
  `fuel_type`         VARCHAR(40)   NULL,
  `transmission`      VARCHAR(40)   NULL,
  `drive`             VARCHAR(40)   NULL,
  `body_type`         VARCHAR(60)   NULL,
  `engine_cc`         SMALLINT UNSIGNED NULL,
  `doors`             TINYINT UNSIGNED NULL,
  `power_kw`          SMALLINT UNSIGNED NULL,
  `stock_number`      VARCHAR(40)   NULL COMMENT 'As CMH shows it, e.g. "10BMDEMU04555"',
  `description`       TEXT          NULL COMMENT 'As written (cleaned on import)',
  `features`          JSON          NULL COMMENT 'Equipment from the specifications list, e.g. ["Navigation", "Park Distance Control"]',
  `image_urls`        JSON          NULL COMMENT 'Photo addresses on www.carshophub.co.za, in CMH''s order (extras banners last)',
  `first_seen_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Last car-list read that found it',
  `missed_reads`      TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Complete car-list reads in a row without it; gone at 2',
  `gone_at`           DATETIME      NULL,
  `detail_fetched_at` DATETIME      NULL COMMENT 'Last time its page was read successfully',
  `detail_modified`   DATETIME      NULL COMMENT 'source_modified when its page was last read (re-read when CMH changes the car)',
  `detail_attempts`   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `detail_error`      VARCHAR(255)  NULL,
  `updated_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`stock_key`),
  KEY `idx_cms_dealer` (`dealer_term_id`, `gone_at`),
  KEY `idx_cms_detail` (`gone_at`, `detail_fetched_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- CMH's dealerships, with the address from CMH's dealer list (refreshed every 30 days).
CREATE TABLE IF NOT EXISTS `cmh_dealers` (
  `dealer_term_id`     INT UNSIGNED NOT NULL COMMENT 'CMH''s WordPress "dealers" term id',
  `name`               VARCHAR(150) NOT NULL,
  `slug`               VARCHAR(150) NULL,
  `listed_cars`        INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Cars CMH counts for it',
  `brand`              VARCHAR(60)  NULL,
  `street`             VARCHAR(160) NULL,
  `suburb`             VARCHAR(80)  NULL,
  `city`               VARCHAR(80)  NULL,
  `province`           VARCHAR(60)  NULL,
  `postal_code`        VARCHAR(10)  NULL,
  `address_fetched_at` DATETIME     NULL,
  `updated_at`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`dealer_term_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `cmh_crawls` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `started_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at`  DATETIME     NULL,
  `complete`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = the whole car list was read',
  `listed`       INT UNSIGNED NOT NULL DEFAULT 0,
  `new_cars`     INT UNSIGNED NOT NULL DEFAULT 0,
  `gone_cars`    INT UNSIGNED NOT NULL DEFAULT 0,
  `prices_read`  INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_read`   INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_failed` INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_left`   INT UNSIGNED NOT NULL DEFAULT 0,
  `note`         VARCHAR(500) NULL,
  PRIMARY KEY (`id`),
  KEY `idx_cmc_complete` (`complete`, `finished_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which CMH dealership each SalesDesk dealership lists: one each way.
CREATE TABLE IF NOT EXISTS `cmh_dealer_branches` (
  `dealer_term_id` INT UNSIGNED NOT NULL,
  `dealer_id`      INT UNSIGNED NOT NULL,
  `added_by`       INT UNSIGNED NULL DEFAULT NULL,
  `added_at`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`dealer_term_id`),
  UNIQUE KEY `uq_cmhdb_dealer` (`dealer_id`),
  CONSTRAINT `fk_cmhdb_dealer` FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Which CMH dealership each SalesDesk dealership imports (0050)';

-- The two commissions per dealership (also added by 0045–0049; added here if those haven't run).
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
