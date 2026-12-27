-- ============================================================
-- SalesDesk — 0075: Suspending and bringing back a dealership (safety release, 27 Dec 2026)
--
-- SAFE TO RE-RUN. Code: includes/dealer_offline.php. Spec: docs/decisions/superadmin.md, "Suspensions".
--
-- 1. cars.kept_paused_at: the car was already paused when its dealership was suspended or taken offline. It stays paused
--    when the dealership comes back (until now every paused car came back, SalesDesk holds included).
-- 2. dealers.suspended_at: suspending the principal took the dealership offline too (is_active = 0), so nothing its team
--    or an importer does can put a car in front of buyers. Reinstating brings it back online.
-- 3. Dealerships already suspended today go offline now. Which of their cars were paused before isn't known, so when
--    they come back every car does, except SalesDesk holds and cars of an exec who no longer works there.
-- ============================================================

SET @sd_first_run = (SELECT COUNT(*) = 0 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'kept_paused_at');

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'kept_paused_at') = 0,
    'ALTER TABLE `cars` ADD COLUMN `kept_paused_at` DATETIME NULL DEFAULT NULL COMMENT ''0075: already paused when the dealership went offline: stays paused when it comes back''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'dealers' AND COLUMN_NAME = 'suspended_at') = 0,
    'ALTER TABLE `dealers` ADD COLUMN `suspended_at` DATETIME NULL DEFAULT NULL COMMENT ''0075: taken offline by suspending its principal''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

UPDATE dealers d JOIN users u ON u.id = d.user_id
SET d.is_active = 0, d.suspended_at = NOW()
WHERE u.status = 'suspended' AND d.is_active = 1;

-- First run only: cars of dealerships that are off now, listed by an exec who isn't working there, stay off without them.
UPDATE cars c
JOIN dealers d ON d.id = c.dealer_id AND d.is_active = 0
LEFT JOIN sales_executives se ON se.id = c.uploaded_by_exec_id AND se.dealer_id = c.dealer_id AND se.verification_status = 'verified'
SET c.exec_paused_at = NOW()
WHERE @sd_first_run = 1 AND c.status = 'paused' AND c.exec_paused_at IS NULL AND c.uploaded_by_exec_id IS NOT NULL AND se.id IS NULL;
