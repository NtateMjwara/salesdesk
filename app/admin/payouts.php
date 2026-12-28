<?php
/**
 * SalesDesk — Admin: Payout Dashboard
 * T1 owns this file.
 *
 * This is the manual EFT control centre for MVP.
 *
 * Sections:
 *   1. Pending commissions — awaiting admin approval
 *   2. Scheduled payouts  — approved and ready to pay
 *   3. Failed payouts     — need retry or investigation
 *   4. Recent paid        — last 30 days, read-only
 *
 * Guards: requireRole('admin'), validateCSRF() on all writes.
 * 0014: every action is superadmin-only and needs a fresh step-up code
 * (app/admin/confirm). Admins get a READ-ONLY view limited to the
 * commissions and payouts of the dealerships / orgs they manage.
 * Every state change goes through transitionCommissionStatus()
 * which enforces valid transitions and writes audit_logs.
 *
 * 0083: brokers are paid by EFT from the Pay page (/app/admin/payout-pay), the only place that shows a full account
 * number. It opens once bank account numbers are encrypted (/app/admin/payout-setup). Spec: docs/decisions/broker-payouts.md.
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/account_payments.php';   // 0079: account numbers as references
require_once '../../includes/ui.php';
require_once '../../includes/mailer.php';
require_once '../../includes/response.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/push_earnings.php';   // 0042: brokers' push fee payouts (monthly)
require_once '../../includes/payouts.php';         // 0043: paid / failed, shared with Stitch
require_once '../../includes/stitch_payouts.php';  // 0043: pay brokers through Stitch

applyCachePolicy('auth');
requireRole('admin');

$pdo     = Database::getInstance();
$adminId = (int) $_SESSION['user_id'];
$canAct  = isSuperadmin($adminId);                       // 0014
[$commScope, $commScopeParams] = adminCommissionScopeSql($adminId, 'c');
[$closerCols, $closerJoin]     = sdCloserSql('c');       // 0016: who closed each deal
$closerCols .= sdPhase3Ready() ? ', c.dealer_confirmation' : ", 'not_required' AS dealer_confirmation";   // 0017
$closerCols .= sdStitchReady() ? ', c.dealer_paid_at, c.dealer_paid_reference' : ', NULL AS dealer_paid_at, NULL AS dealer_paid_reference';   // 0043
$stitchPay   = $canAct && sdStitchPayoutsOn();   // 0043: "Pay with Stitch"
$dealerPaysFirst = sdStitchReady();             // 0083: commissions.dealer_paid_at exists, so the rule can be checked
$payCols     = sdStitchReady() ? 'p.status AS payout_status, p.provider, p.provider_status' : "p.status AS payout_status, 'manual' AS provider, NULL AS provider_status";

// 0083: brokers can be paid once their bank account numbers are encrypted.
$payoutsOff = sdPayoutsOffReason();

// ── POST handler ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = $_POST['action'] ?? '';

    // 0014: money moves are superadmin-only, behind a fresh confirmation.
    if (!$canAct) {
        $_SESSION['flash_error'] = 'Only a superadmin can approve or pay out commissions.';
        redirect('/app/admin/payouts.php');
    }
    sdRequireStepUp('/app/admin/payouts.php');

    // 0016 four-eyes: the person who closed a deal can't approve, pay out or
    // retry its commission. (transitionCommissionStatus() enforces this too.)
    $fourEyesStatus = match ($action) {
        'approve_commission' => 'approved',
        'mark_paid'          => 'paid',
        'settle_platform'    => 'paid',
        'retry_payout'       => 'scheduled',
        'schedule_payout'    => 'scheduled',    // 0083
        'stitch_pay'         => 'processing',   // 0043
        default              => null,
    };
    if ($fourEyesStatus !== null
        && ($why = sdConfirmationBlock((int) ($_POST['commission_id'] ?? 0), $fourEyesStatus))) {   // 0017
        $_SESSION['flash_error'] = $why;
        redirect('/app/admin/payouts.php');
    }
    if ($fourEyesStatus !== null
        && ($why = sdFourEyesViolation((int) ($_POST['commission_id'] ?? 0), $adminId, $fourEyesStatus))) {
        writeAuditLog('commission.four_eyes_blocked', 'commission', (int) ($_POST['commission_id'] ?? 0),
            null, ['attempted' => $action], $adminId);
        $_SESSION['flash_error'] = $why;
        redirect('/app/admin/payouts.php');
    }

    // ── 0043: pay a broker through Stitch ─────────────────────
    if ($action === 'stitch_pay' || $action === 'push_stitch_pay') {
        if ($payoutsOff) {
            $_SESSION['flash_error'] = $payoutsOff;
        } else {
            [$ok, $msg] = $action === 'stitch_pay'
                ? sdStitchSendCommissionPayout((int) ($_POST['payout_id'] ?? 0), $adminId)
                : sdStitchSendPushPayout((int) ($_POST['push_payout_id'] ?? 0), $adminId);
            $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        }
        redirect('/app/admin/payouts.php' . ($action === 'push_stitch_pay' ? '#push' : '#scheduled'));
    }

    // ── 0042: push fee payouts (monthly, from R500) ───────────
    // Four-eyes here: nobody pays a payout to themselves or one that includes cars they pushed (sdPushPayoutBlock()).
    if (str_starts_with($action, 'push_')) {
        $ppId = (int) ($_POST['push_payout_id'] ?? 0);
        if ($action === 'push_prepare') {
            [$made, $lines] = sdPushPayoutsPrepare($adminId);
            [$ok, $msg] = [true, $made ? $made . ' listing fee payout' . ($made === 1 ? '' : 's') . ' scheduled. ' . end($lines)
                                       : 'No new listing fee payouts. ' . end($lines)];
        } elseif ($action === 'push_mark_paid') {
            if (!$payoutsOff && !sdPushPayoutBlock($ppId, $adminId) && trim((string) ($_POST['reference_number'] ?? '')) !== '') {
                sdPayoutPaidInto('listing', $ppId, (int) ($_POST['bank_account_id'] ?? 0));
            }
            [$ok, $msg] = $payoutsOff ? [false, $payoutsOff] : sdPushPayoutMarkPaid($ppId, (string) ($_POST['reference_number'] ?? ''), $adminId);
        } elseif ($action === 'push_mark_failed') {
            [$ok, $msg] = sdPushPayoutMarkFailed($ppId, (string) ($_POST['error_message'] ?? ''), $adminId);
        } elseif ($action === 'push_retry') {
            [$ok, $msg] = sdPushPayoutRetry($ppId, $adminId);
        } else {
            [$ok, $msg] = [false, 'Unknown action.'];
        }
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect('/app/admin/payouts.php#push');
    }

    // ── Approve commission ────────────────────────────────────
    if ($action === 'approve_commission') {
        $commissionId = (int) ($_POST['commission_id'] ?? 0);
        if ($commissionId > 0) {
            $ok = transitionCommissionStatus($commissionId, 'approved', $adminId, 'Admin approved via payout dashboard');
            if ($ok) {
                $commission = getCommissionById($commissionId);
                if ($commission && $commission['broker_id'] === null) {
                    // Platform sale: nobody to pay out. It's paid once the dealer settles the invoice.
                    $_SESSION['flash_ok'] = 'Approved. This is a platform sale (no broker): mark it settled under '
                        . '“Platform sales” once the dealer has paid the invoice.';
                } elseif ($commission) {
                    [, $msg] = sdCommissionSchedule($commissionId, $adminId);   // 0083: or waits for the broker's bank account
                    $_SESSION['flash_ok'] = 'Commission approved. ' . $msg;
                }
            } else {
                $_SESSION['flash_error'] = "Could not approve commission — invalid state transition.";
            }
        }
        redirect('/app/admin/payouts.php');
    }

    // ── Platform sale: the dealer paid the invoice ────────────
    if ($action === 'settle_platform') {
        $commissionId = (int) ($_POST['commission_id'] ?? 0);
        $reference    = mb_substr(trim($_POST['reference_number'] ?? ''), 0, 100);
        $commission   = $commissionId > 0 ? getCommissionById($commissionId) : false;
        if (!$commission || $commission['broker_id'] !== null || $reference === '') {
            $_SESSION['flash_error'] = 'Enter the dealer’s payment reference for a platform sale.';
        } elseif (transitionCommissionStatus($commissionId, 'paid', $adminId, "Dealer invoice settled: {$reference}")) {
            $_SESSION['flash_ok'] = 'Platform sale marked as settled.';
        } else {
            $_SESSION['flash_error'] = 'Could not mark it settled — it has to be approved first.';
        }
        redirect('/app/admin/payouts.php');
    }

    // ── Mark payout paid ─────────────────────────────────────
    if ($action === 'mark_paid') {
        // 0043: the same steps a Stitch disbursement uses when it clears (includes/payouts.php).
        $payoutId = (int) ($_POST['payout_id'] ?? 0);
        $reference = trim((string) ($_POST['reference_number'] ?? ''));
        $view = sdPayoutView('commission', $payoutId);
        if ($view && $reference !== '' && !sdPayoutPayBlock($view, $adminId)) {
            sdPayoutPaidInto('commission', $payoutId, (int) ($_POST['bank_account_id'] ?? 0));
        }
        [$ok, $msg] = sdCommissionPayoutPaid($payoutId, (int) ($_POST['commission_id'] ?? 0), $reference, $adminId, 'manual');
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect('/app/admin/payouts.php');
    }

    // ── Retry failed payout ───────────────────────────────────
    if ($action === 'retry_payout') {
        [$ok, $msg] = sdCommissionPayoutRetry((int) ($_POST['commission_id'] ?? 0), $adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect('/app/admin/payouts.php');
    }

    // ── 0083: an approved commission that was waiting for the broker's bank account ──
    if ($action === 'schedule_payout') {
        [$ok, $msg] = sdCommissionSchedule((int) ($_POST['commission_id'] ?? 0), $adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect('/app/admin/payouts.php');
    }

    // ── Mark payout failed (EFT bounced / returned) ───────────
    // Admin records when an EFT comes back so the broker is
    // notified and the payout enters the retry queue.
    if ($action === 'mark_failed') {
        [$ok, $msg] = sdCommissionPayoutFailed((int) ($_POST['payout_id'] ?? 0), (int) ($_POST['commission_id'] ?? 0),
            (string) ($_POST['error_message'] ?? ''), $adminId);
        $_SESSION['flash_error'] = $msg;   // shown as a warning either way, as before
        redirect('/app/admin/payouts.php');
    }
}

// ── GET: load dashboard data ─────────────────────────────────

// 1. Pending commissions (status = pending).
$pendingCommStmt = $pdo->prepare("
    SELECT
        {$closerCols},
        c.id, c.uuid, c.gross_amount, c.platform_fee, c.net_amount, c.created_at,
        l.uuid          AS lead_uuid,
        l.buyer_name,
        cars.make, cars.model, cars.year,
        bu.email        AS broker_email,
        bp.first_name   AS broker_first,
        bp.last_name    AS broker_last,
        d.company_name  AS dealer_company,
        o.name          AS org_name
    FROM commissions c
    JOIN leads l    ON l.id = c.lead_id
    JOIN cars       ON cars.id = l.car_id
    LEFT JOIN users bu   ON bu.id = c.broker_id
    LEFT JOIN profiles bp ON bp.user_id = c.broker_id
    JOIN dealers d  ON d.id = c.dealer_id
    LEFT JOIN organizations o ON o.id = c.organization_id
    {$closerJoin}
    WHERE c.status = 'pending' AND {$commScope}
      AND (c.broker_id IS NULL OR bu.id IS NOT NULL)
    ORDER BY c.created_at ASC
");
$pendingCommStmt->execute($commScopeParams);
$pendingCommissions = $pendingCommStmt->fetchAll();

// 1b. Platform sales (no broker), approved and waiting for the dealer's payment.
$platformDueStmt = $pdo->prepare("
    SELECT
        {$closerCols},
        c.id, c.dealer_id, c.gross_amount, c.approved_at, c.created_at,
        cars.make, cars.model, cars.year,
        d.company_name AS dealer_company
    FROM commissions c
    JOIN leads l   ON l.id = c.lead_id
    JOIN cars      ON cars.id = l.car_id
    JOIN dealers d ON d.id = c.dealer_id
    {$closerJoin}
    WHERE c.status = 'approved' AND c.broker_id IS NULL AND {$commScope}
    ORDER BY c.approved_at ASC
");
$platformDueStmt->execute($commScopeParams);
$platformDue = $platformDueStmt->fetchAll();

// 1c. 0083: approved, but the broker has no bank account to schedule the payout into.
$noBankStmt = $pdo->prepare("
    SELECT {$closerCols}, c.id, c.net_amount, c.approved_at, bu.email AS broker_email, bp.first_name AS broker_first, bp.last_name AS broker_last,
           cars.make, cars.model, cars.year,
           EXISTS (SELECT 1 FROM bank_accounts ba WHERE ba.user_id = c.broker_id AND ba.is_primary = 1 AND ba.organization_id IS NULL) AS has_bank
    FROM commissions c
    JOIN leads l ON l.id = c.lead_id
    JOIN cars ON cars.id = l.car_id
    JOIN users bu ON bu.id = c.broker_id
    LEFT JOIN profiles bp ON bp.user_id = c.broker_id
    {$closerJoin}
    WHERE c.status = 'approved' AND {$commScope}
    ORDER BY c.approved_at ASC
");
$noBankStmt->execute($commScopeParams);
$waitingBank = $noBankStmt->fetchAll();

// 2. Scheduled payouts.
$scheduledStmt = $pdo->prepare("
    SELECT
        {$closerCols},
        p.id AS payout_id, p.amount, p.scheduled_at, p.retry_count,
        p.idempotency_key, {$payCols},
        c.id AS commission_id, c.status AS commission_status,
        c.gross_amount, c.net_amount,
        ba.bank_name,
        ba.account_number,
        bu.email AS broker_email,
        bp.first_name AS broker_first,
        bp.last_name  AS broker_last,
        c.broker_id, c.organization_id, c.dealer_id,
        o.name AS org_name,
        cars.make, cars.model, cars.year
    FROM payouts p
    JOIN commissions c  ON c.id = p.commission_id
    JOIN bank_accounts ba ON ba.id = p.bank_account_id
    JOIN users bu       ON bu.id = p.broker_id
    JOIN profiles bp    ON bp.user_id = p.broker_id
    JOIN leads l        ON l.id = c.lead_id
    JOIN cars           ON cars.id = l.car_id
    LEFT JOIN organizations o ON o.id = p.organization_id
    {$closerJoin}
    WHERE p.status IN ('scheduled', 'processing') AND {$commScope}   -- 0043: processing = sent to Stitch
    ORDER BY p.status = 'processing', p.scheduled_at ASC
");
$scheduledStmt->execute($commScopeParams);
$scheduledPayouts = $scheduledStmt->fetchAll();

// 3. Failed payouts.
$failedStmt = $pdo->prepare("
    SELECT
        {$closerCols},
        p.id AS payout_id, p.amount, p.error_message, p.retry_count, p.created_at,
        c.id AS commission_id, c.broker_id, c.organization_id,
        bu.email AS broker_email,
        cars.make, cars.model, cars.year,
        o.name AS org_name
    FROM payouts p
    JOIN commissions c ON c.id = p.commission_id
    JOIN users bu      ON bu.id = p.broker_id
    JOIN leads l       ON l.id = c.lead_id
    JOIN cars          ON cars.id = l.car_id
    LEFT JOIN organizations o ON o.id = p.organization_id
    {$closerJoin}
    WHERE p.status = 'failed' AND c.status = 'failed' AND {$commScope}
      AND NOT EXISTS (SELECT 1 FROM payouts p2 WHERE p2.commission_id = p.commission_id AND p2.id > p.id)   -- 0083: the latest attempt only
    ORDER BY p.created_at DESC
    LIMIT 50
");
$failedStmt->execute($commScopeParams);
$failedPayouts = $failedStmt->fetchAll();

// 4. Recent paid (last 30 days).
$recentPaidStmt = $pdo->prepare("
    SELECT
        {$closerCols},
        p.id AS payout_id, p.amount, p.reference_number, p.processed_at,
        bu.email AS broker_email,
        cars.make, cars.model, cars.year
    FROM payouts p
    JOIN commissions c ON c.id = p.commission_id
    JOIN users bu      ON bu.id = p.broker_id
    JOIN leads l       ON l.id = c.lead_id
    JOIN cars          ON cars.id = l.car_id
    {$closerJoin}
    WHERE p.status = 'paid'
      AND p.processed_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
      AND {$commScope}
    ORDER BY p.processed_at DESC
    LIMIT 50
");
$recentPaidStmt->execute($commScopeParams);
$recentPaid = $recentPaidStmt->fetchAll();

// ── Totals for dashboard header ───────────────────────────────
$totalsStmt = $pdo->prepare("
    SELECT
        SUM(CASE WHEN c.status='pending'   AND c.broker_id IS NOT NULL THEN c.net_amount ELSE 0 END) AS pending_value,
        SUM(CASE WHEN c.status='scheduled' THEN c.net_amount ELSE 0 END) AS scheduled_value,
        SUM(CASE WHEN c.status='paid' AND c.broker_id IS NOT NULL AND c.paid_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)
                 THEN c.net_amount ELSE 0 END) AS paid_30d_value,
        COUNT(CASE WHEN c.status='pending'   THEN 1 END) AS pending_count,
        COUNT(CASE WHEN c.status='scheduled' THEN 1 END) AS scheduled_count,
        COUNT(CASE WHEN c.status='failed'    THEN 1 END) AS failed_count
    FROM commissions c
    WHERE {$commScope}
");
$totalsStmt->execute($commScopeParams);
$totals = $totalsStmt->fetch();

// 0042: push fee payouts. Platform-wide (they aren't tied to a dealership), so superadmins only.
$pushPayoutsOn = $canAct && sdPushEarningsReady();
$pushTotals    = $pushPayoutsOn ? sdPushPayoutTotals() : [];
$pushScheduled = $pushPayoutsOn ? sdPushPayoutsAdmin('scheduled') : [];
$pushSending   = $pushPayoutsOn ? sdPushPayoutsAdmin('processing') : [];   // 0043: sent to Stitch
$pushFailed    = $pushPayoutsOn ? sdPushPayoutsAdmin('failed') : [];
$pushPaid      = $pushPayoutsOn ? sdPushPayoutsAdmin('paid') : [];
$ppName = static fn(array $r): string => trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')) ?: (string) $r['broker_email'];

// ── Render ────────────────────────────────────────────────────
ob_start();
?>
<?= sdUiPageHeader('Payouts', $canAct ? 'Approve commissions, pay brokers and settle platform sales. Whoever closed a deal can’t approve or pay it.' : 'Commissions and payouts for the dealerships and organisations you manage.') ?>

<?php if (!$canAct): ?>
<div class="adm-viewnote"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div><strong>Read-only view.</strong> You're seeing commissions and payouts for the dealerships and
    organisations you manage. Approving and paying out is done by a SalesDesk superadmin.</div></div>
<?php endif; ?>

<?php if ($canAct && $payoutsOff): /* 0083 */ ?>
<div class="adm-viewnote"><i class="fa-solid fa-lock" aria-hidden="true"></i><div><strong><?= sdUiE($payoutsOff) ?></strong>
    You can approve commissions, and payouts wait here until then.
    <a href="/app/admin/payout-setup"><?= in_array(sdBankCryptState(), ['no_key', 'wrong_key'], true) ? 'See how to fix it' : 'Turn on paying brokers' ?></a></div></div>
