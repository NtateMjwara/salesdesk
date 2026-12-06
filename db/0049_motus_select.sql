-- ============================================================
-- SalesDesk — 0049: Motus import moves to Motus Select
--
-- SAFE TO RE-RUN. Code: includes/motus_select.php (the nightly read, the dealership list, linking existing Motus
-- dealerships), includes/importers/MotusSelectImporter.php, includes/motus_select_dealerships.php and
-- app/admin/motus-dealerships.php, views/partials/import/motus-page.php, cron/motus-nightly.php.
-- Decision: docs/decisions/brand-importers.md, "Motus Select" (6 Dec 2026).
--
-- Until now a Motus dealership typed its brand site's showroom address (e.g. motusvw.co.za/midrand/showroom/) and a
-- weekly job refreshed it. Sfiso, 6 Dec 2026: configure Motus like the other brand importers, from Motus Select
-- (www.motusselect.co.za, where motus.cars now goes): Motus's group-wide used and demo marketplace, ~6 400 cars at
-- Motus dealerships across all brands. One SalesDesk dealership per Motus Select dealership, each with its own
-- business account; two commissions per dealership (existing Motus dealerships start with today's for both);
-- existing Motus dealerships linked automatically by name; new ones offline by default.
--
-- motus_stock holds one row per car page in Motus Select's vehicle sitemap, keyed by the car's VIN (the end of its
-- address) where it has one. Never stored: the dealerships' staff emails and phone numbers, reviews.
-- motus_crawls.photo_token keeps the photo storage token last seen: Motus's photo addresses carry a signed token for
-- the whole photo store, and when it changes the job swaps it into every stored Motus photo address at once.
-- ============================================================

CREATE TABLE IF NOT EXISTS `motus_stock` (
  `stock_key`         VARCHAR(190)  NOT NULL COMMENT 'The car''s VIN (lower case) from the end of its address, else the whole address slug',
  `url`               VARCHAR(500)  NOT NULL,
  `listing`           ENUM('used','demo') NOT NULL COMMENT 'From the address: /used-cars/ or /demo-cars/',
  `source_lastmod`    DATETIME      NULL,
  `vehicle_id`        INT UNSIGNED  NULL COMMENT 'Motus Select''s vehicle id',
  `dealership_id`     INT UNSIGNED  NULL COMMENT 'Motus Select dealership id. NULL until the car''s page is read',
  `dealership_name`   VARCHAR(150)  NULL,
  `dealership_slug`   VARCHAR(150)  NULL,
  `dealership_address` VARCHAR(255) NULL,
  `province`          VARCHAR(60)   NULL,
  `dealership_lat`    DECIMAL(9,6)  NULL,
  `dealership_lng`    DECIMAL(9,6)  NULL,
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
  `power_kw`          SMALLINT UNSIGNED NULL,
  `vin`               VARCHAR(20)   NULL,
  `stock_number`      VARCHAR(60)   NULL COMMENT 'The dealership''s stock number (also the end of the car''s address on Motus''s brand sites)',
  `mm_code`           VARCHAR(20)   NULL,
  `description`       TEXT          NULL,
  `features`          JSON          NULL,
  `image_urls`        JSON          NULL COMMENT 'Photo addresses on Motus''s photo store (signed), in order',
  `first_seen_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `missed_reads`      TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Complete sitemap reads in a row without it; gone at 2',
  `gone_at`           DATETIME      NULL,
  `detail_fetched_at` DATETIME      NULL,
  `detail_attempts`   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `detail_error`      VARCHAR(255)  NULL,
  `updated_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`stock_key`),
  KEY `idx_mss_dealership` (`dealership_id`, `gone_at`),
  KEY `idx_mss_detail` (`gone_at`, `detail_fetched_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `motus_crawls` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `started_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at`  DATETIME     NULL,
  `complete`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = the vehicle sitemap was read',
  `listed`       INT UNSIGNED NOT NULL DEFAULT 0,
  `new_cars`     INT UNSIGNED NOT NULL DEFAULT 0,
  `gone_cars`    INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_read`   INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_failed` INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_left`   INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Cars never read yet, carried over',
  `photo_token`  VARCHAR(500) NULL COMMENT 'The photo store''s signed token seen on this run''s newest page',
  `note`         VARCHAR(500) NULL,
  PRIMARY KEY (`id`),
  KEY `idx_msc_complete` (`complete`, `finished_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which Motus Select dealership each SalesDesk dealership lists: one each way.
CREATE TABLE IF NOT EXISTS `motus_dealer_branches` (
  `dealership_id` INT UNSIGNED NOT NULL COMMENT 'Motus Select dealership id',
  `dealer_id`     INT UNSIGNED NOT NULL,
  `added_by`      INT UNSIGNED NULL DEFAULT NULL COMMENT 'users.id; NULL for the nightly job (automatic links)',
  `added_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`dealership_id`),
  UNIQUE KEY `uq_mdb_dealer` (`dealer_id`),
  CONSTRAINT `fk_mdb_dealer` FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Which Motus Select dealership each SalesDesk dealership imports (0049)';

-- The two commissions per dealership (also added by 0045–0048; added here if those haven't run).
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
