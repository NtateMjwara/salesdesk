-- ============================================================
-- SalesDesk — 0043: Payments move to Stitch (replacing PayFast)
--
-- SAFE TO RE-RUN. Spec: docs/decisions/payments-stitch.md.
--
--   stitch_tokens      cached client tokens (one per job: payments, payouts, webhooks, subscriptions; ~1 hour)
--   stitch_payments    each Pay by Bank / card payment started from SalesDesk (push credit top-up, Enterprise invoice,
--                      commission invoice), and what happened to it
--   stitch_events      every Stitch webhook (Svix message id = idempotency) and what SalesDesk did with it
--   stitch_plans       our plan + price → Stitch subscription plan id (a price change makes a new Stitch plan)
--   stitch_webhooks    webhook subscriptions added from Admin → Stitch, with their signing secret
--   billing_checkouts  + provider / provider_ref / redirect_url: a monthly-plan sign-up on Stitch (collection id)
--   payouts, push_payouts  + provider (manual | stitch), provider_ref (disbursement id), provider_status, provider_by
--   push_payouts.status    + 'processing' (sent to Stitch, waiting for the bank)
--   commissions        + dealer_paid_at / dealer_paid_reference / dealer_paid_via: the dealer paid the commission invoice
-- ============================================================

CREATE TABLE IF NOT EXISTS stitch_tokens (
    scope_key     CHAR(64) NOT NULL PRIMARY KEY,
    access_token  TEXT NOT NULL,
    expires_at    DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Stitch client tokens, cached (0043)';

CREATE TABLE IF NOT EXISTS stitch_payments (
    id                  INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    external_reference  CHAR(36) NOT NULL COMMENT 'Ours, sent to Stitch as externalReference',
    stitch_id           VARCHAR(120) NULL DEFAULT NULL COMMENT 'Stitch payment request id',
    purpose             ENUM('topup','invoice','commission') NOT NULL,
    purpose_id          INT UNSIGNED NOT NULL COMMENT 'credit_topups / business_invoices / commissions id',
    amount_cents        INT UNSIGNED NOT NULL,
    status              ENUM('started','pending','complete','cancelled','expired','failed') NOT NULL DEFAULT 'started',
    url                 TEXT NULL,
    user_id             INT UNSIGNED NULL DEFAULT NULL COMMENT 'Who pressed Pay',
    payer_bank          VARCHAR(60) NULL DEFAULT NULL,
    error               VARCHAR(255) NULL DEFAULT NULL,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at        DATETIME NULL DEFAULT NULL,
    applied_at          DATETIME NULL DEFAULT NULL COMMENT 'When the money was credited to the invoice / top-up',
    UNIQUE KEY uq_stitch_pay_ref (external_reference),
    KEY idx_stitch_pay_id (stitch_id),
    KEY idx_stitch_pay_purpose (purpose, purpose_id),
    KEY idx_stitch_pay_status (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Online payments through Stitch (0043)';

CREATE TABLE IF NOT EXISTS stitch_events (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    svix_id       VARCHAR(80) NULL DEFAULT NULL,
    event_type    VARCHAR(60) NOT NULL DEFAULT '',
    resource_id   VARCHAR(120) NOT NULL DEFAULT '',
    outcome       VARCHAR(160) NULL DEFAULT NULL,
    payload       MEDIUMTEXT NULL,
    received_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    processed_at  DATETIME NULL DEFAULT NULL,
    UNIQUE KEY uq_stitch_event_svix (svix_id),
    KEY idx_stitch_event_resource (resource_id),
    KEY idx_stitch_event_received (received_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Stitch webhooks and what was done with them (0043)';

CREATE TABLE IF NOT EXISTS stitch_plans (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    plan_id         INT UNSIGNED NOT NULL,
    amount_cents    INT UNSIGNED NOT NULL,
    stitch_plan_id  VARCHAR(120) NOT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_stitch_plan (plan_id, amount_cents)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='SalesDesk plan + price → Stitch subscription plan (0043)';

CREATE TABLE IF NOT EXISTS stitch_webhooks (
    id                 INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    stitch_webhook_id  VARCHAR(120) NOT NULL DEFAULT '',
    url                VARCHAR(255) NOT NULL,
    filter_types       VARCHAR(255) NOT NULL DEFAULT '',
    secret             VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Svix signing secret (whsec_…)',
    active             TINYINT(1) NOT NULL DEFAULT 1,
    created_by         INT UNSIGNED NULL DEFAULT NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Stitch webhook subscriptions (0043)';

-- billing_checkouts: which provider, Stitch's collection id, where the customer approves it
SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'billing_checkouts' AND COLUMN_NAME = 'provider') = 0,
    'ALTER TABLE `billing_checkouts` ADD COLUMN `provider` VARCHAR(20) NOT NULL DEFAULT ''payfast'' COMMENT ''payfast | stitch (0043)'' AFTER `user_id`, ADD COLUMN `provider_ref` VARCHAR(120) NULL DEFAULT NULL COMMENT ''Stitch subscription collection id (0043)'' AFTER `provider`, ADD COLUMN `redirect_url` TEXT NULL COMMENT ''Where the customer approves the debit (0043)'' AFTER `provider_ref`, ADD KEY `idx_checkout_provider_ref` (`provider_ref`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

-- payouts (commission): sent by Stitch?
SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'payouts' AND COLUMN_NAME = 'provider') = 0,
    'ALTER TABLE `payouts` ADD COLUMN `provider` VARCHAR(20) NOT NULL DEFAULT ''manual'' COMMENT ''manual (EFT recorded by hand) | stitch (0043)'', ADD COLUMN `provider_ref` VARCHAR(120) NULL DEFAULT NULL COMMENT ''Stitch disbursement id (0043)'', ADD COLUMN `provider_status` VARCHAR(60) NULL DEFAULT NULL, ADD COLUMN `provider_by` INT UNSIGNED NULL DEFAULT NULL COMMENT ''Superadmin who sent it (0043)'', ADD KEY `idx_payout_provider_ref` (`provider_ref`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

-- push_payouts: the same, and a 'processing' status while the bank clears it
SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'push_payouts') = 1
                      AND (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'push_payouts' AND COLUMN_NAME = 'provider') = 0,
    'ALTER TABLE `push_payouts` MODIFY COLUMN `status` ENUM(''scheduled'',''processing'',''paid'',''failed'') NOT NULL DEFAULT ''scheduled'', ADD COLUMN `provider` VARCHAR(20) NOT NULL DEFAULT ''manual'' COMMENT ''manual | stitch (0043)'', ADD COLUMN `provider_ref` VARCHAR(120) NULL DEFAULT NULL COMMENT ''Stitch disbursement id (0043)'', ADD COLUMN `provider_status` VARCHAR(60) NULL DEFAULT NULL, ADD COLUMN `provider_by` INT UNSIGNED NULL DEFAULT NULL, ADD KEY `idx_push_payout_provider_ref` (`provider_ref`)', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

-- commissions: the dealer paid the commission invoice (online through Stitch, or recorded)
SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'commissions' AND COLUMN_NAME = 'dealer_paid_at') = 0,
    'ALTER TABLE `commissions` ADD COLUMN `dealer_paid_at` DATETIME NULL DEFAULT NULL COMMENT ''Dealer paid the commission invoice (0043)'', ADD COLUMN `dealer_paid_reference` VARCHAR(120) NULL DEFAULT NULL, ADD COLUMN `dealer_paid_via` VARCHAR(20) NULL DEFAULT NULL COMMENT ''stitch (0043)''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;
