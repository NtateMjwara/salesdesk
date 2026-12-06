-- ============================================================
-- SalesDesk — 0048: NTT Motor Group stock copy
--
-- SAFE TO RE-RUN. Code: includes/ntt.php (the nightly read and the dealership list),
-- includes/importers/NttImporter.php (a dealership's import), includes/ntt_dealerships.php and
-- app/admin/ntt-dealerships.php (adding NTT's dealerships), cron/ntt-nightly.php.
-- Decision: docs/decisions/brand-importers.md, "NTT Motor Group" (6 Dec 2026).
--
-- NTT Motor Group's site (www.nttgroup.co.za, WordPress) lists about 2 400 new, used and demo cars at about 61
-- dealerships. Its robots.txt allows everything. SalesDesk reads WordPress's standard public feed for the car list
-- (each car's dealership, condition and when it last changed) and each car's own page for the price, mileage, specs and
-- photos; never NTT's private API-key endpoint (/wp-json/webeng/). Sfiso, 6 Dec 2026: new, used and demo; one
-- SalesDesk dealership per NTT dealership with its own business account; two commissions typed in per dealership;
-- offline until there's an agreement.
--
-- ntt_stock holds one row per car, keyed by NTT's stock number (the end of the car's page address, e.g. "16viv00004").
-- ntt_dealers holds NTT's dealerships (WordPress "dealer" terms) with the address from their dealership page.
-- Never stored: the dealerships' phone numbers.
-- ============================================================

CREATE TABLE IF NOT EXISTS `ntt_stock` (
  `stock_key`         VARCHAR(40)   NOT NULL COMMENT 'NTT stock number, lower case (from the car page address)',
  `post_id`           INT UNSIGNED  NULL COMMENT 'NTT''s WordPress id for the car',
  `url`               VARCHAR(500)  NOT NULL COMMENT 'The car''s page on nttgroup.co.za',
  `title`             VARCHAR(255)  NULL COMMENT 'e.g. "VOLKSWAGEN POLO VIVO 1.4 (5DR)"',
  `source_modified`   DATETIME      NULL COMMENT 'When NTT last changed the car (UTC)',
  `dealer_term_id`    INT UNSIGNED  NULL COMMENT 'Which NTT dealership has the car (ntt_dealers)',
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
  `drive`             VARCHAR(40)   NULL,
  `body_type`         VARCHAR(60)   NULL,
  `engine_cc`         SMALLINT UNSIGNED NULL,
  `doors`             TINYINT UNSIGNED NULL,
  `seats`             TINYINT UNSIGNED NULL,
  `power_kw`          SMALLINT UNSIGNED NULL,
  `stock_number`      VARCHAR(40)   NULL COMMENT 'As NTT shows it, e.g. "16VIV00004"',
  `description`       TEXT          NULL COMMENT 'The car''s "Detailed specifications" text, as written (cleaned on import)',
  `image_urls`        JSON          NULL COMMENT 'Original photo addresses on services.nttgroup.co.za, in order',
  `first_seen_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Last car-list read that found it',
  `missed_reads`      TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Complete car-list reads in a row without it; gone at 2',
  `gone_at`           DATETIME      NULL,
  `detail_fetched_at` DATETIME      NULL COMMENT 'Last time its page was read successfully',
  `detail_modified`   DATETIME      NULL COMMENT 'source_modified when its page was last read (re-read when NTT changes the car)',
  `detail_attempts`   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `detail_error`      VARCHAR(255)  NULL,
  `updated_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`stock_key`),
  KEY `idx_nts_dealer` (`dealer_term_id`, `gone_at`),
  KEY `idx_nts_detail` (`gone_at`, `detail_fetched_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- NTT's dealerships, with the address from their dealership page (refreshed every 30 days).
CREATE TABLE IF NOT EXISTS `ntt_dealers` (
  `dealer_term_id`     INT UNSIGNED NOT NULL COMMENT 'NTT''s WordPress "dealer" term id',
  `name`               VARCHAR(150) NOT NULL,
  `slug`               VARCHAR(150) NULL,
  `listed_cars`        INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Cars NTT counts for it',
  `dealership_url`     VARCHAR(500) NULL COMMENT 'Its dealership page on nttgroup.co.za',
  `street`             VARCHAR(160) NULL,
  `city`               VARCHAR(80)  NULL,
  `province`           VARCHAR(60)  NULL,
  `postal_code`        VARCHAR(10)  NULL,
  `latitude`           DECIMAL(9,6) NULL,
  `longitude`          DECIMAL(9,6) NULL,
  `address_fetched_at` DATETIME     NULL,
  `updated_at`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`dealer_term_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `ntt_crawls` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `started_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at`  DATETIME     NULL,
  `complete`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = the whole car list was read',
  `listed`       INT UNSIGNED NOT NULL DEFAULT 0,
  `new_cars`     INT UNSIGNED NOT NULL DEFAULT 0,
  `gone_cars`    INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_read`   INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_failed` INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_left`   INT UNSIGNED NOT NULL DEFAULT 0,
  `note`         VARCHAR(500) NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ntc_complete` (`complete`, `finished_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which NTT dealership each SalesDesk dealership lists: one each way.
CREATE TABLE IF NOT EXISTS `ntt_dealer_branches` (
  `dealer_term_id` INT UNSIGNED NOT NULL,
  `dealer_id`      INT UNSIGNED NOT NULL,
  `added_by`       INT UNSIGNED NULL DEFAULT NULL,
  `added_at`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`dealer_term_id`),
  UNIQUE KEY `uq_ndb_dealer` (`dealer_id`),
  CONSTRAINT `fk_ndb_dealer` FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Which NTT dealership each SalesDesk dealership imports (0048)';

-- The two commissions per dealership (also added by 0045–0047; added here if those haven't run).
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
