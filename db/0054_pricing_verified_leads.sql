-- ============================================================
-- SalesDesk — 0054: New pricing, phase 4: verified leads
--
-- SAFE TO RE-RUN. Spec: docs/decisions/pricing-model.md §Verification ("A lead counts only if the buyer confirmed it
-- with a one-time code by email and it isn't linked to the broker's own phone, email or device").
-- Code: includes/lead_confirm.php, api/leads/confirm.php, enquiry/index.php.
--
-- The enquiry goes through exactly as today. A buyer who gave an email gets the usual "enquiry received" email with a
-- 6-digit code and a confirm button; they can type the code on the car page or press the button. Only confirmed leads
-- that aren't linked to the broker count towards the broker's tier (includes/tiers.php).
--
-- 1. leads.buyer_confirmed_at: when the buyer confirmed their email (NULL = not confirmed).
-- 2. leads.broker_own: set when the lead is linked to the broker who gets it (session | device | phone | email); such
--    a lead is still a lead, it just never counts towards a tier.
-- 3. lead_confirmations: the pending code and link for a lead (hashes only, never the code itself). Deleted when the
--    buyer confirms, and nightly once expired.
-- ============================================================

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'buyer_confirmed_at') = 0,
    'ALTER TABLE `leads` ADD COLUMN `buyer_confirmed_at` DATETIME NULL DEFAULT NULL COMMENT ''0054: the buyer confirmed their email (code or link)'' AFTER `consent_at`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'broker_own') = 0,
    'ALTER TABLE `leads` ADD COLUMN `broker_own` VARCHAR(10) NULL DEFAULT NULL COMMENT ''0054: linked to the broker (session | device | phone | email): never counts towards a tier'' AFTER `buyer_confirmed_at`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND INDEX_NAME = 'idx_lead_desk_confirmed') = 0,
    'ALTER TABLE `leads` ADD KEY `idx_lead_desk_confirmed` (`salesdesk_id`, `buyer_confirmed_at`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

CREATE TABLE IF NOT EXISTS lead_confirmations (
    lead_id       INT UNSIGNED NOT NULL PRIMARY KEY,
    code_hash     CHAR(64)     NOT NULL COMMENT 'HMAC of the 6-digit code; the code itself is never stored',
    token_hash    CHAR(64)     NOT NULL COMMENT 'SHA-256 of the link token in the email',
    attempts      TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'wrong codes typed (the code stops working at 5; the link still works)',
    sends         TINYINT UNSIGNED NOT NULL DEFAULT 1 COMMENT 'emails sent (at most 3)',
    last_sent_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at    DATETIME     NOT NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_lc_token (token_hash),
    KEY idx_lc_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Pending buyer email confirmations (0054)';
