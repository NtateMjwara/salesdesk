-- ============================================================
-- SalesDesk — 0073: private sellers, phase 3
--
-- SAFE TO RE-RUN. Code: includes/private_messages.php, includes/private_offers.php, includes/private_sellers.php,
-- account/index.php, views/partials/account-my-cars.php, views/partials/private-thread.php,
-- views/partials/private-dealer.php, app/admin/private-cars.php, cars-for-sale/car-detail/index.php, account/sell/.
-- Decision: docs/decisions/private-sellers.md (Sfiso, 27 Dec 2026).
--
--   1. Messages. A buyer (signed in to My SalesDesk) and a private seller talk in SalesDesk. Neither sees the other's
--      number until they choose "Share my number". Messages that mention deposits, couriers or payment links get a
--      warning. Either side can report the other (Report this car / Report this buyer): reports go to Admin → Private cars.
--   2. Counter-offers. The seller can answer a dealership's offer once with "I'd take R ___"; the dealership accepts it
--      or makes a new offer (between the two). No second counter.
--   3. Lower the price. A quick price drop on a live car (no new check). Buyers who saved the car, and buyers whose
--      car alerts now match, are emailed (at most once a week per car). Buyers see "was R ..." for 30 days.
--   4. Sold checklist. Ticks the seller keeps on a sold car (change of ownership, settlement letter, money cleared,
--      keys and papers, insurance). No agreement of sale (Sfiso: "we are not getting involved that far").
--   5. Trade-in. After enquiring on a dealership's car, a buyer can put their own car up for dealership offers. The
--      dealership they enquired with sees it alone for 48 hours from SalesDesk's check, then every dealership does.
--
--   private_listings.price_before / price_lowered_at / price_notified_at   the price drop
--   private_listings.checklist                                             the sold checklist's ticks (bits 1-5)
--   private_listings.trade_in_dealer_id / trade_in_lead_id / first_look_until   a trade-in and its first look
--   private_offers.counter_amount / countered_at / counter_used            the seller's counter-offer
--   private_threads, private_messages                                      the conversations
--   private_reports                                                        reports from buyers and sellers
-- ============================================================

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_listings' AND COLUMN_NAME = 'price_before') = 0,
    'ALTER TABLE `private_listings` ADD COLUMN `price_before` DECIMAL(12,2) NULL DEFAULT NULL COMMENT ''0073: the price before the last drop (buyers see "was ...")'' AFTER `dealers_told_at`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_listings' AND COLUMN_NAME = 'price_lowered_at') = 0,
    'ALTER TABLE `private_listings` ADD COLUMN `price_lowered_at` DATETIME NULL DEFAULT NULL COMMENT ''0073: last price drop'' AFTER `price_before`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_listings' AND COLUMN_NAME = 'price_notified_at') = 0,
    'ALTER TABLE `private_listings` ADD COLUMN `price_notified_at` DATETIME NULL DEFAULT NULL COMMENT ''0073: buyers last emailed about a price drop (once a week at most)'' AFTER `price_lowered_at`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_listings' AND COLUMN_NAME = 'checklist') = 0,
    'ALTER TABLE `private_listings` ADD COLUMN `checklist` TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''0073: sold checklist ticks, one bit each'' AFTER `price_notified_at`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_listings' AND COLUMN_NAME = 'trade_in_dealer_id') = 0,
    'ALTER TABLE `private_listings` ADD COLUMN `trade_in_dealer_id` INT UNSIGNED NULL DEFAULT NULL COMMENT ''0073: a trade-in: the dealership the buyer enquired with (first look)'' AFTER `checklist`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_listings' AND COLUMN_NAME = 'trade_in_lead_id') = 0,
    'ALTER TABLE `private_listings` ADD COLUMN `trade_in_lead_id` INT UNSIGNED NULL DEFAULT NULL COMMENT ''0073: the enquiry (leads.id) it came from'' AFTER `trade_in_dealer_id`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_listings' AND COLUMN_NAME = 'first_look_until') = 0,
    'ALTER TABLE `private_listings` ADD COLUMN `first_look_until` DATETIME NULL DEFAULT NULL COMMENT ''0073: only the trade-in dealership sees it until then (48 hours from the check)'' AFTER `trade_in_lead_id`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_listings' AND INDEX_NAME = 'idx_private_listing_tradein') = 0,
    'ALTER TABLE `private_listings` ADD KEY `idx_private_listing_tradein` (`trade_in_dealer_id`, `first_look_until`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_offers' AND COLUMN_NAME = 'counter_amount') = 0,
    'ALTER TABLE `private_offers` ADD COLUMN `counter_amount` DECIMAL(12,2) NULL DEFAULT NULL COMMENT ''0073: the seller would take this (waiting on the dealership)'' AFTER `note`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_offers' AND COLUMN_NAME = 'countered_at') = 0,
    'ALTER TABLE `private_offers` ADD COLUMN `countered_at` DATETIME NULL DEFAULT NULL COMMENT ''0073: when the seller countered'' AFTER `counter_amount`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_offers' AND COLUMN_NAME = 'counter_used') = 0,
    'ALTER TABLE `private_offers` ADD COLUMN `counter_used` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''0073: one counter per offer'' AFTER `countered_at`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

