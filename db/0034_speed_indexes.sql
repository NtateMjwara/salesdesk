-- SalesDesk 0034 — speed: indexes for lookups that grew slow as imported stock grew (30 Nov 2026).
-- Safe to run more than once: each index is only added when it isn't there yet.

-- "Which desk listed this car first?" (cards on the homepage, Cars for sale, car pages, saved cars).
SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'broker_inventory' AND INDEX_NAME = 'idx_binv_car_added') = 0,
    'ALTER TABLE `broker_inventory` ADD INDEX `idx_binv_car_added` (`car_id`, `added_at`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

-- Newest cars of a dealer (dealer dashboard, inventory) and the public "newest first" lists.
SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'cars' AND INDEX_NAME = 'idx_car_status_created') = 0,
    'ALTER TABLE `cars` ADD INDEX `idx_car_status_created` (`status`, `created_at`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;
