-- ============================================================
-- SalesDesk — 0032: commission locked on the lead (car editing)
--
-- SAFE TO RE-RUN. Decision: docs/decisions/car-editing.md. Code: includes/car_listing.php.
-- Run from Admin → Database updates.
--
-- Decided by Sfiso (30 Nov 2026): a broker earns the commission that was showing when the buyer
-- enquired. Before this, closing a deal worked the commission out from the car as it was at
-- closing, so lowering a car's commission (or its price, on a percentage commission) while a
-- broker's buyer was still negotiating cut that broker's pay. Now that dealers can edit cars,
-- each lead keeps its own copy.
--
--   leads.locked_commission_type    fixed | percentage, as on the car at enquiry
--   leads.locked_commission_value   the rand amount or the percentage
--   leads.locked_price              the car's price at enquiry (percentage commission and a
--                                   percentage network bonus are worked out from it)
--
-- NULL = not locked (a lead from before this migration that was already closed or lost).
-- Closing a lead uses the locked values when they're there, and falls back to the car.
--
-- Backfill: every open lead (not closed, not lost) is locked to its car's commission and price
-- as they are when this runs. Closed leads already have their commission row; lost leads don't
-- need one (if one is reopened, it falls back to the car).
-- Nothing here changes cars, commissions or any money already recorded.
-- ============================================================

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'locked_commission_type') = 0,
    'ALTER TABLE `leads` ADD COLUMN `locked_commission_type` ENUM(''fixed'',''percentage'') NULL DEFAULT NULL COMMENT ''0032: car commission type when the buyer enquired''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'locked_commission_value') = 0,
    'ALTER TABLE `leads` ADD COLUMN `locked_commission_value` DECIMAL(12,2) NULL DEFAULT NULL COMMENT ''0032: rand amount or percentage when the buyer enquired'' AFTER `locked_commission_type`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'locked_price') = 0,
    'ALTER TABLE `leads` ADD COLUMN `locked_price` DECIMAL(12,2) NULL DEFAULT NULL COMMENT ''0032: car price when the buyer enquired'' AFTER `locked_commission_value`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

-- Open leads keep the commission they have today. Only unlocked rows are touched, so re-running
-- never moves a lock that's already set.
UPDATE `leads` l
JOIN `cars` c ON c.id = l.car_id
SET l.locked_commission_type  = c.commission_type,
    l.locked_commission_value = c.commission_value,
    l.locked_price            = c.price
WHERE l.locked_commission_type IS NULL
  AND l.status NOT IN ('closed', 'lost');
