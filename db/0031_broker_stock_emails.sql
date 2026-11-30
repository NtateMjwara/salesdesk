-- ============================================================
-- SalesDesk — 0031: Weekly stock emails for brokers
--
-- SAFE TO RE-RUN. Code: includes/stock_digest.php, cron/broker-stock-weekly.php,
-- app/settings.php (Emails), auth/email-preferences.php and api/email/stock-unsubscribe.php.
--
-- One row per broker who has been considered for the Monday "new cars you can add to your
-- desk" email. Rows are created when a broker first gets the email or opens Settings → Emails.
--   opted_out          1 = the broker turned the email off (Settings, the email's link, or
--                      their mail app's unsubscribe button). Honoured on the next run.
--   unsubscribe_token  random secret in each email's unsubscribe link; works without logging in.
--   last_sent_at       when the last weekly email went out; a broker gets at most one per week,
--                      so the hourly Monday runs never send twice.
-- Before this migration the job runs but sends nothing (it can't honour opt-outs without it).
-- ============================================================

CREATE TABLE IF NOT EXISTS `broker_stock_emails` (
  `user_id`           INT UNSIGNED NOT NULL,
  `opted_out`         TINYINT(1)   NOT NULL DEFAULT 0,
  `opted_out_at`      DATETIME     NULL,
  `unsubscribe_token` CHAR(32)     NOT NULL,
  `last_sent_at`      DATETIME     NULL,
  `last_new_cars`     SMALLINT UNSIGNED NULL COMMENT 'New cars listed in the last email',
  `created_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `uq_bse_token` (`unsubscribe_token`),
  KEY `idx_bse_sent` (`opted_out`, `last_sent_at`),
  CONSTRAINT `fk_bse_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- New cars are found by when they were added; index it for the weekly look-back.
SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'cars' AND INDEX_NAME = 'idx_car_dealer_created') = 0,
  'ALTER TABLE `cars` ADD KEY `idx_car_dealer_created` (`dealer_id`, `created_at`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SELECT '0031 applied — weekly stock emails for brokers ready (runs from cron/broker-stock-weekly.php)' AS result;