<?php elseif ($canAct && getPlatformConfig('bank_key_backup', '') === ''): ?>
<div class="adm-viewnote"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div><strong>Save a copy of the bank details key.</strong>
    If the server lost it, every broker would have to add their bank account again. <a href="/app/admin/payout-setup">See how</a></div></div>
<?php endif; ?>

<div class="ui-stats">
  <?= sdUiStat(formatZAR((float) ($totals['pending_value'] ?? 0)), 'Waiting for approval', (int) $totals['pending_count'] . ' commission' . ((int) $totals['pending_count'] === 1 ? '' : 's'), '#pending') ?>
  <?= sdUiStat(formatZAR((float) ($totals['scheduled_value'] ?? 0)), 'Scheduled to pay', (int) $totals['scheduled_count'] . ' payout' . ((int) $totals['scheduled_count'] === 1 ? '' : 's'), '#scheduled') ?>
  <?= sdUiStat((string) (int) $totals['failed_count'], 'Failed payouts', (int) $totals['failed_count'] ? 'Need action' : 'None', (int) $totals['failed_count'] ? '#failed' : null, (int) $totals['failed_count'] ? 'red' : '') ?>
  <?= sdUiStat(formatZAR((float) ($totals['paid_30d_value'] ?? 0)), 'Paid in 30 days') ?>
