-- ============================================================
-- SalesDesk — 0070: buyer accounts (My SalesDesk)
--
-- SAFE TO RE-RUN. Code: includes/buyer_accounts.php, api/account/*, account/index.php.
-- Decision: docs/decisions/buyer-accounts.md (Sfiso, 23 Dec 2026).
--
-- A buyer can open a free personal account: no password, they sign in with a 6-digit code sent by email. Saved cars,
-- alerts (car requests) and their enquiries follow them to any device. Enquiring never needs an account.
-- Signing up on a broker's desk, or through a broker's link, makes the buyer that broker's client for 6 months (a
-- client lock that starts at sign-up instead of at a confirmed enquiry). Signing up straight on SalesDesk locks nobody.
-- An account unused for 24 months is deleted by the weekly POPIA clean-up.
--
--   buyer_accounts        one per email inbox (email_key = sha256 of the address as one inbox, as client locks use)
--   buyer_login_codes     the emailed codes (hashes only), 15 minutes, 5 tries; deleted once used or expired
--   buyer_sessions        "stay signed in" on a device (hash of the cookie's secret); Sign out on every device
--                         deletes them all
--   buyer_saved_cars      the account's saved cars (a guest's saved cars stay on visitor_wishlist, and move here
--                         when they sign in)
--   client_locks          started_via ('lead' or 'signup'), buyer_account_id; started_lead_id may now be empty
--   leads / car_requests  buyer_account_id: the account an enquiry or alert belongs to
--   car_requests.status   gains 'paused' (Pause in My SalesDesk: no emails until started again)
-- ============================================================

CREATE TABLE IF NOT EXISTS `buyer_accounts` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email`           VARCHAR(190) NOT NULL COMMENT 'Where the sign-in codes go',
  `email_key`       CHAR(64)     NOT NULL COMMENT 'sha256 of the address as one inbox (sdClientLockHashes)',
  `first_name`      VARCHAR(60)  NULL,
  `phone`           VARCHAR(30)  NULL COMMENT 'Optional: fills in their enquiries',
  `signup_desk_id`  INT UNSIGNED NULL COMMENT 'The desk they signed up on (NULL = straight on SalesDesk)',
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Unused for 24 months: deleted',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_buyer_email_key` (`email_key`),
  KEY `idx_buyer_seen` (`last_seen_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `buyer_login_codes` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `token`           CHAR(32)     NOT NULL COMMENT 'Kept in the browser''s session: only it can type this code',
  `email`           VARCHAR(190) NOT NULL,
  `email_key`       CHAR(64)     NOT NULL,
  `first_name`      VARCHAR(60)  NULL,
  `code_hash`       CHAR(64)     NOT NULL,
  `salesdesk_id`    INT UNSIGNED NULL COMMENT 'The broker''s desk the sign-up came through',
  `save_car_id`     INT UNSIGNED NULL COMMENT 'The car to save once signed in',
  `account_id`      INT UNSIGNED NULL COMMENT 'Set when a signed-in buyer changes their email to this address',
  `tries`           TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `expires_at`      DATETIME     NOT NULL,
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_buyer_code_token` (`token`),
  KEY `idx_buyer_code_email` (`email_key`, `created_at`),
  KEY `idx_buyer_code_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `buyer_sessions` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `account_id`      INT UNSIGNED NOT NULL,
  `selector`        CHAR(24)     NOT NULL,
  `secret_hash`     CHAR(64)     NOT NULL,
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_used_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at`      DATETIME     NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_buyer_session_selector` (`selector`),
  KEY `idx_buyer_session_account` (`account_id`),
  KEY `idx_buyer_session_expires` (`expires_at`),
  CONSTRAINT `fk_buyer_session_account` FOREIGN KEY (`account_id`) REFERENCES `buyer_accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `buyer_saved_cars` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `account_id`      INT UNSIGNED NOT NULL,
  `car_id`          INT UNSIGNED NOT NULL,
  `tracking_code`   VARCHAR(32)  NULL COMMENT 'The broker link it was saved from',
  `added_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_buyer_saved` (`account_id`, `car_id`),
  KEY `idx_buyer_saved_car` (`car_id`),
  CONSTRAINT `fk_buyer_saved_account` FOREIGN KEY (`account_id`) REFERENCES `buyer_accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_buyer_saved_car` FOREIGN KEY (`car_id`) REFERENCES `cars` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── client_locks: a lock can start at sign-up ─────────────────
SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'client_locks' AND COLUMN_NAME = 'started_via') = 0,
    'ALTER TABLE `client_locks` ADD COLUMN `started_via` ENUM(''lead'',''signup'') NOT NULL DEFAULT ''lead'' COMMENT ''0070: a confirmed enquiry, or signing up on the broker''''s desk'' AFTER `started_lead_id`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'client_locks' AND COLUMN_NAME = 'buyer_account_id') = 0,
    'ALTER TABLE `client_locks` ADD COLUMN `buyer_account_id` INT UNSIGNED NULL DEFAULT NULL COMMENT ''0070: the account whose sign-up started it'' AFTER `started_via`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'client_locks' AND COLUMN_NAME = 'started_lead_id') = 'NO',
    'ALTER TABLE `client_locks` MODIFY COLUMN `started_lead_id` INT UNSIGNED NULL COMMENT ''The confirmed lead that started the lock (NULL: started at sign-up)''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

-- ── leads: the account an enquiry was sent from ───────────────
SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'buyer_account_id') = 0,
    'ALTER TABLE `leads` ADD COLUMN `buyer_account_id` INT UNSIGNED NULL DEFAULT NULL COMMENT ''0070: shown in this buyer''''s My SalesDesk'' AFTER `buyer_confirmed_at`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND INDEX_NAME = 'idx_lead_buyer_account') = 0,
    'ALTER TABLE `leads` ADD KEY `idx_lead_buyer_account` (`buyer_account_id`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

-- ── car_requests: the account an alert belongs to ─────────────
SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'car_requests' AND COLUMN_NAME = 'buyer_account_id') = 0,
    'ALTER TABLE `car_requests` ADD COLUMN `buyer_account_id` INT UNSIGNED NULL DEFAULT NULL COMMENT ''0070: shown in this buyer''''s My SalesDesk'' AFTER `salesdesk_id`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'car_requests' AND INDEX_NAME = 'idx_car_request_account') = 0,
    'ALTER TABLE `car_requests` ADD KEY `idx_car_request_account` (`buyer_account_id`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'car_requests' AND COLUMN_NAME = 'status') NOT LIKE '%paused%',
    'ALTER TABLE `car_requests` MODIFY COLUMN `status` ENUM(''pending'',''active'',''paused'',''stopped'',''expired'') NOT NULL DEFAULT ''pending''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;
