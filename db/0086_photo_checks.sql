-- ============================================================
-- SalesDesk — 0086: photo links that keep working
--
-- SAFE TO RE-RUN. Code: includes/photo_links.php, cron/photo-links-hourly.php ("photo_links" in includes/cron.php).
-- Decision: docs/decisions/photo-links.md (31 Dec 2026).
--
-- One row per stock source (cars.source_platform): how its latest photo check went and where the next one carries on.
-- Renewing photo links works without this table; checking them and telling superadmins needs it.
-- ============================================================

CREATE TABLE IF NOT EXISTS `photo_checks` (
  `source`       VARCHAR(40)  NOT NULL COMMENT 'cars.source_platform',
  `last_car_id`  INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'The last car checked; the next check carries on after it',
  `checked_at`   DATETIME     NOT NULL,
  `checked`      SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Cars whose main photo gave a clear answer',
  `broken`       SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Of those, still not opening after the repair',
  `unknown`      SMALLINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'No answer from the photo server (never counted as broken)',
  `renewed`      INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Listed cars whose photo links were renewed in that run',
  `broken_since` DATETIME     NULL COMMENT 'Many photos broken since; NULL = fine',
  `alerted_at`   DATETIME     NULL COMMENT 'Superadmins last told (at most once a day)',
  PRIMARY KEY (`source`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='0086: the hourly photo check, per stock source';
