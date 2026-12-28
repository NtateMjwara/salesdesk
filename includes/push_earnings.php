<?php
/**
 * SalesDesk — Brokers' push earnings and monthly payouts (paid distribution step 5, 0042).
 * Spec: docs/decisions/paid-distribution.md §Money, "Step 5 as built".
 *
 * Decided by Sfiso (1 Dec 2026):
 *   - Each paid 30-day placement (push_periods) earns the broker its push price minus SalesDesk's 10% platform fee.
 *     It counts as earned the moment the 30 days are paid for (no refunds). If the broker is suspended, they keep the
 *     fee for the days shown (0077, includes/push_credit_back.php); a period already in a payout isn't changed.
 *   - Placements paid with promotional credit earn the same; SalesDesk funds that part.
 *   - Paid once a month into the broker's own bank account, when R500 or more is due. Less carries over.
 *   - Four-eyes: a superadmin can't pay (or retry) a push payout to themselves, or one that includes a car they
 *     pushed (e.g. from a dealer workspace). Recording a bounced EFT moves no money, so it stays allowed.
 *
 * The monthly job (cron/push-payouts-monthly.php, 1st of the month) schedules one payout per broker for what was
 * earned up to the end of the previous month. Superadmins pay it by EFT in Admin → Payouts and record the reference,
 * as with commission, until Stitch pays automatically (step 6). All amounts in cents.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';   // sdSchemaHas(): remembered readiness checks (Dec 2026 audit)

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

const SD_PUSH_FEE_PCT          = 10;      // SalesDesk's platform fee on push fees (as on commission)
const SD_PUSH_PAYOUT_MIN_CENTS = 50000;   // R500 minimum payout

function sdPushEarningsReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $pdo   = Database::getInstance();
            $ready = sdSchemaHas('push_payouts')
                  && sdSchemaHas('push_periods', 'payout_id');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * SalesDesk's fee on listing fees (%): 10 before the new pricing, none once it's live (new pricing, phase 5, 0055:
 * brokers keep the full fee for periods paid after go-live). Periods already recorded keep the fee they were paid with.
 */
function sdPushFeePct(): int
{
    require_once __DIR__ . '/pricing_model.php';
    return sdNewPricingLive() ? 0 : SD_PUSH_FEE_PCT;
}

/** [fee, broker's share] of a push price, in cents. The fee is rounded to the cent. */
function sdPushFeeSplit(int $priceCents): array
{
    $fee = (int) round($priceCents * sdPushFeePct() / 100);
    return [$fee, $priceCents - $fee];
}

/** "November 2026" for "2026-11". */
function sdPushMonthLabel(string $ym): string
{
    $t = strtotime($ym . '-01');
    return $t ? date('F Y', $t) : $ym;
}

/** When the next monthly payout is prepared: the 1st of next month. */
function sdPushNextPayoutDate(?DateTimeImmutable $now = null): DateTimeImmutable
{
    $now ??= new DateTimeImmutable('now');
    return $now->modify('first day of next month')->setTime(0, 0);
}

// ── What a broker sees ───────────────────────────────────────

/**
 * A broker's push earnings at a glance: unpaid (all, and the part earned before this month), on the way (scheduled
 * or failed payouts) and paid to date.
 */
