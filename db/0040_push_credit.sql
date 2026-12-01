-- ============================================================
-- SalesDesk — 0040: Paid distribution, step 3: push credit
--
-- SAFE TO RE-RUN. Spec: docs/decisions/paid-distribution.md §Money.
--
-- Decided by Sfiso (1 Dec 2026): one balance per business (all its dealerships share it) and one per sales exec;
-- smallest top-up R100, paid by EFT against a SalesDesk invoice for now; no refunds, no expiry; a business lets
-- each exec spend its credit, with a monthly limit per exec. Superadmins can award promotional credit (spent first).
--
--   credit_accounts     one per business (owner_type organization) or exec (owner_type exec = users.id)
--   credit_holds        credit set aside for a push waiting for an Elite broker's answer (charged or released)
--   credit_ledger       every movement, with the balance after it (the statement)
--   credit_topups       EFT top-up invoices: awaiting → paid (credit added) or cancelled
--   credit_exec_access  which execs may spend their business's credit, and how much a month
-- ============================================================

CREATE TABLE IF NOT EXISTS credit_accounts (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    owner_type   ENUM('organization','exec') NOT NULL,
    owner_id     INT UNSIGNED NOT NULL COMMENT 'organizations.id, or users.id for an exec',
    paid_cents   BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Bought credit available (holds already taken off)',
    promo_cents  BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT 'Promotional credit available (spent first)',
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_credit_owner (owner_type, owner_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Push credit balances (0040)';

CREATE TABLE IF NOT EXISTS credit_holds (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    account_id   INT UNSIGNED NOT NULL,
    paid_cents   BIGINT UNSIGNED NOT NULL DEFAULT 0,
    promo_cents  BIGINT UNSIGNED NOT NULL DEFAULT 0,
    spent_by     INT UNSIGNED NULL DEFAULT NULL COMMENT 'Who pushed (an exec spending business credit counts against their limit)',
    ref_type     VARCHAR(30) NULL DEFAULT NULL,
    ref_id       INT UNSIGNED NULL DEFAULT NULL,
    status       ENUM('held','charged','released') NOT NULL DEFAULT 'held',
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    closed_at    DATETIME NULL DEFAULT NULL,
    KEY idx_hold_account (account_id, status),
    KEY idx_hold_ref (ref_type, ref_id),
    CONSTRAINT fk_hold_account FOREIGN KEY (account_id) REFERENCES credit_accounts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Credit set aside for pending pushes (0040)';

CREATE TABLE IF NOT EXISTS credit_topups (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    account_id      INT UNSIGNED NOT NULL,
    invoice_number  VARCHAR(30) NULL DEFAULT NULL,
    billed_to       VARCHAR(190) NOT NULL,
    amount_cents    BIGINT UNSIGNED NOT NULL,
    status          ENUM('awaiting','paid','cancelled') NOT NULL DEFAULT 'awaiting',
    requested_by    INT UNSIGNED NOT NULL,
    requested_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    due_at          DATETIME NOT NULL,
    emailed_at      DATETIME NULL DEFAULT NULL,
    paid_at         DATETIME NULL DEFAULT NULL,
    paid_reference  VARCHAR(80) NULL DEFAULT NULL,
    marked_by       INT UNSIGNED NULL DEFAULT NULL,
    cancelled_at    DATETIME NULL DEFAULT NULL,
    cancel_reason   VARCHAR(255) NULL DEFAULT NULL,
    UNIQUE KEY uq_topup_number (invoice_number),
    KEY idx_topup_status (status, requested_at),
    KEY idx_topup_account (account_id, requested_at),
    CONSTRAINT fk_topup_account FOREIGN KEY (account_id) REFERENCES credit_accounts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='EFT top-up invoices for push credit (0040)';

CREATE TABLE IF NOT EXISTS credit_ledger (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    account_id   INT UNSIGNED NOT NULL,
    kind         ENUM('topup','promo','hold','release','charge') NOT NULL,
    paid_delta   BIGINT NOT NULL DEFAULT 0,
    promo_delta  BIGINT NOT NULL DEFAULT 0,
    paid_after   BIGINT UNSIGNED NOT NULL DEFAULT 0,
    promo_after  BIGINT UNSIGNED NOT NULL DEFAULT 0,
    topup_id     INT UNSIGNED NULL DEFAULT NULL,
    hold_id      INT UNSIGNED NULL DEFAULT NULL,
    ref_type     VARCHAR(30) NULL DEFAULT NULL,
    ref_id       INT UNSIGNED NULL DEFAULT NULL,
    spent_by     INT UNSIGNED NULL DEFAULT NULL,
    note         VARCHAR(255) NULL DEFAULT NULL,
    actor_id     INT UNSIGNED NULL DEFAULT NULL,
    created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_ledger_account (account_id, created_at),
    KEY idx_ledger_spender (account_id, spent_by, created_at),
    CONSTRAINT fk_ledger_account FOREIGN KEY (account_id) REFERENCES credit_accounts (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Push credit statement (0040)';

CREATE TABLE IF NOT EXISTS credit_exec_access (
    account_id           INT UNSIGNED NOT NULL,
    exec_user_id         INT UNSIGNED NOT NULL,
    monthly_limit_cents  BIGINT UNSIGNED NOT NULL,
    granted_by           INT UNSIGNED NULL DEFAULT NULL,
    granted_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (account_id, exec_user_id),
    KEY idx_exec_access_user (exec_user_id),
    CONSTRAINT fk_exec_access_account FOREIGN KEY (account_id) REFERENCES credit_accounts (id) ON DELETE CASCADE,
    CONSTRAINT fk_exec_access_user FOREIGN KEY (exec_user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Execs allowed to spend business credit (0040)';
