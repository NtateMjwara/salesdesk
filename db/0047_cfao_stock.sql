-- ============================================================
-- SalesDesk — 0047: CFAO Mobility stock copy
--
-- SAFE TO RE-RUN. Code: includes/cfao.php (the nightly read and the dealership list),
-- includes/importers/CfaoImporter.php (a dealership's import), includes/cfao_dealerships.php and
-- app/admin/cfao-dealerships.php (adding CFAO's dealerships), cron/cfao-nightly.php.
-- Decision: docs/decisions/brand-importers.md, "CFAO Mobility" (5 Dec 2026).
--
-- CFAO Mobility's website (www.cfaomobility.co.za) lists about 6 100 vehicles at about 213 brand branches. Its
-- listings come from CFAO's API, which robots.txt closes to automated visitors, so SalesDesk reads only what's open
-- to them: the vehicle sitemaps (every car's page, with when it last changed) and each car's own page. Sfiso, 5 Dec
-- 2026: build it now, cars and bakkies (new, used and demo), one SalesDesk dealership per CFAO brand branch, each with
-- its own business account and two commissions (new; used and demo), and keep them OFFLINE until he has spoken to
-- CFAO (robots.txt reserves CFAO's rights against wholesale copying).
--
-- cfao_stock holds one row per car page in the sitemaps, keyed by the stock number at the end of its address (stable
-- even when CFAO changes the make, model or year in the address). Never stored: registration numbers, engine numbers,
-- the dealerships' phone numbers and email, CFAO's AI market analysis and AI-edited photos.
-- ============================================================

CREATE TABLE IF NOT EXISTS `cfao_stock` (
  `stock_key`         VARCHAR(80)   NOT NULL COMMENT 'The end of the car page address without its year, e.g. "0354o-1447328" (CFAO stock number)',
  `url`               VARCHAR(500)  NOT NULL COMMENT 'The car''s page on cfaomobility.co.za',
  `source_lastmod`    DATETIME      NULL COMMENT 'When CFAO last changed the car (sitemap lastmod)',
  `vehicle_id`        INT UNSIGNED  NULL COMMENT 'CFAO''s vehicle id (from the car page)',
  `vehicle_type`      VARCHAR(30)   NULL COMMENT 'Car, LCV … (only Car and LCV are imported)',
  `branch_id`         INT UNSIGNED  NULL COMMENT 'CFAO branch id: which brand branch has the car. NULL until its page is read',
  `branch_name`       VARCHAR(150)  NULL,
  `branch_slug`       VARCHAR(150)  NULL,
  `branch_address`    VARCHAR(255)  NULL,
  `branch_city`       VARCHAR(80)   NULL,
  `province`          VARCHAR(60)   NULL,
  `branch_lat`        DECIMAL(9,6)  NULL,
  `branch_lng`        DECIMAL(9,6)  NULL,
  `condition_type`    ENUM('new','used','demo') NULL,
  `make`              VARCHAR(80)   NULL,
  `model`             VARCHAR(100)  NULL,
  `variant`           VARCHAR(150)  NULL,
  `year`              SMALLINT UNSIGNED NULL,
  `price`             DECIMAL(12,2) NULL,
  `mileage`           INT UNSIGNED  NULL,
  `colour`            VARCHAR(60)   NULL,
  `fuel_type`         VARCHAR(40)   NULL,
  `transmission`      VARCHAR(40)   NULL,
  `drive`             VARCHAR(20)   NULL,
  `body_type`         VARCHAR(60)   NULL,
  `engine_cc`         SMALLINT UNSIGNED NULL,
  `doors`             TINYINT UNSIGNED NULL,
  `seats`             TINYINT UNSIGNED NULL,
  `vin`               VARCHAR(20)   NULL,
  `stock_number`      VARCHAR(60)   NULL COMMENT 'The dealership''s stock number as CFAO shows it',
  `mm_code`           VARCHAR(20)   NULL,
  `service_history`   TINYINT(1)    NULL COMMENT '1 = full service history',
  `description`       TEXT          NULL COMMENT 'The car''s description on its page, as written (cleaned on import)',
  `features`          JSON          NULL COMMENT 'Feature names shown on the car page',
  `image_urls`        JSON          NULL COMMENT 'Original photo addresses (not CFAO''s AI-edited versions), in order',
  `first_seen_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Last sitemap read that listed it',
  `missed_reads`      TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Complete sitemap reads in a row without it; gone at 2',
  `gone_at`           DATETIME      NULL,
  `detail_fetched_at` DATETIME      NULL COMMENT 'Last time its page was read successfully',
  `detail_lastmod`    DATETIME      NULL COMMENT 'source_lastmod when its page was last read (re-read when the sitemap shows a newer one)',
  `detail_attempts`   TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Failed reads in a row; reset on success',
  `detail_error`      VARCHAR(255)  NULL,
  `updated_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`stock_key`),
  KEY `idx_cfs_branch` (`branch_id`, `gone_at`),
  KEY `idx_cfs_detail` (`gone_at`, `detail_fetched_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per nightly read. complete = 1 when every vehicle sitemap was read (only then can cars be marked gone).
CREATE TABLE IF NOT EXISTS `cfao_crawls` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `started_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at`  DATETIME     NULL,
  `complete`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = every vehicle sitemap was read',
  `listed`       INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Car pages in the sitemaps',
  `new_cars`     INT UNSIGNED NOT NULL DEFAULT 0,
  `gone_cars`    INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_read`   INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_failed` INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_left`   INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Car pages still to read (carried over to the next run)',
  `note`         VARCHAR(500) NULL,
  PRIMARY KEY (`id`),
  KEY `idx_cfc_complete` (`complete`, `finished_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which CFAO brand branch each SalesDesk dealership lists: one each way.
CREATE TABLE IF NOT EXISTS `cfao_dealer_branches` (
  `branch_id`  INT UNSIGNED NOT NULL COMMENT 'CFAO branch id (cfao_stock.branch_id)',
  `dealer_id`  INT UNSIGNED NOT NULL,
  `added_by`   INT UNSIGNED NULL DEFAULT NULL COMMENT 'users.id; NULL for the nightly job',
  `added_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`branch_id`),
  UNIQUE KEY `uq_cdb_dealer` (`dealer_id`),
  CONSTRAINT `fk_cdb_dealer` FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Which CFAO brand branch each SalesDesk dealership imports (0047)';

-- The two commissions per dealership (also added by 0045 / 0046; added here if those haven't run).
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
