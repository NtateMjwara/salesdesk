<?php
/**
 * SalesDesk — Admin: Bank statement (0079; includes/bank_statement.php). Superadmins only.
 * Route: /app/admin/payments-statement
 *
 * Upload the CSV from internet banking. Money-in lines are matched to accounts by the number in their reference;
 * nothing is recorded until it's confirmed here: all sure matches in one go, or line by line. The file isn't kept.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/payments_ui.php';
require_once '../../includes/bank_statement.php';

applyCachePolicy('auth');
requireSuperadmin();

$adminId = (int) $_SESSION['user_id'];
$self    = '/app/admin/payments-statement';
if (!sdAccountsReady()) {
    redirect('/app/admin/payments');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    sdRequireStepUp($self, 'Confirm it’s you, then do that again. Nothing was saved yet.');
    $action = (string) ($_POST['action'] ?? '');
    $lineId = (int) ($_POST['line_id'] ?? 0);
    if ($action === 'upload') {
        $f = $_FILES['statement'] ?? null;
        if (!is_array($f) || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
            [$ok, $msg] = [false, in_array($f['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'That file is too big. Choose a shorter period.' : 'Choose the statement file first.'];
        } elseif ((int) $f['size'] > SD_BANK_FILE_MAX) {
            [$ok, $msg] = [false, 'That file is too big. Choose a shorter period.'];
        } else {
            [$ok, $msg] = sdBankImport((string) file_get_contents((string) $f['tmp_name']), $adminId);
        }
    } elseif ($action === 'confirm_all') {
        [$ok, $msg] = sdBankConfirmAll((array) ($_POST['lines'] ?? []), $adminId);
    } elseif ($action === 'record') {
        $acct = sdAccountByNumber((string) ($_POST['number'] ?? ''));
        [$ok, $msg] = $acct ? sdBankRecordLine($lineId, $acct, $adminId, !empty($_POST['again'])) : [false, 'That account number doesn’t exist. Check it, or find the account under Payments.'];
    } elseif ($action === 'ignore') {
        [$ok, $msg] = sdBankIgnore($lineId, $adminId);
    } else {
        [$ok, $msg] = [false, 'Something went wrong. Please try again.'];
    }
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    redirect($self);
}

$lines = sdBankNewLines();
$sure  = array_values(array_filter($lines, static fn($l) => $l['suggest']['acct'] && $l['suggest']['sure']));
$rest  = array_values(array_filter($lines, static fn($l) => !($l['suggest']['acct'] && $l['suggest']['sure'])));
$csrf  = [CSRF_TOKEN_NAME => generateCSRFToken()];

/** One line: what the bank says, whose it looks like, and what to do with it. */
$card = static function (array $l) use ($self, $csrf): string {
    $s    = $l['suggest'];
    $id   = (int) $l['id'];
    $num  = $s['acct'] ? sdAccountNumber($s['acct']) : '';
    $html = '<div class="ui-card pay-line"><div class="pay-line__bank"><strong>' . sdUiE(sdPayMoney((int) $l['amount_cents'])) . '</strong>'
          . '<p class="pay-fine">' . date('j M Y', strtotime((string) $l['paid_on'])) . ' · ' . ($l['description'] !== '' ? sdUiE($l['description']) : 'No reference') . '</p></div><div class="pay-line__who">';
    if ($s['acct']) {
        $html .= '<p><a href="/app/admin/payments-account?n=' . $num . '">' . sdUiE(sdAccountOwnerName($s['acct'])) . '</a> <span class="pay-sub">' . $num . '</span></p><p class="pay-fine">' . sdUiE($s['why'])
               . ($s['twin'] ? '. Already recorded by hand on ' . date('j M', strtotime((string) $s['twin']['paid_on'])) . ': confirming only ticks the line off.' : '') . '</p>';
    } else {
        $html .= '<p class="pay-fine">No account number we know in the reference.</p>';
    }
    $html .= '</div><div class="pay-line__do">';
    $html .= '<form method="post" action="' . $self . '" class="pay-line__form">' . csrf_hidden_field() . '<input type="hidden" name="action" value="record"><input type="hidden" name="line_id" value="' . $id . '">'
           . '<label class="sr-only" for="ln' . $id . '">Account number for ' . sdUiE(sdPayMoney((int) $l['amount_cents'])) . '</label>'
           . '<input class="ui-input" id="ln' . $id . '" name="number" required maxlength="20" autocomplete="off" placeholder="DL4827153" value="' . sdUiE($num) . '">'
           . sdUiButton($s['twin'] ? 'Tick off' : 'Record', null, 'secondary', 'fa-solid fa-check', ['type' => 'submit']) . '</form>'
           . sdUiPostButton('Not a customer', $csrf + ['action' => 'ignore', 'line_id' => (string) $id], 'ghost', 'fa-solid fa-xmark',
               sdUiConfirmAttrs('Ignore this line?', 'Use this for money that isn’t from a customer. Its description is deleted and it won’t come back.', 'Ignore', false), $self) . '</div>';
    if ($s['twin']) {
        $html .= '<form method="post" action="' . $self . '" class="pay-line__again">' . csrf_hidden_field() . '<input type="hidden" name="action" value="record"><input type="hidden" name="again" value="1"><input type="hidden" name="line_id" value="' . $id . '"><input type="hidden" name="number" value="' . $num . '">'
               . '<button class="pay-link" type="submit">It’s another payment of the same amount: record it too</button></form>';
    }
    return $html . '</div>';
};