</div>

<!-- ══════════════════════════════════
     SECTION 1: Pending commissions
     ══════════════════════════════════ -->
<h2 class="ui-section-title" id="pending">Pending commissions <span class="adm-count"><?= count($pendingCommissions) ?></span></h2>

<?php if (empty($pendingCommissions)): ?>
<?= sdUiEmpty('No commissions waiting for approval.', '', [], 'fa-solid fa-circle-check', 'done') ?>
<?php else: ?>
<div class="ui-table-wrap">
  <table class="ui-table">
    <thead>
      <tr>
        <th>Vehicle</th>
        <th>Broker</th>
        <th>Via</th>
        <th>Dealer</th>
        <th>Gross</th>
        <th>Fee</th>
        <th>Net payable</th>
        <th>Submitted</th>
        <th>Action</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($pendingCommissions as $c): ?>
    <tr>
      <td><?= htmlspecialchars("{$c['year']} {$c['make']} {$c['model']}") ?>
        <div><?= sdClosedByBadge($c, $adminId) ?></div></td>
      <td><?= $c['broker_email'] === null
          ? '<strong>Platform sale</strong><div class="adm-sub">No broker: the full commission is SalesDesk’s</div>'
          : htmlspecialchars(trim("{$c['broker_first']} {$c['broker_last']}") ?: $c['broker_email']) ?></td>
      <td><?= $c['org_name'] ? htmlspecialchars($c['org_name']) : '—' ?></td>
      <td><?= htmlspecialchars($c['dealer_company']) ?>
        <?php if (!empty($c['dealer_paid_at'])): /* 0043 */ ?><div><?= sdUiPill('paid', 'Dealer paid') ?></div><?php endif; ?></td>
      <td class="is-num"><?= formatZAR((float)$c['gross_amount']) ?></td>
      <td class="is-num"><?= formatZAR((float)$c['platform_fee']) ?></td>
      <td class="is-num"><?= $c['broker_email'] === null
          ? '<span class="adm-sub">Not paid out</span>' : formatZAR((float)$c['net_amount']) ?></td>
      <td><?= date('d M Y', strtotime($c['created_at'])) ?></td>
      <td>
        <?php $iClosedIt = (int) ($c['closed_by_user_id'] ?? 0) === $adminId; ?>
        <?php if (($c['dealer_confirmation'] ?? '') === 'pending'): ?>
        <?= sdUiPill('pending', 'Awaiting dealer confirmation') ?>
        <?php elseif ($canAct && $iClosedIt): ?>
        <span class="adm-sub" title="Four-eyes rule">You closed this deal — another superadmin approves it</span>
        <?php elseif ($canAct): ?>
        <form method="POST">
          <?= csrf_hidden_field() ?>
          <input type="hidden" name="action" value="approve_commission">
          <input type="hidden" name="commission_id" value="<?= $c['id'] ?>">
          <button class="ui-btn ui-btn--primary" type="submit" <?= sdUiConfirmAttrs('Approve this commission?', 'A payout to the broker is scheduled.', 'Approve', false) ?>>Approve</button>
        </form>
        <?php else: ?><span class="adm-sub">Superadmin</span><?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════
     SECTION 1b: Platform sales awaiting the dealer's payment
     ══════════════════════════════════ -->
