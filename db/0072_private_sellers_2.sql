-- ============================================================
-- SalesDesk — 0072: private sellers, phase 2
--
-- SAFE TO RE-RUN. Code: includes/private_sellers.php, includes/private_offers.php, account/sell/,
-- views/partials/account-my-cars.php, account/sell/still.php, app/dealer/private-cars.php, app/exec/private-cars.php,
-- cron/private-sellers-daily.php. Decision: docs/decisions/private-sellers.md (Sfiso, 25 Dec 2026).
--
--   1. Still for sale? Every 14 days a live car's seller is asked (email with one-click answers, and in My cars).
--      No answer in 7 days: the car is hidden (status 'hidden') until the seller says it's still for sale.
--   2. Dealership offers. The seller chooses who sees the car: buyers only, buyers and dealerships, or dealerships
--      only (not shown to buyers). Every dealership can make an offer (amount, standing 1, 3 or 7 days, a note).
--      Accepting one gives that dealership the seller's first name, mobile and registration number; the car is
--      'reserved' (off SalesDesk) until the dealership marks it bought or the deal falls through. No fee.
--
--   private_listings.status          + 'hidden' (no answer to the still-for-sale question), 'reserved' (offer accepted)
--   private_listings.audience        buyers | both | offers
--   private_listings.still_*         the still-for-sale question: last confirmed, asked, answer due, link (hashed)
--   private_listings.hidden_at       when it was hidden for no answer
--   private_listings.dealers_told_at when dealerships in its province were emailed about it (daily email)
--   private_offers                   dealerships' offers; the seller's details are copied in only once accepted, and
--                                    cleared 30 days after the outcome
--   private_dealer_views             which dealerships opened a private car (the seller's "seen by" figure)
--   dealers.private_cars_email       the dealership's daily email of new private cars in its province (on by default)
-- ============================================================

ALTER TABLE `private_listings`
  MODIFY COLUMN `status` ENUM('pending','live','declined','sold','removed','hidden','reserved') NOT NULL DEFAULT 'pending';

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_listings' AND COLUMN_NAME = 'audience') = 0,
    'ALTER TABLE `private_listings` ADD COLUMN `audience` ENUM(''buyers'',''both'',''offers'') NOT NULL DEFAULT ''buyers'' COMMENT ''0072: who sees it: buyers, buyers and dealerships, dealerships only'' AFTER `finance_status`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_listings' AND COLUMN_NAME = 'still_confirmed_at') = 0,
    'ALTER TABLE `private_listings` ADD COLUMN `still_confirmed_at` DATETIME NULL DEFAULT NULL COMMENT ''0072: last time it went live or the seller said it is still for sale'' AFTER `live_at`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_listings' AND COLUMN_NAME = 'still_asked_at') = 0,
    'ALTER TABLE `private_listings` ADD COLUMN `still_asked_at` DATETIME NULL DEFAULT NULL COMMENT ''0072: when the seller was last asked'' AFTER `still_confirmed_at`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_listings' AND COLUMN_NAME = 'still_due_at') = 0,
    'ALTER TABLE `private_listings` ADD COLUMN `still_due_at` DATETIME NULL DEFAULT NULL COMMENT ''0072: answer by then or the car is hidden; NULL when nothing is asked'' AFTER `still_asked_at`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_listings' AND COLUMN_NAME = 'still_token') = 0,
    'ALTER TABLE `private_listings` ADD COLUMN `still_token` CHAR(64) NULL DEFAULT NULL COMMENT ''0072: sha256 of the one-click answer link'' AFTER `still_due_at`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_listings' AND COLUMN_NAME = 'hidden_at') = 0,
    'ALTER TABLE `private_listings` ADD COLUMN `hidden_at` DATETIME NULL DEFAULT NULL COMMENT ''0072: hidden for no answer'' AFTER `still_token`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_listings' AND COLUMN_NAME = 'dealers_told_at') = 0,
    'ALTER TABLE `private_listings` ADD COLUMN `dealers_told_at` DATETIME NULL DEFAULT NULL COMMENT ''0072: in the dealerships daily email'' AFTER `hidden_at`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_listings' AND INDEX_NAME = 'idx_private_listing_still') = 0,
    'ALTER TABLE `private_listings` ADD KEY `idx_private_listing_still` (`status`, `still_due_at`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_listings' AND INDEX_NAME = 'idx_private_listing_token') = 0,
    'ALTER TABLE `private_listings` ADD KEY `idx_private_listing_token` (`still_token`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

-- Cars already live count as confirmed when they went live.
UPDATE `private_listings` SET `still_confirmed_at` = COALESCE(`reviewed_at`, `live_at`, `submitted_at`)
 WHERE `still_confirmed_at` IS NULL AND `status` = 'live';

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealers' AND COLUMN_NAME = 'private_cars_email') = 0,
    'ALTER TABLE `dealers` ADD COLUMN `private_cars_email` TINYINT(1) NOT NULL DEFAULT 1 COMMENT ''0072: daily email of new private cars in its province'' AFTER `private_account_id`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

CREATE TABLE IF NOT EXISTS `private_offers` (
  `id`                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `listing_id`         INT UNSIGNED NOT NULL,
  `car_id`             INT UNSIGNED NOT NULL,
  `dealer_id`          INT UNSIGNED NOT NULL COMMENT 'The dealership making the offer',
  `user_id`            INT UNSIGNED NULL COMMENT 'users.id of who made it (principal, workspace admin or exec)',
  `amount`             DECIMAL(12,2) NOT NULL,
  `note`               VARCHAR(500) NULL,
  `status`             ENUM('open','accepted','declined','ended','bought','fell_through') NOT NULL DEFAULT 'open',
  `expires_at`         DATETIME     NOT NULL,
  `answered_at`        DATETIME     NULL COMMENT 'Accepted or declined by the seller',
  `outcome_at`         DATETIME     NULL COMMENT 'Bought or fell through',
  `seller_name`        VARCHAR(80)  NULL COMMENT 'Copied in when accepted; cleared 30 days after the outcome',
  `seller_phone`       VARCHAR(30)  NULL,
  `reg_number`         VARCHAR(16)  NULL,
  `details_cleared_at` DATETIME     NULL,
  `created_at`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_private_offer_listing` (`listing_id`, `status`),
  KEY `idx_private_offer_dealer` (`dealer_id`, `status`, `created_at`),
  KEY `idx_private_offer_expiry` (`status`, `expires_at`),
  CONSTRAINT `fk_private_offer_listing` FOREIGN KEY (`listing_id`) REFERENCES `private_listings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_private_offer_dealer` FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `private_dealer_views` (
  `listing_id`    INT UNSIGNED NOT NULL,
  `dealer_id`     INT UNSIGNED NOT NULL,
  `first_seen_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`listing_id`, `dealer_id`),
  KEY `idx_private_dview_dealer` (`dealer_id`),
  CONSTRAINT `fk_private_dview_listing` FOREIGN KEY (`listing_id`) REFERENCES `private_listings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_private_dview_dealer` FOREIGN KEY (`dealer_id`) REFERENCES `dealers` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
