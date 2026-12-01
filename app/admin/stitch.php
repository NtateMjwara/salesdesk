<?php
/**
 * SalesDesk — Admin: Stitch (0043). Superadmins only.
 * Route: /app/admin/stitch
 *
 *   - Set-up status: settings found (includes/stitch.config.php), test or live, database update 0043, webhooks.
 *   - "Check connection": a token for each job (payments, payouts, webhooks, subscriptions) and every Stitch operation,
 *     type and bank code SalesDesk relies on, looked up in Stitch's live schema (sdStitchCheckConnection()).
 *   - "Connect webhooks": registers /api/billing/stitch-webhook with Stitch and keeps the signing secret.
 *   - Every online payment and every webhook, with what SalesDesk did with it.
 * Both buttons need the step-up code.
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/ui.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/billing.php';
require_once '../../includes/stitch_payments.php';
require_once '../../includes/stitch_payouts.php';

applyCachePolicy('auth');
requireSuperadmin();
$adminId = (int) $_SESSION['user_id'];
$self    = '/app/admin/stitch';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    sdRequireStepUp($self);
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'check') {
        $_SESSION['stitch_check'] = ['at' => time(), 'rows' => sdStitchCheckConnection()];
        writeAuditLog('stitch.connection_checked', 'platform', 0, null, ['ok' => !in_array(false, array_column($_SESSION['stitch_check']['rows'], 2), true)], $adminId);
        $_SESSION['flash_ok'] = 'Connection checked. The results are below.';
    } elseif ($action === 'connect_webhooks') {
        [$ok, $msg] = sdStitchConnectWebhooks($adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    }
    redirect($self . ($action === 'check' ? '#check' : ''));
}

$configured = sdStitchConfigured();
$ready      = sdStitchReady();
$test       = sdStitchTestMode();
$hooks      = $ready ? Database::getInstance()->query("SELECT * FROM stitch_webhooks WHERE active = 1 ORDER BY id DESC")->fetchAll() : [];
$secrets    = $ready ? sdStitchWebhookSecrets() : [];
$check      = $_SESSION['stitch_check'] ?? null;
$payments   = sdStitchRecentPayments(30);
$events     = sdStitchRecentEvents(30);
$pfLeft     = sdBillingReady() ? (int) Database::getInstance()->query("SELECT COUNT(*) FROM subscriptions WHERE provider = 'payfast' AND current_period_end > NOW()")->fetchColumn() : 0;
$e          = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
$purposeLbl = ['topup' => 'Push credit', 'invoice' => 'Enterprise invoice', 'commission' => 'Commission invoice'];

ob_start();
?>
<?= sdUiPageHeader('Stitch', 'Online payments, monthly debit orders and broker payouts.') ?>

<div class="ui-stats">
  <?= sdUiStat($configured ? ($test ? 'Test' : 'Live') : 'Off', 'Stitch', $configured ? sdStitchClientId() : 'includes/stitch.config.php missing', null, $configured ? ($test ? 'amber' : 'green') : 'red') ?>
  <?= sdUiStat($ready ? 'Done' : 'To run', 'Database update 0043', $ready ? 'Tables ready' : 'Admin → Database updates', $ready ? null : '/app/admin/migrations', $ready ? 'green' : 'red') ?>
  <?= sdUiStat($secrets ? 'Connected' : 'Not yet', 'Webhooks', $secrets ? count($hooks) . ' subscription' . (count($hooks) === 1 ? '' : 's') : 'Press Connect webhooks', null, $secrets ? 'green' : 'amber') ?>
  <?= sdUiStat((string) $pfLeft, 'Still on PayFast', $pfLeft ? 'Keep payfast.config.php until they end' : 'PayFast can be removed', null, $pfLeft ? '' : 'green') ?>
</div>

<?php if (!$configured): ?>
<div class="adm-viewnote"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>
  <strong>Stitch isn’t set up.</strong> On the server, copy <span class="adm-mono">includes/stitch.config.example.php</span> to
  <span class="adm-mono">includes/stitch.config.php</span> and fill in your client ID and secret (test client first). Until then nothing is charged
  through Stitch: monthly plans stay on PayFast (or “Request Pro”), top-ups and invoices are paid by EFT, payouts are recorded by hand.</div></div>
<?php else: ?>

<?php ob_start(); ?>
  <ol class="adm-steps">
    <li><strong>Check connection</strong> (below): every line should be OK. A missing token means that product isn’t switched on for your Stitch client; ask Stitch to enable it.</li>
    <li><strong>Connect webhooks</strong>: Stitch then tells SalesDesk the moment a payment, debit order or payout changes. Webhook address:
      <span class="adm-mono"><?= $e(sdStitchWebhookUrl()) ?></span></li>
    <li><strong>Ask Stitch to allowlist <?= $e(parse_url(SITE_URL, PHP_URL_HOST) ?: SITE_URL) ?></strong> for redirects (test clients only allow localhost by default),
      and for payouts, to set up your float account and keep it funded.</li>
    <li>Make a small test payment of each kind (top-up, invoice, commission invoice, a monthly plan, a payout), then switch to your live client and
      <span class="adm-mono">STITCH_MODE 'live'</span>.</li>
  </ol>
  <div class="ui-actions">
    <?= sdUiPostButton('Check connection', [CSRF_TOKEN_NAME => generateCSRFToken(), 'action' => 'check'], 'primary', 'fa-solid fa-rotate') ?>
    <?php if ($ready): ?>
    <?= sdUiPostButton($secrets ? 'Connect webhooks again' : 'Connect webhooks', [CSRF_TOKEN_NAME => generateCSRFToken(), 'action' => 'connect_webhooks'], 'secondary', 'fa-solid fa-link',
        sdUiConfirmAttrs('Register SalesDesk’s webhook with Stitch?', 'Stitch will post payment, debit order and payout updates to ' . sdStitchWebhookUrl() . '.', 'Connect', false)) ?>
    <?php endif; ?>
  </div>
<?= sdUiCard('Set *up*', ob_get_clean()) ?>

<h2 class="ui-section-title" id="check">Connection check</h2>
<?php if (!$check): ?>
<?= sdUiEmpty('Not checked yet', 'Press Check connection: SalesDesk asks Stitch for a token for each product and looks up every operation it uses in Stitch’s schema.', [], 'fa-solid fa-circle-check') ?>
<?php else: ?>
<p class="adm-sub adm-gap">Checked <?= $e(date('j M Y, H:i', (int) $check['at'])) ?>. Send a screenshot of anything marked “Fix” to whoever maintains SalesDesk: it names the exact field or operation to correct.</p>
<div class="ui-table-wrap adm-gap">
  <table class="ui-table">
    <thead><tr><th>Area</th><th>What</th><th>Result</th><th>Detail</th></tr></thead>
    <tbody>
    <?php foreach ($check['rows'] as [$job, $item, $ok, $detail]): ?>
    <tr>
      <td><?= $e(ucfirst($job)) ?></td>
      <td class="adm-mono"><?= $e($item) ?></td>
      <td><?= $ok ? sdUiPill('ok', 'OK', 'green') : sdUiPill('fix', 'Fix', 'red') ?></td>
      <td class="adm-sub stitch-detail"><?= $e($detail) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
<?php endif; ?>

<h2 class="ui-section-title">Online payments</h2>
<?php if (!$payments): ?>
<?= sdUiEmpty('None yet', 'Push credit top-ups, Enterprise invoices and commission invoices paid through Stitch show here.', [], 'fa-solid fa-money-bill-transfer') ?>
<?php else: ?>
<div class="ui-table-wrap adm-gap">
  <table class="ui-table">
    <thead><tr><th>Started</th><th>For</th><th>Who</th><th>Amount</th><th>Status</th></tr></thead>
    <tbody>
    <?php foreach ($payments as $p): ?>
    <tr>
      <td class="adm-sub"><?= $e(date('j M, H:i', strtotime((string) $p['created_at']))) ?></td>
      <td><?= $e($purposeLbl[$p['purpose']] ?? $p['purpose']) ?> #<?= (int) $p['purpose_id'] ?><div class="adm-sub adm-mono"><?= $e(substr((string) $p['stitch_id'], -12)) ?></div></td>
      <td class="adm-sub"><?= $e($p['email'] ?? '—') ?></td>
      <td class="is-num"><?= $e(formatZAR(((int) $p['amount_cents']) / 100)) ?></td>
      <td><?= match ($p['status']) {
              'complete' => $p['error'] ? sdUiPill('fix', 'Received, not applied', 'red') : sdUiPill('paid', 'Paid'),
              'pending', 'started' => sdUiPill('pending', 'Waiting'),
              'failed' => sdUiPill('failed', 'Failed'),
              default => sdUiPill($p['status'], ucfirst((string) $p['status']), 'grey'),
          } ?><?php if ($p['error']): ?><div class="adm-sub"><?= $e($p['error']) ?></div><?php endif; ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<h2 class="ui-section-title">Webhooks received</h2>
<?php if (!$events): ?>
<?= sdUiEmpty('None yet', 'Every notification Stitch sends (signed and checked) shows here with what SalesDesk did with it.', [], 'fa-solid fa-circle-check', 'done') ?>
<?php else: ?>
<div class="ui-table-wrap">
  <table class="ui-table">
    <thead><tr><th>When</th><th>Type</th><th>Stitch id</th><th>Outcome</th></tr></thead>
    <tbody>
    <?php foreach ($events as $ev): $bad = str_starts_with((string) $ev['outcome'], 'error') || str_starts_with((string) $ev['outcome'], 'rejected') || str_contains((string) $ev['outcome'], 'not applied'); ?>
    <tr>
      <td class="adm-sub"><?= $e(date('j M, H:i', strtotime((string) $ev['received_at']))) ?></td>
      <td class="adm-mono"><?= $e($ev['event_type']) ?></td>
      <td class="adm-mono adm-sub"><?= $e(substr((string) $ev['resource_id'], -16)) ?></td>
      <td><span class="ui-pill <?= $bad ? 'ui-pill--red' : (str_starts_with((string) $ev['outcome'], 'ignored') ? 'ui-pill--grey' : 'ui-pill--green') ?>"><?= $e($ev['outcome'] ?? 'received') ?></span></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Stitch | Admin';
$pageStyles  = ['/assets/css/admin.css'];
require_once '../../views/layout-app.php';
