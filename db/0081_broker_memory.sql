-- ============================================================
-- SalesDesk — 0081: The broker who brought the buyer (decided by Sfiso, 28 Dec 2026)
--
-- SAFE TO RE-RUN. Code: includes/broker_memory.php. Spec: docs/decisions/broker-memory.md.
--
--   visitor_brokers   one row per browser: the broker who brought this person to SalesDesk (their link or their desk).
--                     Holds against other brokers for 30 days after the last arrival through that broker, and against
--                     SalesDesk itself for 90 days.
--   broker_arrivals   every arrival through a broker, and what it changed. The proof behind a lead, and the clue
--                     (connection and kind of device) for asking a buyer "did this desk send you here?". 90 days.
--   lead_credits      how each lead was credited, written once with the lead. No personal information.
-- IP addresses are kept only as a keyed hash, never the address.
-- ============================================================

CREATE TABLE IF NOT EXISTS visitor_brokers (
    visitor_session_id INT UNSIGNED NOT NULL PRIMARY KEY COMMENT 'visitor_sessions.id (the sd_vid cookie)',
    broker_id          INT UNSIGNED NOT NULL COMMENT 'users.id',
    salesdesk_id       INT UNSIGNED NOT NULL,
    entry              VARCHAR(8)   NOT NULL COMMENT 'link | desk | asked (the buyer said so)',
    source             VARCHAR(12)  NOT NULL DEFAULT 'direct' COMMENT 'whatsapp, facebook, ... (SD_AN_SOURCES)',
    car_id             INT UNSIGNED NULL DEFAULT NULL COMMENT 'The car whose link brought them',
    first_at           DATETIME     NOT NULL,
    last_at            DATETIME     NOT NULL COMMENT 'Latest arrival through this broker',
    KEY idx_vb_broker (broker_id, last_at),
    KEY idx_vb_last (last_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='The broker who brought this browser to SalesDesk (0081)';

CREATE TABLE IF NOT EXISTS broker_arrivals (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    visitor_session_id INT UNSIGNED NOT NULL,
    broker_id          INT UNSIGNED NOT NULL,
    salesdesk_id       INT UNSIGNED NOT NULL,
    entry              VARCHAR(8)   NOT NULL COMMENT 'link | desk | asked',
    source             VARCHAR(12)  NOT NULL DEFAULT 'direct',
    car_id             INT UNSIGNED NULL DEFAULT NULL,
    outcome            VARCHAR(8)   NOT NULL COMMENT 'first | again | kept (another broker keeps them) | moved | no (the buyer said no)',
    ip_hash            CHAR(64)     NOT NULL COMMENT 'Keyed hash of the IP address; never the address',
    device             VARCHAR(8)   NOT NULL DEFAULT 'other',
    created_at         DATETIME     NOT NULL,
    KEY idx_ba_visitor (visitor_session_id, created_at),
    KEY idx_ba_clue (ip_hash, device, created_at),
    KEY idx_ba_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Arrivals through a broker, kept 90 days (0081)';

CREATE TABLE IF NOT EXISTS lead_credits (
    lead_id           INT UNSIGNED NOT NULL PRIMARY KEY,
    basis             VARCHAR(8)   NOT NULL COMMENT 'client | memory | asked | page | paid | none (SalesDesk)',
    broker_id         INT UNSIGNED NULL DEFAULT NULL COMMENT 'Who got the lead',
    salesdesk_id      INT UNSIGNED NULL DEFAULT NULL,
    used_salesdesk_id INT UNSIGNED NULL DEFAULT NULL COMMENT 'The desk the buyer enquired on; empty = SalesDesk itself',
    entry             VARCHAR(8)   NULL DEFAULT NULL,
    source            VARCHAR(12)  NULL DEFAULT NULL,
    first_at          DATETIME     NULL DEFAULT NULL COMMENT 'When the broker first brought them',
    last_at           DATETIME     NULL DEFAULT NULL,
    trail             TEXT         NULL DEFAULT NULL COMMENT 'JSON: the arrivals before this enquiry',
    created_at        DATETIME     NOT NULL,
    KEY idx_lc_created (created_at),
    KEY idx_lc_broker (broker_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='How each lead was credited (0081)';
