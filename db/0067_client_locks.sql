-- ============================================================
-- SalesDesk — 0067: client locks (a buyer stays with the broker who brought them)
--
-- SAFE TO RE-RUN. Code: includes/client_locks.php, api/leads/submit.php, includes/lead_confirm.php.
-- Decision: docs/decisions/client-locks.md (Sfiso, 13 Dec 2026).
--
-- When a buyer confirms an enquiry they made through a broker's desk or a broker's link, they become that broker's
-- client for 6 months. Their commission enquiries in that time, through any other desk or straight on SalesDesk, are
-- credited to that broker. Each new enquiry starts the 6 months again; a sale or a lost lead doesn't end it.
-- Paid listings (no commission) and SalesDesk's own direct enquiries never start a lock.
--
--   client_locks          one buyer locked to one broker. The buyer is known only by hashes of their phone number
--                         and email address (no personal details are copied here). Deleted weekly once expired.
--   leads.client_lock_id  the lock that credited this lead to its broker (NULL = the desk or link the buyer used)
--
-- After the SQL, a follow-up step locks the buyers of confirmed broker leads from the last 6 months.
-- ============================================================

CREATE TABLE IF NOT EXISTS `client_locks` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `broker_id`       INT UNSIGNED NOT NULL COMMENT 'The broker the buyer is locked to',
  `phone_hash`      CHAR(64)     NULL COMMENT 'sha256 of the last 9 digits of the buyer''s phone (sdLeadPhoneKey)',
  `email_hash`      CHAR(64)     NULL COMMENT 'sha256 of the buyer''s email as one inbox (sdLeadEmailKey)',
  `started_lead_id` INT UNSIGNED NOT NULL COMMENT 'The confirmed lead that started the lock',
  `started_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_enquiry_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'The buyer''s latest enquiry credited to this broker',
  `expires_at`      DATETIME     NOT NULL COMMENT 'last_enquiry_at + 6 months',
  `released_at`     DATETIME     NULL COMMENT 'Ended early by a superadmin',
  `released_by`     INT UNSIGNED NULL,
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_client_locks_phone` (`phone_hash`, `expires_at`),
  KEY `idx_client_locks_email` (`email_hash`, `expires_at`),
  KEY `idx_client_locks_broker` (`broker_id`, `expires_at`),
  KEY `idx_client_locks_lead` (`started_lead_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'client_lock_id') = 0,
    'ALTER TABLE `leads` ADD COLUMN `client_lock_id` INT UNSIGNED NULL DEFAULT NULL COMMENT ''0067: credited to this broker because the buyer is their client (client_locks.id)'' AFTER `attribution_locked`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND INDEX_NAME = 'idx_lead_client_lock') = 0,
    'ALTER TABLE `leads` ADD KEY `idx_lead_client_lock` (`client_lock_id`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;
