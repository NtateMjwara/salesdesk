-- ============================================================
-- SalesDesk — 0039: Paid distribution, step 2: reach and reach badges
--
-- SAFE TO RE-RUN. Spec: docs/decisions/paid-distribution.md §Brokers market their reach.
--
--   broker_social_accounts  a broker's YouTube / TikTok / X / Facebook / Instagram / LinkedIn
--                           account: the link, the follower count they claim, and the count
--                           SalesDesk verified (only verified counts towards a badge).
--   broker_reach            the nightly result per broker: verified followers, car views and
--                           leads on their desk in the last 90 days, reach, and the badge
--                           (Silver / Gold / Platinum) with its one-month grace when it drops.
-- ============================================================

CREATE TABLE IF NOT EXISTS broker_social_accounts (
    id                 INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id            INT UNSIGNED NOT NULL,
    platform           ENUM('youtube','tiktok','x','facebook','instagram','linkedin') NOT NULL,
    profile_url        VARCHAR(255) NOT NULL,
    followers_claimed  INT UNSIGNED NOT NULL DEFAULT 0,
    followers_verified INT UNSIGNED NULL DEFAULT NULL COMMENT 'Last count SalesDesk checked; NULL = never verified or rejected',
    status             ENUM('pending','verified','rejected') NOT NULL DEFAULT 'pending'
                       COMMENT 'pending = waiting for a check (new, changed, or due for its 90-day check)',
    review_note        VARCHAR(255) NULL DEFAULT NULL,
    submitted_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    verified_at        DATETIME NULL DEFAULT NULL,
    reviewed_by        INT UNSIGNED NULL DEFAULT NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_bsa_user_platform (user_id, platform),
    KEY idx_bsa_status (status, submitted_at),
    CONSTRAINT fk_bsa_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Brokers'' social accounts for reach badges (0039)';

CREATE TABLE IF NOT EXISTS broker_reach (
    user_id            INT UNSIGNED NOT NULL PRIMARY KEY,
    verified_followers INT UNSIGNED NOT NULL DEFAULT 0,
    car_views_90       INT UNSIGNED NOT NULL DEFAULT 0,
    leads_90           INT UNSIGNED NOT NULL DEFAULT 0,
    reach              INT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'verified_followers + car_views_90',
    level              ENUM('none','silver','gold','platinum') NOT NULL DEFAULT 'none',
    level_since        DATETIME NULL DEFAULT NULL,
    grace_until        DATETIME NULL DEFAULT NULL COMMENT 'Numbers fell below the level: it is kept until then',
    computed_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_reach_level (level, reach),
    CONSTRAINT fk_reach_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Nightly reach and badge per broker (0039)';
