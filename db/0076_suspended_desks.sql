-- ============================================================
-- SalesDesk — 0076: A suspended broker's desk goes offline (decided by Sfiso, 27 Dec 2026)
--
-- SAFE TO RE-RUN. Code: includes/desk_offline.php. Spec: docs/decisions/superadmin.md, "Suspensions".
--
-- 1. salesdesks.suspended_at: suspending the broker took this desk offline (is_active = 0). Reactivating them brings back
--    only a desk with this set, so a desk that was never live, or was switched off for another reason, stays off.
-- 2. Desks of brokers who are already suspended go offline now.
-- Leads, commission, the desk's cars and its address (slug) aren't touched.
-- ============================================================

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'salesdesks' AND COLUMN_NAME = 'suspended_at') = 0,
    'ALTER TABLE `salesdesks` ADD COLUMN `suspended_at` DATETIME NULL DEFAULT NULL COMMENT ''0076: taken offline by suspending its broker''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

UPDATE salesdesks sd JOIN users u ON u.id = sd.user_id
SET sd.is_active = 0, sd.suspended_at = NOW()
WHERE u.status = 'suspended' AND sd.is_active = 1;
