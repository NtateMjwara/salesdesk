<?php
/**
 * SalesDesk — Admin: pay one broker by EFT (0083; includes/payouts.php). Superadmins only.
 * Route: /app/admin/payout-pay?type=commission|listing&id=
 *
 * The only page that shows a broker's full account number: after the step-up code, only to someone who may pay this
 * payout (four-eyes, the dealership has paid), and every view is in the audit log. Recording the payment posts to
 * /app/admin/payouts, which checks everything again.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/ui.php';
require_once '../../includes/payouts.php';
require_once '../../includes/push_earnings.php';
require_once '../../includes/account_payments.php';

applyCachePolicy('auth');
requireSuperadmin();

$adminId = (int) $_SESSION['user_id'];
$type    = ($_GET['type'] ?? '') === 'listing' ? 'listing' : 'commission';
$id      = (int) ($_GET['id'] ?? 0);
$back    = '/app/admin/payouts' . ($type === 'listing' ? '#push' : '#scheduled');

$p = $id > 0 ? sdPayoutView($type, $id) : null;
if (!$p) {
    $_SESSION['flash_error'] = 'That payout doesn’t exist.';
    redirect($back);
}
if ($why = sdPayoutPayBlock($p, $adminId)) {
    $_SESSION['flash_error'] = $why;
    redirect($back);
}
sdRequireStepUp('/app/admin/payout-pay?type=' . $type . '&id=' . $id, 'Confirm it’s you to see the broker’s bank details.');

$bank   = $p['bank'];
$number = $bank ? sdBankNumber($bank) : null;
if ($number !== null) {
    writeAuditLog('payout.bank_viewed', $type === 'commission' ? 'payout' : 'push_payout', $id, null,
        ['broker_id' => (int) $p['broker_id'], 'bank_account_id' => (int) $bank['id'], 'account' => '···' . substr($number, -4)], $adminId);
}
$ref    = sdPayReference('broker', (int) $p['broker_id']);
$amount = formatZAR((float) $p['amount']);
$lines  = $number === null ? [] : [
    ['Amount', $amount, number_format((float) $p['amount'], 2, '.', '')],
    ['Account holder', $bank['account_holder'], $bank['account_holder']],
    ['Bank', $bank['bank_name'], null],
    ['Account number', trim(chunk_split($number, 4, ' ')), $number],
    ['Branch code', $bank['branch_code'], $bank['branch_code']],
    ['Account type', ucfirst((string) $bank['account_type']), null],
    ['Their reference', $ref !== '' ? $ref : 'SalesDesk', $ref !== '' ? $ref : 'SalesDesk'],
];

ob_start();
?>
<?= sdUiPageHeader('Pay *' . str_replace('*', '', $p['broker']) . '*', $p['for'], '', $back, 'Payouts') ?>

<?php if ($p['bank_changed']): ?>
<div class="alert alert-warn adm-gap"><i class="fa-solid fa-triangle-exclamation alert-icon" aria-hidden="true"></i>
  <div><strong>This bank account was changed on <?= date('j M Y', strtotime($p['bank_changed'])) ?>.</strong> If you’re not sure it was the broker, phone them before you pay.</div></div>
<?php endif; ?>
<?php if (!$p['broker_active']): ?>
<div class="alert alert-warn adm-gap"><i class="fa-solid fa-triangle-exclamation alert-icon" aria-hidden="true"></i>
  <div><strong>This broker’s account isn’t active.</strong> Check why before you pay.</div></div>
<?php endif; ?>

<?php if ($number === null): ?>
<?= sdUiEmpty('This account number can’t be read', 'The broker has to add their bank account again on their Earnings page. The payout then moves to it by itself.',
    [['Back to payouts', $back, 'secondary']], 'fa-solid fa-building-columns') ?>
<?php else: ?>
<section class="ui-card" aria-labelledby="ppBank">
  <h2 class="ui-card__title" id="ppBank">1. Send the <em>EFT</em></h2>
  <p class="ui-card__sub">From SalesDesk’s own bank account, in your banking app.</p>
  <dl class="pay-bank pay-bank--copy">
    <?php foreach ($lines as [$k, $v, $copy]): ?>
    <div<?= $k === 'Amount' ? ' class="is-ref"' : '' ?>><dt><?= sdUiE($k) ?></dt><dd><?= sdUiE($v) ?></dd><?= $copy !== null ? str_replace('type="button"', 'type="button" aria-label="Copy ' . sdUiE(strtolower($k)) . '"', sdUiCopyButton((string) $copy, 'Copy')) : '' ?></div>
    <?php endforeach; ?>
  </dl>
</section>

<section class="ui-card" aria-labelledby="ppDone">
  <h2 class="ui-card__title" id="ppDone">2. Record it as <em>paid</em></h2>
  <p class="ui-card__sub">Only once the bank has accepted it. The broker gets an email with this reference.</p>
  <form method="post" action="/app/admin/payouts" <?= sdUiConfirmAttrs('Have you sent ' . $amount . '?', 'It’s marked as paid to ' . $p['broker'] . ', and they’re told. This can’t be undone.', 'Yes, it’s paid', false) ?>>
    <?= csrf_hidden_field() ?>
    <input type="hidden" name="action" value="<?= $type === 'commission' ? 'mark_paid' : 'push_mark_paid' ?>">
    <input type="hidden" name="<?= $type === 'commission' ? 'payout_id' : 'push_payout_id' ?>" value="<?= $id ?>">
    <?php if ($type === 'commission'): ?><input type="hidden" name="commission_id" value="<?= (int) $p['commission_id'] ?>"><?php endif; ?>
    <input type="hidden" name="bank_account_id" value="<?= (int) $bank['id'] ?>">
    <?= sdUiField('Reference on their statement', '<input class="ui-input" id="ppRef" name="reference_number" maxlength="80" required value="' . sdUiE($ref) . '">', 'ppRef') ?>
    <div class="ui-card__actions"><?= sdUiButton('Mark as paid', null, 'primary', 'fa-solid fa-check', ['type' => 'submit']) ?></div>
  </form>
</section>
<p class="pay-fine">EFT came back? Use “Mark failed” on the payouts page. Opening this page is recorded in the audit log.</p>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Pay a broker';
$pageStyles  = ['/assets/css/admin.css', '/assets/css/payments.css'];
require_once '../../views/layout-app.php';
