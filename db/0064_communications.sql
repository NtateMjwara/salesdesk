-- ============================================================
-- SalesDesk — 0064: Communications, part 1 (broker invites)
--
-- SAFE TO RE-RUN. Code: includes/comms.php, app/admin/comms.php (Admin → Communications),
-- app/admin/comms-preview.php, auth/invite.php (the invite link), auth/invite-optout.php and
-- api/email/invite-unsubscribe.php (opting out). Decision: docs/decisions/communications.md (Sfiso, 12 Dec 2026).
--
-- users.comms_access: an admin a superadmin has allowed to use Communications. Superadmins always can.
--
-- comms_invites: one row per email address ever invited to join as a broker. POPIA s69 allows one approach to ask
-- for consent, so an address is invited once and never again (no reminders). At most 10 invites are sent a day,
-- across all admins. The link's token is stored only as a hash.
--
-- comms_suppressions: people who asked not to be contacted. Only a hash of the address is kept, so the list holds
-- no personal information, and an address on it is never invited, whoever adds it later.
-- ============================================================

-- ── 1. users.comms_access ──────────────────────────────────
SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'comms_access') = 0, 'ALTER TABLE `users` ADD COLUMN `comms_access` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''0064: 1 = this admin may use Communications (superadmins always can)''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

-- ── 2. Invites ─────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS `comms_invites` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email`           VARCHAR(190) NOT NULL COMMENT 'Lower case',
  `email_hash`      CHAR(64)     NOT NULL COMMENT 'sha256 of the lower-case address (matches comms_suppressions)',
  `name`            VARCHAR(120) NOT NULL,
  `source`          VARCHAR(200) NOT NULL COMMENT 'Where the address came from; the email tells them (POPIA s18)',
  `token_hash`      CHAR(64)     NULL COMMENT 'sha256 of the link token; the token itself is only in the email',
  `status`          ENUM('sent','failed') NOT NULL,
  `error`           VARCHAR(255) NULL,
  `sent_by`         INT UNSIGNED NOT NULL COMMENT 'users.id of the admin',
  `sent_at`         DATETIME     NULL,
  `opened_at`       DATETIME     NULL COMMENT 'First time the link in the email was followed',
  `unsubscribed_at` DATETIME     NULL,
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_comms_invites_email_hash` (`email_hash`),
  UNIQUE KEY `uq_comms_invites_token` (`token_hash`),
  KEY `idx_comms_invites_sent` (`status`, `sent_at`),
  KEY `idx_comms_invites_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── 3. Do not contact ──────────────────────────────────────
CREATE TABLE IF NOT EXISTS `comms_suppressions` (
  `email_hash` CHAR(64)    NOT NULL COMMENT 'sha256 of the lower-case address',
  `reason`     ENUM('unsubscribed','manual') NOT NULL DEFAULT 'unsubscribed',
  `created_at` DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`email_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SELECT '0064 applied — Communications (broker invites)' AS result;
