-- SalesDesk 0036 — buyer experience phase 4: car requests (30 Nov 2026).
-- A buyer states what they want (price range, car type, optional make/model/province) and their email, confirms by
-- email (double opt-in, POPIA), and gets a short digest when matching cars are listed. Safe to run more than once.

CREATE TABLE IF NOT EXISTS `car_requests` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `token`           CHAR(32)     NOT NULL COMMENT 'Secret for the confirm / manage / unsubscribe links',
  `email`           VARCHAR(190) NULL DEFAULT NULL COMMENT 'Removed when the request stops or expires',
  `status`          ENUM('pending','active','stopped','expired') NOT NULL DEFAULT 'pending',
  `make`            VARCHAR(60)  NULL DEFAULT NULL,
  `model`           VARCHAR(100) NULL DEFAULT NULL,
  `body_type`       VARCHAR(40)  NULL DEFAULT NULL,
  `condition_type`  VARCHAR(10)  NULL DEFAULT NULL,
  `price_min`       INT UNSIGNED NULL DEFAULT NULL,
  `price_max`       INT UNSIGNED NULL DEFAULT NULL,
  `province`        VARCHAR(60)  NULL DEFAULT NULL,
  `salesdesk_id`    INT UNSIGNED NULL DEFAULT NULL COMMENT 'The desk it was made on: matching cars on that desk link through it',
  `consent_at`      DATETIME     NOT NULL,
  `confirmed_at`    DATETIME     NULL DEFAULT NULL,
  `last_checked_at` DATETIME     NULL DEFAULT NULL COMMENT 'Cars listed after this are new to the request',
  `last_sent_at`    DATETIME     NULL DEFAULT NULL,
  `expires_at`      DATETIME     NULL DEFAULT NULL,
  `stopped_at`      DATETIME     NULL DEFAULT NULL,
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_car_request_token` (`token`),
  KEY `idx_car_request_status` (`status`, `expires_at`),
  KEY `idx_car_request_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Cars already sent for a request, so nobody gets the same car twice.
CREATE TABLE IF NOT EXISTS `car_request_matches` (
  `request_id` INT UNSIGNED NOT NULL,
  `car_id`     INT UNSIGNED NOT NULL,
  `sent_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`request_id`, `car_id`),
  CONSTRAINT `fk_crm_request` FOREIGN KEY (`request_id`) REFERENCES `car_requests` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Emails buyers trigger from the public site (comparison emails, request confirmations), per hashed IP address,
-- to stop the forms being used to send spam. No email addresses are kept here.
CREATE TABLE IF NOT EXISTS `buyer_email_log` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kind`       VARCHAR(20)  NOT NULL,
  `ip_hash`    CHAR(64)     NOT NULL,
  `created_at` DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_buyer_email_log` (`kind`, `ip_hash`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
