-- ============================================================
-- SalesDesk — 0055: New pricing, phase 5: paid listings under broker tiers
--
-- SAFE TO RE-RUN. Spec: docs/decisions/pricing-model.md §"Phase 5 as built".
-- Code: includes/pushes.php, includes/push_earnings.php (everything is gated on the "New pricing live" switch).
--
-- Once the new pricing is live:
--   Silver desks take paid listings at a fixed R0.50 (1 credit) per car per 30 days and can't refuse them, up to
--   25 000 cars, from any number of dealerships. Gold desks set their own price (R0.50–R5) and accept each one, up to
--   100 000 cars, and are listed first. Bronze desks take none. Brokers keep the full fee for periods paid after
--   go-live (no 10% SalesDesk fee).
--
-- 1. car_pushes.placed_tier: the terms a paid listing was placed (or last renewed) under: 'silver' (fixed price, straight
--    on) or 'gold' (own price, accepted). NULL = placed before go-live. When the broker moves below that tier, the
--    listing runs to the end of its 30 days and doesn't renew.
-- ============================================================

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'car_pushes' AND COLUMN_NAME = 'placed_tier') = 0,
    'ALTER TABLE `car_pushes` ADD COLUMN `placed_tier` ENUM(''silver'',''gold'') NULL DEFAULT NULL COMMENT ''0055: the tier terms it was placed or last renewed under (NULL = before go-live)'' AFTER `price_cents`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;