<?php if (!empty($platformDue)): ?>
<h2 class="ui-section-title">Platform sales: awaiting dealer payment <span class="adm-count"><?= count($platformDue) ?></span></h2>
<p class="adm-sub adm-gap">Approved sales with no broker. Nothing is paid out: mark each one settled when the dealer’s
  invoice payment comes in.</p>
<div class="ui-table-wrap adm-gap">
  <table class="ui-table">
    <thead>
      <tr><th>Vehicle</th><th>Dealer</th><th>Invoice amount</th><th>Approved</th><th>Payment reference</th></tr>
    </thead>
    <tbody>
    <?php foreach ($platformDue as $pd): ?>
    <tr>
      <td><?= htmlspecialchars("{$pd['year']} {$pd['make']} {$pd['model']}") ?><div><?= sdClosedByBadge($pd, $adminId) ?></div></td>
      <td><?= htmlspecialchars($pd['dealer_company']) ?>
        <?php if (!empty($pd['dealer_paid_at'])): /* 0043 */ ?><div><?= sdUiPill('paid', 'Paid ' . date('j M', strtotime((string) $pd['dealer_paid_at']))) ?></div><?php endif; ?></td>
      <td class="adm-mono"><?= formatZAR((float) $pd['gross_amount']) ?></td>
      <td class="adm-sub"><?= $pd['approved_at'] ? date('d M Y', strtotime($pd['approved_at'])) : '—' ?></td>
      <td>
        <?php if ($canAct && (int) ($pd['closed_by_user_id'] ?? 0) === $adminId): ?>
        <span class="adm-sub" title="Four-eyes rule">You closed this deal — another superadmin settles it</span>
        <?php elseif ($canAct && sdAccountsReady() && empty($pd['dealer_paid_at'])): /* 0079: recorded on the dealership's account, which settles this */ ?>
        <a class="ui-btn ui-btn--secondary" href="/app/admin/payments-account?n=<?= urlencode(sdPayReferenceDealer((int) $pd['dealer_id'])) ?>&amp;target=commission:<?= (int) $pd['id'] ?>#record">Record payment</a>
        <?php elseif ($canAct): ?>
        <form method="POST">
          <?= csrf_hidden_field() ?>
          <input type="hidden" name="action" value="settle_platform">
          <input type="hidden" name="commission_id" value="<?= (int) $pd['id'] ?>">
          <label class="sr-only" for="settleRef<?= (int) $pd['id'] ?>">Payment reference</label>
          <input class="ui-input" id="settleRef<?= (int) $pd['id'] ?>" name="reference_number" maxlength="100"
                 required placeholder="Dealer's EFT reference" value="<?= htmlspecialchars((string) ($pd['dealer_paid_reference'] ?? '')) ?>">
          <button class="ui-btn ui-btn--secondary" type="submit">Mark settled</button>
        </form>
        <?php else: ?><span class="adm-sub">Superadmin</span><?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════
     SECTION 1c: Approved, no bank account yet (0083)
     ══════════════════════════════════ -->