function sdPushEarningsSummary(int $brokerId): array
{
    $out = ['unpaid' => 0, 'unpaid_due' => 0, 'unpaid_periods' => 0, 'on_way' => 0, 'failed' => 0, 'paid' => 0, 'paid_n' => 0, 'any' => false];
    if (!sdPushEarningsReady()) {
        return $out;
    }
    $pdo    = Database::getInstance();
    $cutoff = (new DateTimeImmutable('first day of this month'))->setTime(0, 0)->format('Y-m-d H:i:s');
    $st = $pdo->prepare("
        SELECT COALESCE(SUM(net_cents), 0) AS unpaid,
               COALESCE(SUM(CASE WHEN period_start < ? THEN net_cents ELSE 0 END), 0) AS due,
               COUNT(*) AS n
        FROM push_periods WHERE broker_user_id = ? AND payout_id IS NULL
    ");
    $st->execute([$cutoff, $brokerId]);
    $r = $st->fetch();
    $out['unpaid']         = (int) $r['unpaid'];
    $out['unpaid_due']     = (int) $r['due'];
    $out['unpaid_periods'] = (int) $r['n'];

    $st = $pdo->prepare("
        SELECT COALESCE(SUM(CASE WHEN status IN ('scheduled','processing') THEN net_cents ELSE 0 END), 0) AS on_way,
               COALESCE(SUM(CASE WHEN status = 'failed' THEN net_cents ELSE 0 END), 0) AS failed,
               COALESCE(SUM(CASE WHEN status = 'paid' THEN net_cents ELSE 0 END), 0) AS paid,
               COUNT(CASE WHEN status = 'paid' THEN 1 END) AS paid_n,
               COUNT(*) AS n
        FROM push_payouts WHERE broker_user_id = ?
    ");
    $st->execute([$brokerId]);
    $p = $st->fetch();
    $out['on_way'] = (int) $p['on_way'];
    $out['failed'] = (int) $p['failed'];
    $out['paid']   = (int) $p['paid'];
    $out['paid_n'] = (int) $p['paid_n'];
    $out['any']    = $out['unpaid_periods'] > 0 || (int) $p['n'] > 0;
    return $out;
}

/**
 * A broker's push earnings by the month they were earned (newest first): placements, push fees, the 10% fee, their
 * share, and where the money is (not paid yet, or the payout that pays it).
 */
function sdPushEarningsByMonth(int $brokerId, int $months = 12): array
{
    if (!sdPushEarningsReady()) {
        return [];
    }
    $st = Database::getInstance()->prepare("
        SELECT DATE_FORMAT(pp.period_start, '%Y-%m') AS ym,
               COUNT(*) AS periods,
               SUM(pp.price_cents) AS gross, SUM(pp.fee_cents) AS fee, SUM(pp.net_cents) AS net,
               SUM(pp.payout_id IS NULL) AS unpaid_n,
               SUM(CASE WHEN po.status = 'paid' THEN 1 ELSE 0 END) AS paid_n,
               SUM(CASE WHEN po.status = 'failed' THEN 1 ELSE 0 END) AS failed_n
        FROM push_periods pp
        LEFT JOIN push_payouts po ON po.id = pp.payout_id
        WHERE pp.broker_user_id = ?
        GROUP BY ym
        ORDER BY ym DESC
        LIMIT " . max(1, min(60, $months)) . "
    ");
    $st->execute([$brokerId]);
    return $st->fetchAll();
}

/** A broker's push payouts, newest first. */
function sdPushPayoutsForBroker(int $brokerId, int $limit = 24): array
{
    if (!sdPushEarningsReady()) {
        return [];
    }
    $st = Database::getInstance()->prepare("
        SELECT po.*, ba.bank_name, ba.account_number
        FROM push_payouts po LEFT JOIN bank_accounts ba ON ba.id = po.bank_account_id
        WHERE po.broker_user_id = ?
        ORDER BY po.created_at DESC
        LIMIT " . max(1, min(100, $limit)) . "
    ");
    $st->execute([$brokerId]);
    return $st->fetchAll();
}

// ── The monthly run ──────────────────────────────────────────

/**
 * Schedules a payout for every broker with R500 or more earned before the 1st of this month and not paid out yet.
 * Safe to run again: a broker already scheduled for that month is skipped, and only unpaid periods are picked up.
 * A broker without a bank account is reminded (once a month) and their balance carries over.
 *
 * @return array{0:int,1:array<int,string>} [payouts scheduled, log lines]
 */
function sdPushPayoutsPrepare(?int $actorId = null, ?DateTimeImmutable $now = null): array
{
    if (!sdPushEarningsReady()) {
        return [0, ['Listing fee earnings aren’t set up yet: run database update 0042.']];
    }
    $pdo     = Database::getInstance();
    $now   ??= new DateTimeImmutable('now');
    $cutoffT = $now->modify('first day of this month')->setTime(0, 0);
    $cutoff  = $cutoffT->format('Y-m-d H:i:s');
    $month   = $cutoffT->modify('-1 month')->format('Y-m');
    $label   = sdPushMonthLabel($month);
    $lines   = ['Listing fee payouts for earnings up to ' . $cutoffT->modify('-1 day')->format('j M Y') . ' (' . $label . ').'];

    $st = $pdo->prepare("
        SELECT broker_user_id, SUM(net_cents) AS net
        FROM push_periods
        WHERE payout_id IS NULL AND period_start < ?
        GROUP BY broker_user_id
    ");
    $st->execute([$cutoff]);
    $made = 0; $carried = 0; $carriedCents = 0; $noBank = 0;

    foreach ($st->fetchAll() as $b) {
        $brokerId = (int) $b['broker_user_id'];
        $net      = (int) $b['net'];
        if ($net < SD_PUSH_PAYOUT_MIN_CENTS) {
            $carried++;
            $carriedCents += $net;
            continue;
        }
        $bank = getBrokerBankAccount($brokerId);
        if (!$bank) {
            $noBank++;
            $carriedCents += $net;
            sdPushPayoutRemindBank($brokerId, $net, $cutoff);
            $lines[] = '  broker #' . $brokerId . ': ' . sdPushMoney($net) . ' due but no bank account: reminded, carried over.';
            continue;
        }
        $exists = $pdo->prepare("SELECT id FROM push_payouts WHERE broker_user_id = ? AND period_month = ?");
        $exists->execute([$brokerId, $month]);
        if ($exists->fetchColumn()) {
            $lines[] = '  broker #' . $brokerId . ': already has a payout for ' . $label . '; ' . sdPushMoney($net) . ' carries over.';
            continue;
        }

        try {
            $pdo->beginTransaction();
            $pdo->prepare("INSERT INTO push_payouts (uuid, broker_user_id, period_month, bank_account_id, status, created_by, created_at)
                           VALUES (?, ?, ?, ?, 'scheduled', ?, NOW())")
                ->execute([generateUuidV4(), $brokerId, $month, (int) $bank['id'], $actorId]);
            $payoutId = (int) $pdo->lastInsertId();
            $pdo->prepare("UPDATE push_periods SET payout_id = ? WHERE broker_user_id = ? AND payout_id IS NULL AND period_start < ?")
                ->execute([$payoutId, $brokerId, $cutoff]);
            // The totals come from the rows actually linked, so the payout always adds up to its periods.
            $sum = $pdo->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(price_cents),0) AS gross, COALESCE(SUM(fee_cents),0) AS fee,
                                         COALESCE(SUM(net_cents),0) AS net,
                                         COALESCE(SUM(CASE WHEN price_cents > 0 THEN ROUND(net_cents * promo_cents / price_cents) ELSE 0 END),0) AS promo_net
                                  FROM push_periods WHERE payout_id = ?");
            $sum->execute([$payoutId]);
            $s = $sum->fetch();
            $pdo->prepare("UPDATE push_payouts SET periods = ?, gross_cents = ?, fee_cents = ?, net_cents = ?, promo_net_cents = ? WHERE id = ?")
                ->execute([(int) $s['n'], (int) $s['gross'], (int) $s['fee'], (int) $s['net'], (int) $s['promo_net'], $payoutId]);
            $pdo->commit();
        } catch (Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $lines[] = '  broker #' . $brokerId . ': FAILED to schedule: ' . $ex->getMessage();
            continue;
        }

        writeAuditLog('push_payout.scheduled', 'push_payout', $payoutId, null,
            ['broker_user_id' => $brokerId, 'month' => $month, 'periods' => (int) $s['n'], 'net_cents' => (int) $s['net'],
             'promo_net_cents' => (int) $s['promo_net']], $actorId);
        sdPushPayoutNotify($brokerId, 'Listing fees for ' . $label . ': ' . sdPushMoney((int) $s['net']) . ' on the way',
            'SalesDesk is paying your listing fees into your bank account. You’ll get the EFT reference when it’s paid.');
        $made++;
        $lines[] = '  broker #' . $brokerId . ': ' . sdPushMoney((int) $s['net']) . ' scheduled (' . (int) $s['n'] . ' placements).';
    }

    $lines[] = $made . ' payout' . ($made === 1 ? '' : 's') . ' scheduled. '
        . $carried . ' broker' . ($carried === 1 ? '' : 's') . ' under ' . sdPushMoney(SD_PUSH_PAYOUT_MIN_CENTS)
        . ($noBank ? ', ' . $noBank . ' without a bank account' : '') . '; ' . sdPushMoney($carriedCents) . ' carries over.';
    return [$made, $lines];
}

/** sdCronRun() entry point. */
function sdPushPayoutsRunMonthly(): array
{
    [, $lines] = sdPushPayoutsPrepare(null);
    return $lines;
}

function sdPushMoney(int $cents): string
{
    return formatZAR($cents / 100);   // the same format as commission amounts
}

function sdPushPayoutNotify(int $brokerId, string $title, string $body, string $type = 'push_payout'): void
{
    try {
        Database::getInstance()->prepare("INSERT INTO notifications (user_id, type, title, body, meta, created_at) VALUES (?, ?, ?, ?, ?, NOW())")
            ->execute([$brokerId, $type, $title, $body, json_encode(['link' => '/app/broker/earnings#push'])]);
    } catch (Throwable) {
    }
}

/** One reminder per monthly run to a broker who's owed push fees but hasn't added a bank account. */
function sdPushPayoutRemindBank(int $brokerId, int $net, string $since): void
{
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT 1 FROM notifications WHERE user_id = ? AND type = 'push_payout_bank' AND created_at >= ? LIMIT 1");
    $st->execute([$brokerId, $since]);
    if ($st->fetchColumn()) {
        return;
    }
    sdPushPayoutNotify($brokerId, 'Add your bank account to be paid ' . sdPushMoney($net),
        'You’ve earned listing fees, but SalesDesk has no bank account to pay them into. Add one on your Earnings page; '
        . 'the money waits for you and is paid in the next monthly payout.', 'push_payout_bank');
    sdPushPayoutEmail($brokerId, 'Add your bank account to be paid ' . sdPushMoney($net),
        '<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 16px;">You’ve earned <strong>' . sdPushMoney($net)
        . '</strong> in listing fees, but we have no bank account to pay them into. Add yours on your Earnings page and it’s paid in the next monthly payout. Nothing is lost while you wait.</p>');
}

function sdPushPayoutEmail(int $brokerId, string $subject, string $html): void
{
    try {
        require_once __DIR__ . '/mailer.php';
        $st = Database::getInstance()->prepare("SELECT u.email, p.first_name FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ? AND u.status = 'active'");
        $st->execute([$brokerId]);
        $u = $st->fetch();
        if (!$u || !filter_var((string) $u['email'], FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $name = htmlspecialchars(trim((string) ($u['first_name'] ?? '')) ?: 'there', ENT_QUOTES, 'UTF-8');
        $url  = htmlspecialchars(SITE_URL . '/app/broker/earnings#push', ENT_QUOTES, 'UTF-8');
        $body = '<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 12px;">Hi ' . $name . ',</p>' . $html
              . '<a href="' . $url . '" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">See your earnings</a>';
        sendEmail((string) $u['email'], $subject, $body);
    } catch (Throwable) {
    }
}

// ── Superadmins pay ──────────────────────────────────────────

function sdPushPayoutFind(int $id): ?array
{
    if (!sdPushEarningsReady()) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT * FROM push_payouts WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/**
 * Four-eyes for push payouts: null when $actorId may pay $payoutId, otherwise why not. Nobody pays themselves, and
 * nobody pays out a placement they pushed (a superadmin working in a dealer workspace pushes as that dealership).
 */
function sdPushPayoutBlock(int $payoutId, int $actorId): ?string
{
    $po = sdPushPayoutFind($payoutId);
    if (!$po) {
        return 'That payout doesn’t exist.';
    }
    if ((int) $po['broker_user_id'] === $actorId) {
        return 'This payout is to you, so another superadmin has to pay it (four-eyes rule).';
    }
    $st = Database::getInstance()->prepare("SELECT 1 FROM push_periods pp JOIN car_pushes cp ON cp.id = pp.push_id
                                            WHERE pp.payout_id = ? AND cp.pushed_by = ? LIMIT 1");
    $st->execute([$payoutId, $actorId]);
    if ($st->fetchColumn()) {
        return 'You placed paid listings included in this payout, so another superadmin has to pay it (four-eyes rule).';
    }
    return null;
}

/** Records the EFT: scheduled → paid. 0043: or a Stitch disbursement cleared ($via 'stitch'): processing → paid. */
function sdPushPayoutMarkPaid(int $payoutId, string $reference, int $actorId, string $via = 'manual'): array
{
    $reference = mb_substr(trim($reference), 0, 100);
    $po   = sdPushPayoutFind($payoutId);
    $from = $via === 'stitch' ? 'processing' : 'scheduled';
    if (!$po || $po['status'] !== $from) {
        return [false, 'That payout isn’t waiting to be paid.'];
    }
    if ($reference === '') {
        return [false, 'Enter the EFT reference.'];
    }
    if ($why = sdPushPayoutBlock($payoutId, $actorId)) {
        writeAuditLog('push_payout.four_eyes_blocked', 'push_payout', $payoutId, null, ['attempted' => 'paid'], $actorId);
        return [false, $why];
    }
    $up = Database::getInstance()->prepare("UPDATE push_payouts SET status = 'paid', reference_number = ?, error_message = NULL,
                                            processed_by = ?, processed_at = NOW() WHERE id = ? AND status = ?");
    $up->execute([$reference, $actorId, $payoutId, $from]);
    if ($up->rowCount() !== 1) {
        return [false, 'That payout changed meanwhile. Nothing was recorded.'];
    }
    writeAuditLog('push_payout.paid', 'push_payout', $payoutId, ['status' => $from],
        ['status' => 'paid', 'reference_number' => $reference, 'net_cents' => (int) $po['net_cents'], 'via' => $via], $actorId);
    $amt   = sdPushMoney((int) $po['net_cents']);
    $label = sdPushMonthLabel((string) $po['period_month']);
    sdPushPayoutNotify((int) $po['broker_user_id'], 'Listing fees paid: ' . $amt, 'Your listing fees for ' . $label . ' were paid by EFT, reference ' . $reference . '.');
    sdPushPayoutEmail((int) $po['broker_user_id'], 'Listing fees paid: ' . $amt . ' for ' . $label,
        '<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 16px;">Your listing fees for <strong>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
        . '</strong> were paid into your bank account.</p>'
        . '<table cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;background:#f8faff;border:1px solid #e2e8f0;border-radius:10px;margin:0 0 18px;font-size:13px;">'
        . '<tr><td style="padding:10px 16px;color:#475569;">Listing fees (' . (int) $po['periods'] . ' placements)</td><td style="padding:10px 16px;font-family:monospace;text-align:right;">' . sdPushMoney((int) $po['gross_cents']) . '</td></tr>'
        . ((int) $po['fee_cents'] > 0   // 0055: no fee on periods paid after go-live, so no fee line
            ? '<tr><td style="padding:10px 16px;color:#475569;">SalesDesk fee</td><td style="padding:10px 16px;font-family:monospace;text-align:right;color:#dc2626;">&minus; ' . sdPushMoney((int) $po['fee_cents']) . '</td></tr>' : '')
        . '<tr><td style="padding:12px 16px;font-weight:700;color:#1e293b;">Paid to you</td><td style="padding:12px 16px;font-family:monospace;font-weight:800;text-align:right;color:#15803d;">' . $amt . '</td></tr>'
        . '<tr><td style="padding:10px 16px;color:#475569;">EFT reference</td><td style="padding:10px 16px;font-family:monospace;text-align:right;">' . htmlspecialchars($reference, ENT_QUOTES, 'UTF-8') . '</td></tr></table>'
        . '<p style="font-size:13px;color:#64748b;line-height:1.6;margin:0 0 18px;">Allow 1–2 business days for the EFT to clear.</p>');
    return [true, 'Payout marked as paid. The broker has been told.'];
}

/** The EFT bounced: scheduled → failed (0043: or Stitch's disbursement failed: processing → failed). Moves no money. */
function sdPushPayoutMarkFailed(int $payoutId, string $reason, int $actorId): array
{
    $reason = mb_substr(trim($reason), 0, 255);
    $po = sdPushPayoutFind($payoutId);
    if (!$po || !in_array($po['status'], ['scheduled', 'processing'], true)) {
        return [false, 'That payout isn’t waiting to be paid.'];
    }
    if ($reason === '') {
        return [false, 'Say what went wrong (e.g. the EFT was returned).'];
    }
    Database::getInstance()->prepare("UPDATE push_payouts SET status = 'failed', error_message = ?, processed_by = ?, processed_at = NOW() WHERE id = ?")
        ->execute([$reason, $actorId, $payoutId]);
    writeAuditLog('push_payout.failed', 'push_payout', $payoutId, ['status' => $po['status']], ['status' => 'failed', 'error_message' => $reason], $actorId);
    $amt = sdPushMoney((int) $po['net_cents']);
    sdPushPayoutNotify((int) $po['broker_user_id'], 'Action needed: your listing fee payout didn’t go through',
        'We couldn’t pay ' . $amt . ' into your bank account. Check your bank details on your Earnings page; we’ll try again.', 'payout_failed');
    sdPushPayoutEmail((int) $po['broker_user_id'], 'Action needed: your listing fee payout didn’t go through',
        '<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 16px;">We couldn’t pay <strong>' . $amt
        . '</strong> in listing fees into your bank account. Please check your bank details on your Earnings page. Once they’re right, we’ll pay it again.</p>');
    return [true, 'Payout marked as failed. The broker has been asked to check their bank details.'];
}

/** failed → scheduled again, into the broker's current bank account. */
function sdPushPayoutRetry(int $payoutId, int $actorId): array
{
    $po = sdPushPayoutFind($payoutId);
    if (!$po || $po['status'] !== 'failed') {
        return [false, 'Only a failed payout can be tried again.'];
    }
    if ($why = sdPushPayoutBlock($payoutId, $actorId)) {
        writeAuditLog('push_payout.four_eyes_blocked', 'push_payout', $payoutId, null, ['attempted' => 'retry'], $actorId);
        return [false, $why];
    }
    $bank = getBrokerBankAccount((int) $po['broker_user_id']);
    if (!$bank) {
        return [false, 'The broker has no bank account on file yet.'];
    }
    Database::getInstance()->prepare("UPDATE push_payouts SET status = 'scheduled', bank_account_id = ?, retry_count = retry_count + 1,
                                      processed_by = NULL, processed_at = NULL" . (sdPushPayoutStitchCols() ? ", provider = 'manual', provider_ref = NULL, provider_status = NULL" : '') . "
                                      WHERE id = ? AND status = 'failed'")
        ->execute([(int) $bank['id'], $payoutId]);
    writeAuditLog('push_payout.retry_scheduled', 'push_payout', $payoutId, ['status' => 'failed', 'bank_account_id' => $po['bank_account_id']],
        ['status' => 'scheduled', 'bank_account_id' => (int) $bank['id']], $actorId);
    return [true, 'Payout scheduled again, into the broker’s current bank account.'];
}

/** 0043: push_payouts has the Stitch columns? */
function sdPushPayoutStitchCols(): bool
{
    static $has = null;
    if ($has === null) {
        $has = sdSchemaHas('push_payouts', 'provider');
    }
    return $has;
}

// ── What superadmins see ─────────────────────────────────────

/** Push payouts in a status (scheduled, failed, or paid in the last 30 days), with the broker and bank. */
function sdPushPayoutsAdmin(string $status): array
{
    if (!sdPushEarningsReady() || !in_array($status, ['scheduled', 'processing', 'failed', 'paid'], true)) {
        return [];
    }
    $where = $status === 'paid' ? "po.status = 'paid' AND po.processed_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)" : 'po.status = ?';
    $st = Database::getInstance()->prepare("
        SELECT po.*, u.email AS broker_email, pr.first_name, pr.last_name, ba.bank_name, ba.account_number
        FROM push_payouts po
        JOIN users u ON u.id = po.broker_user_id
        LEFT JOIN profiles pr ON pr.user_id = po.broker_user_id
        LEFT JOIN bank_accounts ba ON ba.id = po.bank_account_id
        WHERE {$where}
        ORDER BY " . ($status === 'paid' ? 'po.processed_at DESC' : 'po.created_at ASC') . "
        LIMIT 200
    ");
    $st->execute($status === 'paid' ? [] : [$status]);
    return $st->fetchAll();
}

/** Totals for Admin → Payouts. */
function sdPushPayoutTotals(): array
{
    $out = ['scheduled' => 0, 'scheduled_n' => 0, 'failed_n' => 0, 'paid_30d' => 0, 'carry' => 0, 'carry_n' => 0, 'month' => 0, 'fees_30d' => 0];
    if (!sdPushEarningsReady()) {
        return $out;
    }
    $pdo = Database::getInstance();
    $r = $pdo->query("
        SELECT COALESCE(SUM(CASE WHEN status = 'scheduled' THEN net_cents END), 0) AS s,
               COUNT(CASE WHEN status = 'scheduled' THEN 1 END) AS sn,
               COUNT(CASE WHEN status = 'failed' THEN 1 END) AS fn,
               COALESCE(SUM(CASE WHEN status = 'paid' AND processed_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) THEN net_cents END), 0) AS p
        FROM push_payouts
    ")->fetch();
    $out['scheduled']   = (int) $r['s'];
    $out['scheduled_n'] = (int) $r['sn'];
    $out['failed_n']    = (int) $r['fn'];
    $out['paid_30d']    = (int) $r['p'];

    $cutoff = (new DateTimeImmutable('first day of this month'))->setTime(0, 0)->format('Y-m-d H:i:s');
    $c = $pdo->prepare("
        SELECT COALESCE(SUM(CASE WHEN period_start < ? THEN net_cents END), 0) AS carry,
               COUNT(DISTINCT CASE WHEN period_start < ? THEN broker_user_id END) AS carry_n,
               COALESCE(SUM(CASE WHEN period_start >= ? THEN net_cents END), 0) AS month
        FROM push_periods WHERE payout_id IS NULL
    ");
    $c->execute([$cutoff, $cutoff, $cutoff]);
    $c = $c->fetch();
    $out['carry']   = (int) $c['carry'];
    $out['carry_n'] = (int) $c['carry_n'];
    $out['month']   = (int) $c['month'];
    $out['fees_30d'] = (int) $pdo->query("SELECT COALESCE(SUM(fee_cents), 0) FROM push_periods WHERE period_start >= DATE_SUB(NOW(), INTERVAL 30 DAY)")->fetchColumn();
    return $out;
}
