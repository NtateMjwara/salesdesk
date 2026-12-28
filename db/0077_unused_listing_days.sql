-- ============================================================
-- SalesDesk — 0077: Credit back for unused paid listing days (decided by Sfiso, 27 Dec 2026)
--
-- SAFE TO RE-RUN. Code: includes/push_credit_back.php. Spec: docs/decisions/paid-distribution.md, "Unused days".
--
-- When SalesDesk suspends a broker, the paid listings running on their desk end and whoever paid gets credit back for
-- the days that were not shown.
--
-- 1. credit_ledger.kind gains 'unused' (that credit on the statement).
-- 2. push_periods.returned_paid_cents / returned_promo_cents / returned_at: what went back for the period. A period with
--    returned_at set is never credited again.
-- Nothing is credited by this file. The hourly Paid listings job then credits listings still running on the desks of
-- brokers who are suspended already, counted from the day their desk went offline (salesdesks.suspended_at).
-- ============================================================

ALTER TABLE credit_ledger
    MODIFY COLUMN kind ENUM('topup','promo','hold','release','charge','plan','unused') NOT NULL;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'push_periods' AND COLUMN_NAME = 'returned_at') = 0,
    'ALTER TABLE `push_periods` ADD COLUMN `returned_paid_cents` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''0077: bought credit returned for unused days'', ADD COLUMN `returned_promo_cents` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''0077: promotional credit returned for unused days'', ADD COLUMN `returned_at` DATETIME NULL DEFAULT NULL COMMENT ''0077: when unused days were credited back''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;
