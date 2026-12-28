<?php
/**
 * SalesDesk — Broker Earnings & Bank Account
 * T4 owns this file. Route: /app/broker/earnings.php
 *
 * Commission list: car, dealer, gross, fee, net, status.
 * Totals: earned (paid) + pending.
 * Payout history.
 * Bank account setup inline.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/vip_network.php';   // 4a: network bonus
require_once '../../includes/csrf.php';
require_once '../../includes/ui.php';   // UX phase 3: shared components
require_once '../../includes/entitlements.php';    // 0042: sdPushLaunched()
require_once '../../includes/push_earnings.php';   // 0042: push fees and monthly payouts
require_once '../../includes/account_payments.php';   // 0079: the broker's account number

applyCachePolicy('auth');
requireLogin();
requireRole('broker');

$pdo    = Database::getInstance();
$userId = (int) $_SESSION['user_id'];

// ── Salesdesk ─────────────────────────────────────────────────
$deskStmt = $pdo->prepare("SELECT id, display_name FROM salesdesks WHERE user_id = ? AND is_active = 1 LIMIT 1");
$deskStmt->execute([$userId]);
$desk = $deskStmt->fetch();
if (!$desk) { redirect('/auth/register'); }
$salesdeskId = (int) $desk['id'];

$csrf = generateCSRFToken();
$payRef = sdPayReference('broker', $userId);   // 0079: the reference on SalesDesk's payments to them

// ── Handle bank account save ──────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_bank_account') {
        $holder  = trim($_POST['account_holder'] ?? '');
        $bank    = trim($_POST['bank_name']      ?? '');
        $accNum  = trim($_POST['account_number'] ?? '');
        $branch  = trim($_POST['branch_code']    ?? '');
        $accType = $_POST['account_type'] ?? 'cheque';

        $bankErrors = [];
        if (!$holder)                                      $bankErrors[] = 'Account holder name is required.';
        if (!$bank)                                        $bankErrors[] = 'Bank name is required.';
        if (!$accNum || !preg_match('/^\d{6,20}$/', preg_replace('/\s/', '', $accNum)))
                                                           $bankErrors[] = 'Please enter a valid account number (digits only).';
        if (!$branch || !preg_match('/^\d{5,6}$/', preg_replace('/\s/', '', $branch)))
                                                           $bankErrors[] = 'Please enter a valid 5 or 6 digit branch code.';
        if (!in_array($accType, ['cheque','savings','transmission']))
                                                           $accType = 'cheque';

        if (!$bankErrors) {
            // Set existing accounts as non-primary.
            $pdo->prepare("UPDATE bank_accounts SET is_primary=0 WHERE user_id=?")->execute([$userId]);
            // Insert new.
            $pdo->prepare("
                INSERT INTO bank_accounts
                    (user_id, account_holder, bank_name, account_number, branch_code, account_type, is_primary, created_at)
                VALUES (?, ?, ?, ?, ?, ?, 1, NOW())
                ON DUPLICATE KEY UPDATE
                    account_holder=VALUES(account_holder),
                    bank_name=VALUES(bank_name),
                    account_number=VALUES(account_number),
                    branch_code=VALUES(branch_code),
                    account_type=VALUES(account_type),
                    is_primary=1
            ")->execute([$userId, $holder, $bank, preg_replace('/\s/', '', $accNum), preg_replace('/\s/', '', $branch), $accType]);
            $_SESSION['flash_ok'] = 'Bank account saved successfully.';
            redirect('/app/broker/earnings');
        }
    }
}

$bankErrors = $bankErrors ?? [];
// UX phase 3: saved messages show as the app's toast (layout-app.php); bank form errors stay in the form.

// ── Load bank account ─────────────────────────────────────────
$bankStmt = $pdo->prepare("
    SELECT * FROM bank_accounts WHERE user_id = ? AND is_primary = 1 LIMIT 1
");
$bankStmt->execute([$userId]);
$bankAccount = $bankStmt->fetch();

// ── Load commissions ──────────────────────────────────────────
$commStmt = $pdo->prepare("
    SELECT
        cm.id, cm.uuid, cm.gross_amount, cm.platform_fee, cm.net_amount,
        " . (sdVipReady() ? 'cm.network_bonus' : '0 AS network_bonus') . ",
        cm.status, cm.approved_at, cm.paid_at, cm.created_at,
        l.uuid AS lead_uuid, l.buyer_name,
        c.make, c.model, c.year,
        d.company_name AS dealer_name
    FROM commissions cm
    JOIN leads l  ON l.id = cm.lead_id
    JOIN cars c   ON c.id = l.car_id
    JOIN dealers d ON d.id = cm.dealer_id
    WHERE cm.broker_id = ?
    ORDER BY cm.created_at DESC
");
$commStmt->execute([$userId]);
$commissions = $commStmt->fetchAll();

// ── Summary totals ────────────────────────────────────────────
$totals = $pdo->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN status='paid'                                THEN net_amount ELSE 0 END), 0) AS total_paid,
        COALESCE(SUM(CASE WHEN status IN ('pending','approved','scheduled') THEN net_amount ELSE 0 END), 0) AS total_pending,
        COUNT(CASE WHEN status='paid' THEN 1 END)    AS count_paid,
        COUNT(CASE WHEN status='pending' THEN 1 END) AS count_pending
    FROM commissions WHERE broker_id = ?
");
$totals->execute([$userId]);
$totals = $totals->fetch();

// ── Load payouts ──────────────────────────────────────────────
$payoutsStmt = $pdo->prepare("
    SELECT p.id, p.amount, p.status, p.reference_number, p.processed_at, p.scheduled_at, p.created_at,
           ba.bank_name, ba.account_number,
           c.year, c.make, c.model
    FROM payouts p
    LEFT JOIN bank_accounts ba ON ba.id = p.bank_account_id
    LEFT JOIN commissions cm ON cm.id = p.commission_id
    LEFT JOIN leads l ON l.id = cm.lead_id
    LEFT JOIN cars c ON c.id = l.car_id
    WHERE p.broker_id = ?
    ORDER BY p.created_at DESC
    LIMIT 20
");
$payoutsStmt->execute([$userId]);
$payouts = $payoutsStmt->fetchAll();
foreach ($payouts as &$po) {
    $po['for'] = $po['make'] ? 'Commission · ' . trim($po['year'] . ' ' . $po['make'] . ' ' . $po['model']) : 'Commission';
}
unset($po);

// ── 0042: push fees (paid distribution step 5) ───────────────
// Shown once paid distribution is live, or earlier to a broker who already has push earnings (a pilot).
$pushSum    = sdPushEarningsSummary($userId);
$pushOn     = sdPushEarningsReady() && (sdPushLaunched() || $pushSum['any']);
$pushMonths = $pushOn ? sdPushEarningsByMonth($userId) : [];
if ($pushOn) {
    foreach (sdPushPayoutsForBroker($userId) as $pp) {
        $payouts[] = [
            'amount' => (int) $pp['net_cents'] / 100, 'status' => $pp['status'], 'reference_number' => $pp['reference_number'],
            'processed_at' => $pp['processed_at'], 'scheduled_at' => $pp['created_at'], 'created_at' => $pp['created_at'],
            'bank_name' => $pp['bank_name'], 'account_number' => $pp['account_number'],
            'for' => 'Listing fees · ' . sdPushMonthLabel((string) $pp['period_month']),
        ];
    }
    usort($payouts, static fn($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));
    $payouts = array_slice($payouts, 0, 30);
}

// SA banks list.
$saBanks = [
    'ABSA', 'Capitec Bank', 'First National Bank (FNB)', 'Nedbank',
    'Standard Bank', 'African Bank', 'Bidvest Bank', 'Discovery Bank',
    'Grindrod Bank', 'Investec', 'Mercantile Bank', 'Old Mutual Finance',
    'SA Home Loans', 'TymeBank', 'Ubank', 'Other',
];

// ── Render ────────────────────────────────────────────────────
$pageTitle  = 'Earnings';
$pageStyles = ['/assets/css/broker-earnings.css'];
$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$commPill = static fn(string $st): string => match ($st) {
    'pending'    => sdUiPill('pending', 'Waiting for approval'),
    'approved'   => sdUiPill('approved', 'Approved'),
    'scheduled'  => sdUiPill('scheduled', 'Payout scheduled', 'blue'),
    'processing' => sdUiPill('processing', 'Being paid', 'blue'),
    'paid'       => sdUiPill('paid', 'Paid'),
    'failed'     => sdUiPill('failed', 'Payout failed'),
    default      => sdUiPill($st),
};
$owed  = (float) $totals['total_pending'];
$paid  = (float) $totals['total_paid'];
$owedN = count(array_filter($commissions, static fn($c) => in_array($c['status'], ['pending', 'approved', 'scheduled'], true)));
$val   = static fn(string $k): string => (string) ($_POST[$k] ?? ($k === 'account_number' || !is_array($bankAccount) ? '' : ($bankAccount[$k] ?? '')));   // the account number is never shown back

ob_start();
?>
<?= sdUiPageHeader('Your *earnings*', $desk['display_name']) ?>

<?php if (!$bankAccount): ?>
<div class="alert alert-warn be-alert">
  <i class="fa-solid fa-building-columns alert-icon" aria-hidden="true"></i>
  <div><strong>Add your bank account so SalesDesk can pay you.</strong> <a href="#bank">Add it now</a></div>
</div>
<?php endif; ?>

<section class="be-summary" aria-label="Summary">
  <div class="be-summary__main">
    <span class="be-summary__label"><?= $pushOn ? 'Commission owed to you' : 'Owed to you' ?></span>
    <span class="be-summary__amount"><?= formatZAR($owed) ?></span>
    <span class="be-summary__sub"><?= $owedN ? $owedN . ' commission' . ($owedN === 1 ? '' : 's') . ' on the way' : 'Nothing waiting right now' ?></span>
  </div>
  <div class="be-summary__side">
    <span class="be-summary__label"><?= $pushOn ? 'Commission paid to you' : 'Paid to you' ?></span>
    <span class="be-summary__paid"><?= formatZAR($paid) ?></span>
    <span class="be-summary__sub"><?= (int) $totals['count_paid'] ?> commission<?= (int) $totals['count_paid'] === 1 ? '' : 's' ?> all time</span>
  </div>
</section>
<p class="be-how">How it works: when a buyer you sent buys the car, the dealership closes the deal and your commission is created.
  SalesDesk approves it, then pays it into your bank account. Amounts are after the SalesDesk fee.</p>

<section class="be-section" aria-labelledby="beComm">
  <h2 class="ui-section-title" id="beComm">Commissions</h2>
  <?php if (empty($commissions)): ?>
  <?= sdUiEmpty('No commissions yet', 'A commission is created when a dealership closes a sale on a lead from your desk.',
      [['See your leads', '/app/broker/leads', 'secondary']], 'fa-solid fa-coins') ?>
  <?php else: ?>
  <div class="ui-table-wrap">
    <table class="ui-table">
      <thead><tr><th>Car</th><th>Buyer</th><th>Dealership</th><th class="is-num">To you</th><th>Status</th><th>Date</th></tr></thead>
      <tbody>
      <?php foreach ($commissions as $c): ?>
      <tr>
        <td class="is-primary" data-label=""><?= $e($c['year'] . ' ' . $c['make'] . ' ' . $c['model']) ?></td>
        <td data-label="Buyer"><?= $e(sdBuyerFirstName($c['buyer_name'])) ?></td>
        <td data-label="Dealership"><?= $e($c['dealer_name']) ?></td>
        <td class="is-num" data-label="To you"><strong class="be-net"><?= formatZAR((float) $c['net_amount']) ?></strong>
          <span class="be-gross"><?= formatZAR((float) $c['gross_amount']) ?> less <?= formatZAR((float) $c['platform_fee']) ?> fee<?= (float) $c['network_bonus'] > 0 ? ', incl. ' . formatZAR((float) $c['network_bonus']) . ' network bonus' : '' ?></span></td>
        <td data-label="Status"><?= $commPill((string) $c['status']) ?></td>
        <td data-label="Date"><?= $e(date('j M Y', strtotime($c['paid_at'] ?: $c['created_at']))) ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>

<?php if ($pushOn):
    $nextRun  = sdPushNextPayoutDate()->format('j M Y');
    $shortBy  = SD_PUSH_PAYOUT_MIN_CENTS - $pushSum['unpaid'];
    $pushNext = $pushSum['unpaid'] <= 0 ? 'Nothing waiting right now'
        : ($shortBy <= 0 ? 'In the payout prepared on ' . $nextRun
                         : sdPushMoney($shortBy) . ' more to reach the ' . sdPushMoney(SD_PUSH_PAYOUT_MIN_CENTS) . ' minimum. It carries over until then.'); ?>
<section class="be-section" id="push" aria-labelledby="bePush">
  <h2 class="ui-section-title" id="bePush">Listing fees</h2>
  <?php if ($pushSum['failed'] > 0): ?>
  <div class="alert alert-error be-alert" role="alert">
    <i class="fa-solid fa-circle-exclamation alert-icon" aria-hidden="true"></i>
    <div><strong>A listing fee payout of <?= $e(sdPushMoney($pushSum['failed'])) ?> didn’t go through.</strong> Check your bank account below; SalesDesk pays it again once it’s right. <a href="#bank">Check it now</a></div>
  </div>
  <?php endif; ?>
  <section class="be-summary" aria-label="Listing fees summary">
    <div class="be-summary__main">
      <span class="be-summary__label">Earned, not paid yet</span>
      <span class="be-summary__amount"><?= $e(sdPushMoney($pushSum['unpaid'])) ?></span>
      <span class="be-summary__sub"><?= $e($pushNext) ?></span>
      <?php if ($pushSum['on_way'] > 0): ?>
      <span class="be-summary__sub">Plus <?= $e(sdPushMoney($pushSum['on_way'])) ?> on its way to your bank</span>
      <?php endif; ?>
    </div>
    <div class="be-summary__side">
      <span class="be-summary__label">Listing fees paid to you</span>
      <span class="be-summary__paid"><?= $e(sdPushMoney($pushSum['paid'])) ?></span>
      <span class="be-summary__sub"><?= (int) $pushSum['paid_n'] ?> payout<?= (int) $pushSum['paid_n'] === 1 ? '' : 's' ?> all time</span>
    </div>
  </section>
  <p class="be-how">You earn the listing fee for each car a dealership pays to put on your desk, for every 30 days it stays<?= sdPushFeePct() > 0
    ? ', less SalesDesk’s ' . sdPushFeePct() . '% fee' : ' (you keep the full fee; listings paid before the new pricing carry SalesDesk’s ' . SD_PUSH_FEE_PCT . '% fee)' ?>. It counts the moment the 30 days are paid for. On the 1st of each month SalesDesk
    pays what you earned up to the end of the previous month into your bank account, when it’s
    <?= $e(sdPushMoney(SD_PUSH_PAYOUT_MIN_CENTS)) ?> or more; less carries over to the next month.</p>
  <?php if (empty($pushMonths)): ?>
  <?= sdUiEmpty('No listing fees yet', 'When a dealership places a paid listing on your desk, what you earn shows here.',
      [['See paid listings', '/app/broker/pushes', 'secondary']], 'fa-solid fa-coins') ?>
  <?php else: ?>
  <div class="ui-table-wrap">
    <table class="ui-table">
      <thead><tr><th>Earned in</th><th class="is-num">Placements</th><th class="is-num">To you</th><th>Status</th></tr></thead>
      <tbody>
      <?php foreach ($pushMonths as $m):
          $n = (int) $m['periods'];
          $status = (int) $m['paid_n'] === $n ? sdUiPill('paid')
              : ((int) $m['failed_n'] > 0 ? sdUiPill('failed', 'Payout failed')
              : ((int) $m['unpaid_n'] === $n ? ($m['ym'] === date('Y-m') ? sdUiPill('earning', 'Earning this month', 'grey') : sdUiPill('carried', 'Carried over', 'amber'))
              : ((int) $m['unpaid_n'] === 0 && (int) $m['paid_n'] === 0 ? sdUiPill('scheduled', 'Payout on its way', 'blue') : sdUiPill('part', 'Part paid', 'blue')))); ?>
      <tr>
        <td class="is-primary" data-label=""><?= $e(sdPushMonthLabel((string) $m['ym'])) ?></td>
        <td class="is-num" data-label="Placements"><?= $n ?></td>
        <td class="is-num" data-label="To you"><strong class="be-net"><?= $e(sdPushMoney((int) $m['net'])) ?></strong>
          <span class="be-gross"><?= (int) $m['fee'] > 0 ? $e(sdPushMoney((int) $m['gross'])) . ' less ' . $e(sdPushMoney((int) $m['fee'])) . ' fee' : 'No fee' ?></span></td>
        <td data-label="Status"><?= $status ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if (!empty($payouts)): ?>
<section class="be-section" aria-labelledby="bePay">
  <h2 class="ui-section-title" id="bePay">Payouts</h2>
  <div class="ui-table-wrap">
    <table class="ui-table">
      <thead><tr><th class="is-num">Amount</th><th>For</th><th>Paid into</th><th>Reference</th><th>Status</th><th>Date</th></tr></thead>
      <tbody>
      <?php foreach ($payouts as $p): ?>
      <tr>
        <td class="is-primary is-num" data-label=""><?= formatZAR((float) $p['amount']) ?></td>
        <td data-label="For"><?= $e($p['for']) ?></td>
        <td data-label="Paid into"><?= $e($p['bank_name'] ?? '—') ?><?= $p['account_number'] ? ' ···' . $e(substr($p['account_number'], -4)) : '' ?></td>
        <td data-label="Reference" class="be-mono"><?= $e($p['reference_number'] ?? '—') ?></td>
        <td data-label="Status"><?= $p['status'] === 'paid' ? sdUiPill('paid') : ($p['status'] === 'failed' ? sdUiPill('failed') : sdUiPill('scheduled', ucfirst((string) $p['status']), 'blue')) ?></td>
        <td data-label="Date"><?= $e(date('j M Y', strtotime($p['processed_at'] ?: $p['scheduled_at']))) ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>

<section class="be-section" id="bank" aria-labelledby="beBank">
  <?php ob_start(); ?>
    <?php if ($bankAccount): ?>
    <div class="be-bank">
      <span class="be-bank__icon" aria-hidden="true"><i class="fa-solid fa-building-columns"></i></span>
      <span class="be-bank__info">
        <strong><?= $e($bankAccount['bank_name']) ?></strong>
        <span><?= $e($bankAccount['account_holder']) ?> · ···· <?= $e(substr($bankAccount['account_number'], -4)) ?> · <?= $e(ucfirst($bankAccount['account_type'])) ?></span>
      </span>
    </div>
    <?php endif; ?>
    <?php if ($payRef !== ''): /* 0079 */ ?>
    <p class="be-payref">Your SalesDesk account number is <strong><?= $e($payRef) ?></strong>. SalesDesk’s payments to you carry it as the reference on your bank statement.</p>
    <?php endif; ?>
    <details class="be-bankform"<?= (!$bankAccount || $bankErrors) ? ' open' : '' ?>>
      <summary class="ui-btn ui-btn--secondary"<?= !$bankAccount ? ' hidden' : '' ?>><i class="fa-solid fa-pen" aria-hidden="true"></i><span>Change bank account</span></summary>
      <form method="POST" id="bankForm" data-ui-once>
        <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="save_bank_account">
        <?php if ($bankErrors): ?>
        <div class="alert alert-error" role="alert"><i class="fa-solid fa-circle-exclamation alert-icon" aria-hidden="true"></i><div><?= $e(implode(' ', $bankErrors)) ?></div></div>
        <?php endif; ?>
        <?= sdUiField('Account holder', '<input class="ui-input" type="text" id="account_holder" name="account_holder" required maxlength="120" autocomplete="name" placeholder="Full legal name or company name" value="' . $e($val('account_holder')) . '">', 'account_holder') ?>
        <div class="ui-fields-2">
          <?php $bankOpts = '<option value="">Choose your bank</option>';
          foreach ($saBanks as $b) { $bankOpts .= '<option value="' . $e($b) . '"' . ($val('bank_name') === $b ? ' selected' : '') . '>' . $e($b) . '</option>'; } ?>
          <?= sdUiField('Bank', '<select class="ui-input" id="bank_name" name="bank_name" required>' . $bankOpts . '</select>', 'bank_name') ?>
          <?php $typeOpts = '';
          foreach (['cheque' => 'Cheque', 'savings' => 'Savings', 'transmission' => 'Transmission'] as $v => $l) { $typeOpts .= '<option value="' . $v . '"' . (($val('account_type') ?: 'cheque') === $v ? ' selected' : '') . '>' . $l . '</option>'; } ?>
          <?= sdUiField('Account type', '<select class="ui-input" id="account_type" name="account_type">' . $typeOpts . '</select>', 'account_type') ?>
        </div>
        <div class="ui-fields-2">
          <?= sdUiField('Account number', '<input class="ui-input" type="text" id="account_number" name="account_number" required maxlength="20" inputmode="numeric" autocomplete="off" placeholder="Digits only" value="' . $e($val('account_number')) . '">', 'account_number', $bankAccount ? 'Enter the full number again to change it.' : '') ?>
          <?= sdUiField('Branch code', '<input class="ui-input" type="text" id="branch_code" name="branch_code" required maxlength="6" inputmode="numeric" placeholder="e.g. 250655" value="' . $e($val('branch_code')) . '">', 'branch_code') ?>
        </div>
        <p class="ui-field__help"><i class="fa-solid fa-shield-halved" aria-hidden="true"></i> Used only to pay your commission<?= $pushOn ? ' and listing fees' : '' ?>. Never shared.</p>
        <div class="ui-card__actions"><button class="ui-btn ui-btn--primary" type="submit"><i class="fa-solid fa-check" aria-hidden="true"></i><span>Save bank account</span></button></div>
      </form>
    </details>
  <?php echo sdUiCard('Where we *pay you*', ob_get_clean()); ?>
</section>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
