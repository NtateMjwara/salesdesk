-- ============================================================
-- SalesDesk — 0057: Brokers, dealers and sales execs line up (decided by Sfiso, 7 Dec 2026)
--
-- SAFE TO RE-RUN. Needs 0027 (CRM) and 0052 (exec seats). Spec: docs/audits/2026-12-roles-alignment.md.
-- Code: includes/lead_outcomes.php (sales, close requests, broker questions), includes/exec_lifecycle.php
-- (an exec leaving, being removed, suspended or reinstated).
--
-- Nothing changes for anyone until it's used: every new column starts empty.
--
-- 1. sales_executives.verification_status gains 'left': the exec left the dealership, or the principal removed them.
--    They are unplaced again (can apply or be invited elsewhere); the row keeps the old dealership until they move.
--    left_at records when. request_reminded_at: the principal was reminded once about a join request waiting 2 days.
-- 2. cars.exec_paused_at: the car was paused because the exec who listed it was suspended, declined, removed, left or
--    lost their seat. Reinstating the exec puts back only these cars (never a SalesDesk hold, never a car someone
--    paused on purpose).
-- 3. leads.close_request / close_requested_at / close_requested_by: a sales exec asked the dealership to close the
--    lead as sold or lost. Cleared when the lead is closed, lost or moved on.
-- 4. lead_queries: a broker asks the dealership about a lead from a fixed list of questions; the dealership answers
--    from a fixed list. No free text, so no contact details pass between them.
-- ============================================================

ALTER TABLE sales_executives
    MODIFY COLUMN verification_status ENUM('pending','verified','rejected','suspended','left') NOT NULL DEFAULT 'pending';

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_executives' AND COLUMN_NAME = 'left_at') = 0,
    'ALTER TABLE `sales_executives` ADD COLUMN `left_at` DATETIME NULL DEFAULT NULL COMMENT ''0057: left the dealership, or removed by the principal'' AFTER `seat_suspended_at`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sales_executives' AND COLUMN_NAME = 'request_reminded_at') = 0,
    'ALTER TABLE `sales_executives` ADD COLUMN `request_reminded_at` DATETIME NULL DEFAULT NULL COMMENT ''0057: the principal was reminded about this join request'' AFTER `left_at`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND COLUMN_NAME = 'exec_paused_at') = 0,
    'ALTER TABLE `cars` ADD COLUMN `exec_paused_at` DATETIME NULL DEFAULT NULL COMMENT ''0057: paused because the exec who listed it stopped working (restored only with that exec)''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'close_request') = 0,
    'ALTER TABLE `leads` ADD COLUMN `close_request` ENUM(''sold'',''lost'') NULL DEFAULT NULL COMMENT ''0057: a sales exec asked the dealership to close the lead''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'close_requested_at') = 0,
    'ALTER TABLE `leads` ADD COLUMN `close_requested_at` DATETIME NULL DEFAULT NULL AFTER `close_request`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'close_requested_by') = 0,
    'ALTER TABLE `leads` ADD COLUMN `close_requested_by` INT UNSIGNED NULL DEFAULT NULL AFTER `close_requested_at`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND INDEX_NAME = 'idx_leads_close_request') = 0,
    'ALTER TABLE `leads` ADD INDEX `idx_leads_close_request` (`dealer_id`, `close_request`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

CREATE TABLE IF NOT EXISTS lead_queries (
    id                   INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    lead_id              INT UNSIGNED NOT NULL,
    dealer_id            INT UNSIGNED NOT NULL,
    broker_user_id       INT UNSIGNED NOT NULL,
    question             VARCHAR(30)  NOT NULL COMMENT 'a key of SD_LEAD_QUESTIONS',
    answer               VARCHAR(30)  NULL DEFAULT NULL COMMENT 'a key of SD_LEAD_ANSWERS',
    asked_at             DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    answered_at          DATETIME NULL DEFAULT NULL,
    answered_by_user_id  INT UNSIGNED NULL DEFAULT NULL,
    KEY idx_lq_lead (lead_id, asked_at),
    KEY idx_lq_dealer_open (dealer_id, answered_at),
    CONSTRAINT fk_lq_lead FOREIGN KEY (lead_id) REFERENCES leads (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Brokers ask the dealership about a lead, fixed questions and answers (0057)';
