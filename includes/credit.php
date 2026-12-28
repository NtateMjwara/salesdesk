<?php
/**
 * SalesDesk — Push credit (paid distribution step 3, 0040).
 * Spec: docs/decisions/paid-distribution.md §Money.
 *
 * Decided by Sfiso (1 Dec 2026):
 *   - One balance per business (all its dealerships share it) and one per sales exec.
 *   - Top-ups from R100 (SD_CREDIT_MIN_TOPUP_CENTS), paid by EFT against a SalesDesk invoice until Stitch: the credit
 *     is added when a superadmin marks the invoice paid.
 *   - No refunds, no expiry. Unused days of a paid listing go back to the balance when SalesDesk suspends the broker
 *     (0077, includes/push_credit_back.php).
 *   - A business lets each exec spend its credit, with a monthly limit per exec.
 *   - Only paying business plans can push (can_push), so only their businesses and execs can buy credit.
 *   - Superadmins can award promotional credit, case by case. It's spent before bought credit.
 *
 * Until paid distribution launches (sdPushLaunched()), only superadmins can add credit (promotional, e.g. a pilot);
 * top-ups aren't offered, so nobody pays for a feature that isn't live.
 *
 * Spending (used by pushing, step 4): sdCreditCharge() takes credit at once (Pro desks); sdCreditHold() sets it aside
 * for a push waiting for an Elite broker, then sdCreditCaptureHold() or sdCreditReleaseHold(). All amounts in cents.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';   // sdSchemaHas(): remembered readiness checks (Dec 2026 audit)

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/entitlements.php';
require_once __DIR__ . '/business.php';
require_once __DIR__ . '/pricing_model.php';   // new pricing (0051+): credits display, top-up fees
require_once __DIR__ . '/account_payments.php'; // 0079: account numbers, money already on an account

const SD_CREDIT_MIN_TOPUP_CENTS = 10000;       // R100
const SD_CREDIT_MAX_TOPUP_CENTS = 100000000;   // R1 000 000 per top-up (a guard against typos)
const SD_CREDIT_TOPUP_DUE_DAYS  = 7;
const SD_CREDIT_MAX_PROMO_CENTS = 1000000;     // R10 000 per award

function sdCreditReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('credit_accounts', 'credit_holds', 'credit_topups', 'credit_ledger', 'credit_exec_access');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** "R1 234.50" (cents shown only when there are some). */
function sdCreditMoney(int $cents): string
{
    $neg = $cents < 0;
    $c   = abs($cents);
    return ($neg ? '−' : '') . 'R' . number_format(intdiv($c, 100), 0, '.', ' ') . ($c % 100 ? '.' . str_pad((string) ($c % 100), 2, '0', STR_PAD_LEFT) : '');
}

/** Rand typed by a person ("1 500", "1500.50", "R250") → cents, or null. */
function sdCreditParseRand(string $in): ?int
{
    $s = str_replace([' ', ',', 'R', 'r', "\u{a0}"], ['', '.', '', '', ''], trim($in));
    if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $s)) {
        return null;
    }
    return (int) round(((float) $s) * 100);
}

// ── Who owns what ────────────────────────────────────────────

