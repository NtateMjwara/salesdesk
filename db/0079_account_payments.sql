-- ============================================================
-- SalesDesk — 0079: Account numbers and payments by EFT (decided by Sfiso, 28 Dec 2026)
--
-- SAFE TO RE-RUN. Code: includes/account_payments.php, includes/bank_statement.php. Spec: docs/decisions/manual-payments.md.
-- Run it before 0080 (the new dealer prices).
--
--   billing_accounts     one account number per business (DL), sales exec (SE) and broker (BR): the reference on every EFT
--   account_payments     money received (or undone), as a superadmin recorded it
--   account_allocations  which invoice each rand went to; a payment without one is the balance on the account
--   bank_lines           money-in lines of uploaded bank statements, and what was done with each
--   business_invoices    + starts_on_payment (the plan starts the day this is paid), included_credits (the listing credit
--                        that comes with this invoice, fixed when it is issued)
--   commissions          the invoice of every commission already paid out to its broker counts as paid by the dealership
-- Account numbers for everyone who has none are made by the PHP step that follows this file.
-- ============================================================

CREATE TABLE IF NOT EXISTS billing_accounts (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_type  ENUM('organization','exec','broker') NOT NULL,
    owner_id    INT UNSIGNED NOT NULL COMMENT 'organizations.id, or users.id for execs and brokers',
    prefix      CHAR(2) NOT NULL COMMENT 'DL | SE | BR',
    digits      CHAR(7) NOT NULL COMMENT 'Random, the last one is a check digit. Unique whatever the letters.',
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_bacct_digits (digits),
    UNIQUE KEY uq_bacct_owner (owner_type, owner_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Account numbers: the reference on every EFT (0079)';

CREATE TABLE IF NOT EXISTS account_payments (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    account_id    INT UNSIGNED NOT NULL,
    amount_cents  BIGINT UNSIGNED NOT NULL,
    paid_on       DATE NOT NULL COMMENT 'The date on the bank statement',
    reference     VARCHAR(120) NOT NULL DEFAULT '' COMMENT 'As on the bank statement',
    source        ENUM('manual','statement') NOT NULL DEFAULT 'manual',
    form_key      CHAR(32) NULL DEFAULT NULL COMMENT 'One per form, so pressing twice records once',
    recorded_by   INT UNSIGNED NULL DEFAULT NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    undone_at     DATETIME NULL DEFAULT NULL,
    undone_by     INT UNSIGNED NULL DEFAULT NULL,
    undo_reason   VARCHAR(255) NULL DEFAULT NULL,
    UNIQUE KEY uq_apay_form (form_key),
    KEY idx_apay_account (account_id, paid_on),
    KEY idx_apay_date (paid_on),
    CONSTRAINT fk_apay_account FOREIGN KEY (account_id) REFERENCES billing_accounts (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='EFT payments received from customers (0079)';

CREATE TABLE IF NOT EXISTS account_allocations (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    account_id    INT UNSIGNED NOT NULL,
    payment_id    INT UNSIGNED NOT NULL,
    kind          ENUM('invoice','topup','commission') NOT NULL,
    target_id     INT UNSIGNED NOT NULL COMMENT 'business_invoices / credit_topups / commissions id',
    amount_cents  BIGINT UNSIGNED NOT NULL,
    created_by    INT UNSIGNED NULL DEFAULT NULL,
    created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_aalloc_target (kind, target_id),
    KEY idx_aalloc_payment (payment_id),
    KEY idx_aalloc_account (account_id),
    CONSTRAINT fk_aalloc_payment FOREIGN KEY (payment_id) REFERENCES account_payments (id),
    CONSTRAINT fk_aalloc_account FOREIGN KEY (account_id) REFERENCES billing_accounts (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='What each payment paid for (0079)';

CREATE TABLE IF NOT EXISTS bank_lines (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    line_hash     CHAR(64) NOT NULL COMMENT 'Date, amount, text and its place that day: uploading the same line again is ignored',
    paid_on       DATE NOT NULL,
    amount_cents  BIGINT UNSIGNED NOT NULL,
    description   VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Cleared when the line is not a customer payment',
    state         ENUM('new','recorded','linked','ignored') NOT NULL DEFAULT 'new',
    payment_id    INT UNSIGNED NULL DEFAULT NULL,
    uploaded_by   INT UNSIGNED NULL DEFAULT NULL,
    uploaded_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    decided_by    INT UNSIGNED NULL DEFAULT NULL,
    decided_at    DATETIME NULL DEFAULT NULL,
    UNIQUE KEY uq_bline_hash (line_hash),
    KEY idx_bline_state (state, paid_on),
    KEY idx_bline_payment (payment_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Money-in lines from uploaded bank statements (0079)';

SET @sd_sql = (SELECT IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'business_invoices' AND COLUMN_NAME = 'starts_on_payment') = 0,
    'ALTER TABLE `business_invoices` ADD COLUMN `starts_on_payment` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''0079: the plan starts (and the month runs) from the day this is paid'', ADD COLUMN `included_credits` INT UNSIGNED NULL DEFAULT NULL COMMENT ''0079: listing credits that come with this invoice; NULL on invoices paid before 0079''', 'DO 0'));
PREPARE sd_stmt FROM @sd_sql; EXECUTE sd_stmt; DEALLOCATE PREPARE sd_stmt;

-- Invoices still open keep the credits of the price they were issued at, whatever the plan includes later (0080).
UPDATE business_invoices i
  JOIN plan_limits l ON l.plan_id = i.plan_id AND l.limit_key = 'included_credits'
   SET i.included_credits = COALESCE(l.limit_value, 0)
 WHERE i.status = 'open' AND i.included_credits IS NULL;

-- Until now a dealership paying a commission invoice by EFT could not be recorded: where the broker (or SalesDesk) has
-- already been paid, the invoice counts as paid.
UPDATE commissions SET dealer_paid_at = COALESCE(paid_at, updated_at), dealer_paid_via = 'earlier'
 WHERE status = 'paid' AND dealer_paid_at IS NULL;
