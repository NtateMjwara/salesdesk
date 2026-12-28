<?php
/**
 * SalesDesk — Admin: Push credit (paid distribution step 3, 0040; includes/credit.php). Superadmins only.
 *
 * Top-up invoices waiting for EFT: record the payment (credit is added) or cancel. Award promotional credit to a
 * business or an exec, with a reason. Every balance at a glance. Recording payments and awarding credit need a fresh
 * step-up code, like Payouts.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/credit.php';
require_once '../../includes/ui.php';

applyCachePolicy('auth');
require_once __DIR__ . '/../../includes/superadmin.php';
requireSuperadmin();   // platform-wide, money

$actorId = (int) $_SESSION['user_id'];
$self    = '/app/admin/credit';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    sdRequireStepUp($self, 'Confirm it’s you, then repeat that. Nothing was changed.');
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'mark_paid') {
        [$ok, $msg] = sdCreditTopupMarkPaid((int) ($_POST['topup_id'] ?? 0), (string) ($_POST['reference'] ?? ''), $actorId);
    } elseif ($action === 'cancel_topup') {
        [$ok, $msg] = sdCreditTopupCancel((int) ($_POST['topup_id'] ?? 0), (string) ($_POST['reason'] ?? ''), $actorId);
    } elseif ($action === 'promo') {
        $target = (string) ($_POST['target'] ?? '');
        if ($target === 'exec') {
            $st = Database::getInstance()->prepare("SELECT id FROM users WHERE email = ? AND role = 'sales_exec' LIMIT 1");
            $st->execute([mb_strtolower(trim((string) ($_POST['exec_email'] ?? '')))]);
            $execId = (int) $st->fetchColumn();
            [$ok, $msg] = $execId ? sdCreditAwardPromo('exec', $execId, (string) ($_POST['amount'] ?? ''), (string) ($_POST['reason'] ?? ''), $actorId)
                                  : [false, 'No sales exec has that email address.'];
        } else {
            [$ok, $msg] = sdCreditAwardPromo('organization', (int) ($_POST['org_id'] ?? 0), (string) ($_POST['amount'] ?? ''), (string) ($_POST['reason'] ?? ''), $actorId);
        }
    } else {
        [$ok, $msg] = [false, 'Something went wrong. Please try again.'];
    }
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    redirect($self);
}

$ready    = sdCreditReady();
$awaiting = $ready ? sdCreditAwaitingTopups() : [];
$accounts = $ready ? sdCreditAllAccounts() : [];
$orgs     = [];
if ($ready) {
    foreach (Database::getInstance()->query("SELECT id, name FROM organizations ORDER BY name LIMIT 1000")->fetchAll() as $o) {
        if (sdCreditOrgCanPush((int) $o['id'])) {
            $orgs[(int) $o['id']] = (string) $o['name'];
        }
    }
}
$totPaid  = array_sum(array_map(static fn($a) => (int) $a['paid_cents'], $accounts));
$totPromo = array_sum(array_map(static fn($a) => (int) $a['promo_cents'], $accounts));
$totHeld  = array_sum(array_map(static fn($a) => (int) $a['balance']['held'], $accounts));
$csrf     = generateCSRFToken();

ob_start();
?>
<?= sdUiPageHeader('Listing *credit*', 'Top-up invoices waiting for payment, promotional credit, and every balance. Credit doesn’t expire and isn’t refundable.') ?>

<?php if (!$ready): ?>
<?= sdUiEmpty('Listing credit isn’t on yet', 'Run database update 0040 in Database updates first.', [['Database updates', '/app/admin/migrations']], 'fa-solid fa-wallet') ?>
<?php else: ?>

<div class="ui-stats">
  <?= sdUiStat((string) count($awaiting), 'Invoices waiting', $awaiting ? sdCreditMoney(array_sum(array_map('sdCreditTopupTotal', $awaiting))) . ' to collect' : 'None', null, $awaiting ? 'amber' : '') ?>
  <?= sdUiStat(sdCreditMoney($totPaid), 'Bought credit held', 'Owed in paid listings to brokers', null, 'blue') ?>
  <?= sdUiStat(sdCreditMoney($totPromo), 'Promotional credit', 'Paid by SalesDesk when spent') ?>
  <?= sdUiStat(sdCreditMoney($totHeld), 'Set aside', 'Paid listings waiting for a broker') ?>
</div>

<section aria-labelledby="crAwaiting">
  <h2 class="ui-section-title" id="crAwaiting">Top-ups waiting for payment</h2>
  <?php if (!$awaiting): ?>
  <?= sdUiEmpty('Nothing waiting', 'When a business or exec asks for a top-up, its invoice shows here until the EFT arrives.', [], 'fa-solid fa-circle-check', 'no-results') ?>
  <?php else: foreach ($awaiting as $t):
    $overdue = strtotime((string) $t['due_at']) < time(); ?>
  <section class="ui-card credit-pay" aria-label="<?= htmlspecialchars($t['invoice_number']) ?>">
    <h3 class="ui-card__title"><?= htmlspecialchars($t['invoice_number']) ?> · <?= htmlspecialchars(sdCreditMoney(sdCreditTopupTotal($t))) ?></h3>
    <?php if ((int) ($t['fee_cents'] ?? 0) > 0): /* new pricing (0052) */ ?>
    <p class="credit-fine"><?= htmlspecialchars(sdCreditMoney((int) $t['amount_cents'])) ?> credit (<?= htmlspecialchars(sdCreditsText((int) $t['amount_cents'])) ?>) + <?= htmlspecialchars(sdCreditMoney((int) $t['fee_cents'])) ?> top-up fee (<?= (int) $t['fee_pct'] ?>%). Only the credit is added when it’s paid.</p>
    <?php endif; ?>
    <p class="credit-fine"><?= htmlspecialchars($t['billed_to']) ?> (<?= $t['owner_type'] === 'organization' ? 'business' : 'exec' ?>)
      · asked <?= htmlspecialchars(date('j M', strtotime((string) $t['requested_at']))) ?>
      · due <?= htmlspecialchars(date('j M Y', strtotime((string) $t['due_at']))) ?><?= $overdue ? ' (overdue)' : '' ?>
      · <a href="/app/billing/topup?id=<?= (int) $t['id'] ?>">View invoice</a></p>
    <div class="credit-pay__row">
      <?php $topRef = sdPayReference((string) $t['owner_type'], (int) $t['owner_id']); if ($topRef !== ''): /* 0079: recorded on the account */ ?>
      <?= sdUiButton('Record payment', '/app/admin/payments-account?n=' . $topRef . '&target=topup:' . (int) $t['id'] . '#record', 'secondary', 'fa-solid fa-check') ?>
      <?php else: ?>
      <form method="post" action="<?= $self ?>" class="credit-pay__form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
        <input type="hidden" name="action" value="mark_paid">
        <input type="hidden" name="topup_id" value="<?= (int) $t['id'] ?>">
        <?= sdUiField('EFT reference', '<input class="ui-input" id="crRef' . (int) $t['id'] . '" name="reference" required maxlength="80" placeholder="As on the bank statement">', 'crRef' . (int) $t['id']) ?>
        <?= sdUiButton('Payment received', null, 'secondary', 'fa-solid fa-check', ['type' => 'submit']) ?>
      </form>
      <?php endif; ?>
      <?= sdUiReasonSheet('Cancel invoice', ['csrf_token' => $csrf, 'action' => 'cancel_topup', 'topup_id' => (string) (int) $t['id']], [
          'action' => $self, 'title' => 'Cancel ' . $t['invoice_number'] . '?', 'ok' => 'Cancel invoice',
          'detail' => 'Nothing will be owed on it, and no credit is added.', 'placeholder' => 'e.g. Asked by mistake']) ?>
    </div>
  </section>
  <?php endforeach; endif; ?>
