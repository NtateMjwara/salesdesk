-- ============================================================
-- SalesDesk — 0083: Brokers' bank account numbers encrypted, so brokers can be paid (28 Dec 2026)
--
-- SAFE TO RE-RUN. Code: includes/bank_accounts.php. Spec: docs/decisions/broker-payouts.md.
-- Replaces 0006, which was never in the in-app list; if 0006 did run on this database, nothing changes here.
--
--   bank_accounts.account_number_encrypted   the full number, AES-256-GCM. The key is only on the server
--                                            (includes/bank-key.config.php), never in the database or in git.
--   bank_accounts.encryption_version         0 = still plain, 1 = 0006's old format, 2 = encrypted,
--                                            9 = can't be read any more (the key was lost; the broker adds it again)
--
-- This only adds the columns. The numbers are encrypted in Admin → Payouts → Turn on paying brokers, which makes the key
-- first. account_number then keeps "****" and the last 4 digits.
-- ============================================================

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bank_accounts' AND COLUMN_NAME = 'account_number_encrypted') = 0,
    'ALTER TABLE bank_accounts ADD COLUMN account_number_encrypted TEXT NULL COMMENT ''The full number, encrypted (0083)'' AFTER account_number', 'SELECT 1'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'bank_accounts' AND COLUMN_NAME = 'encryption_version') = 0,
    'ALTER TABLE bank_accounts ADD COLUMN encryption_version TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''0 plain, 1 old format, 2 encrypted, 9 unreadable (0083)'' AFTER account_number_encrypted', 'SELECT 1'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;
