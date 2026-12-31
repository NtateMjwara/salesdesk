-- ============================================================
-- SalesDesk — 0085: private sellers, phase 4
--
-- SAFE TO RE-RUN. Code: includes/private_checks.php, includes/private_viewings.php, includes/private_tools.php,
-- includes/private_sellers.php, sell-my-car.php, account/index.php, account/sell/index.php,
-- views/partials/private-thread.php, views/partials/account-my-cars.php, app/admin/private-cars.php.
-- Decision: docs/decisions/private-sellers.md (Sfiso, 31 Dec 2026).
--
--   1. Viewings. In a conversation, one side suggests up to 3 times; the other picks one (or suggests others).
--      Both get it by email with a calendar file, and a reminder that morning. SalesDesk never holds an address.
--   2. Did it sell on SalesDesk? Asked when a seller takes a live car off: to a buyer met on SalesDesk, to a
--      dealership through SalesDesk, somewhere else, or not selling any more. For SalesDesk's figures only.
--   3. Warning signs for Admin (flag only, nothing is blocked): the same mobile number on other accounts, many cars
--      sold in 90 days, and a photo that matches another car on SalesDesk (photo fingerprints).
--   4. "Suggest a dealership account": Admin emails a seller who seems to sell cars for a living (once).
--
--   private_viewings                    the viewings (one open at a time per conversation)
--   private_listings.sold_via           buyer | dealer | elsewhere | keep (NULL: not asked or no answer)
--   photo_prints                        a 64-bit fingerprint (dHash) per car photo; no picture is kept
--   buyer_accounts.dealer_suggested_at  when Admin suggested a dealership account
-- ============================================================

CREATE TABLE IF NOT EXISTS `private_viewings` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `thread_id`    INT UNSIGNED NOT NULL,
  `proposed_by`  ENUM('buyer','seller') NOT NULL,
  `slot1`        DATETIME NOT NULL,
  `slot2`        DATETIME NULL,
  `slot3`        DATETIME NULL,
  `status`       ENUM('proposed','booked','withdrawn','declined','cancelled') NOT NULL DEFAULT 'proposed',
  `starts_at`    DATETIME NULL COMMENT 'The time picked',
  `decided_at`   DATETIME NULL,
  `cancelled_by` ENUM('buyer','seller') NULL,
  `reminded_at`  DATETIME NULL COMMENT 'The morning reminder went out',
  `ics_token`    CHAR(32) NOT NULL COMMENT 'For the calendar file link in emails',
  `created_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_private_viewing_thread` (`thread_id`, `status`),
  KEY `idx_private_viewing_due` (`status`, `starts_at`),
  CONSTRAINT `fk_private_viewing_thread` FOREIGN KEY (`thread_id`) REFERENCES `private_threads` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='0085: viewings booked in a private-car conversation';

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'private_listings' AND COLUMN_NAME = 'sold_via') = 0,
    'ALTER TABLE `private_listings` ADD COLUMN `sold_via` ENUM(''buyer'',''dealer'',''elsewhere'',''keep'') NULL DEFAULT NULL COMMENT ''0085: Did it sell on SalesDesk? (the seller''''s answer)'' AFTER `status`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

CREATE TABLE IF NOT EXISTS `photo_prints` (
  `car_id`    INT UNSIGNED NOT NULL,
  `photo_key` CHAR(40) NOT NULL COMMENT 'sha1 of the photo URL',
  `print`     BIGINT NOT NULL COMMENT '64-bit difference hash of the photo',
  `made_at`   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`car_id`, `photo_key`),
  CONSTRAINT `fk_photo_print_car` FOREIGN KEY (`car_id`) REFERENCES `cars` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='0085: photo fingerprints, to spot a private car listed with photos copied from another car';

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'buyer_accounts' AND COLUMN_NAME = 'dealer_suggested_at') = 0,
    'ALTER TABLE `buyer_accounts` ADD COLUMN `dealer_suggested_at` DATETIME NULL DEFAULT NULL COMMENT ''0085: Admin suggested a dealership account''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;
