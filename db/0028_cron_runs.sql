-- ============================================================
-- SalesDesk — 0028: Scheduled job runs
--
-- SAFE TO RE-RUN. Code: includes/cron.php, app/admin/cron.php (Admin → Scheduled jobs).
--
-- Every run of a scheduled job (CRM alerts, billing, nudges, POPIA clean-up) is recorded here,
-- whether the server's cron started it or a superadmin pressed "Run now". The admin page uses it
-- to show when each job last ran, whether it worked, and what it did. Rows older than 90 days are
-- pruned by the runner. Before this migration the jobs still run; they just aren't recorded.
-- ============================================================

CREATE TABLE IF NOT EXISTS `cron_runs` (
  `id`                   INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `job`                  VARCHAR(40)  NOT NULL COMMENT 'Key in SD_CRON_JOBS (includes/cron.php)',
  `trigger_type`         ENUM('cron','manual') NOT NULL DEFAULT 'cron',
  `triggered_by_user_id` INT UNSIGNED NULL COMMENT 'Superadmin who pressed Run now',
  `started_at`           DATETIME     NOT NULL,
  `finished_at`          DATETIME     NULL,
  `status`               ENUM('running','ok','failed','skipped') NOT NULL DEFAULT 'running'
                         COMMENT 'skipped = another run of the same job was still busy',
  `output`               MEDIUMTEXT   NULL COMMENT 'Log lines; no buyer personal data is written by the jobs',
  PRIMARY KEY (`id`),
  KEY `idx_cron_job_started` (`job`, `started_at`),
  KEY `idx_cron_triggered_by` (`triggered_by_user_id`),
  CONSTRAINT `fk_cron_triggered_by` FOREIGN KEY (`triggered_by_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
