-- ============================================================
-- SalesDesk — 0063: Eastvaal Motor Group stock copy
--
-- SAFE TO RE-RUN. Code: includes/eastvaal.php (the nightly read and the dealership list),
-- includes/importers/EastvaalImporter.php (a dealership's import), includes/eastvaal_dealerships.php and
-- app/admin/eastvaal-dealerships.php (adding Eastvaal's dealerships), cron/eastvaal-nightly.php.
-- Decision: docs/decisions/brand-importers.md, "Eastvaal Motor Group" (11 Dec 2026).
--
-- Eastvaal Motor Group's website (www.eastvaal.co.za) is WordPress built by webeng, like NTT's; robots.txt allows
-- everything. WordPress's public feed lists every car (used-cars) with its dealership ("dealer" term), condition (new,
-- used, demo) and when it last changed, and the dealership pages with their addresses. Each car's page adds its price,
-- mileage, specs, features, dealer comments, stock number and photos (on cdn.cmscloud.co.za). Sfiso, 11 Dec 2026: build
-- it now, new, used and demo cars, same as Alpine: one SalesDesk dealership per Eastvaal dealership, each with its own
-- business account, two commissions per dealership (new; used and demo), offline by default, cars with no photos not
-- listed.
--
-- eastvaal_branches: Eastvaal's dealerships (the "dealer" terms) with an address from one of their dealership pages.
-- eastvaal_stock: one row per car. Rows are never deleted by the job: a car that leaves the site gets gone_at (after
-- two complete reads without it), and the dealerships' copies are marked sold. Never stored: phone numbers.
-- ============================================================

CREATE TABLE IF NOT EXISTS `eastvaal_branches` (
  `branch_id`       INT UNSIGNED NOT NULL COMMENT 'Eastvaal''s "dealer" term id, e.g. 106 = Eastvaal Motor City',
  `name`            VARCHAR(150) NOT NULL,
  `slug`            VARCHAR(150) NULL,
  `page_url`        VARCHAR(500) NULL COMMENT 'One of its dealership pages (for the address)',
  `street_line1`    VARCHAR(120) NULL,
  `suburb`          VARCHAR(80)  NULL,
  `city`            VARCHAR(80)  NULL,
  `postal_code`     VARCHAR(10)  NULL,
  `latitude`        DECIMAL(9,6) NULL,
  `longitude`       DECIMAL(9,6) NULL,
  `address_read_at` DATETIME     NULL,
  `first_seen_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`branch_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `eastvaal_stock` (
  `post_id`           INT UNSIGNED  NOT NULL COMMENT 'WordPress id of the car',
  `branch_id`         INT UNSIGNED  NULL COMMENT 'eastvaal_branches.branch_id, from the feed',
  `url`               VARCHAR(500)  NOT NULL,
  `title`             VARCHAR(255)  NULL,
  `department`        ENUM('new','used','demo') NULL COMMENT 'From the feed (condition term)',
  `source_modified`   DATETIME      NULL COMMENT 'When Eastvaal last changed the car (feed, GMT)',
  `stock_no`          VARCHAR(60)   NULL COMMENT 'Stock number from the car''s page, e.g. "65EMFPU360345"',
  `make`              VARCHAR(80)   NULL,
  `model`             VARCHAR(100)  NULL,
  `variant`           VARCHAR(150)  NULL,
  `year`              SMALLINT UNSIGNED NULL,
  `price`             DECIMAL(12,2) NULL,
  `mileage`           INT UNSIGNED  NULL,
  `colour`            VARCHAR(80)   NULL,
  `fuel_type`         VARCHAR(40)   NULL,
  `transmission`      VARCHAR(40)   NULL,
  `drive`             VARCHAR(40)   NULL,
  `body_type`         VARCHAR(60)   NULL,
  `engine_cc`         SMALLINT UNSIGNED NULL,
  `power_kw`          SMALLINT UNSIGNED NULL,
  `doors`             TINYINT UNSIGNED NULL,
  `seats`             TINYINT UNSIGNED NULL,
  `features`          TEXT          NULL,
  `description`       TEXT          NULL COMMENT 'Dealer comments, as written (cleaned on import)',
  `image_urls`        JSON          NULL COMMENT 'Photo addresses on cdn.cmscloud.co.za, in order',
  `first_seen_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Last feed read that had it',
  `missed_reads`      TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Complete reads in a row without it; gone at 2',
  `gone_at`           DATETIME      NULL,
  `detail_fetched_at` DATETIME      NULL COMMENT 'Last time the car''s page was read',
  `detail_modified`   DATETIME      NULL COMMENT 'source_modified when the page was read',
  `detail_attempts`   TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Failed page reads in a row',
  `detail_error`      VARCHAR(255)  NULL,
  `updated_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`post_id`),
  KEY `idx_evs_branch` (`branch_id`, `gone_at`),
  KEY `idx_evs_gone` (`gone_at`, `last_seen_at`),
  KEY `idx_evs_detail` (`gone_at`, `detail_fetched_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per nightly read, so the pages can say how fresh the copy is, and so cars are only marked gone after
-- reads that got the whole car list (complete = 1).
CREATE TABLE IF NOT EXISTS `eastvaal_crawls` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `started_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at`  DATETIME     NULL,
  `complete`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = the whole car list was read',
  `listed`       INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Cars in the feed',
  `reported`     INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'How many the feed said it had',
  `new_cars`     INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Cars seen for the first time',
  `gone_cars`    INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_read`   INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Car pages read',
  `pages_failed` INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_left`   INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Car pages due but left for the next run',
  `note`         VARCHAR(500) NULL,
  PRIMARY KEY (`id`),
  KEY `idx_evc_complete` (`complete`, `finished_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which Eastvaal dealership each SalesDesk dealership lists: one each way.
CREATE TABLE IF NOT EXISTS `eastvaal_dealer_branches` (
  `branch_id`  INT UNSIGNED NOT NULL COMMENT 'eastvaal_branches.branch_id',
  `dealer_id`  INT UNSIGNED NOT NULL,
  `added_by`   INT UNSIGNED NULL DEFAULT NULL COMMENT 'users.id; NULL for the nightly job',
  `added_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`branch_id`),
  UNIQUE KEY `uq_evdb_dealer` (`dealer_id`),
  CONSTRAINT `fk_evdb_dealer` FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Which Eastvaal dealership each SalesDesk dealership imports (0063)';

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