<?php if ($waitingBank): ?>
<h2 class="ui-section-title" id="nobank">Approved: waiting for a bank account <span class="adm-count"><?= count($waitingBank) ?></span></h2>
<p class="adm-sub adm-gap">These brokers haven’t added a bank account. Each payout is scheduled by itself when they do.</p>
<div class="ui-table-wrap adm-gap">
  <table class="ui-table">
    <thead><tr><th>Broker</th><th>Vehicle</th><th>Net payable</th><th>Approved</th><th>Action</th></tr></thead>
    <tbody>
    <?php foreach ($waitingBank as $w): ?>
    <tr>
      <td><?= htmlspecialchars(trim("{$w['broker_first']} {$w['broker_last']}") ?: $w['broker_email']) ?><div class="adm-sub"><?= htmlspecialchars($w['broker_email']) ?></div></td>
      <td><?= htmlspecialchars("{$w['year']} {$w['make']} {$w['model']}") ?></td>
      <td class="is-num"><?= formatZAR((float) $w['net_amount']) ?></td>
      <td><?= $w['approved_at'] ? date('d M Y', strtotime($w['approved_at'])) : '—' ?></td>
      <td><?= !$canAct ? '<span class="adm-sub">Superadmin</span>'
          : ((int) ($w['closed_by_user_id'] ?? 0) === $adminId && $w['has_bank'] ? '<span class="adm-sub" title="Four-eyes rule">You closed this deal — another superadmin schedules it</span>'
          : sdUiPostButton($w['has_bank'] ? 'Schedule payout' : 'Remind them', [CSRF_TOKEN_NAME => generateCSRFToken(), 'action' => 'schedule_payout', 'commission_id' => (int) $w['id']], 'secondary')) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════
     SECTION 2: Scheduled payouts
     ══════════════════════════════════ -->
