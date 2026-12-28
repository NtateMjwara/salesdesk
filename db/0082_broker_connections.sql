-- ============================================================
-- SalesDesk — 0082: Buyers matched to their broker by connection (decided by Sfiso, 28 Dec 2026)
--
-- SAFE TO RE-RUN. Code: includes/broker_memory.php. Spec: docs/decisions/broker-memory.md.
--
--   visitor_connections   the internet connections each browser was seen on lately, so a buyer who clicked a broker's link
--                         in one browser and carries on in another (an app's own browser, then Safari; a phone, then a
--                         laptop at home) stays with that broker without being asked. Deleted after a week unused
--                         (weekly job). IP addresses are kept only as a keyed hash, never the address.
-- ============================================================

CREATE TABLE IF NOT EXISTS visitor_connections (
    visitor_session_id INT UNSIGNED NOT NULL COMMENT 'visitor_sessions.id (the sd_vid cookie)',
    ip_hash            CHAR(64)     NOT NULL COMMENT 'Keyed hash of the IP address (IPv6: its first half, the connection)',
    device             VARCHAR(8)   NOT NULL DEFAULT 'other',
    last_at            DATETIME     NOT NULL,
    PRIMARY KEY (visitor_session_id, ip_hash),
    KEY idx_vcn_ip (ip_hash, last_at),
    KEY idx_vcn_last (last_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Connections each browser was seen on lately (0082)';
