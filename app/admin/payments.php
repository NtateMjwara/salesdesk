<?php
/**
 * SalesDesk — Admin: Payments (0079; includes/account_payments.php). Superadmins only.
 * Route: /app/admin/payments
 *
 * EFTs from customers: find the account by its number or name and record what arrived (on its own page,
 * payments-account), see what's waiting for payment, and the latest payments. The bank statement upload is the second
 * tab, our own banking details the third. Spec: docs/decisions/manual-payments.md.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/payments_ui.php';

applyCachePolicy('auth');
requireSuperadmin();   // platform-wide, money

$self  = '/app/admin/payments';
$ready = sdAccountsReady();
$q     = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 80) : '';
if ($ready && $q !== '' && ($hit = sdAccountByNumber($q))) {   // an account number goes straight to its account
    redirect('/app/admin/payments-account?n=' . sdAccountNumber($hit));
}
$found   = $ready && $q !== '' ? sdAccountsSearch($q, '', max(1, (int) ($_GET['page'] ?? 1))) : null;
$waiting = $ready && $q === '' ? sdAccountsWaiting(60) : [];
$debts   = array_values(array_filter($waiting, static fn($i) => !$i['order']));
$orders  = array_values(array_filter($waiting, static fn($i) => $i['order']));
$recent  = $ready && $q === '' ? sdPaymentsRecent(20) : [];
$sum     = $ready ? sdPaymentsSummary() : [];
$late    = array_filter($debts, static fn($i) => strtotime($i['due']) < time());

ob_start();
?>
<?= sdUiPageHeader('*Payments*', 'EFTs from dealerships and sales execs. Each one has an account number to use as the reference for everything it pays.') ?>

<?php if (!$ready): ?>
<?= sdUiEmpty('Payments aren’t on yet', 'Run database update 0079 in Database updates first.', [['Database updates', '/app/admin/migrations']], 'fa-solid fa-money-bill-transfer') ?>
<?php else: ?>
<?= sdPayTabs('payments') ?>

<?php if (!sdBankDetails()): ?>
<div class="alert alert-error"><span class="alert-icon">!</span><div><strong>Your bank account isn’t set.</strong> Invoices ask people to email support for it. <a href="/app/admin/banking">Add the banking details</a>.</div></div>
<?php endif; ?>

<form method="get" action="<?= $self ?>" class="ui-card pay-find" role="search">
  <?= sdUiField('Who paid?', '<input class="ui-input" id="payQ" name="q" type="search" required maxlength="80" autocomplete="off" placeholder="DL4827153, a dealership or a name" value="' . sdUiE($q) . '">', 'payQ', 'The account number is the reference on the bank statement.') ?>
  <?= sdUiButton('Find account', null, 'primary', 'fa-solid fa-magnifying-glass', ['type' => 'submit']) ?>
</form>

<?php if ($found !== null): ?>
<section aria-labelledby="payFound">
  <h2 class="ui-section-title" id="payFound"><?= $found['total'] ?> account<?= $found['total'] === 1 ? '' : 's' ?> found</h2>
  <?php if (!$found['rows']): ?>
  <?= sdUiEmpty('No account matches “' . $q . '”', sdAccountNumbersIn($q) || preg_match('/\d{5,}/', $q) ? 'Check the number: one wrong digit makes it invalid, so it can’t point to somebody else.' : 'Try part of the dealership’s name, or the person’s email address.', [['All payments', $self, 'secondary']], 'fa-solid fa-magnifying-glass', 'no-results') ?>
  <?php else: ?>
  <div class="ui-list">
    <?php foreach ($found['rows'] as $a): ?>
    <?= sdUiRow(['icon' => $a['owner_type'] === 'organization' ? 'fa-solid fa-building' : 'fa-solid fa-user', 'title' => $a['name'], 'sub' => sdAccountNumber($a),
        'meta' => array_values(array_filter([sdAccountTypeLabel($a), (string) $a['email']])), 'href' => '/app/admin/payments-account?n=' . sdAccountNumber($a)]) ?>
    <?php endforeach; ?>
  </div>
  <?= sdUiPager($found['page'], $found['pages'], static fn(int $p): string => $self . '?q=' . urlencode($q) . '&page=' . $p) ?>
  <?php endif; ?>
</section>
<?php else: ?>

<div class="ui-stats">
  <?= sdUiStat(sdPayMoney($sum['month_cents']), 'Received in ' . date('F'), '', null, 'green') ?>
  <?= sdUiStat(sdPayMoney(array_sum(array_column($debts, 'owing'))), 'Owed to SalesDesk', count($debts) . ' invoice' . (count($debts) === 1 ? '' : 's'), $debts ? '#owed' : null) ?>
  <?= sdUiStat((string) count($late), 'Overdue', $late ? sdPayMoney(array_sum(array_column($late, 'owing'))) : 'None', $late ? '#owed' : null, $late ? 'red' : '') ?>
  <?= sdUiStat(sdPayMoney($sum['balance_cents']), 'Unused balances', 'Paid in, for next invoices') ?>
</div>

<?php foreach ([['owed', 'Owed', $debts, 'Nothing is owed', 'Unpaid plan and commission invoices show here.'],
                ['orders', 'Waiting to start', $orders, 'Nothing waiting', 'Plans that start, and top-ups that are added, once they’re paid show here. Nobody owes these.']] as [$id, $title, $list, $none, $noneText]): ?>
<section aria-labelledby="pay-<?= $id ?>">
  <h2 class="ui-section-title" id="<?= $id ?>"><span id="pay-<?= $id ?>"><?= $title ?></span> <span class="adm-count"><?= count($list) ?></span></h2>
  <?php if (!$list): ?>
  <?= sdUiEmpty($none, $noneText, [], 'fa-solid fa-circle-check', 'done') ?>
  <?php else: ?>
  <div class="ui-list">
    <?php foreach ($list as $it): $n = sdAccountNumber($it['acct']); $isLate = !$it['order'] && strtotime($it['due']) < time(); ?>
    <?= sdUiRow(['icon' => 'fa-solid fa-file-invoice', 'title' => $it['name'], 'sub' => $it['label'],
        'meta' => array_values(array_filter([$n, $it['number'], ($it['order'] ? 'Pay by ' : 'Due ') . date('j M Y', strtotime($it['due'])), $it['received'] > 0 ? sdPayMoney($it['received']) . ' received' : ''])),
        'pill' => $isLate ? sdUiPill('overdue') : '', 'value' => sdPayMoney($it['owing']),
        'href' => '/app/admin/payments-account?n=' . $n . '&target=' . urlencode($it['key']) . '#record']) ?>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>
<?php endforeach; ?>

<section aria-labelledby="payRecent">
  <h2 class="ui-section-title" id="payRecent">Latest payments</h2>
  <?php if (!$recent): ?>
  <?= sdUiEmpty('No payments recorded yet', 'Find the account above, or upload a bank statement and confirm what it matches.', [['Upload a statement', '/app/admin/payments-statement', 'secondary']], 'fa-solid fa-money-bill-transfer') ?>
  <?php else: ?>
  <div class="ui-list">
    <?php foreach ($recent as $p): ?>
    <?= sdUiRow(['icon' => 'fa-solid fa-money-bill-transfer', 'tone' => $p['undone_at'] ? '' : 'green', 'title' => $p['name'], 'muted' => (bool) $p['undone_at'],
        'sub' => $p['undone_at'] ? 'Undone: ' . $p['undo_reason'] : ($p['paid'] ? 'Paid ' . implode(', ', $p['paid']) : 'On the account for the next invoice'),
        'meta' => array_values(array_filter([$p['acct'] ? sdAccountNumber($p['acct']) : '', date('j M Y', strtotime((string) $p['paid_on'])), $p['source'] === 'statement' ? 'From the bank statement' : ''])),
        'pill' => $p['undone_at'] ? sdUiPill('undone', 'Undone') : '', 'value' => sdPayMoney((int) $p['amount_cents']),
        'href' => $p['acct'] ? '/app/admin/payments-account?n=' . sdAccountNumber($p['acct']) . '#payments' : null]) ?>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Payments';
$pageStyles  = ['/assets/css/payments.css'];
require_once '../../views/layout-app.php';
