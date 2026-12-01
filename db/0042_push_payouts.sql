-- ============================================================
-- SalesDesk — 0042: Paid distribution, step 5: brokers' push earnings and monthly payouts
--
-- SAFE TO RE-RUN. Spec: docs/decisions/paid-distribution.md §Money, "Step 5 as built".
--
-- Decided by Sfiso (1 Dec 2026):
--   - The broker earns each push fee minus SalesDesk's 10% platform fee, the moment the 30 days are paid for.
--   - Pushes paid with promotional credit earn the broker the same (SalesDesk funds it).
--   - Paid once a month, to the broker's own bank account, when R500 or more is due; less carries over.
--   - Four-eyes: a superadmin can't pay a push payout to themselves, or one that includes cars they pushed.
--
--   push_periods.fee_cents / net_cents  the 10% fee and the broker's share, fixed when the period is paid
--   push_periods.payout_id              the monthly payout that pays it (NULL = not paid out yet)
--   push_payouts                        one payout per broker per month (scheduled → paid, or failed → retried)
-- ============================================================

CREATE TABLE IF NOT EXISTS push_payouts (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    uuid             CHAR(36) NOT NULL,
    broker_user_id   INT UNSIGNED NOT NULL,
    period_month     CHAR(7) NOT NULL COMMENT 'Pays what was earned up to the end of this month (YYYY-MM)',
    periods          INT UNSIGNED NOT NULL DEFAULT 0 COMMENT '30-day placements paid for',
    gross_cents      INT UNSIGNED NOT NULL DEFAULT 0,
    fee_cents        INT UNSIGNED NOT NULL DEFAULT 0,
    net_cents        INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Paid to the broker',
    promo_net_cents  INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Part of net_cents funded by SalesDesk (promotional credit)',
    bank_account_id  INT UNSIGNED NULL DEFAULT NULL,
    status           ENUM('scheduled','paid','failed') NOT NULL DEFAULT 'scheduled',
    reference_number VARCHAR(100) NULL DEFAULT NULL,
    error_message    VARCHAR(255) NULL DEFAULT NULL,
    retry_count      TINYINT UNSIGNED NOT NULL DEFAULT 0,
    created_by       INT UNSIGNED NULL DEFAULT NULL COMMENT 'NULL = the monthly job',
    processed_by     INT UNSIGNED NULL DEFAULT NULL,
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processed_at     DATETIME NULL DEFAULT NULL,
    UNIQUE KEY uq_push_payout_uuid (uuid),
    UNIQUE KEY uq_push_payout_month (broker_user_id, period_month),
    KEY idx_push_payout_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Monthly payouts of brokers'' push earnings (0042)';

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'push_periods' AND COLUMN_NAME = 'fee_cents') = 0,
    'ALTER TABLE `push_periods` ADD COLUMN `fee_cents` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''SalesDesk platform fee (0042)'' AFTER `promo_cents`, ADD COLUMN `net_cents` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''Earned by the broker (0042)'' AFTER `fee_cents`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'push_periods' AND COLUMN_NAME = 'payout_id') = 0,
    'ALTER TABLE `push_periods` ADD COLUMN `payout_id` INT UNSIGNED NULL DEFAULT NULL COMMENT ''push_payouts row that pays it (0042)'' AFTER `net_cents`, ADD KEY `idx_period_unpaid` (`broker_user_id`, `payout_id`, `period_start`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

-- Periods paid before 0042 ran: the 10% fee, rounded to the cent (the same sum sdPushFeeSplit() makes).
UPDATE push_periods
SET fee_cents = ROUND(price_cents * 10 / 100),
    net_cents = price_cents - ROUND(price_cents * 10 / 100)
WHERE fee_cents = 0 AND net_cents = 0 AND price_cents > 0;
