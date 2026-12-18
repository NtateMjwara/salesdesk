-- ============================================================
-- SalesDesk — 0068: the contact page's message form (/contact)
--
-- SAFE TO RE-RUN. Code: includes/contact.php, contact.php, app/admin/comms-contact.php,
-- app/admin/comms-contact-view.php. Decision: docs/decisions/contact-page.md (Sfiso, 18 Dec 2026).
--
-- One row per message sent from the contact page's form. Senders have no account (buyers, prospective brokers and
-- dealerships, anyone), so the team replies by email; the row records who handled it. Shown in Admin →
-- Communications → Contact form. Every message is deleted 12 months after it was sent (the hourly Communications
-- job). ip_hash is the sender's IP address in scrambled form, used only to limit how many messages one connection can
-- send in an hour.
-- ============================================================

CREATE TABLE IF NOT EXISTS `contact_messages` (
  `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `role`         ENUM('buyer','broker','dealer','other') NOT NULL COMMENT 'What the sender picked under "I am"',
  `subject`      VARCHAR(100) NOT NULL COMMENT 'One of the subjects offered for that role',
  `name`         VARCHAR(100) NOT NULL,
  `email`        VARCHAR(190) NOT NULL,
  `phone`        VARCHAR(30)  NULL,
  `visit_when`   VARCHAR(100) NULL COMMENT 'Preferred day and time, for "Book an office visit"',
  `body`         TEXT         NOT NULL COMMENT 'Plain text',
  `user_id`      INT UNSIGNED NULL COMMENT 'Set when the sender was signed in',
  `status`       ENUM('new','replied','closed') NOT NULL DEFAULT 'new',
  `team_note`    VARCHAR(1000) NULL COMMENT 'What the team did (written when marking it replied or closed)',
  `read_at`      DATETIME     NULL COMMENT 'First opened by someone on the team',
  `read_by`      INT UNSIGNED NULL,
  `handled_at`   DATETIME     NULL COMMENT 'Marked replied or closed',
  `handled_by`   INT UNSIGNED NULL,
  `ip_hash`      CHAR(64)     NOT NULL,
  `created_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_contact_inbox` (`status`, `created_at`),
  KEY `idx_contact_ip` (`ip_hash`, `created_at`),
  KEY `idx_contact_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
