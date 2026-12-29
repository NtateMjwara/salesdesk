-- ============================================================
-- SalesDesk — 0084: Deactivating and activating a dealership (29 Dec 2026)
--
-- SAFE TO RE-RUN. Code: includes/dealer_status.php. Spec: docs/decisions/superadmin.md, "Deactivating a dealership".
--
-- Online / offline (dealers.is_active) only decides whether buyers see the dealership. Deactivated is stronger: it is
-- offline, and nobody at the dealership can work in SalesDesk until a superadmin activates it again.
--
-- 1. deactivated_at: set while the dealership is deactivated.
-- 2. deactivated_by_user_id, deactivated_reason: who did it, and what the dealership was told.
-- 3. deactivated_was_online: it was online when it was deactivated, so activating it puts it back online.
-- ============================================================

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealers' AND COLUMN_NAME = 'deactivated_at') = 0,
    'ALTER TABLE `dealers`
        ADD COLUMN `deactivated_at` DATETIME NULL DEFAULT NULL COMMENT ''0084: deactivated by a superadmin: offline, and its people cannot work in it'',
        ADD COLUMN `deactivated_by_user_id` INT UNSIGNED NULL DEFAULT NULL,
        ADD COLUMN `deactivated_reason` VARCHAR(255) NULL DEFAULT NULL,
        ADD COLUMN `deactivated_was_online` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''0084: activating it puts it back online''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;
