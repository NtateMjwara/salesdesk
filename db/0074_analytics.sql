-- ============================================================
-- SalesDesk — 0074: analytics (traffic and clicks per car, desk, dealership and sales exec)
--
-- SAFE TO RE-RUN. Code: includes/analytics.php, includes/analytics_ui.php, api/cars/activity.php,
-- api/salesdesks/visit.php, assets/js/car-activity.js. Decision: docs/decisions/analytics.md (Sfiso, 27 Dec 2026).
--
--   analytics_daily    per day, car and desk: how many people were shown the car, opened it and tapped each button.
--                      desk_id 0 = straight on SalesDesk (no broker). dealer_id and exec_id are the car's on that day.
--   analytics_visits   per day, visits to a desk, a dealership's cars or an exec's cars, by where people came from.
--   analytics_seen     what a browser was already counted for today, so a person counts once a day. A scrambled code,
--                      never an IP address or a cookie; rows older than yesterday are deleted every night.
--
-- The first two are totals only (no personal data) and are kept. No foreign keys: a total outlives a car taken off a
-- desk, which is the point (car_views lost the link to the desk).
-- platform_config.analytics_since: when counting started (shown on the pages).
-- ============================================================

CREATE TABLE IF NOT EXISTS `analytics_daily` (
  `day`        DATE NOT NULL,
  `car_id`     INT UNSIGNED NOT NULL,
  `desk_id`    INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'salesdesks.id; 0 = straight on SalesDesk',
  `dealer_id`  INT UNSIGNED NOT NULL,
  `exec_id`    INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'sales_executives.id of who listed the car; 0 = nobody',
  `shown`      INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'people who saw the car in a list',
  `views`      INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'people who opened the car',
  `whatsapp`   INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'tapped WhatsApp',
  `enquire`    INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'tapped Enquire / Send enquiry',
  `shares`     INT UNSIGNED NOT NULL DEFAULT 0,
  `saves`      INT UNSIGNED NOT NULL DEFAULT 0,
  `photos`     INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'opened the photos',
  PRIMARY KEY (`day`, `car_id`, `desk_id`),
  KEY `idx_an_dealer` (`dealer_id`, `day`),
  KEY `idx_an_desk`   (`desk_id`, `day`),
  KEY `idx_an_exec`   (`exec_id`, `day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='0074: traffic per day, car and desk (totals only)';

CREATE TABLE IF NOT EXISTS `analytics_visits` (
  `scope`      ENUM('desk','dealer','exec') NOT NULL,
  `scope_id`   INT UNSIGNED NOT NULL,
  `dealer_id`  INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'exec rows: the dealership they were at',
  `day`        DATE NOT NULL,
  `source`     VARCHAR(12) NOT NULL DEFAULT 'direct',
  `visits`     INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`scope`, `scope_id`, `dealer_id`, `day`, `source`),
  KEY `idx_av_day` (`scope`, `day`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='0074: visits per day and where they came from (totals only)';

CREATE TABLE IF NOT EXISTS `analytics_seen` (
  `day`     DATE NOT NULL,
  `who`     BINARY(16) NOT NULL COMMENT 'scrambled, changes every day',
  `kind`    TINYINT UNSIGNED NOT NULL,
  `a`       INT UNSIGNED NOT NULL DEFAULT 0,
  `b`       INT UNSIGNED NOT NULL DEFAULT 0,
  `source`  VARCHAR(12) NULL DEFAULT NULL,
  PRIMARY KEY (`day`, `who`, `kind`, `a`, `b`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='0074: counted once a day; deleted after a day';

INSERT IGNORE INTO `platform_config` (`config_key`, `config_value`) VALUES
  ('analytics_since', DATE_FORMAT(NOW(), '%Y-%m-%d')),
  ('analytics_salt', SHA2(CONCAT(UUID(), RAND(), NOW(6)), 256));
