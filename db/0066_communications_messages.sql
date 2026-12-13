-- ============================================================
-- SalesDesk — 0066: Communications, part 3 (messages)
--
-- SAFE TO RE-RUN. Needs 0064 and 0065. Code: includes/messages.php, app/messages.php, app/messages-view.php,
-- app/admin/comms-messages.php, app/admin/comms-messages-view.php, app/admin/comms-messages-new.php.
-- Decision: docs/decisions/communications.md (Sfiso, 12–13 Dec 2026).
--
-- Two-way messages between one person (a broker, a dealer principal or a sales exec) and the SalesDesk team.
-- Either side can start a conversation. On the SalesDesk side it is one shared inbox: every admin who has
-- Communications and can see that person (superadmins: everyone; other admins: their own portfolio) sees the
-- conversation and can reply. Replies happen in the portal, not by email.
--
--   comms_threads   one conversation (a subject) with one person
--   comms_messages  the messages in it
-- ============================================================

CREATE TABLE IF NOT EXISTS `comms_threads` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`         INT UNSIGNED NOT NULL COMMENT 'The person (broker, dealer principal or sales exec)',
  `subject`         VARCHAR(150) NOT NULL,
  `status`          ENUM('open','closed') NOT NULL DEFAULT 'open' COMMENT 'Closed by the team; a new message from the person opens it again',
  `started_by`      ENUM('team','user') NOT NULL,
  `created_by`      INT UNSIGNED NOT NULL COMMENT 'The admin or the person who started it',
  `last_message_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_from`       ENUM('team','user') NOT NULL COMMENT 'Who wrote last: user = it needs a reply',
  `user_read_at`    DATETIME     NULL COMMENT 'The person last opened it',
  `team_read_at`    DATETIME     NULL COMMENT 'Someone on the team last opened it (shared inbox)',
  `user_emailed_at` DATETIME     NULL COMMENT 'Last "new message" email to the person (one until they read it)',
  `team_emailed_at` DATETIME     NULL COMMENT 'Last "new message" email to the team mailbox (one until someone reads it)',
  `closed_at`       DATETIME     NULL,
  `closed_by`       INT UNSIGNED NULL,
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_comms_threads_user` (`user_id`, `last_message_at`),
  KEY `idx_comms_threads_inbox` (`status`, `last_from`, `last_message_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `comms_messages` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `thread_id`  INT UNSIGNED NOT NULL,
  `sender_id`  INT UNSIGNED NOT NULL COMMENT 'The admin (from_team = 1) or the person',
  `from_team`  TINYINT(1)   NOT NULL DEFAULT 0,
  `body`       TEXT         NOT NULL COMMENT 'Plain text',
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_comms_messages_thread` (`thread_id`, `id`),
  KEY `idx_comms_messages_sender` (`sender_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