CREATE TABLE IF NOT EXISTS `private_threads` (
  `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `listing_id`       INT UNSIGNED NOT NULL,
  `car_id`           INT UNSIGNED NOT NULL,
  `buyer_account_id` INT UNSIGNED NULL COMMENT 'NULL once the buyer deletes their account',
  `buyer_name`       VARCHAR(80)  NULL COMMENT 'The buyer''s first name as the seller sees it',
  `buyer_phone`      VARCHAR(30)  NULL COMMENT 'Only once the buyer shares it; cleared when the car comes off SalesDesk',
  `buyer_shared_at`  DATETIME     NULL,
  `seller_phone`     VARCHAR(30)  NULL COMMENT 'Only once the seller shares it; cleared when the car comes off SalesDesk',
  `seller_shared_at` DATETIME     NULL,
  `buyer_unread`     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `seller_unread`    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `flagged`          TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'A message mentioned deposits, couriers, payment links ...',
  `status`           ENUM('open','closed') NOT NULL DEFAULT 'open',
  `closed_reason`    VARCHAR(40)  NULL COMMENT 'car_closed | admin',
  `last_message_at`  DATETIME     NULL,
  `created_at`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_private_thread` (`listing_id`, `buyer_account_id`),
  KEY `idx_private_thread_buyer` (`buyer_account_id`, `last_message_at`),
  KEY `idx_private_thread_listing` (`listing_id`, `last_message_at`),
  CONSTRAINT `fk_private_thread_listing` FOREIGN KEY (`listing_id`) REFERENCES `private_listings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_private_thread_buyer` FOREIGN KEY (`buyer_account_id`) REFERENCES `buyer_accounts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `private_messages` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `thread_id`  INT UNSIGNED NOT NULL,
  `sender`     ENUM('buyer','seller','system') NOT NULL,
  `body`       TEXT         NOT NULL,
  `flagged`    TINYINT(1)   NOT NULL DEFAULT 0,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_private_message_thread` (`thread_id`, `id`),
  CONSTRAINT `fk_private_message_thread` FOREIGN KEY (`thread_id`) REFERENCES `private_threads` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `private_reports` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `listing_id`    INT UNSIGNED NOT NULL,
  `thread_id`     INT UNSIGNED NULL COMMENT 'The conversation, when reported from one',
  `by_role`       ENUM('buyer','seller') NOT NULL COMMENT 'buyer: Report this car; seller: Report this buyer',
  `by_account_id` INT UNSIGNED NULL,
  `reason`        ENUM('scam','wrong','sold','rude','other') NOT NULL,
  `detail`        VARCHAR(1000) NULL COMMENT 'Cleared 12 months after the report is handled',
  `status`        ENUM('open','done') NOT NULL DEFAULT 'open',
  `outcome`       VARCHAR(300) NULL,
  `handled_by`    INT UNSIGNED NULL COMMENT 'users.id of the admin',
  `handled_at`    DATETIME     NULL,
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_private_report_status` (`status`, `created_at`),
  KEY `idx_private_report_listing` (`listing_id`),
  CONSTRAINT `fk_private_report_listing` FOREIGN KEY (`listing_id`) REFERENCES `private_listings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_private_report_thread` FOREIGN KEY (`thread_id`) REFERENCES `private_threads` (`id`) ON DELETE SET NULL,
  CONSTRAINT `fk_private_report_account` FOREIGN KEY (`by_account_id`) REFERENCES `buyer_accounts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
