-- ============================================================
-- SalesDesk — 0071: private sellers, phase 1
--
-- SAFE TO RE-RUN. Code: includes/private_sellers.php, includes/sms.php, account/sell/, account/index.php (My cars),
-- api/private/enquire.php, app/admin/private-cars.php.
-- Decision: docs/decisions/private-sellers.md (Sfiso, 23 Dec 2026).
--
-- A private seller is a buyer account (0070) that sells too. They confirm their mobile number once (SMS), then list up
-- to 2 cars at a time. SalesDesk checks every car before it goes live. Buyers enquire on the car; the enquiry goes to
-- the seller in My SalesDesk and by email, never as a lead (no commission, no broker, no client lock).
--
-- A private car is an ordinary row in `cars` (so search, saved cars, compare, alerts and the sitemap work), with
-- source_platform = 'private' and commission 0. Its "dealership" is a hidden dealers row made for that one listing
-- (company_name 'Private seller', the seller's town as its address), marked by dealers.private_account_id. Those rows
-- are left out of the dealership directory, the dealership search, admin's dealership lists and brokers' Marketplace.
--
--   buyer_accounts.phone_verified_at   when the seller confirmed their mobile by SMS (NULL: not confirmed)
--   buyer_accounts.seller_since        when the account first chose to sell
--   buyer_phone_codes                  the SMS codes (hashes only), 10 minutes, 5 tries
--   private_listings                   one per private car: the seller, the registration number (never shown to
--                                      buyers), finance status, the check (pending / live / declined / sold / removed)
--   private_enquiries                  buyers' enquiries on a private car; the buyer's details are cleared when the
--                                      car is sold or removed
--   dealers.private_account_id         marks a private seller's hidden dealers row
-- ============================================================

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'buyer_accounts' AND COLUMN_NAME = 'phone_verified_at') = 0,
    'ALTER TABLE `buyer_accounts` ADD COLUMN `phone_verified_at` DATETIME NULL DEFAULT NULL COMMENT ''0071: mobile confirmed by SMS (private sellers)'' AFTER `phone`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'buyer_accounts' AND COLUMN_NAME = 'seller_since') = 0,
    'ALTER TABLE `buyer_accounts` ADD COLUMN `seller_since` DATETIME NULL DEFAULT NULL COMMENT ''0071: first chose to sell a car'' AFTER `phone_verified_at`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealers' AND COLUMN_NAME = 'private_account_id') = 0,
    'ALTER TABLE `dealers` ADD COLUMN `private_account_id` INT UNSIGNED NULL DEFAULT NULL COMMENT ''0071: a private seller''''s hidden row (buyer_accounts.id)'' AFTER `organization_id`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealers' AND INDEX_NAME = 'idx_dealer_private_account') = 0,
    'ALTER TABLE `dealers` ADD KEY `idx_dealer_private_account` (`private_account_id`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

CREATE TABLE IF NOT EXISTS `buyer_phone_codes` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `account_id`      INT UNSIGNED NOT NULL,
  `phone`           VARCHAR(30)  NOT NULL COMMENT 'The number the code went to',
  `code_hash`       CHAR(64)     NOT NULL,
  `tries`           TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `expires_at`      DATETIME     NOT NULL,
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_phone_code_account` (`account_id`, `created_at`),
  KEY `idx_phone_code_expires` (`expires_at`),
  CONSTRAINT `fk_phone_code_account` FOREIGN KEY (`account_id`) REFERENCES `buyer_accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `private_listings` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `car_id`          INT UNSIGNED NOT NULL,
  `account_id`      INT UNSIGNED NULL COMMENT 'The seller (NULL once their account is deleted)',
  `reg_number`      VARCHAR(16)  NULL COMMENT 'Never shown to buyers; cleared when the car is sold or removed',
  `reg_key`         VARCHAR(16)  NULL COMMENT 'Letters and digits only, upper case: finds the same car listed twice',
  `finance_status`  ENUM('paid_off','financed') NOT NULL DEFAULT 'paid_off',
  `status`          ENUM('pending','live','declined','sold','removed') NOT NULL DEFAULT 'pending',
  `decline_reason`  VARCHAR(500) NULL,
  `submitted_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Last sent for checking',
  `reviewed_at`     DATETIME     NULL,
  `reviewed_by`     INT UNSIGNED NULL COMMENT 'users.id of the admin',
  `live_at`         DATETIME     NULL,
  `closed_at`       DATETIME     NULL COMMENT 'Sold or removed',
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_private_listing_car` (`car_id`),
  KEY `idx_private_listing_account` (`account_id`, `status`),
  KEY `idx_private_listing_status` (`status`, `submitted_at`),
  KEY `idx_private_listing_reg` (`reg_key`),
  CONSTRAINT `fk_private_listing_car` FOREIGN KEY (`car_id`) REFERENCES `cars` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_private_listing_account` FOREIGN KEY (`account_id`) REFERENCES `buyer_accounts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `private_enquiries` (
  `id`               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `listing_id`       INT UNSIGNED NOT NULL,
  `car_id`           INT UNSIGNED NOT NULL,
  `buyer_account_id` INT UNSIGNED NULL COMMENT 'Shown in this buyer''s My SalesDesk',
  `buyer_name`       VARCHAR(120) NULL COMMENT 'Cleared when the car is sold or removed',
  `buyer_phone`      VARCHAR(30)  NULL,
  `buyer_email`      VARCHAR(190) NULL,
  `buyer_message`    TEXT         NULL,
  `phone_key`        CHAR(64)     NULL COMMENT 'sha256 of the phone: one enquiry per car per buyer a day',
  `consent_at`       DATETIME     NOT NULL,
  `cleared_at`       DATETIME     NULL,
  `created_at`       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_private_enq_listing` (`listing_id`, `created_at`),
  KEY `idx_private_enq_buyer` (`buyer_account_id`),
  KEY `idx_private_enq_phone` (`car_id`, `phone_key`, `created_at`),
  CONSTRAINT `fk_private_enq_listing` FOREIGN KEY (`listing_id`) REFERENCES `private_listings` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_private_enq_buyer` FOREIGN KEY (`buyer_account_id`) REFERENCES `buyer_accounts` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
