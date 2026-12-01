-- ============================================================
-- SalesDesk — 0041: Paid distribution, step 4: pushing cars to brokers' desks
--
-- SAFE TO RE-RUN. Spec: docs/decisions/paid-distribution.md §Pushing.
--
--   car_pushes          one car pushed to one desk: pending (Elite, waiting for the broker) → active (on the desk,
--                       30 days at a time, renewed automatically) → ended; or declined / lapsed (credit released)
--   push_periods        each 30-day period paid for, with how much was bought vs promotional credit (broker
--                       earnings, step 5, are worked out from these)
--   broker_push_prices  an Elite broker's own push price (cents per car per 30 days)
--   broker_inventory.push_id  marks a desk row that is a paid placement (the broker can't remove it; it doesn't
--                       count against the broker's own desk limit)
--   leads.push_id       a lead on a pushed placement: no commission for that broker
-- ============================================================

CREATE TABLE IF NOT EXISTS car_pushes (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    car_id            INT UNSIGNED NOT NULL,
    dealer_id         INT UNSIGNED NOT NULL COMMENT 'The dealership whose car it is (a Pro desk takes 50 dealerships)',
    salesdesk_id      INT UNSIGNED NOT NULL,
    broker_user_id    INT UNSIGNED NOT NULL,
    pushed_by         INT UNSIGNED NOT NULL,
    account_id        INT UNSIGNED NOT NULL COMMENT 'credit_accounts row that pays',
    price_cents       INT UNSIGNED NOT NULL COMMENT 'Per 30 days, fixed when pushed',
    status            ENUM('pending','active','declined','lapsed','ended') NOT NULL DEFAULT 'pending',
    hold_id           INT UNSIGNED NULL DEFAULT NULL,
    inventory_id      INT UNSIGNED NULL DEFAULT NULL,
    pushed_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    responded_at      DATETIME NULL DEFAULT NULL,
    period_start      DATETIME NULL DEFAULT NULL,
    period_end        DATETIME NULL DEFAULT NULL,
    renew             TINYINT(1) NOT NULL DEFAULT 1,
    renew_stopped_by  ENUM('dealer','broker') NULL DEFAULT NULL,
    ended_at          DATETIME NULL DEFAULT NULL,
    end_reason        VARCHAR(160) NULL DEFAULT NULL,
    KEY idx_push_desk (salesdesk_id, status),
    KEY idx_push_car (car_id, status),
    KEY idx_push_due (status, period_end),
    KEY idx_push_dealer (dealer_id, status),
    KEY idx_push_pending (status, pushed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Cars pushed to brokers'' desks (0041)';

CREATE TABLE IF NOT EXISTS push_periods (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    push_id       INT UNSIGNED NOT NULL,
    broker_user_id INT UNSIGNED NOT NULL,
    period_start  DATETIME NOT NULL,
    period_end    DATETIME NOT NULL,
    price_cents   INT UNSIGNED NOT NULL,
    paid_cents    INT UNSIGNED NOT NULL DEFAULT 0,
    promo_cents   INT UNSIGNED NOT NULL DEFAULT 0,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_period_push (push_id),
    KEY idx_period_broker (broker_user_id, created_at),
    CONSTRAINT fk_period_push FOREIGN KEY (push_id) REFERENCES car_pushes (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Paid 30-day push periods (0041)';

CREATE TABLE IF NOT EXISTS broker_push_prices (
    user_id      INT UNSIGNED NOT NULL PRIMARY KEY,
    price_cents  INT UNSIGNED NOT NULL,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_push_price_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Elite brokers'' push prices (0041)';

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'broker_inventory' AND COLUMN_NAME = 'push_id') = 0,
    'ALTER TABLE `broker_inventory` ADD COLUMN `push_id` INT UNSIGNED NULL DEFAULT NULL COMMENT ''Paid placement (0041)'', ADD KEY `idx_bi_push` (`push_id`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'leads' AND COLUMN_NAME = 'push_id') = 0,
    'ALTER TABLE `leads` ADD COLUMN `push_id` INT UNSIGNED NULL DEFAULT NULL COMMENT ''Lead on a pushed placement: no commission (0041)''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;
