-- ============================================================
-- SalesDesk — 0030: Westvaal Motor Group stock copy
--
-- SAFE TO RE-RUN. Code: includes/westvaal.php (the nightly crawl and the branch list),
-- includes/importers/WestvaalImporter.php (a dealership's branch import), cron/westvaal-nightly.php.
--
-- All Westvaal branches share one website (www.westvaal.co.za, on the NetDirector / Keyloop platform). Its stock
-- pages list every branch's cars together and don't say which branch a car is at; only each car's own page does.
-- So, instead of every dealership reading ~900 car pages, one nightly job keeps a single copy of the group's used
-- and demo stock here, with each car's branch (decided with Sfiso, 29 Nov 2026: public pages only, used + demo).
-- A dealership with Westvaal import switched on then picks its branch and imports from this copy instantly.
--
-- One row per car on the Westvaal site. Rows are never deleted by the job: a car that leaves the site gets
-- gone_at, and the dealerships' copies are marked sold.
-- ============================================================

CREATE TABLE IF NOT EXISTS `westvaal_stock` (
  `stock_id`          VARCHAR(20)   NOT NULL COMMENT 'NetDirector stock id, the number at the start of the car page address',
  `listing`           ENUM('used','demo') NOT NULL COMMENT 'Which Westvaal stock list it was found on',
  `url`               VARCHAR(500)  NOT NULL COMMENT 'The car''s own page on westvaal.co.za',
  `branch_hash`       CHAR(40)      NULL COMMENT 'NetDirector location id (from the car page). NULL until its page has been read',
  `branch_name`       VARCHAR(150)  NULL,
  `name`              VARCHAR(255)  NULL COMMENT 'Full title, e.g. "Suzuki Ignis IGNIS 1.2 GLX"',
  `make`              VARCHAR(80)   NULL,
  `model`             VARCHAR(100)  NULL,
  `variant`           VARCHAR(150)  NULL,
  `year`              SMALLINT UNSIGNED NULL,
  `price`             DECIMAL(12,2) NULL COMMENT 'Selling price in rand, as shown on the site',
  `mileage`           INT UNSIGNED  NULL,
  `colour`            VARCHAR(60)   NULL,
  `fuel_type`         VARCHAR(40)   NULL,
  `transmission`      VARCHAR(40)   NULL,
  `body_type`         VARCHAR(60)   NULL,
  `engine_cc`         SMALLINT UNSIGNED NULL,
  `doors`             TINYINT UNSIGNED NULL,
  `description`       TEXT          NULL,
  `features`          JSON          NULL COMMENT 'List of feature names from the car page',
  `image_urls`        JSON          NULL COMMENT 'Full gallery, original-size photo addresses',
  `first_seen_at`     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at`      DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Last time a stock-list crawl found it',
  `gone_at`           DATETIME      NULL COMMENT 'Set when a complete crawl no longer finds it',
  `detail_fetched_at` DATETIME      NULL COMMENT 'Last time its own page was read successfully',
  `detail_attempts`   TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Failed reads in a row; reset on success',
  `detail_error`      VARCHAR(255)  NULL,
  `updated_at`        DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`stock_id`),
  KEY `idx_wvs_branch` (`branch_hash`, `gone_at`),
  KEY `idx_wvs_detail` (`gone_at`, `detail_fetched_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per nightly crawl, so the import page can say how fresh the copy is, and so cars are only marked gone
-- after a crawl that read every stock-list page (complete = 1).
CREATE TABLE IF NOT EXISTS `westvaal_crawls` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `started_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `finished_at`  DATETIME     NULL,
  `complete`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = every stock-list page was read',
  `used_found`   INT UNSIGNED NOT NULL DEFAULT 0,
  `demo_found`   INT UNSIGNED NOT NULL DEFAULT 0,
  `new_cars`     INT UNSIGNED NOT NULL DEFAULT 0,
  `gone_cars`    INT UNSIGNED NOT NULL DEFAULT 0,
  `pages_read`   INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Car pages read this run',
  `pages_failed` INT UNSIGNED NOT NULL DEFAULT 0,
  `note`         VARCHAR(500) NULL,
  PRIMARY KEY (`id`),
  KEY `idx_wvc_complete` (`complete`, `finished_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Added 30 Nov 2026: each car's branch address, from the car's own page (used-car pages show it; demo pages don't).
-- Used to give Westvaal dealerships their address. Used cars read before this column existed are queued to be read
-- again on the next run, so their address is picked up.
SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'westvaal_stock' AND COLUMN_NAME = 'branch_address') = 0,
  'ALTER TABLE `westvaal_stock` ADD COLUMN `branch_address` JSON NULL COMMENT ''Branch address from the car page: street_line1, suburb, city, province, postal_code'' AFTER `branch_name`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;
UPDATE `westvaal_stock` SET `detail_fetched_at` = NULL
WHERE `listing` = 'used' AND `branch_address` IS NULL AND `detail_fetched_at` IS NOT NULL AND `gone_at` IS NULL;
