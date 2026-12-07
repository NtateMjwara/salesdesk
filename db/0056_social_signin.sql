-- ============================================================
-- SalesDesk — 0056: New pricing, phase 9: brokers sign in to their social accounts
--
-- SAFE TO RE-RUN. Spec: docs/decisions/pricing-model.md §"Phase 9 as built". Code: includes/social_signin.php.
--
-- A broker can sign in to YouTube, TikTok, X, Facebook (a Page) or Instagram (a professional account) from Your tier,
-- and SalesDesk reads the follower count from the platform itself: no admin check needed. Admin checks in
-- Admin → Reach checks stay for LinkedIn and for anyone who'd rather add a link.
-- Nothing is kept from the sign-in except the account's id, handle and follower count: no passwords, no tokens.
--
-- 1. broker_social_accounts.verify_method: 'admin' (checked by SalesDesk, as before) or 'signin'.
-- 2. broker_social_accounts.platform_user_id / platform_handle: the platform's own id and @handle for a signed-in
--    account. One account can count for one broker only (unique per platform).
-- 3. broker_social_accounts.signed_in_at: when the broker last signed in (the follower count is from then).
-- ============================================================

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'broker_social_accounts' AND COLUMN_NAME = 'verify_method') = 0,
    'ALTER TABLE `broker_social_accounts` ADD COLUMN `verify_method` ENUM(''admin'',''signin'') NOT NULL DEFAULT ''admin'' COMMENT ''0056: how the follower count was verified'' AFTER `status`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'broker_social_accounts' AND COLUMN_NAME = 'platform_user_id') = 0,
    'ALTER TABLE `broker_social_accounts` ADD COLUMN `platform_user_id` VARCHAR(128) NULL DEFAULT NULL COMMENT ''0056: the platform''''s own account id (signed in)'' AFTER `verify_method`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'broker_social_accounts' AND COLUMN_NAME = 'platform_handle') = 0,
    'ALTER TABLE `broker_social_accounts` ADD COLUMN `platform_handle` VARCHAR(128) NULL DEFAULT NULL COMMENT ''0056: @handle or name shown for a signed-in account'' AFTER `platform_user_id`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'broker_social_accounts' AND COLUMN_NAME = 'signed_in_at') = 0,
    'ALTER TABLE `broker_social_accounts` ADD COLUMN `signed_in_at` DATETIME NULL DEFAULT NULL COMMENT ''0056: last sign-in (the count is from then)'' AFTER `platform_handle`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'broker_social_accounts' AND INDEX_NAME = 'uq_bsa_platform_account') = 0,
    'ALTER TABLE `broker_social_accounts` ADD UNIQUE KEY `uq_bsa_platform_account` (`platform`, `platform_user_id`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;
