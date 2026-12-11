-- ============================================================
-- SalesDesk — 0061: Super Group Dealerships stock copy
--
-- SAFE TO RE-RUN. Code: includes/supergroup.php (the nightly read and the dealership list),
-- includes/importers/SupergroupImporter.php (a dealership's import), includes/supergroup_dealerships.php and
-- app/admin/supergroup-dealerships.php (adding Super Group's dealerships), cron/supergroup-nightly.php.
-- Decision: docs/decisions/brand-importers.md, "Super Group Dealerships" (11 Dec 2026).
--
-- Super Group Dealerships' website (www.supergroupdealerships.co.za) lists every car of its ~66 dealerships on one
-- page, /showroom/, with each car's price, specs, first photo and dealership (name and street address). Each car's
-- own page adds its VIN, M&M code, description and all its photos. robots.txt allows both (not /api/, which isn't
-- used). Their photos only load through signed links that expire after about three weeks, so each car's page is read
-- again regularly and its photo links renewed. Sfiso, 11 Dec 2026: build it now, new, used and demo cars, renew the
-- photo links weekly, same as Alpine: one SalesDesk dealership per Super Group dealership, each with its own business
-- account, offline by default, two commissions per dealership (new; used and demo), cars with no photos not listed.
--
-- supergroup_dealers: one row per Super Group dealership, keyed by its name (the number in Super Group's car
-- addresses isn't one per dealership). supergroup_stock: one row per car. Rows are never deleted by the job: a car
-- that leaves the site gets gone_at (after two complete reads without it), and the dealerships' copies are marked sold.
-- Never stored: the dealerships' phone numbers.
-- ============================================================

CREATE TABLE IF NOT EXISTS `supergroup_dealers` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'SalesDesk''s own id for the Super Group dealership',
  `name`          VARCHAR(150) NOT NULL COMMENT 'As Super Group shows it, e.g. "Montana Toyota"',
  `address`       VARCHAR(255) NULL COMMENT 'Street address as the stock list gives it',
  `postal_code`   VARCHAR(10)  NULL COMMENT 'From a car page''s address, when it has one',
  `first_seen_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_sgd_name` (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `supergroup_stock` (
  `stock_id`          INT UNSIGNED  NOT NULL COMMENT 'Super Group''s stockId for the car',
  `client_id`         INT UNSIGNED  NOT NULL COMMENT 'supergroup_dealers.id: which Super Group dealership has the car',
  `url`               VARCHAR(500)  NOT NULL COMMENT 'The car''s page on supergroupdealerships.co.za',
  `department`        ENUM('new','used','demo') NOT NULL COMMENT 'NEW = new; CPO with DEM in the stock number = demo; else used',
  `make`              VARCHAR(80)   NULL,
  `model`             VARCHAR(100)  NULL,
  `variant`           VARCHAR(150)  NULL,
  `year`              SMALLINT UNSIGNED NULL,
  `price`             DECIMAL(12,2) NULL,
  `mileage`           INT UNSIGNED  NULL,
  `colour`            VARCHAR(80)   NULL,
  `fuel_type`         VARCHAR(40)   NULL,
  `transmission`      VARCHAR(40)   NULL,
  `body_type`         VARCHAR(60)   NULL,
  `stock_code`        VARCHAR(40)   NULL COMMENT 'The dealership''s own stock number',
  `list_image`        VARCHAR(1000) NULL COMMENT 'First photo from the stock list (its signed link is renewed every night)',
  `vin`               VARCHAR(20)   NULL COMMENT 'From the car''s page',
  `mm_code`           VARCHAR(20)   NULL COMMENT 'From the car''s page',
  `description`       TEXT          NULL COMMENT 'From the car''s page, as written (cleaned on import)',
  `image_urls`        JSON          NULL COMMENT 'All photos from the car''s page (signed links), in order',
  `photos_expire_at`  DATETIME      NULL COMMENT 'When the first of those signed links expires',
  `first_seen_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Last read of the stock list that had it',
  `missed_reads`      TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Complete reads in a row without it; gone at 2',
  `gone_at`           DATETIME      NULL,
  `detail_fetched_at` DATETIME      NULL COMMENT 'Last time the car''s page was read',
  `detail_attempts`   TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Failed page reads in a row',
  `detail_error`      VARCHAR(255)  NULL,
  `updated_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`stock_id`),
  KEY `idx_sgs_client` (`client_id`, `gone_at`),
  KEY `idx_sgs_gone` (`gone_at`, `last_seen_at`),
  KEY `idx_sgs_detail` (`gone_at`, `detail_fetched_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per nightly read, so the pages can say how fresh the copy is, and so cars are only marked gone after
-- reads that got the whole stock list (complete = 1).
CREATE TABLE IF NOT EXISTS `supergroup_crawls` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `started_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at`  DATETIME     NULL,
  `complete`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = the whole stock list was read',
  `new_found`    INT UNSIGNED NOT NULL DEFAULT 0,
  `used_found`   INT UNSIGNED NOT NULL DEFAULT 0,
  `demo_found`   INT UNSIGNED NOT NULL DEFAULT 0,
  `new_cars`     INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Cars seen for the first time',
  `gone_cars`    INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_read`   INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Car pages read',
  `pages_failed` INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_left`   INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Car pages due but left for the next run',
  `note`         VARCHAR(500) NULL,
  PRIMARY KEY (`id`),
  KEY `idx_sgc_complete` (`complete`, `finished_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which Super Group dealership each SalesDesk dealership lists: one each way.
CREATE TABLE IF NOT EXISTS `supergroup_dealer_branches` (
  `client_id`  INT UNSIGNED NOT NULL COMMENT 'supergroup_dealers.id',
  `dealer_id`  INT UNSIGNED NOT NULL,
  `added_by`   INT UNSIGNED NULL DEFAULT NULL COMMENT 'users.id; NULL for the nightly job',
  `added_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`client_id`),
  UNIQUE KEY `uq_sgdb_dealer` (`dealer_id`),
  CONSTRAINT `fk_sgdb_dealer` FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Which Super Group dealership each SalesDesk dealership imports (0061)';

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
