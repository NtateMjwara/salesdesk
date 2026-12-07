-- ============================================================
-- SalesDesk — 0053: New pricing, phase 3: broker tiers (Bronze / Silver / Gold)
--
-- SAFE TO RE-RUN. Needs 0051 (the tier plans). Spec: docs/decisions/pricing-model.md §Qualifying for Silver and Gold.
-- Code: includes/tiers.php, includes/desk_visits.php, api/salesdesks/visit.php.
--
-- Nothing changes for brokers when this runs. Desk visitors start being counted straight away (so every broker has
-- 90 days of numbers when the new pricing goes live); tiers are worked out nightly but only shown to superadmins until
-- go-live.
--
-- 1. desk_visitors: one row per desk per visitor (the sd_vid browser cookie). Unique desk visitors over 90 days =
--    rows seen in the last 90 days. Recorded by a script on the desk's own pages, so bots that don't run scripts and
--    the broker's own visits don't count. ip_hash (a salted hash, never the address) caps how many new visitors one
--    connection can add to a desk in a day. Rows are deleted 180 days after the visitor was last seen.
-- 2. broker_tiers: each broker's tier and how it's kept (route, follower audit, missed monthly checks, admin hold),
--    with the numbers from the last nightly run.
-- 3. platform_config desk_visit_salt: a random secret for ip_hash.
-- ============================================================

CREATE TABLE IF NOT EXISTS desk_visitors (
    salesdesk_id       INT UNSIGNED NOT NULL,
    visitor_session_id INT UNSIGNED NOT NULL COMMENT 'visitor_sessions.id (the sd_vid cookie)',
    ip_hash            CHAR(64)     NOT NULL COMMENT 'HMAC of the IP address with desk_visit_salt; never the address',
    first_seen_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_seen_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (salesdesk_id, visitor_session_id),
    KEY idx_dv_desk_seen (salesdesk_id, last_seen_at),
    KEY idx_dv_ip_day (salesdesk_id, ip_hash, first_seen_at),
    KEY idx_dv_seen (last_seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Unique visitors per desk, for broker tiers (0053)';

CREATE TABLE IF NOT EXISTS broker_tiers (
    user_id             INT UNSIGNED NOT NULL PRIMARY KEY,
    tier                ENUM('bronze','silver','gold') NOT NULL DEFAULT 'bronze',
    route               VARCHAR(12)  NULL DEFAULT NULL COMMENT 'how the tier was reached: followers | visitors | leads | admin',
    tier_since          DATETIME     NULL DEFAULT NULL,
    followers_audit_at  DATETIME     NULL DEFAULT NULL COMMENT 'reached on followers: visitors or leads must back it by then',
    followers_off       TINYINT(1)   NOT NULL DEFAULT 0 COMMENT '1 = failed a follower audit; followers no longer promote',
    missed_checks       TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'monthly checks missed in a row (demoted at 2)',
    last_monthly_check  DATE         NULL DEFAULT NULL,
    hold_until          DATE         NULL DEFAULT NULL COMMENT 'an admin holds the tier until this date (no automatic change)',
    hold_reason         VARCHAR(255) NULL DEFAULT NULL,
    held_by             INT UNSIGNED NULL DEFAULT NULL,
    followers           INT UNSIGNED NOT NULL DEFAULT 0,
    visitors_90         INT UNSIGNED NOT NULL DEFAULT 0,
    leads_90            INT UNSIGNED NOT NULL DEFAULT 0,
    computed_at         DATETIME     NULL DEFAULT NULL,
    updated_at          DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_bt_tier (tier)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Broker tier per broker (0053)';

INSERT IGNORE INTO platform_config (config_key, config_value)
VALUES ('desk_visit_salt', SHA2(CONCAT(UUID(), RAND(), NOW(6)), 256));
