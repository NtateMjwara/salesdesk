<?php
/**
 * SalesDesk — Admin: one account (0079). Superadmins only.
 * Route: /app/admin/payments-account?n=DL4827153 [&target=invoice:12]
 *
 * Record a payment that arrived, see what the account owes, its payments (undo a wrong one) and its statement.
 * A broker's number shows whose it is: brokers don't pay SalesDesk, it's the reference on their payouts.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/payments_ui.php';

applyCachePolicy('auth');
requireSuperadmin();

$adminId = (int) $_SESSION['user_id'];
$acct    = sdAccountsReady() ? sdAccountByNumber(is_string($_GET['n'] ?? null) ? $_GET['n'] : '') : null;
if (!$acct) {
    $_SESSION['flash_error'] = 'That account number doesn’t exist. Check it and try again.';
    redirect('/app/admin/payments');
}
$n    = sdAccountNumber($acct);
$self = '/app/admin/payments-account?n=' . $n;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'record') {   // keep what was typed: the code step and a refusal come back to this form
        $_SESSION['pay_form'] = ['n' => $n] + array_map(static fn($v) => mb_substr((string) $v, 0, 120),
            array_intersect_key($_POST, array_flip(['amount', 'paid_on', 'reference', 'target'])));
    }
    sdRequireStepUp($self, 'Confirm it’s you, then record it. Nothing was saved yet.');
    if ($action === 'record') {
        $cents = sdPayParseRand((string) ($_POST['amount'] ?? ''));
        [$ok, $msg] = $cents === null
            ? [false, 'Enter the amount received, in rand, for example 10 000.']
            : sdPaymentRecord($acct, $cents, (string) ($_POST['paid_on'] ?? ''), (string) ($_POST['reference'] ?? ''), $adminId, [
                'target' => (string) ($_POST['target'] ?? ''), 'form_key' => (string) ($_POST['form_key'] ?? ''), 'again' => !empty($_POST['again'])]);
        if ($ok) {
            unset($_SESSION['pay_form']);
        } else {
            $_SESSION['pay_form']['again'] = str_contains($msg, 'second payment');
        }
    } elseif ($action === 'undo') {
        $pay = Database::getInstance()->prepare('SELECT 1 FROM account_payments WHERE id = ? AND account_id = ?');
        $pay->execute([(int) ($_POST['payment_id'] ?? 0), (int) $acct['id']]);
        [$ok, $msg] = $pay->fetchColumn() ? sdPaymentUndo((int) $_POST['payment_id'], (string) ($_POST['reason'] ?? ''), $adminId) : [false, 'That payment isn’t on this account.'];
    } else {
        [$ok, $msg] = [false, 'Something went wrong. Please try again.'];
    }
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    redirect($self);
}

$isBroker = $acct['owner_type'] === 'broker';
$name     = sdAccountOwnerName($acct);
$items    = $isBroker ? [] : sdAccountOpenItems($acct);
$byKey    = array_column($items, null, 'key');
$owed     = sdAccountOwed($items);
$balance  = sdAccountBalance((int) $acct['id']);
$pays     = sdPaymentsRecent(30, (int) $acct['id']);
$old      = ($_SESSION['pay_form']['n'] ?? '') === $n ? $_SESSION['pay_form'] : [];
unset($_SESSION['pay_form']);
$target   = (string) ($old['target'] ?? (is_string($_GET['target'] ?? null) ? $_GET['target'] : ''));
$target   = isset($byKey[$target]) ? $target : '';
$amount   = (string) ($old['amount'] ?? ($target !== '' ? rtrim(rtrim(number_format($byKey[$target]['owing'] / 100, 2, '.', ''), '0'), '.') : ''));
$back     = '/app/admin/payments';
$ownerUrl = null;
if ($acct['owner_type'] === 'organization') {
    $d = Database::getInstance()->prepare('SELECT MIN(id) FROM dealers WHERE organization_id = ?');
    $d->execute([(int) $acct['owner_id']]);
    $ownerUrl = ($id = (int) $d->fetchColumn()) ? '/app/admin/dealerships-view?id=' . $id . '&tab=business' : null;
} else {
    $ownerUrl = '/app/admin/users-view?id=' . (int) $acct['owner_id'];
}
$opts = '<option value="">Let SalesDesk decide (oldest first)</option>';
foreach ($items as $it) {
    $mine  = $it['closer'] === $adminId;   // four-eyes
    $opts .= '<option value="' . sdUiE($it['key']) . '"' . ($it['key'] === $target ? ' selected' : '') . ($mine ? ' disabled' : '') . '>'
           . sdUiE($it['number'] . ' · ' . sdPayMoney($it['owing']) . ' · ' . $it['label'] . ($mine ? ' (you closed this deal)' : '')) . '</option>';
}

ob_start();
?>
<?= sdUiPageHeader($name, sdAccountTypeLabel($acct) . ' account ' . $n, $ownerUrl ? sdUiButton($acct['owner_type'] === 'organization' ? 'Open dealership' : 'Open user', $ownerUrl, 'ghost', 'fa-solid fa-user') : '', $back, 'Payments') ?>

<?php if ($isBroker): ?>
<?= sdUiCard('A broker’s *number*', sdPayNumberHtml($acct) . '<p class="pay-fine">Brokers don’t pay SalesDesk, so there’s nothing to record here. Use this number as the reference when you pay them (Admin → Payouts), so they recognise the payment on their own bank statement.</p>') ?>
<?php else: ?>
<div class="ui-stats pay-stats">
  <?= sdUiStat(sdPayMoney($owed), 'To pay', $owed ? 'Invoices due now or soon' : 'Nothing owed', null, $owed ? 'amber' : 'green') ?>
  <?= sdUiStat(sdPayMoney($balance), 'Balance', $balance ? 'Used for the next invoice' : 'No unused money') ?>
</div>

<section class="ui-card pay-record" id="record" aria-labelledby="payRecord">
  <h2 class="ui-card__title" id="payRecord">Record a <em>payment</em></h2>
  <p class="ui-card__sub">What arrived in the bank account. The customer gets a receipt by email.</p>
  <form method="post" action="<?= sdUiE($self) ?>">
    <?= csrf_hidden_field() ?>
    <input type="hidden" name="action" value="record">
    <input type="hidden" name="form_key" value="<?= bin2hex(random_bytes(16)) ?>">
    <div class="pay-record__row">
      <?= sdUiField('Amount (rand)', '<input class="ui-input" id="prAmount" name="amount" inputmode="decimal" required maxlength="16" autocomplete="off" placeholder="10 000" value="' . sdUiE($amount) . '">', 'prAmount') ?>
      <?= sdUiField('Date it arrived', '<input class="ui-input" id="prDate" name="paid_on" type="date" required max="' . date('Y-m-d') . '" value="' . sdUiE($old['paid_on'] ?? date('Y-m-d')) . '">', 'prDate') ?>
    </div>
    <?= sdUiField('Reference on the bank statement', '<input class="ui-input" id="prRef" name="reference" maxlength="120" autocomplete="off" value="' . sdUiE($old['reference'] ?? $n) . '">', 'prRef') ?>
    <?= $items ? sdUiField('What it pays', '<select class="ui-input" id="prTarget" name="target">' . $opts . '</select>', 'prTarget', 'Money left over stays on the account and pays the next invoice.') : '<p class="pay-fine">Nothing is waiting for payment, so the money stays on the account and pays the next invoice.</p>' ?>
    <?php if (!empty($old['again'])): ?>
    <label class="pay-check"><input type="checkbox" name="again" value="1"> <span>It’s a second payment of the same amount</span></label>
    <?php endif; ?>
    <div><?= sdUiButton('Record payment', null, 'primary', 'fa-solid fa-check', ['type' => 'submit']) ?></div>
  </form>
</section>

<section aria-labelledby="payItems">
  <h2 class="ui-section-title" id="payItems">Waiting for payment</h2>
  <?= $items ? sdPayItemsHtml($items) : sdUiEmpty('Nothing waiting', 'Everything is paid.', [], 'fa-solid fa-circle-check', 'done') ?>
</section>

<section aria-labelledby="payList">
  <h2 class="ui-section-title" id="payments"><span id="payList">Payments received</span></h2>
  <?php if (!$pays): ?>
  <?= sdUiEmpty('No payments yet', 'Payments you record show here.', [], 'fa-solid fa-money-bill-transfer', 'no-results') ?>
  <?php else: foreach ($pays as $p): ?>
  <div class="ui-card pay-item<?= $p['undone_at'] ? ' is-undone' : '' ?>">
    <div class="pay-item__main">
      <strong><?= sdUiE(sdPayMoney((int) $p['amount_cents'])) ?></strong> <?= $p['undone_at'] ? sdUiPill('undone', 'Undone') : '' ?>
      <p class="pay-fine"><?= date('j M Y', strtotime((string) $p['paid_on'])) ?><?= $p['reference'] !== '' ? ' · “' . sdUiE($p['reference']) . '”' : '' ?> ·
        <?= $p['undone_at'] ? 'undone ' . date('j M Y', strtotime((string) $p['undone_at'])) . ': ' . sdUiE($p['undo_reason'])
                            : ($p['paid'] ? 'paid ' . sdUiE(implode(', ', $p['paid'])) : 'on the account for the next invoice') ?></p>
      <p class="pay-fine">Recorded <?= date('j M Y, H:i', strtotime((string) $p['created_at'])) ?><?= $p['by_email'] ? ' by ' . sdUiE($p['by_email']) : '' ?><?= $p['source'] === 'statement' ? ' from the bank statement' : '' ?></p>
    </div>
    <?php if (!$p['undone_at']): ?>
    <?= sdUiReasonSheet('Undo', [CSRF_TOKEN_NAME => generateCSRFToken(), 'action' => 'undo', 'payment_id' => (string) (int) $p['id']], [
        'action' => $self, 'title' => 'Undo this payment?', 'ok' => 'Undo payment', 'required' => true,
        'detail' => sdPayMoney((int) $p['amount_cents']) . ' comes off this account and what it paid is owed again. Not possible once it has started a plan or added listing credit.',
        'placeholder' => 'e.g. Recorded on the wrong account']) ?>
    <?php endif; ?>
  </div>
  <?php endforeach; endif; ?>
</section>

<?= sdPayStatementHtml($acct, is_string($_GET['period'] ?? null) ? $_GET['period'] : '12m', $self . '&') ?>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = $name . ' · Payments';
$pageStyles  = ['/assets/css/payments.css'];
require_once '../../views/layout-app.php';