<h2 class="ui-section-title" id="scheduled">Scheduled payouts <span class="adm-count"><?= count($scheduledPayouts) ?></span></h2>

<?php if (empty($scheduledPayouts)): ?>
<?= sdUiEmpty('No payouts scheduled.', 'Approved commissions show up here, ready to pay.', [], 'fa-solid fa-circle-check', 'done') ?>
<?php else: ?>
<div class="ui-table-wrap">
  <table class="ui-table">
    <thead>
      <tr>
        <th>Broker / Org</th>
        <th>Vehicle</th>
        <th>Bank</th>
        <th>Amount</th>
        <th>Scheduled</th>
        <th>Pay</th>
        <th><span class="sr-only">More</span></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($scheduledPayouts as $p): ?>
    <tr>
      <td>
        <div><?= htmlspecialchars(trim("{$p['broker_first']} {$p['broker_last']}")) ?></div>
        <?php if ($p['org_name']): ?>
        <div class="adm-sub">via <?= htmlspecialchars($p['org_name']) ?></div>
        <?php endif; ?>
        <div class="adm-sub"><?= htmlspecialchars($p['broker_email']) ?></div>
        <div><?= sdClosedByBadge($p, $adminId) ?></div>
      </td>
      <td><?= htmlspecialchars("{$p['year']} {$p['make']} {$p['model']}") ?></td>
      <td>
        <?= htmlspecialchars($p['bank_name']) ?><br>
        <span class="adm-sub">
          ···<?= htmlspecialchars(substr($p['account_number'], -4)) ?>
        </span>
      </td>
      <td class="is-num">
        <?= formatZAR((float)$p['amount']) ?>
      </td>
      <td><?= date('d M Y', strtotime($p['scheduled_at'])) ?></td>
      <td>
        <?php if ($p['payout_status'] === 'processing'): /* 0043 */ ?>
        <?= sdUiPill('processing', sdStitchDisbursementLabel((string) $p['provider_status']), $p['provider_status'] === 'DisbursementPaused' ? 'amber' : 'blue') ?>
        <?php elseif ($canAct && (int) ($p['closed_by_user_id'] ?? 0) === $adminId): ?>
        <span class="adm-sub">—</span>
        <?php elseif ($canAct): ?>
        <?php if (!$payoutsOff && $stitchPay && sdStitchCanPayBank($p['bank_name'])): /* 0043 */ ?>
        <form method="POST" class="ui-actions" <?= sdUiConfirmAttrs('Pay this broker through Stitch?', formatZAR((float) $p['amount']) . ' goes from SalesDesk’s Stitch float to their ' . $p['bank_name'] . ' account. It’s marked paid when the bank confirms.', 'Pay', false) ?>>
          <?= csrf_hidden_field() ?>
          <input type="hidden" name="action" value="stitch_pay">
          <input type="hidden" name="payout_id" value="<?= $p['payout_id'] ?>">
          <input type="hidden" name="commission_id" value="<?= $p['commission_id'] ?>">
          <button class="ui-btn ui-btn--secondary" type="submit"><i class="fa-solid fa-lock" aria-hidden="true"></i> Pay with Stitch</button>
        </form>
        <?php endif; ?>
        <?php if ($dealerPaysFirst && empty($p['dealer_paid_at'])): /* 0083: the terms: payable once the dealership has paid */ ?>
        <?= sdUiPill('waiting', 'Waiting for the dealership to pay', 'amber') ?>
        <?php if (sdAccountsReady()): ?><div><a class="adm-paylink" href="/app/admin/payments-account?n=<?= urlencode(sdPayReferenceDealer((int) $p['dealer_id'])) ?>&amp;target=commission:<?= (int) $p['commission_id'] ?>#record">Record its payment</a></div><?php endif; ?>
        <?php elseif ($payoutsOff): ?>
        <span class="adm-sub">On hold</span>
        <?php else: ?>
        <?= sdUiButton('Pay', '/app/admin/payout-pay?type=commission&id=' . (int) $p['payout_id'], 'secondary', 'fa-solid fa-money-bill-transfer') ?>
        <?php endif; ?>
        <?php else: ?><span class="adm-sub">—</span><?php endif; ?>
      </td>
      <td>
        <?php if ($p['payout_status'] === 'processing'): ?>
        <span class="adm-sub">Stitch reports back</span>
        <?php elseif ($canAct && (int) ($p['closed_by_user_id'] ?? 0) === $adminId): ?>
        <span class="adm-sub" title="Four-eyes rule">You closed this deal — another superadmin pays it</span>
        <?php elseif ($canAct): ?>
        <?= sdUiReasonSheet('Mark failed', [CSRF_TOKEN_NAME => generateCSRFToken(), 'action' => 'mark_failed', 'payout_id' => (int) $p['payout_id'], 'commission_id' => (int) $p['commission_id']], [
              'title' => 'Mark this payout as failed?', 'field' => 'error_message', 'required' => true,
              'detail' => 'The broker is asked to check their bank details, and the payout moves to the retry list.',
              'placeholder' => 'e.g. EFT returned: invalid account number', 'ok' => 'Mark failed and notify']) ?>
        <?php else: ?><span class="adm-sub">Superadmin</span><?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════
     SECTION 3: Failed payouts
     ══════════════════════════════════ -->