</section>

<?php
$orgOpts = '<option value="">Choose a business</option>';
foreach ($orgs as $id => $n) { $orgOpts .= '<option value="' . $id . '">' . htmlspecialchars($n) . '</option>'; }
?>
<?= sdUiCard('Award *promotional credit*',
    '<form method="post" action="' . $self . '" class="credit-promo">'
    . '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($csrf) . '"><input type="hidden" name="action" value="promo">'
    . sdUiField('Give it to', '<select class="ui-input" id="cpTarget" name="target"><option value="organization">A business (' . htmlspecialchars(str_replace(' and ', ' or ', sdCreditPushPlansText())) . ')</option><option value="exec">A sales exec</option></select>', 'cpTarget')
    . sdUiField('Business', '<select class="ui-input" id="cpOrg" name="org_id">' . $orgOpts . '</select>', 'cpOrg', $orgs ? 'Only businesses that can place paid listings are listed.' : 'No business is on ' . str_replace(' and ', ' or ', sdCreditPushPlansText()) . ' yet.')
    . sdUiField('Or the exec’s email', '<input class="ui-input" id="cpExec" name="exec_email" type="email" maxlength="190" placeholder="exec@dealership.co.za">', 'cpExec', 'Used when “A sales exec” is chosen.')
    . sdUiField('Amount (rand)', '<input class="ui-input" id="cpAmount" name="amount" inputmode="decimal" required maxlength="10" placeholder="100">', 'cpAmount', 'Up to ' . sdCreditMoney(SD_CREDIT_MAX_PROMO_CENTS) . ' at a time. Spent before bought credit; never refunded.')
    . sdUiField('Reason', '<input class="ui-input" id="cpReason" name="reason" required maxlength="200" placeholder="e.g. Launch pilot">', 'cpReason', 'They see it on their statement; it’s in the audit log.')
    . '<div class="credit-topup__go">' . sdUiButton('Award credit', null, 'primary', 'fa-solid fa-gift', ['type' => 'submit']) . '</div>'
    . '</form>', 'Brokers still earn the normal listing fee on promotional paid listings; SalesDesk pays it.', 'credit-card') ?>

<section aria-labelledby="crAccounts">
  <h2 class="ui-section-title" id="crAccounts">Balances</h2>
  <?php if (!$accounts): ?>
  <?= sdUiEmpty('No credit accounts yet', 'An account opens with a business’s or exec’s first top-up or promotional credit.', [], 'fa-solid fa-wallet') ?>
  <?php else: ?>
  <div class="ui-list">
    <?php foreach ($accounts as $a): ?>
    <?= sdUiRow(['icon' => $a['owner_type'] === 'organization' ? 'fa-solid fa-building' : 'fa-solid fa-user', 'title' => $a['name'],
        'sub' => $a['owner_type'] === 'organization' ? 'Business' : 'Sales exec',
        'meta' => array_values(array_filter([(int) $a['promo_cents'] > 0 ? sdCreditMoney((int) $a['promo_cents']) . ' promotional' : '',
                                             $a['balance']['held'] > 0 ? sdCreditMoney($a['balance']['held']) . ' set aside' : ''])),
        'value' => sdCreditMoney($a['balance']['available'])]) ?>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>

<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Listing credit';
$pageStyles  = ['/assets/css/credit.css'];
require_once '../../views/layout-app.php';