ob_start();
?>
<?= sdUiPageHeader('Bank *statement*', 'Upload the statement and SalesDesk matches each payment to its account. You confirm before anything is recorded.') ?>
<?= sdPayTabs('statement') ?>

<form method="post" action="<?= $self ?>" enctype="multipart/form-data" class="ui-card pay-find">
  <?= csrf_hidden_field() ?>
  <input type="hidden" name="action" value="upload">
  <?= sdUiField('Statement file (CSV)', '<input class="ui-input pay-file" id="bsFile" name="statement" type="file" accept=".csv,text/csv,text/plain" required>', 'bsFile', 'Download it as CSV from internet banking. Overlapping periods are fine: a line is only added once. The file isn’t kept.') ?>
  <?= sdUiButton('Upload', null, $sure ? 'secondary' : 'primary', 'fa-solid fa-upload', ['type' => 'submit']) ?>
</form>

<?php if (!$lines): ?>
<?= sdUiEmpty('Nothing to check', 'Payments from a statement you upload show here until you’ve dealt with them.', [], 'fa-solid fa-circle-check', 'done') ?>
<?php else: ?>

<?php if ($sure): ?>
<section aria-labelledby="bsSure">
  <div class="pay-head">
    <h2 class="ui-section-title" id="bsSure">Matched <span class="adm-count"><?= count($sure) ?></span></h2>
    <form method="post" action="<?= $self ?>" class="ui-inline-form" <?= sdUiConfirmAttrs('Record ' . count($sure) . ' payment' . (count($sure) === 1 ? '' : 's') . '?', sdPayMoney(array_sum(array_map(static fn($l) => $l['suggest']['twin'] ? 0 : (int) $l['amount_cents'], $sure))) . ' in total' . (array_filter(array_column(array_column($sure, 'suggest'), 'twin')) ? '; what you already recorded by hand is only ticked off' : '') . '. Each customer gets a receipt, and plans and top-ups that are now paid start straight away.', 'Record', false) ?>>
      <?= csrf_hidden_field() ?><input type="hidden" name="action" value="confirm_all">
      <?php foreach ($sure as $l): ?><input type="hidden" name="lines[]" value="<?= (int) $l['id'] ?>"><?php endforeach; ?>
      <?= sdUiButton('Record all ' . count($sure), null, 'primary', 'fa-solid fa-check', ['type' => 'submit']) ?>
    </form>
  </div>
  <?php foreach ($sure as $l) { echo $card($l); } ?>
</section>
<?php endif; ?>

<?php if ($rest): ?>
<section aria-labelledby="bsRest">
  <h2 class="ui-section-title" id="bsRest">Needs you <span class="adm-count"><?= count($rest) ?></span></h2>
  <p class="pay-fine pay-gap">Type the account number if you know whose it is (find it by name under <a href="/app/admin/payments">Payments</a>), or mark it as not a customer.</p>
  <?php foreach ($rest as $l) { echo $card($l); } ?>
</section>
<?php endif; ?>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Bank statement';
$pageStyles  = ['/assets/css/payments.css'];
require_once '../../views/layout-app.php';
