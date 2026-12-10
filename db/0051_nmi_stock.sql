-- ============================================================
-- SalesDesk — 0051: NMI stock copy
--
-- SAFE TO RE-RUN. Code: includes/nmi.php (the nightly read and the dealership list),
-- includes/importers/NmiImporter.php (a dealership's import), includes/nmi_dealerships.php and
-- app/admin/nmi-dealerships.php (adding NMI's dealerships), cron/nmi-nightly.php.
-- Decision: docs/decisions/brand-importers.md, "NMI" (10 Dec 2026).
--
-- NMI (NMI Durban South Motors, nmi.co.za) lists its used cars on MyWheels (mywheels.co.za, ~1 450 cars at NMI's
-- dealerships), and its brand dealership websites (audicity.co.za, nmitoyota.co.za, baronsvw.co.za, …) run the same
-- WordPress system with a "new vehicle listing" for new stock (today only the Audi dealerships use it). All their
-- robots.txt files allow the car pages. SalesDesk reads WordPress's public feed for each car list and each car's own
-- page (schema.org Vehicle) for the details, the selling dealership and the photos (on content.nmi.co.za).
-- Sfiso, 10 Dec 2026: build it now; MyWheels and new cars; every MyWheels car labelled used (as MyWheels does); same
-- as CMH and NTT: one SalesDesk dealership per NMI dealership with its own business account, two commissions typed in
-- per dealership, offline by default.
--
-- nmi_stock holds one row per car entry, keyed by the site and its WordPress id ("mw:77694" on MyWheels,
-- "audicity:4071" on a brand site); the VIN is read from the car page. nmi_dealers holds the selling dealerships as
-- the car pages name them, with the address they give. Never stored: the dealerships' phone numbers and email
-- addresses.
-- ============================================================

CREATE TABLE IF NOT EXISTS `nmi_stock` (
  `stock_key`         VARCHAR(60)   NOT NULL COMMENT 'Site and WordPress id, e.g. "mw:77694", "audicity:4071"',
  `site`              VARCHAR(40)   NOT NULL COMMENT 'mw (MyWheels) or the brand site''s short name',
  `listing`           ENUM('used','new') NOT NULL COMMENT 'used = MyWheels; new = a brand site''s new vehicle listing',
  `post_id`           INT UNSIGNED  NOT NULL,
  `url`               VARCHAR(500)  NOT NULL,
  `title`             VARCHAR(255)  NULL,
  `nmi_dealer_id`     INT UNSIGNED  NULL COMMENT 'Which NMI dealership sells it (nmi_dealers). NULL until its page is read',
  `vehicle_id`        VARCHAR(30)   NULL COMMENT 'NMI''s vehicle id (the page''s "Vehicle ID", schema.org sku)',
  `vin`               VARCHAR(20)   NULL,
  `make`              VARCHAR(80)   NULL,
  `model`             VARCHAR(100)  NULL,
  `variant`           VARCHAR(150)  NULL,
  `year`              SMALLINT UNSIGNED NULL,
  `price`             DECIMAL(12,2) NULL,
  `mileage`           INT UNSIGNED  NULL,
  `colour`            VARCHAR(60)   NULL,
  `fuel_type`         VARCHAR(40)   NULL,
  `transmission`      VARCHAR(40)   NULL,
  `body_type`         VARCHAR(60)   NULL,
  `doors`             TINYINT UNSIGNED NULL,
  `service_history`   VARCHAR(40)   NULL COMMENT 'As the page says: Full, Partial, None',
  `description`       TEXT          NULL COMMENT 'As written (cleaned on import)',
  `image_urls`        JSON          NULL COMMENT 'This car''s photos on content.nmi.co.za, in order',
  `first_seen_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Last complete list read that found it',
  `missed_reads`      TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Complete list reads in a row without it; gone at 2',
  `gone_at`           DATETIME      NULL,
  `detail_fetched_at` DATETIME      NULL COMMENT 'Last time its page was read successfully',
  `detail_attempts`   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `detail_error`      VARCHAR(255)  NULL,
  `updated_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`stock_key`),
  KEY `idx_nms_dealer` (`nmi_dealer_id`, `gone_at`),
  KEY `idx_nms_detail` (`gone_at`, `detail_fetched_at`),
  KEY `idx_nms_vin` (`vin`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- NMI's selling dealerships, as the car pages name them (schema.org seller), with the address they give.
CREATE TABLE IF NOT EXISTS `nmi_dealers` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`        VARCHAR(150) NOT NULL COMMENT 'e.g. "Barons Woodmead", "NMI Ford Alberton"',
  `name_key`    VARCHAR(150) NOT NULL COMMENT 'Lower case letters and digits of the name',
  `website`     VARCHAR(255) NULL,
  `street`      VARCHAR(160) NULL,
  `suburb`      VARCHAR(80)  NULL,
  `city`        VARCHAR(80)  NULL,
  `province`    VARCHAR(60)  NULL COMMENT 'From NMI''s dealership list (nmi.co.za) when the names match',
  `postal_code` VARCHAR(10)  NULL,
  `updated_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_nmd_name_key` (`name_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `nmi_crawls` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `started_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at`  DATETIME     NULL,
  `complete`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = MyWheels'' whole car list was read',
  `listed`       INT UNSIGNED NOT NULL DEFAULT 0,
  `new_cars`     INT UNSIGNED NOT NULL DEFAULT 0,
  `gone_cars`    INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_read`   INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_failed` INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_left`   INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Cars never read yet, carried over',
  `note`         VARCHAR(500) NULL,
  PRIMARY KEY (`id`),
  KEY `idx_nmc_complete` (`complete`, `finished_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which NMI dealership each SalesDesk dealership lists: one each way.
CREATE TABLE IF NOT EXISTS `nmi_dealer_branches` (
  `nmi_dealer_id` INT UNSIGNED NOT NULL,
  `dealer_id`     INT UNSIGNED NOT NULL,
  `added_by`      INT UNSIGNED NULL DEFAULT NULL,
  `added_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`nmi_dealer_id`),
  UNIQUE KEY `uq_nmidb_dealer` (`dealer_id`),
  CONSTRAINT `fk_nmidb_dealer` FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Which NMI dealership each SalesDesk dealership imports (0051)';

-- The two commissions per dealership (also added by 0045–0050; added here if those haven't run).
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