/** A sales exec's dealership and business (verified execs only), or null. */
function sdCreditExecContext(int $userId): ?array
{
    $st = Database::getInstance()->prepare("
        SELECT se.dealer_id, d.organization_id, d.company_name
        FROM sales_executives se JOIN dealers d ON d.id = se.dealer_id
        WHERE se.user_id = ? AND se.verification_status = 'verified' LIMIT 1
    ");
    $st->execute([$userId]);
    $r = $st->fetch();
    return $r ? ['dealer_id' => (int) $r['dealer_id'], 'org_id' => $r['organization_id'] ? (int) $r['organization_id'] : null,
                 'company_name' => (string) $r['company_name']] : null;
}

/** Can this business push (Business Pro / Enterprise)? */
function sdCreditOrgCanPush(?int $orgId): bool
{
    return $orgId !== null && $orgId > 0 && sdPlansReady() && canDo('organization', $orgId, 'can_push');
}

/** Can this owner buy and spend credit? Execs follow their dealership's business plan. */
function sdCreditOwnerCanPush(string $type, int $ownerId): bool
{
    if ($type === 'organization') {
        return sdCreditOrgCanPush($ownerId);
    }
    $ctx = sdCreditExecContext($ownerId);
    return $ctx !== null && sdCreditOrgCanPush($ctx['org_id']);
}

/** A display name for an account's owner (the business name, or the exec's name). */
function sdCreditOwnerName(string $type, int $ownerId): string
{
    $pdo = Database::getInstance();
    if ($type === 'organization') {
        $st = $pdo->prepare('SELECT name FROM organizations WHERE id = ?');
        $st->execute([$ownerId]);
        return (string) ($st->fetchColumn() ?: 'Business #' . $ownerId);
    }
    $st = $pdo->prepare("SELECT TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS n, u.email
                         FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ?");
    $st->execute([$ownerId]);
    $r = $st->fetch();
    return $r ? (trim((string) $r['n']) !== '' ? (string) $r['n'] : (string) $r['email']) : 'Exec #' . $ownerId;
}

/** The account for an owner; created on first use when $create. */
function sdCreditAccount(string $type, int $ownerId, bool $create = false): ?array
{
    if (!sdCreditReady() || !in_array($type, ['organization', 'exec'], true) || $ownerId <= 0) {
        return null;
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT * FROM credit_accounts WHERE owner_type = ? AND owner_id = ?");
    $st->execute([$type, $ownerId]);
    $row = $st->fetch();
    if (!$row && $create) {
        $pdo->prepare("INSERT IGNORE INTO credit_accounts (owner_type, owner_id) VALUES (?, ?)")->execute([$type, $ownerId]);
        $st->execute([$type, $ownerId]);
        $row = $st->fetch();
    }
    return $row ?: null;
}

function sdCreditAccountById(int $id): ?array
{
    if (!sdCreditReady()) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT * FROM credit_accounts WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/**
 * Balance summary: available (bought + promotional, holds already taken off) and set aside for pending pushes.
 *
 * @return array{paid: int, promo: int, available: int, held: int}
 */
function sdCreditBalance(?array $acct): array
{
    if (!$acct) {
        return ['paid' => 0, 'promo' => 0, 'available' => 0, 'held' => 0];
    }
    $st = Database::getInstance()->prepare("SELECT COALESCE(SUM(paid_cents + promo_cents), 0) FROM credit_holds WHERE account_id = ? AND status = 'held'");
    $st->execute([(int) $acct['id']]);
    return ['paid' => (int) $acct['paid_cents'], 'promo' => (int) $acct['promo_cents'],
            'available' => (int) $acct['paid_cents'] + (int) $acct['promo_cents'], 'held' => (int) $st->fetchColumn()];
}

// ── Statement ────────────────────────────────────────────────

/** Ledger rows, newest first, with who spent each (for business statements). */
function sdCreditStatement(int $accountId, int $limit = 50): array
{
    if (!sdCreditReady()) {
        return [];
    }
    $st = Database::getInstance()->prepare("
        SELECT l.*, t.invoice_number,
               TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS spender_name
        FROM credit_ledger l
        LEFT JOIN credit_topups t ON t.id = l.topup_id
        LEFT JOIN profiles p ON p.user_id = l.spent_by
        WHERE l.account_id = ?
        ORDER BY l.id DESC LIMIT " . max(1, min(500, $limit))
    );
    $st->execute([$accountId]);
    return $st->fetchAll();
}

/** "Top-up SDC-2026-00012", "Promotional credit", "Push … (held)". */
function sdCreditLedgerLabel(array $row): string
{
    return match ($row['kind']) {
        'topup'   => 'Top-up' . ($row['invoice_number'] ? ' ' . $row['invoice_number'] : ''),
        'promo'   => 'Promotional credit',
        'plan'    => 'Included with your plan',   // 0052
        'hold'    => 'Set aside: paid listing pending',
        'release' => 'Returned: not accepted',
        'unused'  => 'Returned: unused days',   // 0077: the broker's desk went offline
        'charge'  => (int) $row['paid_delta'] + (int) $row['promo_delta'] === 0 ? 'Paid listing accepted' : 'Paid listing on a desk',
        default   => ucfirst((string) $row['kind']),
    } . ($row['note'] && in_array($row['kind'], ['promo', 'hold', 'unused'], true) ? ' · ' . $row['note'] : '');
}

// ── Top-ups (EFT invoices) ──────────────────────────────────

function sdCreditTopupNumber(int $id): string
{
    $prefix = preg_replace('/[^A-Z0-9]/', '', strtoupper((string) getPlatformConfig('credit_invoice_prefix', 'SDC'))) ?: 'SDC';
    return $prefix . '-' . date('Y') . '-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT);
}

function sdCreditTopup(int $id): ?array
{
    if (!sdCreditReady()) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT t.*, a.owner_type, a.owner_id FROM credit_topups t JOIN credit_accounts a ON a.id = t.account_id WHERE t.id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

// ── New pricing (0052): credits and the top-up fee ──────────

/** Has 0052 added the top-up fee columns? */
function sdCreditFeeReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdCreditReady() && sdSchemaHas('credit_topups', 'fee_cents');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * An amount of listing credit as people see it: "3 000 credits" once the new pricing is live (1 credit = R0.50),
 * "R1 500" before.
 */
function sdCreditAmount(int $cents): string
{
    return sdNewPricingLive() ? sdCreditsText($cents) : sdCreditMoney($cents);
}

/**
 * The top-up fee rate (%) on this owner's plan: Pro 20%, Elite 10% (the plan setting topup_fee_pct). 0 until the new
 * pricing is live. An exec pays their dealership's business plan's rate.
 */
function sdCreditTopupFeePct(string $type, int $ownerId): int
{
    if (!sdNewPricingLive() || !sdCreditFeeReady() || !sdPlansReady()) {
        return 0;
    }
    $orgId = $type === 'organization' ? $ownerId : (sdCreditExecContext($ownerId)['org_id'] ?? null);
    if (!$orgId) {
        return 0;
    }
    $pct = entitlement('organization', (int) $orgId, 'topup_fee_pct');
    return $pct === null ? 0 : max(0, min(100, (int) $pct));
}

/** The fee on a top-up of $cents at $pct, rounded to the cent. */
function sdCreditTopupFeeCents(int $cents, int $pct): int
{
    return $pct > 0 ? (int) round($cents * $pct / 100) : 0;
}

/** The business plans that include paid listings, as people see them. */
function sdCreditPushPlansText(): string
{
    return sdNewPricingLive() ? 'Pro and Elite' : 'Business Pro and Enterprise';
}

/** What a top-up invoice asks for: the credit bought plus the plan's top-up fee. */
function sdCreditTopupTotal(array $t): int
{
    return (int) $t['amount_cents'] + (int) ($t['fee_cents'] ?? 0);
}

function sdCreditTopups(int $accountId, int $limit = 24): array
{
    if (!sdCreditReady()) {
        return [];
    }
    $st = Database::getInstance()->prepare("SELECT * FROM credit_topups WHERE account_id = ? ORDER BY id DESC LIMIT " . max(1, min(120, $limit)));
    $st->execute([$accountId]);
    return $st->fetchAll();
}

/**
 * Ask for a top-up: issues an EFT invoice (due in SD_CREDIT_TOPUP_DUE_DAYS) and emails it. The credit is added when a
 * superadmin marks it paid. The caller checks the person may top up this account (sdCanManageBilling for a business).
 */
function sdCreditRequestTopup(string $type, int $ownerId, string $amount, int $userId): array
{
    if (!sdCreditReady()) {
        return [false, 'Listing credit isn’t switched on yet.', null];
    }
    if (!sdPushLaunched()) {
        return [false, 'Paid listings aren’t live yet, so credit can’t be bought yet.', null];
    }
    if (!sdCreditOwnerCanPush($type, $ownerId)) {
        return [false, 'Placing paid listings on brokers comes with ' . sdCreditPushPlansText() . '.', null];
    }
    $cents = sdCreditParseRand($amount);
    if ($cents === null || $cents < SD_CREDIT_MIN_TOPUP_CENTS) {
        return [false, 'The smallest top-up is ' . sdCreditMoney(SD_CREDIT_MIN_TOPUP_CENTS) . '.', null];
    }
    if (sdNewPricingLive() && $cents % SD_CREDIT_UNIT_CENTS !== 0) {   // 0052: credit is bought in whole credits
        return [false, 'Top up in whole credits: 1 credit is R0.50, so the amount must be a multiple of 50c (for example R500 for 1 000 credits).', null];
    }
    if ($cents > SD_CREDIT_MAX_TOPUP_CENTS) {
        return [false, 'That’s more than one top-up allows. Please split it, or contact SalesDesk.', null];
    }
    $acct = sdCreditAccount($type, $ownerId, true);
    $pdo  = Database::getInstance();
    $name = sdCreditOwnerName($type, $ownerId);
    // New pricing: the plan's top-up fee goes on the invoice, on top of the credit bought (0052).
    $pct  = sdCreditTopupFeePct($type, $ownerId);
    $fee  = sdCreditTopupFeeCents($cents, $pct);
    if (sdCreditFeeReady()) {
        $pdo->prepare("INSERT INTO credit_topups (account_id, billed_to, amount_cents, fee_cents, fee_pct, status, requested_by, requested_at, due_at)
                       VALUES (?, ?, ?, ?, ?, 'awaiting', ?, NOW(), NOW() + INTERVAL " . SD_CREDIT_TOPUP_DUE_DAYS . " DAY)")
            ->execute([(int) $acct['id'], mb_substr($name, 0, 190), $cents, $fee, $pct, $userId]);
    } else {
        $pdo->prepare("INSERT INTO credit_topups (account_id, billed_to, amount_cents, status, requested_by, requested_at, due_at)
                       VALUES (?, ?, ?, 'awaiting', ?, NOW(), NOW() + INTERVAL " . SD_CREDIT_TOPUP_DUE_DAYS . " DAY)")
            ->execute([(int) $acct['id'], mb_substr($name, 0, 190), $cents, $userId]);
    }
    $id = (int) $pdo->lastInsertId();
    $pdo->prepare("UPDATE credit_topups SET invoice_number = ? WHERE id = ?")->execute([sdCreditTopupNumber($id), $id]);
    $audit = ['invoice' => sdCreditTopupNumber($id), 'amount_cents' => $cents];
    if ($fee > 0) {
        $audit += ['fee_cents' => $fee, 'fee_pct' => $pct];
    }
    writeAuditLog('credit.topup_requested', $type === 'organization' ? 'organization' : 'user', $ownerId, null, $audit, $userId);
    sdAccountApply($type, $ownerId, $userId);   // 0079: money already on the account pays it
    if ((sdCreditTopup($id)['status'] ?? '') === 'paid') {
        return [true, sdCreditAmount($cents) . ' added. Invoice ' . sdCreditTopupNumber($id) . ' was paid from the money already on your account.', $id];
    }
    sdCreditEmailTopup($id);
    $what = $fee > 0
        ? sdCreditAmount($cents) . ' (' . sdCreditMoney($cents + $fee) . ', with the ' . $pct . '% top-up fee)'
        : sdCreditMoney($cents);
    return [true, 'Invoice ' . sdCreditTopupNumber($id) . ' for ' . $what . ' is ready. Pay by EFT with ' . sdPayReference($type, $ownerId, sdCreditTopupNumber($id)) . ' as the reference; the credit is added when the payment arrives.', $id];
}

/** Who hears about an account's money: the business's billing contacts, or the exec. */
function sdCreditContacts(string $type, int $ownerId): array
{
    if ($type === 'exec') {
        return [$ownerId];
    }
    require_once __DIR__ . '/billing.php';
    return sdBillingOrgContacts($ownerId);
}

function sdCreditNotify(string $type, int $ownerId, string $title, string $body, string $link): void
{
    $ids = sdCreditContacts($type, $ownerId);
    $st  = Database::getInstance()->prepare("INSERT INTO notifications (user_id, type, title, body, meta, created_at) VALUES (?, 'credit', ?, ?, ?, NOW())");
    foreach ($ids as $uid) {
        try {
            $st->execute([(int) $uid, $title, $body, json_encode(['link' => $link])]);
        } catch (Throwable $e) {
            error_log('[SalesDesk credit] notify: ' . $e->getMessage());
        }
    }
}

/** Where an account's owner manages their credit. */
function sdCreditPagePath(string $type): string
{
    return $type === 'organization' ? '/app/dealer/credit' : '/app/exec/credit';
}

/** Email a top-up invoice (with EFT details) to the account's contacts and the person who asked. */
function sdCreditEmailTopup(int $id): int
{
    $t = sdCreditTopup($id);
    if (!$t) {
        return 0;
    }
    require_once __DIR__ . '/mailer.php';
    $pdo = Database::getInstance();
    $ids = array_unique(array_merge(sdCreditContacts((string) $t['owner_type'], (int) $t['owner_id']), [(int) $t['requested_by']]));
    $e   = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $num = $e($t['invoice_number']);
    $ref = sdPayReference((string) $t['owner_type'], (int) $t['owner_id'], (string) $t['invoice_number']);   // 0079: the account number
    $rand = static fn(int $c): string => 'R ' . number_format($c / 100, 2, '.', ',');
    $amt  = $e($rand(sdCreditTopupTotal($t)));
    $fee  = (int) ($t['fee_cents'] ?? 0);
    // New pricing: the credit bought and the plan's top-up fee on their own lines, then the total.
    $line = static fn(string $label, string $value, bool $strong = false): string => '<tr><td style="padding:' . ($strong ? '12px' : '8px') . ' 16px;font-size:14px;'
        . ($strong ? 'font-weight:700;' : '') . 'color:#1e293b;">' . $label . '</td><td style="padding:' . ($strong ? '12px' : '8px') . ' 16px;font-family:monospace;text-align:right;'
        . ($strong ? 'font-size:16px;font-weight:800;color:#0f4c9e;' : 'font-size:14px;color:#1e293b;') . '">' . $value . '</td></tr>';
    $lines = $fee > 0
        ? $line('Listing credit: ' . $e(sdCreditsText((int) $t['amount_cents'])), $e($rand((int) $t['amount_cents'])))
          . $line('Top-up fee (' . (int) ($t['fee_pct'] ?? 0) . '% on your plan)', $e($rand($fee)))
          . $line('Total due', $amt, true)
        : $line('Listing credit', $amt, true);
    $due = $e(date('j M Y', strtotime((string) $t['due_at'])));
    $url = $e(SITE_URL . '/app/billing/topup?id=' . (int) $t['id']);
    $body = '<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 4px;">Listing credit invoice ' . $num . '</h2>'
          . '<p style="font-size:13px;color:#94a3b8;margin:0 0 18px;">For ' . $e($t['billed_to']) . ' · due ' . $due . '</p>'
          . '<table cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;background:#f8faff;border:1px solid #e2e8f0;border-radius:10px;margin:0 0 18px;">'
          . $lines . '</table>'
          . '<p style="font-size:13px;color:#475569;line-height:1.6;margin:0 0 6px;"><strong>Pay by EFT</strong>, using <strong>' . $e($ref) . '</strong> as the reference. The credit is added when the payment arrives.</p>'
          . '<table cellpadding="0" cellspacing="0" style="font-size:13px;margin:0 0 18px;">'
          . sdBankEmailRows($ref) . '</table>'
          . '<a href="' . $url . '" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">View or print the invoice</a>'
          . '<p style="font-size:12px;color:#94a3b8;line-height:1.6;margin:18px 0 0;">Prices exclude VAT. Listing credit doesn’t expire. Unused credit is refunded if you ask within 7 days of paying. Questions? Reply to this email.</p>';
    $sent = 0;
    if ($ids) {
        $s = $pdo->query("SELECT email FROM users WHERE status = 'active' AND id IN (" . implode(',', array_map('intval', $ids)) . ")");
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $email) {
            if (sendEmail((string) $email, 'SalesDesk listing credit invoice ' . $t['invoice_number'] . ' — ' . $rand(sdCreditTopupTotal($t)), $body)) {
                $sent++;
            }
        }
    }
    $pdo->prepare("UPDATE credit_topups SET emailed_at = NOW() WHERE id = ?")->execute([$id]);
    return $sent;
}

/** Superadmins record the EFT payment: the credit is added. */
function sdCreditTopupMarkPaid(int $id, string $reference, int $actorId, string $via = 'eft'): array
{
    require_once __DIR__ . '/superadmin.php';
    // 0043: a Stitch payment (confirmed with Stitch, includes/stitch_payments.php) adds the credit itself, no superadmin.
    // 0079: 'account' = covered by payments a superadmin recorded (includes/account_payments.php).
    $online = $via === 'stitch' || $via === 'account';
    $by     = $actorId > 0 ? $actorId : null;
    if (!$online && !isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can record payments.'];
    }
    $reference = mb_substr(trim($reference), 0, 80);
    if ($reference === '') {
        return [false, 'Enter the EFT reference (or a short note) so the payment can be traced.'];
    }
    $pdo = Database::getInstance();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM credit_topups WHERE id = ? FOR UPDATE");
        $st->execute([$id]);
        $t = $st->fetch();
        if (!$t || $t['status'] !== 'awaiting') {
            $pdo->rollBack();
            return [false, 'That top-up isn’t waiting for payment.'];
        }
        $a = sdCreditLockAccount((int) $t['account_id']);
        $paidAfter = (int) $a['paid_cents'] + (int) $t['amount_cents'];
        $pdo->prepare("UPDATE credit_accounts SET paid_cents = ? WHERE id = ?")->execute([$paidAfter, (int) $a['id']]);
        $pdo->prepare("UPDATE credit_topups SET status = 'paid', paid_at = NOW(), paid_reference = ?, marked_by = ? WHERE id = ?")
            ->execute([$reference, $by, $id]);
        sdCreditLedgerAdd((int) $a['id'], 'topup', (int) $t['amount_cents'], 0, $paidAfter, (int) $a['promo_cents'],
            ['topup_id' => $id, 'actor_id' => $by, 'note' => ($via === 'stitch' ? 'Paid online, Stitch ' : 'EFT ') . $reference]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('[SalesDesk credit] mark paid: ' . $e->getMessage());
        return [false, 'That didn’t save. Please try again.'];
    }
    $t = sdCreditTopup($id);
    writeAuditLog('credit.topup_paid', $t['owner_type'] === 'organization' ? 'organization' : 'user', (int) $t['owner_id'],
        ['status' => 'awaiting'], ['invoice' => $t['invoice_number'], 'amount_cents' => (int) $t['amount_cents'], 'reference' => $reference, 'via' => $via], $by);
    sdCreditNotify((string) $t['owner_type'], (int) $t['owner_id'], 'Listing credit added',
        sdCreditAmount((int) $t['amount_cents']) . ' from invoice ' . $t['invoice_number'] . ' is now in your credit. Thank you.', sdCreditPagePath((string) $t['owner_type']));
    return [true, 'Payment recorded: ' . sdCreditAmount((int) $t['amount_cents']) . ' added to ' . $t['billed_to'] . '.'];
}

/** Cancel a top-up nobody will pay (superadmin, the person who asked, or whoever manages the account). Nothing is owed on it. */
function sdCreditTopupCancel(int $id, string $reason, int $actorId, bool $callerManagesAccount = false): array
{
    require_once __DIR__ . '/superadmin.php';
    $t = sdCreditTopup($id);
    if (!$t || $t['status'] !== 'awaiting') {
        return [false, 'That top-up isn’t waiting for payment.'];
    }
    $isSuper = isSuperadmin($actorId);
    if (!$isSuper && !$callerManagesAccount && (int) $t['requested_by'] !== $actorId) {
        return [false, 'Only the person who asked for it, or SalesDesk, can cancel this top-up.'];
    }
    $reason = mb_substr(trim($reason), 0, 255) ?: ($isSuper ? 'Cancelled by SalesDesk' : 'Cancelled by the requester');
    Database::getInstance()->prepare("UPDATE credit_topups SET status = 'cancelled', cancelled_at = NOW(), cancel_reason = ? WHERE id = ? AND status = 'awaiting'")
        ->execute([$reason, $id]);
    $back = sdAccountsReady() ? sdItemRelease('topup', $id) : 0;   // 0079: money it had received goes back to the account
    writeAuditLog('credit.topup_cancelled', $t['owner_type'] === 'organization' ? 'organization' : 'user', (int) $t['owner_id'],
        ['status' => 'awaiting'], ['invoice' => $t['invoice_number'], 'reason' => $reason], $actorId);
    return [true, 'Invoice ' . $t['invoice_number'] . ' cancelled. Nothing is owed on it.'];
}

/** Can this user see this top-up invoice? The account's contacts, the person who asked, or a superadmin. */
function sdCreditTopupViewable(array $t, int $userId): bool
{
    require_once __DIR__ . '/superadmin.php';
    if (isSuperadmin($userId) || (int) $t['requested_by'] === $userId) {
        return true;
    }
    return in_array($userId, array_map('intval', sdCreditContacts((string) $t['owner_type'], (int) $t['owner_id'])), true);
}

/** Top-ups waiting for payment, oldest first (Admin → Push credit). */
function sdCreditAwaitingTopups(int $limit = 100): array
{
    if (!sdCreditReady()) {
        return [];
    }
    return Database::getInstance()->query("SELECT t.*, a.owner_type, a.owner_id FROM credit_topups t JOIN credit_accounts a ON a.id = t.account_id
                                           WHERE t.status = 'awaiting' ORDER BY t.id ASC LIMIT " . max(1, $limit))->fetchAll();
}

// ── Promotional credit ───────────────────────────────────────

/** A superadmin awards promotional credit, with a reason. Spent before bought credit; never refunded. */
function sdCreditAwardPromo(string $type, int $ownerId, string $amount, string $reason, int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!sdCreditReady()) {
        return [false, 'Listing credit isn’t switched on yet.'];
    }
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can award promotional credit.'];
    }
    $cents = sdCreditParseRand($amount);
    if ($cents === null || $cents <= 0 || $cents > SD_CREDIT_MAX_PROMO_CENTS) {
        return [false, 'Enter an amount between R1 and ' . sdCreditMoney(SD_CREDIT_MAX_PROMO_CENTS) . '.'];
    }
    $reason = mb_substr(trim($reason), 0, 200);
    if ($reason === '') {
        return [false, 'Say why (it shows on their statement and in the audit log).'];
    }
    if (!sdCreditOwnerCanPush($type, $ownerId)) {
        return [false, ($type === 'organization' ? 'This business' : 'This exec’s dealership') . ' isn’t on Business Pro or Enterprise, so it can’t place paid listings.'];
    }
    $acct = sdCreditAccount($type, $ownerId, true);
    $pdo  = Database::getInstance();
    $pdo->beginTransaction();
    try {
        $a = sdCreditLockAccount((int) $acct['id']);
        $promoAfter = (int) $a['promo_cents'] + $cents;
        $pdo->prepare("UPDATE credit_accounts SET promo_cents = ? WHERE id = ?")->execute([$promoAfter, (int) $a['id']]);
        sdCreditLedgerAdd((int) $a['id'], 'promo', 0, $cents, (int) $a['paid_cents'], $promoAfter, ['actor_id' => $actorId, 'note' => $reason]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('[SalesDesk credit] promo: ' . $e->getMessage());
        return [false, 'That didn’t save. Please try again.'];
    }
    $name = sdCreditOwnerName($type, $ownerId);
    writeAuditLog('credit.promo_awarded', $type === 'organization' ? 'organization' : 'user', $ownerId, null,
        ['amount_cents' => $cents, 'reason' => $reason], $actorId);
    sdCreditNotify($type, $ownerId, 'Promotional credit from SalesDesk',
        sdCreditMoney($cents) . ' of listing credit has been added: ' . $reason, sdCreditPagePath($type));
    return [true, sdCreditMoney($cents) . ' of promotional credit added for ' . $name . '.'];
}

// ── Execs spending business credit ───────────────────────────

/** Execs of a business's dealerships (verified), with their access and this month's spend. */
function sdCreditExecList(int $orgId): array
{
    if (!sdCreditReady()) {
        return [];
    }
    $acct = sdCreditAccount('organization', $orgId);
    $st = Database::getInstance()->prepare("
        SELECT se.user_id, d.company_name, u.email,
               TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS name,
               x.monthly_limit_cents
        FROM sales_executives se
        JOIN dealers d ON d.id = se.dealer_id
        JOIN users u ON u.id = se.user_id
        LEFT JOIN profiles p ON p.user_id = se.user_id
        LEFT JOIN credit_exec_access x ON x.exec_user_id = se.user_id AND x.account_id = ?
        WHERE d.organization_id = ? AND se.verification_status = 'verified'
        ORDER BY name, u.email
    ");
    $st->execute([(int) ($acct['id'] ?? 0), $orgId]);
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['spent_month'] = $acct ? sdCreditExecMonthSpent((int) $acct['id'], (int) $r['user_id']) : 0;
    }
    return $rows;
}

/** What an exec has spent of an account's credit this calendar month (holds count; releases and returned days give it back). */
function sdCreditExecMonthSpent(int $accountId, int $execUserId): int
{
    $st = Database::getInstance()->prepare("
        SELECT COALESCE(-SUM(paid_delta + promo_delta), 0) FROM credit_ledger
        WHERE account_id = ? AND spent_by = ? AND kind IN ('hold','release','charge','unused') AND created_at >= DATE_FORMAT(NOW(), '%Y-%m-01')
    ");
    $st->execute([$accountId, $execUserId]);
    return max(0, (int) $st->fetchColumn());
}

/** The exec's access to an account, or null. */
function sdCreditExecAccess(int $accountId, int $execUserId): ?array
{
    $st = Database::getInstance()->prepare("SELECT * FROM credit_exec_access WHERE account_id = ? AND exec_user_id = ?");
    $st->execute([$accountId, $execUserId]);
    return $st->fetch() ?: null;
}

/**
 * Turn an exec's access on (with a monthly limit) or off ($limit = '' / null). The caller checks the actor manages
 * the business's billing.
 */
function sdCreditSetExecAccess(int $orgId, int $execUserId, ?string $limit, int $actorId): array
{
    if (!sdCreditReady()) {
        return [false, 'Listing credit isn’t switched on yet.'];
    }
    $ctx = sdCreditExecContext($execUserId);
    if (!$ctx || $ctx['org_id'] !== $orgId) {
        return [false, 'That exec isn’t on your team.'];
    }
    $acct = sdCreditAccount('organization', $orgId, true);
    $pdo  = Database::getInstance();
    $name = sdCreditOwnerName('exec', $execUserId);
    $old  = sdCreditExecAccess((int) $acct['id'], $execUserId);
    if ($limit === null || trim($limit) === '') {
        $pdo->prepare("DELETE FROM credit_exec_access WHERE account_id = ? AND exec_user_id = ?")->execute([(int) $acct['id'], $execUserId]);
        writeAuditLog('credit.exec_access_removed', 'organization', $orgId, ['exec' => $execUserId, 'limit_cents' => $old['monthly_limit_cents'] ?? null], null, $actorId);
        return [true, $name . ' can no longer spend the business’s credit.'];
    }
    $cents = sdCreditParseRand($limit);
    if ($cents === null || $cents <= 0) {
        return [false, 'Enter a monthly limit in rand, e.g. 200.'];
    }
    $pdo->prepare("INSERT INTO credit_exec_access (account_id, exec_user_id, monthly_limit_cents, granted_by, granted_at) VALUES (?, ?, ?, ?, NOW())
                   ON DUPLICATE KEY UPDATE monthly_limit_cents = VALUES(monthly_limit_cents), granted_by = VALUES(granted_by), granted_at = NOW()")
        ->execute([(int) $acct['id'], $execUserId, $cents, $actorId]);
    writeAuditLog('credit.exec_access_set', 'organization', $orgId, ['exec' => $execUserId, 'limit_cents' => $old['monthly_limit_cents'] ?? null],
        ['exec' => $execUserId, 'limit_cents' => $cents], $actorId);
    try {
        $pdo->prepare("INSERT INTO notifications (user_id, type, title, body, meta, created_at) VALUES (?, 'credit', ?, ?, ?, NOW())")
            ->execute([$execUserId, 'You can use your dealership’s listing credit',
                'Up to ' . sdCreditMoney($cents) . ' a month, for placing paid listings on brokers’ desks.', json_encode(['link' => '/app/exec/credit'])]);
    } catch (Throwable) {
    }
    return [true, $name . ' can now spend up to ' . sdCreditMoney($cents) . ' a month of the business’s credit.'];
}

// ── Spending (pushing, step 4) ───────────────────────────────

/** Lock an account row for the rest of the current transaction. */
function sdCreditLockAccount(int $accountId): array
{
    $st = Database::getInstance()->prepare("SELECT * FROM credit_accounts WHERE id = ? FOR UPDATE");
    $st->execute([$accountId]);
    $a = $st->fetch();
    if (!$a) {
        throw new RuntimeException('Credit account not found');
    }
    return $a;
}

function sdCreditLedgerAdd(int $accountId, string $kind, int $paidDelta, int $promoDelta, int $paidAfter, int $promoAfter, array $x = []): void
{
    Database::getInstance()->prepare("
        INSERT INTO credit_ledger (account_id, kind, paid_delta, promo_delta, paid_after, promo_after, topup_id, hold_id, ref_type, ref_id, spent_by, note, actor_id, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ")->execute([$accountId, $kind, $paidDelta, $promoDelta, $paidAfter, $promoAfter, $x['topup_id'] ?? null, $x['hold_id'] ?? null,
                 $x['ref_type'] ?? null, $x['ref_id'] ?? null, $x['spent_by'] ?? null, isset($x['note']) ? mb_substr((string) $x['note'], 0, 255) : null, $x['actor_id'] ?? null]);
}

/**
 * How much $spender may spend from this account now: the available balance, and for an exec spending their business's
 * credit, no more than what's left of their monthly limit. 0 when they have no access.
 */
function sdCreditSpendable(array $acct, int $spender): int
{
    $available = (int) $acct['paid_cents'] + (int) $acct['promo_cents'];
    if ($acct['owner_type'] === 'organization' && sdCreditExecContext($spender) !== null) {
        $acc = sdCreditExecAccess((int) $acct['id'], $spender);
        if (!$acc) {
            return 0;
        }
        return max(0, min($available, (int) $acc['monthly_limit_cents'] - sdCreditExecMonthSpent((int) $acct['id'], $spender)));
    }
    return $available;
}

/** Take $cents (promotional first) inside the caller's transaction. Returns [paidTaken, promoTaken, paidAfter, promoAfter]. */
function sdCreditTake(array $a, int $cents): array
{
    $promo = min((int) $a['promo_cents'], $cents);
    $paid  = $cents - $promo;
    return [$paid, $promo, (int) $a['paid_cents'] - $paid, (int) $a['promo_cents'] - $promo];
}

/**
 * Charge at once (a push to a Pro desk). Returns [ok, message, ledgerId|null]. $refType/$refId identify the push.
 */
function sdCreditCharge(int $accountId, int $cents, int $spender, string $refType, int $refId, string $note = ''): array
{
    return sdCreditSpend('charge', $accountId, $cents, $spender, $refType, $refId, $note);
}

/** Set credit aside (a push waiting for an Elite broker). Returns [ok, message, holdId|null]. */
function sdCreditHold(int $accountId, int $cents, int $spender, string $refType, int $refId, string $note = ''): array
{
    return sdCreditSpend('hold', $accountId, $cents, $spender, $refType, $refId, $note);
}

function sdCreditSpend(string $kind, int $accountId, int $cents, int $spender, string $refType, int $refId, string $note): array
{
    if (!sdCreditReady() || $cents <= 0) {
        return [false, 'Listing credit isn’t available.', null];
    }
    $pdo = Database::getInstance();
    $pdo->beginTransaction();
    try {
        $a = sdCreditLockAccount($accountId);
        if (!sdCreditOwnerCanPush((string) $a['owner_type'], (int) $a['owner_id'])) {
            $pdo->rollBack();
            return [false, 'Paid listings come with ' . sdCreditPushPlansText() . '.', null];
        }
        if (sdCreditSpendable($a, $spender) < $cents) {
            $pdo->rollBack();
            $asExec = $a['owner_type'] === 'organization' && sdCreditExecContext($spender) !== null;
            if ($asExec && !sdCreditExecAccess($accountId, $spender)) {
                return [false, 'Your dealership hasn’t let you spend its credit. Ask your dealer principal, or use your own credit.', null];
            }
            return [false, 'Not enough credit' . ($asExec ? ' left in your monthly limit' : '') . '.', null];
        }
        [$paid, $promo, $paidAfter, $promoAfter] = sdCreditTake($a, $cents);
        $pdo->prepare("UPDATE credit_accounts SET paid_cents = ?, promo_cents = ? WHERE id = ?")->execute([$paidAfter, $promoAfter, $accountId]);
        $holdId = null;
        if ($kind === 'hold') {
            $pdo->prepare("INSERT INTO credit_holds (account_id, paid_cents, promo_cents, spent_by, ref_type, ref_id, status, created_at) VALUES (?, ?, ?, ?, ?, ?, 'held', NOW())")
                ->execute([$accountId, $paid, $promo, $spender, $refType, $refId]);
            $holdId = (int) $pdo->lastInsertId();
        }
        sdCreditLedgerAdd($accountId, $kind, -$paid, -$promo, $paidAfter, $promoAfter,
            ['hold_id' => $holdId, 'ref_type' => $refType, 'ref_id' => $refId, 'spent_by' => $spender, 'actor_id' => $spender, 'note' => $note]);
        $ledgerId = (int) $pdo->lastInsertId();
        $pdo->commit();
        return [true, '', $kind === 'hold' ? $holdId : $ledgerId];
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('[SalesDesk credit] spend: ' . $e->getMessage());
        return [false, 'That didn’t go through. Please try again.', null];
    }
}

/** The Elite broker accepted: the held credit is spent (the balance already excludes it). */
function sdCreditCaptureHold(int $holdId, ?int $actorId = null): array
{
    return sdCreditCloseHold($holdId, 'charged', $actorId);
}

/** The Elite broker declined or didn't answer: the held credit goes back. */
function sdCreditReleaseHold(int $holdId, ?int $actorId = null): array
{
    return sdCreditCloseHold($holdId, 'released', $actorId);
}

function sdCreditCloseHold(int $holdId, string $to, ?int $actorId): array
{
    if (!sdCreditReady()) {
        return [false, 'Listing credit isn’t available.'];
    }
    $pdo = Database::getInstance();
    $pdo->beginTransaction();
    try {
        $st = $pdo->prepare("SELECT * FROM credit_holds WHERE id = ? FOR UPDATE");
        $st->execute([$holdId]);
        $h = $st->fetch();
        if (!$h || $h['status'] !== 'held') {
            $pdo->rollBack();
            return [false, 'That hold is already closed.'];
        }
        $a = sdCreditLockAccount((int) $h['account_id']);
        $paidAfter  = (int) $a['paid_cents'];
        $promoAfter = (int) $a['promo_cents'];
        $paidDelta = $promoDelta = 0;
        if ($to === 'released') {
            $paidDelta = (int) $h['paid_cents'];
            $promoDelta = (int) $h['promo_cents'];
            $paidAfter += $paidDelta;
            $promoAfter += $promoDelta;
            $pdo->prepare("UPDATE credit_accounts SET paid_cents = ?, promo_cents = ? WHERE id = ?")->execute([$paidAfter, $promoAfter, (int) $a['id']]);
        }
        $pdo->prepare("UPDATE credit_holds SET status = ?, closed_at = NOW() WHERE id = ?")->execute([$to, $holdId]);
        sdCreditLedgerAdd((int) $a['id'], $to === 'released' ? 'release' : 'charge', $paidDelta, $promoDelta, $paidAfter, $promoAfter,
            ['hold_id' => $holdId, 'ref_type' => $h['ref_type'], 'ref_id' => $h['ref_id'] !== null ? (int) $h['ref_id'] : null,
             'spent_by' => $h['spent_by'] !== null ? (int) $h['spent_by'] : null, 'actor_id' => $actorId,
             'note' => $to === 'released' ? null : 'Accepted by the broker']);
        $pdo->commit();
        return [true, ''];
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('[SalesDesk credit] close hold: ' . $e->getMessage());
        return [false, 'That didn’t go through. Please try again.'];
    }
}

/** All accounts with their owner names and balances (Admin → Push credit). */
function sdCreditAllAccounts(int $limit = 200): array
{
    if (!sdCreditReady()) {
        return [];
    }
    $rows = Database::getInstance()->query("SELECT * FROM credit_accounts ORDER BY (paid_cents + promo_cents) DESC, id DESC LIMIT " . max(1, $limit))->fetchAll();
    foreach ($rows as &$r) {
        $r['name']    = sdCreditOwnerName((string) $r['owner_type'], (int) $r['owner_id']);
        $r['balance'] = sdCreditBalance($r);
    }
    return $rows;
}