<?php if (!empty($failedPayouts)): ?>
<h2 class="ui-section-title" id="failed">Failed payouts <span class="adm-count"><?= count($failedPayouts) ?></span></h2>
<div class="ui-table-wrap">
  <table class="ui-table">
    <thead><tr><th>Broker</th><th>Vehicle</th><th>Amount</th><th>Error</th><th>Retries</th><th>Action</th></tr></thead>
    <tbody>
    <?php foreach ($failedPayouts as $fp): ?>
    <tr>
      <td><?= htmlspecialchars($fp['broker_email']) ?></td>
      <td><?= htmlspecialchars("{$fp['year']} {$fp['make']} {$fp['model']}") ?>
        <div><?= sdClosedByBadge($fp, $adminId) ?></div></td>
      <td class="is-num"><?= formatZAR((float)$fp['amount']) ?></td>
      <td><?= htmlspecialchars($fp['error_message'] ?? 'Unknown error') ?></td>
      <td class="is-num"><?= (int)$fp['retry_count'] ?></td>
      <td>
        <?php if ($canAct && (int) ($fp['closed_by_user_id'] ?? 0) === $adminId): ?>
        <span class="adm-sub" title="Four-eyes rule">You closed this deal — another superadmin pays it</span>
        <?php elseif ($canAct): ?>
        <form method="POST">
          <?= csrf_hidden_field() ?>
          <input type="hidden" name="action" value="retry_payout">
          <input type="hidden" name="commission_id" value="<?= $fp['commission_id'] ?>">
          <button class="ui-btn ui-btn--secondary" type="submit" <?= sdUiConfirmAttrs('Retry this payout?', 'A new payout is scheduled for the same amount.', 'Retry', false) ?>>Retry</button>
        </form>
        <?php else: ?><span class="adm-sub">Superadmin</span><?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<!-- ══════════════════════════════════
     SECTION 4: Recently paid
     ══════════════════════════════════ -->
<h2 class="ui-section-title">Recently paid <span class="adm-sub">last 30 days</span></h2>
<?php if (empty($recentPaid)): ?>
<?= sdUiEmpty('No payouts in the last 30 days.', '', [], 'fa-solid fa-money-bill-transfer') ?>
<?php else: ?>
<div class="ui-table-wrap">
  <table class="ui-table">
    <thead><tr><th>Broker</th><th>Vehicle</th><th>Net paid</th><th>EFT reference</th><th>Paid on</th></tr></thead>
    <tbody>
    <?php foreach ($recentPaid as $rp): ?>
    <tr>
      <td><?= htmlspecialchars($rp['broker_email']) ?></td>
      <td><?= htmlspecialchars("{$rp['year']} {$rp['make']} {$rp['model']}") ?></td>
      <td class="is-num"><?= formatZAR((float)$rp['amount']) ?></td>
      <td class="is-num"><?= htmlspecialchars($rp['reference_number'] ?? '—') ?></td>
      <td><?= $rp['processed_at'] ? date('d M Y', strtotime($rp['processed_at'])) : '—' ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php if ($pushPayoutsOn): ?>
<!-- ══════════════════════════════════
     0042: Push fee payouts (monthly)
     ══════════════════════════════════ -->
<h2 class="ui-section-title" id="push">Listing fee payouts <span class="adm-count"><?= count($pushScheduled) ?></span></h2>
<p class="adm-sub adm-gap"><?= sdPushFeePct() > 0 ? 'Brokers earn each listing fee less SalesDesk’s ' . sdPushFeePct() . '% fee.'
    : 'Brokers keep the full listing fee for periods paid since the new pricing went live (earlier periods carry the ' . SD_PUSH_FEE_PCT . '% fee).' ?> On the 1st of each month every broker
  with <?= htmlspecialchars(sdPushMoney(SD_PUSH_PAYOUT_MIN_CENTS)) ?> or more earned by the end of last month gets one payout here; less carries
  over. Press Pay to see the bank details and record the EFT. Nobody can pay a payout to themselves or one that includes cars they pushed.</p>
<div class="ui-stats">
  <?= sdUiStat(sdPushMoney($pushTotals['scheduled']), 'Listing fees to pay', $pushTotals['scheduled_n'] . ' payout' . ($pushTotals['scheduled_n'] === 1 ? '' : 's')) ?>
  <?= sdUiStat(sdPushMoney($pushTotals['carry']), 'Waiting from earlier months', $pushTotals['carry_n'] . ' broker' . ($pushTotals['carry_n'] === 1 ? '' : 's') . ' under R500 or no bank account') ?>
  <?= sdUiStat(sdPushMoney($pushTotals['month']), 'Earned this month', 'Paid out on ' . sdPushNextPayoutDate()->format('j M')) ?>
  <?= sdUiStat(sdPushMoney($pushTotals['fees_30d']), 'SalesDesk fees, 30 days', 'Paid in 30 days: ' . sdPushMoney($pushTotals['paid_30d'])) ?>
</div>
<div class="adm-gap">
  <?= sdUiPostButton('Prepare last month’s payouts', [CSRF_TOKEN_NAME => generateCSRFToken(), 'action' => 'push_prepare'], 'secondary', 'fa-solid fa-rotate',
      sdUiConfirmAttrs('Prepare listing fee payouts now?', 'The monthly job does this on the 1st. Running it again is safe: nothing is scheduled twice.', 'Prepare', false)) ?>
</div>

