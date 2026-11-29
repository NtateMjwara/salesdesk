<?php
/**
 * SalesDesk — Admin: Buyer data (POPIA access and deletion requests). Route: /app/admin/buyer-data
 *
 * Superadmins only, behind a fresh step-up code: the page shows buyers' personal details
 * from every dealership. Find a buyer's leads by phone, email, lead ref or lead number, see
 * everything held about them (for an access request), and "Erase buyer data" on a lead (for a
 * deletion request). The erase runs the same clean-up as the weekly cron/popia-scrub.php
 * (includes/popia.php) and is audited as lead.buyer_erased with the reason given.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once __DIR__ . '/../../includes/ui.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/superadmin.php';
require_once '../../includes/popia.php';

applyCachePolicy('auth');
requireSuperadmin();

$adminId = (int) $_SESSION['user_id'];
$query   = trim((string) ($_GET['q'] ?? ''));
$leadId  = (int) ($_GET['lead'] ?? 0);
$self    = '/app/admin/buyer-data' . ($leadId > 0 ? '?lead=' . $leadId : ($query !== '' ? '?q=' . urlencode($query) : ''));

sdRequireStepUp($self, 'Confirm it’s you to open buyer data. It holds buyers’ personal details.');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $postLead = (int) ($_POST['lead_id'] ?? 0);
    $back     = '/app/admin/buyer-data?lead=' . $postLead;
    sdRequireStepUp($back);
    if (($_POST['action'] ?? '') !== 'erase') {
        $_SESSION['flash_error'] = 'Unknown action. Nothing was changed.';
    } elseif (empty($_POST['confirm'])) {
        $_SESSION['flash_error'] = 'Tick the box to confirm. Nothing was changed.';
    } else {
        [$ok, $msg] = sdPopiaEraseLead($postLead, (string) ($_POST['reason'] ?? ''), $adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    }
    redirect($back);
}

$results = $query !== '' ? sdPopiaFindLeads($query) : [];
$lead    = $leadId > 0 ? sdPopiaLeadData($leadId) : null;
$erased  = $lead ? sdPopiaIsErased($lead) : false;

$runs = Database::getInstance()->query("
    SELECT run_at, records_scrubbed, operator, notes FROM popia_audit ORDER BY run_at DESC, id DESC LIMIT 10
")->fetchAll();

$stageLabel = static fn(string $s): string => ucfirst(str_replace('_', ' ', $s));
$val        = static fn($v): string => ($v === null || $v === '') ? '—' : htmlspecialchars((string) $v);
$intentText = ['within_30d' => 'Within 30 days', 'one_to_3mo' => 'In 1–3 months'];

$pageTitle  = 'Buyer data | Admin';
$pageStyles = ['/assets/css/admin.css', '/assets/css/buyer-data.css'];
ob_start();
?>
<div class="adm-detail-head">
  <h1 class="ui-title">Buyer data</h1>
</div>

<p class="adm-muted adm-gap">
  For POPIA requests from buyers. Find their enquiries, see what SalesDesk holds about them, and erase it when they
  ask. Buyer details on leads older than <?= (int) getPlatformConfigInt('popia_retention_days', DEFAULT_POPIA_RETENTION_DAYS) ?>
  days are cleared automatically every week.
</p>

<form method="GET" class="adm-filter bd-search" role="search">
  <label class="sr-only" for="bdQuery">Phone, email, lead ref or lead number</label>
  <input class="ui-input" id="bdQuery" name="q" value="<?= htmlspecialchars($query) ?>" required
         placeholder="Phone, email, lead ref (8 characters) or #lead number">
  <button class="ui-btn ui-btn--primary" type="submit">Find</button>
  <?php if ($query !== '' || $lead): ?><a class="ui-btn ui-btn--ghost" href="/app/admin/buyer-data">Clear</a><?php endif; ?>
</form>

<?php if ($query !== ''): ?>
<h2 class="ui-card__title">Matching enquiries <span class="adm-detail-sub"><?= count($results) ?></span></h2>
  <?php if (!$results): ?>
  <div class="card card-body bd-empty adm-gap">No enquiries match “<?= htmlspecialchars($query) ?>”. Phone numbers match on their last 9 digits.</div>
  <?php else: ?>
  <div class="ui-table-wrap adm-gap">
    <table class="ui-table">
      <thead><tr><th>Lead</th><th>Buyer</th><th>Car and dealership</th><th>Stage</th><th>Enquiry</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($results as $r): ?>
      <tr>
        <td class="adm-mono">#<?= (int) $r['id'] ?><div class="adm-sub"><?= htmlspecialchars(strtoupper(substr((string) $r['uuid'], 0, 8))) ?></div></td>
        <td>
          <?php if ($r['buyer_name'] === null && $r['buyer_phone'] === null && $r['buyer_email'] === null): ?>
          <span class="adm-sub">Details removed</span>
          <?php else: ?>
          <span class="adm-strong"><?= $val($r['buyer_name']) ?></span>
          <div class="adm-sub"><?= $val($r['buyer_phone']) ?> · <?= $val($r['buyer_email']) ?></div>
          <?php endif; ?>
        </td>
        <td><?= htmlspecialchars("{$r['year']} {$r['make']} {$r['model']}") ?><div class="adm-sub"><?= htmlspecialchars($r['dealer_name']) ?></div></td>
        <td><?= htmlspecialchars($stageLabel($r['status'])) ?></td>
        <td class="adm-sub"><?= date('d M Y', strtotime($r['created_at'])) ?></td>
        <td><a class="ui-btn ui-btn--ghost btn-xs" href="/app/admin/buyer-data?lead=<?= (int) $r['id'] ?>">Open</a></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>
<?php endif; ?>

<?php if ($leadId > 0 && !$lead): ?>
<div class="alert alert-error adm-gap"><span class="alert-icon">!</span><div>Lead #<?= $leadId ?> doesn’t exist.</div></div>
<?php elseif ($lead): ?>
<div class="card card-body adm-gap bd-lead">
  <div class="bd-lead-head">
    <div>
      <h2 class="adm-h2 bd-lead-title">Lead #<?= (int) $lead['id'] ?> · <?= htmlspecialchars("{$lead['year']} {$lead['make']} {$lead['model']}") ?></h2>
      <div class="adm-sub"><?= htmlspecialchars($lead['dealer_name']) ?> · <?= htmlspecialchars($stageLabel($lead['status'])) ?>
        · enquiry <?= date('d M Y', strtotime($lead['created_at'])) ?> · ref <?= htmlspecialchars(strtoupper(substr((string) $lead['uuid'], 0, 8))) ?></div>
    </div>
    <?php if ($erased): ?><span class="ui-pill ui-pill--red">Buyer data erased</span><?php endif; ?>
  </div>

  <h3 class="bd-h3">What SalesDesk holds about this buyer</h3>
  <dl class="bd-grid">
    <dt>Name</dt>    <dd><?= $val($lead['buyer_name']) ?></dd>
    <dt>Phone</dt>   <dd><?= $val($lead['buyer_phone']) ?></dd>
    <dt>Email</dt>   <dd><?= $val($lead['buyer_email']) ?></dd>
    <dt>Message</dt> <dd><?= $val($lead['buyer_message']) ?></dd>
    <dt>Timing</dt>  <dd><?= htmlspecialchars($intentText[$lead['buyer_intent'] ?? ''] ?? 'Just browsing') ?></dd>
    <dt>Consent</dt> <dd><?= $lead['consent_given'] ? 'Agreed to be contacted' . ($lead['consent_at'] ? ' on ' . date('d M Y H:i', strtotime($lead['consent_at'])) : '') : 'No consent recorded' ?></dd>
    <dt>Dealer’s old notes</dt> <dd class="bd-pre"><?= $val($lead['dealer_notes']) ?></dd>
  </dl>

  <h3 class="bd-h3">Timeline notes <span class="adm-detail-sub"><?= count($lead['notes']) ?></span></h3>
  <?php if (!$lead['notes']): ?>
  <p class="adm-sub">None.</p>
  <?php else: ?>
  <ul class="bd-list">
    <?php foreach ($lead['notes'] as $n): ?>
    <li><span class="adm-mono"><?= date('d M Y', strtotime($n['created_at'])) ?></span>
      <span class="adm-sub"><?= htmlspecialchars(str_replace('_', ' ', $n['type'])) ?></span>
      <span class="bd-pre"><?= htmlspecialchars($n['body']) ?></span></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>

  <h3 class="bd-h3">Follow-ups <span class="adm-detail-sub"><?= count($lead['tasks']) ?></span></h3>
  <?php if (!$lead['tasks']): ?>
  <p class="adm-sub">None.</p>
  <?php else: ?>
  <ul class="bd-list">
    <?php foreach ($lead['tasks'] as $t): ?>
    <li><span class="adm-mono"><?= date('d M Y', strtotime($t['due_at'])) ?></span>
      <span class="adm-sub"><?= $t['done_at'] ? 'done' : ($t['cancelled_at'] ? 'cancelled' : 'open') ?></span>
      <?= htmlspecialchars($t['title']) ?></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>

  <h3 class="bd-h3">Notes in the audit log <span class="adm-detail-sub"><?= count($lead['audit_notes']) ?></span></h3>
  <?php if (!$lead['audit_notes']): ?>
  <p class="adm-sub">None.</p>
  <?php else: ?>
  <ul class="bd-list">
    <?php foreach ($lead['audit_notes'] as $an): ?>
    <li><span class="adm-mono"><?= date('d M Y', strtotime($an['created_at'])) ?></span>
      <span class="adm-sub">stage change</span>
      <span class="bd-pre"><?= htmlspecialchars((string) $an['note']) ?></span></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>

  <p class="adm-sub bd-note">Not covered here: emails already sent about this lead, and the buyer’s details the
    dealership may have copied into its own systems.</p>

  <?php if (!$erased): ?>
  <form method="POST" class="bd-erase">
    <?= csrf_hidden_field() ?>
    <input type="hidden" name="action" value="erase">
    <input type="hidden" name="lead_id" value="<?= (int) $lead['id'] ?>">
    <h3 class="bd-h3 bd-danger">Erase buyer data</h3>
    <p class="adm-muted">Clears the name, phone, email, message, dealer notes, timeline notes, follow-ups,
      notifications and audit-log notes about this lead, and cancels open follow-ups. The lead, its stage, dates, consent record and any
      commission stay. This can’t be undone.</p>
    <label class="ui-field__label" for="bdReason">Reason</label>
    <input class="ui-input" id="bdReason" name="reason" required minlength="5" maxlength="200"
           placeholder="e.g. Deletion request received by email on 3 Dec (don't repeat the buyer's details)">
    <label class="bd-check"><input type="checkbox" name="confirm" value="1" required>
      I’ve checked this is the right buyer</label>
    <button class="ui-btn ui-btn--danger" type="submit">Erase buyer data</button>
  </form>
  <?php endif; ?>
</div>
<?php endif; ?>

<h2 class="ui-card__title">Recent clean-ups</h2>
<?php if (!$runs): ?>
<p class="adm-sub">No runs recorded yet.</p>
<?php else: ?>
<div class="ui-table-wrap">
  <table class="ui-table">
    <thead><tr><th>When</th><th>By</th><th>Leads cleared</th><th>Details</th></tr></thead>
    <tbody>
    <?php foreach ($runs as $run): ?>
    <tr>
      <td class="adm-sub"><?= date('d M Y H:i', strtotime($run['run_at'])) ?></td>
      <td class="adm-mono"><?= htmlspecialchars($run['operator']) ?></td>
      <td class="adm-mono"><?= (int) $run['records_scrubbed'] ?></td>
      <td class="adm-muted"><?= htmlspecialchars((string) $run['notes']) ?></td>
    </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
