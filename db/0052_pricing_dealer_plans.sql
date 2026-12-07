-- ============================================================
-- SalesDesk — 0052: New pricing, phase 2: dealer plans (included credit, top-up fees, exec seats)
--
-- SAFE TO RE-RUN. Needs 0040 (listing credit) and 0051 (the new plans). Spec: docs/decisions/pricing-model.md.
-- Code: includes/plan_credit.php, includes/exec_seats.php, includes/credit.php.
--
-- Nothing changes for anyone when this runs: all of it waits for the new pricing to go live.
--
-- 1. plan_credit_grants: one row per business per paid plan period, so a plan's included credit (Pro 3 000 credits,
--    Elite 5 000) lands exactly once each time the plan is paid for.
-- 2. credit_ledger.kind gains 'plan' (credit that came with the plan).
-- 3. credit_topups.fee_cents / fee_pct: the plan's top-up fee (Pro 20%, Elite 10%) added to a top-up invoice.
--    amount_cents stays the credit bought; the invoice total is amount_cents + fee_cents.
-- 4. sales_executives.seat_suspended_at: set when an exec is suspended because the dealership's plan has fewer exec
--    seats (last in, first out), so they can be restored, in joining order, when seats free up again.
-- ============================================================

CREATE TABLE IF NOT EXISTS plan_credit_grants (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    organization_id INT UNSIGNED NOT NULL,
    period_key      VARCHAR(20)  NOT NULL COMMENT 'p + paid-through date (YYYYMMDD), or m + month for a plan with no end date',
    subscription_id INT UNSIGNED NULL DEFAULT NULL,
    plan_id         INT UNSIGNED NULL DEFAULT NULL,
    credits         INT UNSIGNED NOT NULL,
    cents           INT UNSIGNED NOT NULL,
    ledger_id       BIGINT UNSIGNED NULL DEFAULT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_plan_credit_period (organization_id, period_key),
    KEY idx_plan_credit_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Included listing credit, once per paid plan period (0052)';

ALTER TABLE credit_ledger
    MODIFY COLUMN kind ENUM('topup','promo','hold','release','charge','plan') NOT NULL;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_topups' AND COLUMN_NAME = 'fee_cents') = 0,
    'ALTER TABLE `credit_topups` ADD COLUMN `fee_cents` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''0052: the plan''''s top-up fee, on top of amount_cents'' AFTER `amount_cents`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'credit_topups' AND COLUMN_NAME = 'fee_pct') = 0,
    'ALTER TABLE `credit_topups` ADD COLUMN `fee_pct` TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''0052: the fee rate when the invoice was issued'' AFTER `fee_cents`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_executives' AND COLUMN_NAME = 'seat_suspended_at') = 0,
    'ALTER TABLE `sales_executives` ADD COLUMN `seat_suspended_at` DATETIME NULL DEFAULT NULL COMMENT ''0052: suspended because the plan has fewer exec seats'' AFTER `rejection_reason`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;
