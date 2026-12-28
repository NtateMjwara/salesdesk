-- ============================================================
-- SalesDesk — 0078: Visits to SalesDesk as a whole (admin analytics, 28 Dec 2026)
--
-- SAFE TO RE-RUN. Code: includes/analytics.php. Spec: docs/decisions/analytics.md, "Admin".
--
-- 1. analytics_visits.scope gains 'site': people on any public page, once a day each, and where they came from. Totals only.
-- 2. platform_config.analytics_site_since: the day counting them started (kept when run again).
-- Desk, dealership and exec visits (0074) are not touched.
-- ============================================================

ALTER TABLE `analytics_visits`
    MODIFY COLUMN `scope` ENUM('desk','dealer','exec','site') NOT NULL;

INSERT IGNORE INTO `platform_config` (`config_key`, `config_value`) VALUES
  ('analytics_site_since', DATE_FORMAT(NOW(), '%Y-%m-%d'));