<?php if (empty($pushScheduled)): ?>
<?= sdUiEmpty('No listing fee payouts to pay.', 'The monthly job schedules them on the 1st.', [], 'fa-solid fa-circle-check', 'done') ?>
<?php else: ?>
<div class="ui-table-wrap adm-gap">
  <table class="ui-table">
    <thead><tr><th>Broker</th><th>For</th><th>Bank</th><th>Amount</th><th>Pay</th><th><span class="sr-only">More</span></th></tr></thead>
    <tbody>
    <?php foreach ($pushScheduled as $pp): $block = sdPushPayoutBlock((int) $pp['id'], $adminId); ?>
    <tr>
      <td><div><?= htmlspecialchars($ppName($pp)) ?></div><div class="adm-sub"><?= htmlspecialchars($pp['broker_email']) ?></div></td>
      <td>Listing fees · <?= htmlspecialchars(sdPushMonthLabel((string) $pp['period_month'])) ?>
        <div class="adm-sub"><?= (int) $pp['periods'] ?> placements<?= (int) $pp['retry_count'] ? ' · retry ' . (int) $pp['retry_count'] : '' ?></div></td>
      <td><?= htmlspecialchars((string) ($pp['bank_name'] ?? '—')) ?><br><span class="adm-sub">···<?= htmlspecialchars(substr((string) ($pp['account_number'] ?? ''), -4)) ?></span></td>
      <td class="is-num"><?= htmlspecialchars(sdPushMoney((int) $pp['net_cents'])) ?>
        <div class="adm-sub"><?= htmlspecialchars(sdPushMoney((int) $pp['gross_cents'])) ?> less <?= htmlspecialchars(sdPushMoney((int) $pp['fee_cents'])) ?> fee</div>
        <?php if ((int) $pp['promo_net_cents'] > 0): ?><div class="adm-sub"><?= htmlspecialchars(sdPushMoney((int) $pp['promo_net_cents'])) ?> funded by SalesDesk (promotional credit)</div><?php endif; ?></td>
      <td>
        <?php if ($block): ?>
        <span class="adm-sub" title="Four-eyes rule"><?= htmlspecialchars($block) ?></span>
        <?php elseif ($payoutsOff): ?>
        <span class="adm-sub">On hold</span>
        <?php else: ?>
        <?= sdUiButton('Pay', '/app/admin/payout-pay?type=listing&id=' . (int) $pp['id'], 'secondary', 'fa-solid fa-money-bill-transfer') ?>
        <?php endif; ?>
      </td>
      <td>
        <?= sdUiReasonSheet('Mark failed', [CSRF_TOKEN_NAME => generateCSRFToken(), 'action' => 'push_mark_failed', 'push_payout_id' => (int) $pp['id']], [
              'title' => 'Mark this payout as failed?', 'field' => 'error_message', 'required' => true,
              'detail' => 'The broker is asked to check their bank details, and the payout moves to the retry list.',
              'placeholder' => 'e.g. EFT returned: invalid account number', 'ok' => 'Mark failed and notify']) ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php if (!empty($pushSending)): /* 0043 */ ?>
<h3 class="ui-section-title">Being paid by Stitch <span class="adm-count"><?= count($pushSending) ?></span></h3>
<div class="ui-table-wrap adm-gap">
  <table class="ui-table">
    <thead><tr><th>Broker</th><th>For</th><th>Amount</th><th>Stitch</th></tr></thead>
    <tbody>
    <?php foreach ($pushSending as $pp): ?>
    <tr>
      <td><?= htmlspecialchars($ppName($pp)) ?><div class="adm-sub"><?= htmlspecialchars($pp['broker_email']) ?></div></td>
      <td>Listing fees · <?= htmlspecialchars(sdPushMonthLabel((string) $pp['period_month'])) ?></td>
      <td class="is-num"><?= htmlspecialchars(sdPushMoney((int) $pp['net_cents'])) ?></td>
      <td><?= sdUiPill('processing', sdStitchDisbursementLabel((string) ($pp['provider_status'] ?? '')), ($pp['provider_status'] ?? '') === 'DisbursementPaused' ? 'amber' : 'blue') ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php if (!empty($pushFailed)): ?>
<h3 class="ui-section-title">Failed listing fee payouts <span class="adm-count"><?= count($pushFailed) ?></span></h3>
<div class="ui-table-wrap adm-gap">
  <table class="ui-table">
    <thead><tr><th>Broker</th><th>For</th><th>Amount</th><th>Error</th><th>Action</th></tr></thead>
    <tbody>
    <?php foreach ($pushFailed as $pp): $block = sdPushPayoutBlock((int) $pp['id'], $adminId); ?>
    <tr>
      <td><?= htmlspecialchars($ppName($pp)) ?><div class="adm-sub"><?= htmlspecialchars($pp['broker_email']) ?></div></td>
      <td>Listing fees · <?= htmlspecialchars(sdPushMonthLabel((string) $pp['period_month'])) ?></td>
      <td class="is-num"><?= htmlspecialchars(sdPushMoney((int) $pp['net_cents'])) ?></td>
      <td><?= htmlspecialchars((string) ($pp['error_message'] ?? '')) ?></td>
      <td>
        <?php if ($block): ?>
        <span class="adm-sub" title="Four-eyes rule"><?= htmlspecialchars($block) ?></span>
        <?php else: ?>
        <?= sdUiPostButton('Retry', [CSRF_TOKEN_NAME => generateCSRFToken(), 'action' => 'push_retry', 'push_payout_id' => (int) $pp['id']], 'secondary', '',
            sdUiConfirmAttrs('Pay this again?', 'It’s scheduled again, into the broker’s current bank account.', 'Retry', false)) ?>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php if (!empty($pushPaid)): ?>
<h3 class="ui-section-title">Listing fees paid <span class="adm-sub">last 30 days</span></h3>
<div class="ui-table-wrap">
  <table class="ui-table">
    <thead><tr><th>Broker</th><th>For</th><th>Net paid</th><th>EFT reference</th><th>Paid on</th></tr></thead>
    <tbody>
    <?php foreach ($pushPaid as $pp): ?>
    <tr>
      <td><?= htmlspecialchars($pp['broker_email']) ?></td>
      <td>Listing fees · <?= htmlspecialchars(sdPushMonthLabel((string) $pp['period_month'])) ?></td>
      <td class="is-num"><?= htmlspecialchars(sdPushMoney((int) $pp['net_cents'])) ?></td>
      <td class="is-num"><?= htmlspecialchars((string) ($pp['reference_number'] ?? '—')) ?></td>
      <td><?= $pp['processed_at'] ? date('d M Y', strtotime((string) $pp['processed_at'])) : '—' ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
<?php endif; ?>

<?php
$pageContent = ob_get_clean();

// 0014: removed a local csrf_hidden_field() — it duplicated the one in
// includes/csrf.php and made this page fail with "Cannot redeclare".

$pageTitle = 'Payouts | Admin';
$pageStyles  = ['/assets/css/admin.css'];
require_once '../../views/layout-app.php';
