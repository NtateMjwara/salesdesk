<?php
/**
 * SalesDesk — Admin: Stitch (0043). Superadmins only.
 * Route: /app/admin/stitch
 *
 *   - Set-up status: settings found (includes/stitch.config.php), test or live, database update 0043, webhook secret.
 *   - "Check connection": reaching Stitch Express, signing in for payments and for card subscriptions, and the read-only
 *     calls SalesDesk relies on (sdStitchCheckConnection()). Nothing is created or charged.
 *   - "Connect to Stitch": registers /api/billing/stitch-webhook (keeping the signing secret) and the return address
 *     /app/billing/stitch-return with Stitch. Safe to press again.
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
    } elseif ($action === 'connect') {
        [$ok, $msg] = sdStitchConnect($adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    }
    redirect($self . ($action === 'check' ? '#check' : ''));
}

$configured = sdStitchConfigured();
$ready      = sdStitchReady();
$test       = sdStitchTestMode();
$secrets    = $ready ? sdStitchWebhookSecrets() : [];
$check      = $_SESSION['stitch_check'] ?? null;
$payments   = sdStitchRecentPayments(30);
$events     = sdStitchRecentEvents(30);
$pfLeft     = sdBillingReady() ? (int) Database::getInstance()->query("SELECT COUNT(*) FROM subscriptions WHERE provider = 'payfast' AND current_period_end > NOW()")->fetchColumn() : 0;
$e          = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES);
$purposeLbl = ['topup' => 'Push credit', 'invoice' => 'Enterprise invoice', 'commission' => 'Commission invoice'];

ob_start();
?>
<?= sdUiPageHeader('Stitch', 'Online payments and monthly card subscriptions (Stitch Express).') ?>

<div class="ui-stats">
  <?= sdUiStat($configured ? ($test ? 'Test' : 'Live') : 'Off', 'Stitch', $configured ? sdStitchClientId() : 'includes/stitch.config.php missing', null, $configured ? ($test ? 'amber' : 'green') : 'red') ?>
  <?= sdUiStat($ready ? 'Done' : 'To run', 'Database update 0043', $ready ? 'Tables ready' : 'Admin → Database updates', $ready ? null : '/app/admin/migrations', $ready ? 'green' : 'red') ?>
  <?= sdUiStat($secrets ? 'Connected' : 'Not yet', 'Webhook', $secrets ? 'Signing secret saved' : 'Press Connect to Stitch', null, $secrets ? 'green' : 'amber') ?>
  <?= sdUiStat((string) $pfLeft, 'Still on PayFast', $pfLeft ? 'Keep payfast.config.php until they end' : 'PayFast can be removed', null, $pfLeft ? '' : 'green') ?>
</div>

<?php if (!$configured): ?>
<div class="adm-viewnote"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><div>
  <strong>Stitch isn’t set up.</strong> On the server, copy <span class="adm-mono">includes/stitch.config.example.php</span> to
  <span class="adm-mono">includes/stitch.config.php</span> and fill in your client ID and secret (test client first). Until then nothing is charged
  through Stitch: monthly plans stay on PayFast (or “Request Pro”) and top-ups and invoices are paid by EFT.</div></div>
<?php else: ?>

<?php ob_start(); ?>
  <ol class="adm-steps">
    <li><strong>Check connection</strong> (below). “Payments” must be OK before anyone can pay online.</li>
    <li><strong>Connect to Stitch</strong>: registers SalesDesk’s webhook (<span class="adm-mono"><?= $e(sdStitchWebhookUrl()) ?></span>), so a payment is
      confirmed the moment it’s made, and the address customers return to after paying (<span class="adm-mono"><?= $e(sdStitchReturnUrl()) ?></span>).</li>
    <li><strong>Monthly plans by card</strong>: ask Stitch to enable recurring card payments (subscriptions) for your account. When “Subscriptions” shows OK,
      add <span class="adm-mono">define('STITCH_SUBSCRIPTIONS', true);</span> to stitch.config.php. Until then new sign-ups stay on PayFast.<?= sdStitchSubscriptionsEnabled() ? ' <strong>On.</strong>' : '' ?></li>
    <li>Make a small test payment of each kind (top-up, invoice, commission invoice, a monthly plan), then switch to your live client and
      <span class="adm-mono">STITCH_MODE 'live'</span>.</li>
  </ol>
  <p class="adm-sub">Broker payouts stay EFT recorded in Admin → Payouts: Stitch Express only withdraws to SalesDesk’s own bank account, it can’t pay brokers.</p>
  <div class="ui-actions">
    <?= sdUiPostButton('Check connection', [CSRF_TOKEN_NAME => generateCSRFToken(), 'action' => 'check'], 'primary', 'fa-solid fa-rotate') ?>
    <?php if ($ready): ?>
    <?= sdUiPostButton($secrets ? 'Connect to Stitch again' : 'Connect to Stitch', [CSRF_TOKEN_NAME => generateCSRFToken(), 'action' => 'connect'], 'secondary', 'fa-solid fa-link',
        sdUiConfirmAttrs('Connect SalesDesk to Stitch?', 'Stitch will post payments to ' . sdStitchWebhookUrl() . ' and send customers back to ' . sdStitchReturnUrl() . '.', 'Connect', false)) ?>
    <?php endif; ?>
  </div>
<?= sdUiCard('Set *up*', ob_get_clean()) ?>

<h2 class="ui-section-title" id="check">Connection check</h2>
<?php if (!$check): ?>
<?= sdUiEmpty('Not checked yet', 'Press Check connection: SalesDesk signs in to Stitch for each product and reads what it relies on. Nothing is charged.', [], 'fa-solid fa-circle-check') ?>
<?php else: ?>
<p class="adm-sub adm-gap">Checked <?= $e(date('j M Y, H:i', (int) $check['at'])) ?>. Send a screenshot of anything marked “Fix” to whoever maintains SalesDesk: it says exactly what to fix.</p>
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

<h2 class="ui-section-title">Webhooks and refused requests</h2>
<?php if (!$events): ?>
<?= sdUiEmpty('None yet', 'Every notification Stitch sends (signed and checked), and anything Stitch refused to start, shows here.', [], 'fa-solid fa-circle-check', 'done') ?>
<?php else: ?>
<div class="ui-table-wrap">
  <table class="ui-table">
    <thead><tr><th>When</th><th>Type</th><th>Stitch id</th><th>Outcome</th></tr></thead>
    <tbody>
    <?php foreach ($events as $ev): $bad = str_starts_with((string) $ev['outcome'], 'error') || str_starts_with((string) $ev['outcome'], 'rejected') || str_starts_with((string) $ev['outcome'], 'failed') || str_contains((string) $ev['outcome'], 'not applied'); ?>
    <tr>
      <td class="adm-sub"><?= $e(date('j M, H:i', strtotime((string) $ev['received_at']))) ?></td>
      <td class="adm-mono"><?= $e($ev['event_type']) ?></td>
      <td class="adm-mono adm-sub"><?= $e(substr((string) $ev['resource_id'], -16)) ?></td>
      <?php if (str_starts_with((string) $ev['event_type'], 'refused')): ?>
      <td><span class="ui-pill ui-pill--red">refused</span><div class="adm-sub"><?= $e(substr((string) $ev['outcome'], 7)) ?></div></td>
      <?php else: ?>
      <td><span class="ui-pill <?= $bad ? 'ui-pill--red' : (str_starts_with((string) $ev['outcome'], 'ignored') ? 'ui-pill--grey' : 'ui-pill--green') ?>"><?= $e($ev['outcome'] ?? 'received') ?></span></td>
      <?php endif; ?>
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
