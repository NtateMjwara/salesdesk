-- ============================================================
-- SalesDesk — 0065: Communications, part 2 (announcements) and the part 1 follow-ups
--
-- SAFE TO RE-RUN. Needs 0064. Code: includes/comms.php (invites, the editable email, the 7-day clean-up),
-- includes/announcements.php, app/admin/comms*.php, app/announcements.php, auth/announcement-emails.php,
-- api/email/announcement-unsubscribe.php, cron/comms-hourly.php. Decision: docs/decisions/communications.md
-- (Sfiso, 13 Dec 2026).
--
-- Part 1 follow-ups:
--   - comms_templates: the invite email's wording and the signature, edited by superadmins.
--   - Invites are kept 7 days: after that the name, address, where it came from and any error are cleared
--     (details_removed_at). The row keeps only the address's hash, so the one-invite-per-address rule and the
--     opt-out link still work. joined_user_id records who joined, so "Joined" survives the clean-up.
--
-- Part 2, announcements: a banner in the portal for the roles chosen, a notification, and optionally an email.
--   comms_announcements           one row per announcement (published_at set when it goes out)
--   comms_announcement_dismissals who closed the banner
--   comms_email_queue             announcement emails waiting to be sent by the hourly job, a few at a time
--   comms_email_prefs             a user's "no announcement emails" choice and the token in their unsubscribe link
-- ============================================================

-- ── 1. Invites: details can be cleared, joins are recorded ─
ALTER TABLE `comms_invites` MODIFY `email`  VARCHAR(190) NULL COMMENT 'Lower case; cleared after 7 days';
ALTER TABLE `comms_invites` MODIFY `name`   VARCHAR(120) NULL COMMENT 'Cleared after 7 days';
ALTER TABLE `comms_invites` MODIFY `source` VARCHAR(200) NULL COMMENT 'Where the address came from; cleared after 7 days';

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comms_invites' AND COLUMN_NAME = 'joined_user_id') = 0, 'ALTER TABLE `comms_invites` ADD COLUMN `joined_user_id` INT UNSIGNED NULL COMMENT ''0065: the account they made'' AFTER `unsubscribed_at`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'comms_invites' AND COLUMN_NAME = 'details_removed_at') = 0, 'ALTER TABLE `comms_invites` ADD COLUMN `details_removed_at` DATETIME NULL COMMENT ''0065: name, address and source cleared (7 days)'' AFTER `joined_user_id`', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

-- ── 2. Editable wording ─────────────────────────────────────
CREATE TABLE IF NOT EXISTS `comms_templates` (
  `tkey`       VARCHAR(40)  NOT NULL COMMENT 'broker_invite | signature',
  `fields`     LONGTEXT     NOT NULL COMMENT 'JSON: the wording; anything missing uses the built-in text',
  `updated_by` INT UNSIGNED NULL,
  `updated_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`tkey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 3. Announcements ────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `comms_announcements` (
  `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title`          VARCHAR(120) NOT NULL,
  `body`           TEXT         NOT NULL COMMENT 'Plain text; blank lines start paragraphs',
  `link_label`     VARCHAR(40)  NULL,
  `link_url`       VARCHAR(300) NULL COMMENT 'A SalesDesk path (/app/…) or an https:// address',
  `tone`           ENUM('info','important') NOT NULL DEFAULT 'info',
  `to_brokers`     TINYINT(1)   NOT NULL DEFAULT 0,
  `to_dealers`     TINYINT(1)   NOT NULL DEFAULT 0 COMMENT 'Dealer principals (role dealer)',
  `to_execs`       TINYINT(1)   NOT NULL DEFAULT 0,
  `send_email`     TINYINT(1)   NOT NULL DEFAULT 0,
  `starts_at`      DATETIME     NOT NULL COMMENT 'When it goes out (the hourly job publishes scheduled ones)',
  `ends_at`        DATETIME     NULL COMMENT 'The banner shows until then (NULL = until people close it)',
  `published_at`   DATETIME     NULL COMMENT 'Notifications made and emails queued',
  `recipients`     INT UNSIGNED NOT NULL DEFAULT 0,
  `withdrawn_at`   DATETIME     NULL COMMENT 'Cancelled before it went out, or ended early',
  `withdrawn_by`   INT UNSIGNED NULL,
  `created_by`     INT UNSIGNED NOT NULL,
  `created_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_comms_ann_due` (`published_at`, `withdrawn_at`, `starts_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `comms_announcement_dismissals` (
  `announcement_id` INT UNSIGNED NOT NULL,
  `user_id`         INT UNSIGNED NOT NULL,
  `dismissed_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`announcement_id`, `user_id`),
  KEY `idx_comms_dismiss_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `comms_email_queue` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `announcement_id` INT UNSIGNED NOT NULL,
  `user_id`         INT UNSIGNED NOT NULL,
  `status`          ENUM('queued','sent','failed','skipped') NOT NULL DEFAULT 'queued',
  `error`           VARCHAR(255) NULL,
  `sent_at`         DATETIME     NULL,
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_comms_queue` (`announcement_id`, `user_id`),
  KEY `idx_comms_queue_status` (`status`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `comms_email_prefs` (
  `user_id`           INT UNSIGNED NOT NULL,
  `announcements_off` TINYINT(1)   NOT NULL DEFAULT 0,
  `token`             CHAR(48)     NOT NULL COMMENT 'In the unsubscribe link of announcement emails',
  `updated_at`        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`user_id`),
  UNIQUE KEY `uq_comms_prefs_token` (`token`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SELECT '0065 applied — Communications part 2 (announcements, editable invite email, 7-day invite clean-up)' AS result;
