<?php
/**
 * SalesDesk — Admin: our banking details (28 Dec 2026; includes/bank_details.php). Superadmins only.
 * Route: /app/admin/banking
 *
 * The account customers pay into, shown on every invoice: the built-in one (includes/bank.config.php on the server)
 * until it's changed here. Changing it needs the step-up code, is audited, and every superadmin is emailed. Works
 * without database update 0079. Also the switch for paying online (off: no payment company has accepted SalesDesk yet).
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/payments_ui.php';
require_once '../../includes/stitch_payments.php';
require_once '../../includes/billing.php';

applyCachePolicy('auth');
requireSuperadmin();

$adminId = (int) $_SESSION['user_id'];
$self    = '/app/admin/banking';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'save') {   // keep what was typed through the code step or a refusal
        $_SESSION['bank_form'] = array_map(static fn($v) => mb_substr((string) $v, 0, 120), array_intersect_key($_POST, SD_BANK_FIELDS));
    }
    sdRequireStepUp($self, 'Confirm it’s you, then save again. Nothing was changed yet.');
    if ($action === 'save') {
        [$ok, $msg] = sdBankSave($_POST, $adminId);
        if ($ok) {
            unset($_SESSION['bank_form']);
        }
    } elseif ($action === 'builtin') {
        [$ok, $msg] = sdBankUseBuiltIn($adminId);
    } elseif ($action === 'online') {
        [$ok, $msg] = sdSetOnlinePayments(($_POST['on'] ?? '') === '1', $adminId);
    } else {
        [$ok, $msg] = [false, 'Something went wrong. Please try again.'];
    }
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    redirect($self);
}

$saved   = sdBankSaved();
$built   = sdBankBuiltIn();
$now     = sdBankDetails();
$form    = ($_SESSION['bank_form'] ?? []) + ($now ?? []);
unset($_SESSION['bank_form']);
$ready   = sdAccountsReady();
$online  = sdOnlinePaymentsOn();
$company = [sdStitchOn() ? 'Stitch' : '', sdPayfastConfigured() ? 'PayFast' : ''];
$company = implode(' and ', array_filter($company));
$hints   = ['bank' => 'e.g. Capitec Business', 'holder' => 'Exactly as the bank has it', 'account' => 'Digits only', 'branch' => '5 or 6 digits', 'type' => 'Optional, e.g. Business account', 'swift' => 'Optional, only for payments from abroad. It isn’t shown on invoices.'];

ob_start();
?>
<?= sdUiPageHeader('Banking *details*', 'The account customers pay into. It shows on every invoice and invoice email.') ?>
<?php if ($ready) { echo sdPayTabs('banking'); } ?>

<?= sdUiCard('On invoices *now*', ($now
    ? sdPayBankHtml('') . '<p class="pay-fine">' . ($saved ? 'Changed here' . ($built ? '; a built-in account is kept as the fallback.' : '.') : 'This is the built-in account.') . '</p>'
      . ($saved && $built && $saved != $built ? '<div>' . sdUiPostButton('Go back to the built-in account (···' . substr($built['account'], -4) . ')', [CSRF_TOKEN_NAME => generateCSRFToken(), 'action' => 'builtin'], 'ghost', 'fa-solid fa-rotate-left',
            sdUiConfirmAttrs('Go back to the built-in account?', 'Invoices will show ' . $built['bank'] . ' account ···' . substr($built['account'], -4) . ' again.', 'Go back', false), $self) . '</div>' : '')
    : '<p>No bank account is set. Invoices ask people to email support for it. Fill in the form below, or upload <span class="adm-mono">includes/bank.config.php</span> to the server.</p>')) ?>

<section class="ui-card" aria-labelledby="bkChange">
  <h2 class="ui-card__title" id="bkChange">Change the <em>account</em></h2>
  <p class="ui-card__sub">Check every digit: people will pay into whatever you save. All superadmins are told about the change.</p>
  <form method="post" action="<?= $self ?>" <?= sdUiConfirmAttrs('Save these banking details?', 'Every invoice, including those already sent, shows the new account when it’s opened. Emails already sent still show the old one.', 'Save', false) ?>>
    <?= csrf_hidden_field() ?>
    <input type="hidden" name="action" value="save">
    <div class="pay-grid">
      <?php foreach (SD_BANK_FIELDS as $k => [, $label, $max]): ?>
      <?= sdUiField($label, '<input class="ui-input" id="bk_' . $k . '" name="' . $k . '" maxlength="' . $max . '" autocomplete="off"' . (in_array($k, ['account', 'branch'], true) ? ' inputmode="numeric"' : '') . (in_array($k, ['type', 'swift'], true) ? '' : ' required')
          . ' value="' . sdUiE($form[$k] ?? '') . '">', 'bk_' . $k, $hints[$k]) ?>
      <?php endforeach; ?>
    </div>
    <div><?= sdUiButton('Save banking details', null, 'primary', 'fa-solid fa-check', ['type' => 'submit']) ?></div>
  </form>
</section>

<?php if ($ready): ?>
<?= sdUiCard('Paying *online*', '<p>' . ($online ? 'On' . ($company ? ': customers can also pay online through ' . sdUiE($company) . '.' : ', but no payment company is set up, so nothing shows.')
        : 'Off. Everyone pays by EFT with their account number.' . ($company ? ' ' . sdUiE($company) . ' is still set up on the server.' : '')) . '</p>'
    . '<p class="pay-fine">Switch this on once a payment company has accepted SalesDesk. Card subscriptions already running carry on either way.</p>'
    . '<div class="pay-act">' . sdUiPostButton($online ? 'Switch off' : 'Switch on', [CSRF_TOKEN_NAME => generateCSRFToken(), 'action' => 'online', 'on' => $online ? '0' : '1'], 'secondary', '',
        sdUiConfirmAttrs($online ? 'Switch online payment off?' : 'Switch online payment on?', $online ? 'Pay now buttons disappear; people pay by EFT.' : 'Pay now buttons show wherever a payment company is set up.', $online ? 'Switch off' : 'Switch on', false), $self) . '</div>') ?>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Banking details';
$pageStyles  = ['/assets/css/payments.css'];
require_once '../../views/layout-app.php';
