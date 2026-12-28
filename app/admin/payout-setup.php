<?php
/**
 * SalesDesk — Admin: turn on paying brokers (0083; includes/bank_accounts.php). Superadmins only.
 * Route: /app/admin/payout-setup
 *
 * One button makes the key on the server and encrypts every broker's account number; then the superadmin keeps a copy
 * of the key. The key itself is never shown here: whoever has it and the database can read every account number. (Only
 * when the server can't write the file does this page hand out a NEW, unused key to upload.)
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/ui.php';
require_once '../../includes/bank_accounts.php';

applyCachePolicy('auth');
requireSuperadmin();

$adminId = (int) $_SESSION['user_id'];
$self    = '/app/admin/payout-setup';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    sdRequireStepUp($self, 'Confirm it’s you, then press the button again. Nothing was changed yet.');
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'keyfile') {   // a new, unused key to upload; never the one in use
        if (sdBankKey() !== null || !in_array(sdBankCryptState(), ['off', 'no_key'], true)) {
            $_SESSION['flash_error'] = 'There’s already a key on the server.';
            redirect($self);
        }
        writeAuditLog('bank_encryption.key_file_downloaded', 'platform', 0, null, null, $adminId);
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="bank-key.config.php"');
        header('Cache-Control: no-store');
        echo sdBankKeyFileText();
        exit;
    }
    [$ok, $msg] = match ($action) {
        'on'       => sdBankCryptTurnOn($adminId),
        'backedup' => sdBankKeyBackedUp($adminId),
        'again'    => sdBankKeyStartAgain($adminId),
        default    => [false, 'Something went wrong. Please try again.'],
    };
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    redirect($self);
}

$state   = sdBankCryptState();
$backup  = getPlatformConfig('bank_key_backup', '');
$check   = sdBankCryptCheck();
$n       = (int) Database::getInstance()->query('SELECT COUNT(*) FROM bank_accounts')->fetchColumn();
$byHand  = in_array($state, ['off', 'no_key'], true) && sdBankKey() === null && (is_file(SD_BANK_KEY_FILE) || !is_writable(dirname(SD_BANK_KEY_FILE)));
$file    = '<span class="pay-mono">includes/bank-key.config.php</span>';
$post    = static fn(string $label, string $action, string $variant = 'primary', string $icon = '', string $confirm = ''): string
    => sdUiPostButton($label, [CSRF_TOKEN_NAME => generateCSRFToken(), 'action' => $action], $variant, $icon, $confirm, '/app/admin/payout-setup');
$upload  = '<p>This server isn’t allowed to save the key file itself, so you do it once:</p><ol class="pay-steps"><li>Download the key file.</li>'
    . '<li>Upload it to the <span class="pay-mono">includes</span> folder on the server, with the name <span class="pay-mono">bank-key.config.php</span>.</li>'
    . '<li>Keep a copy in a password manager, delete the download, and come back here.</li></ol><div class="pay-act">' . $post('Download a key file', 'keyfile', $state === 'off' ? 'primary' : 'secondary', 'fa-solid fa-lock') . '</div>';

ob_start();
?>
<?= sdUiPageHeader('Paying *brokers*', 'Brokers’ bank account numbers have to be encrypted before anyone can be paid.', '', '/app/admin/payouts', 'Payouts') ?>

<?php if ($state === 'migrate'): ?>
<?= sdUiCard('Run the database *update* first', '<p>Database update 0083 adds what this needs. Then come back here.</p><div class="pay-act">' . sdUiButton('Database updates', '/app/admin/migrations', 'primary') . '</div>') ?>

<?php elseif ($state === 'off'): ?>
<?php if ($byHand): ?>
<?= sdUiCard('Add the *key*', $upload) ?>
<?php else: ?>
<?= sdUiCard('Turn it *on*', '<p>One press does it all:</p><ol class="pay-steps"><li>makes a secret key and saves it on this server only;</li>'
    . '<li>encrypts the ' . ($n === 1 ? 'one bank account' : $n . ' bank accounts') . ' saved so far, checking each one can be read back;</li><li>opens the Pay button on Payouts.</li></ol>'
    . '<p>From then on every new or changed account is encrypted as it’s saved.</p><div class="pay-act">'
    . $post('Turn on paying brokers', 'on', 'primary', 'fa-solid fa-lock', sdUiConfirmAttrs('Turn on paying brokers?', 'Account numbers are encrypted on this server. Afterwards, save a copy of the key.', 'Turn on', false)) . '</div>') ?>
<?php endif; ?>

<?php elseif ($state === 'part'): ?>
<?= sdUiCard('Finish *encrypting*', '<p>Some bank account numbers aren’t encrypted yet. Nobody can be paid until they are.</p><div class="pay-act">' . $post('Finish', 'on', 'primary', 'fa-solid fa-lock') . '</div>') ?>

<?php elseif ($state === 'on'): ?>
<?= sdUiCard('It’s *on*', '<p>' . sdUiPill('active', 'Brokers can be paid') . '</p><p>' . ($check['total'] === 0 ? 'No broker has added a bank account yet. Each one is encrypted when it’s saved.'
    : ($check['bad'] === 0 ? ($check['total'] === 1 ? 'The one bank account is' : 'All ' . $check['total'] . ' bank accounts are') . ' encrypted, and ' . ($check['total'] === 1 ? 'was' : 'were') . ' read back correctly just now.'
        : $check['ok'] . ' of ' . $check['total'] . ' bank accounts can be read. ' . $check['bad'] . ' can’t: those brokers have to add their account again.')) . '</p>'
    . '<p class="pay-fine">The full number shows only on the Pay page: to a superadmin, after an emailed code, for a payout they’re allowed to pay. Every look is in the audit log.</p>'
    . ($backup !== '' ? '<div class="pay-act">' . sdUiButton('Go to payouts', '/app/admin/payouts', 'primary') . '</div>' : '')) ?>

<?= sdUiCard($backup !== '' ? 'The key is *kept safe*' : 'Now save a copy of the *key*', $backup !== ''
    ? '<p>You confirmed a copy on ' . date('j M Y', strtotime($backup)) . '. The key in use is ' . (is_file(SD_BANK_KEY_FILE) ? $file . ' on the server' : 'the server’s BANK_ENCRYPTION_KEY setting') . '. Don’t delete it when you upload new files.</p>'
    : (is_file(SD_BANK_KEY_FILE)
        ? '<p>If the server lost this file, no account number could be read and every broker would have to add theirs again.</p><ol class="pay-steps"><li>In your hosting’s File Manager, open ' . $file . '.</li>'
            . '<li>Copy what’s in it into a password manager.</li><li>Don’t email it, put it in a chat or add it to GitHub.</li></ol>'
        : '<p>The key is the server’s BANK_ENCRYPTION_KEY setting. Keep a copy of it in a password manager.</p>')
      . '<div class="pay-act">' . $post('I’ve saved a copy', 'backedup', 'primary', 'fa-solid fa-check') . '</div>') ?>

<?php else: /* no_key, wrong_key */ ?>
<?= sdUiCard($state === 'no_key' ? 'The key is *missing*' : 'This isn’t the right *key*', '<p>' . ($state === 'no_key' ? $file . ' isn’t on the server, or can’t be read'
    : $file . ' isn’t the one the account numbers were encrypted with') . ', so no broker can be paid and brokers can’t save a bank account.</p>'
    . '<p><strong>Put your saved copy back</strong> at ' . $file . ', then reload this page. Nothing is lost.</p>') ?>
<?php if ($byHand) { echo sdUiCard('No copy? Make a new *key*', $upload); } ?>
<?= sdUiCard('The key is *gone for good*', '<p>Start again with a new key. The account numbers saved so far can’t be read any more, so every broker is asked to add their bank account again. Payouts wait and nothing else changes.</p><div class="pay-act">'
    . $post('Start again with a new key', 'again', 'danger', '', sdUiConfirmAttrs('Start again with a new key?', 'Every broker has to add their bank account again. If you can still find the old key, put it back instead.', 'Start again')) . '</div>') ?>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Paying brokers';
$pageStyles  = ['/assets/css/admin.css', '/assets/css/payments.css'];
require_once '../../views/layout-app.php';
