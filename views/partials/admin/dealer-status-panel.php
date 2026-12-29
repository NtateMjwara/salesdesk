<?php
/**
 * Admin partial — a dealership's status and its principal (0084, 29 Dec 2026). Tab "Status & principal".
 *
 * Expects: array $dealer (getManagedDealer row), int $dealerId, int $adminId, string $self
 *
 *   • Active / Deactivated: may its people work in it? Superadmins (includes/dealer_status.php)
 *   • Online / Offline: do buyers see it? Managing admins where SalesDesk runs it, superadmins everywhere
 *   • Principal: install, replace, move, remove. Superadmins, with a review and a code (includes/dealer_principal.php)
 */
require_once __DIR__ . '/../../../includes/dealer_principal.php';

$spE     = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$spSuper = isSuperadmin($adminId);
$spName  = (string) $dealer['company_name'];
$spState = sdDealerState($dealer);
$spWho   = sdPrincipalPerson($dealer['user_id'] !== null ? (int) $dealer['user_id'] : null);
$spSelf  = $self . '&tab=status';
$spCsrf  = [CSRF_TOKEN_NAME => generateCSRFToken(), 'dealer_id' => $dealerId];
$spCan   = $spSuper || !$spWho;   // online / offline

$spDraft  = $_SESSION['principal_draft'] ?? null;
$spDraft  = $spSuper && $spDraft && (int) $spDraft['dealer_id'] === $dealerId && time() - (int) $spDraft['at'] < 1800 ? $spDraft : null;
$spPlan   = $spDraft && isset($_GET['review']) ? sdPrincipalPlan($dealerId, $spDraft['in']) : null;
$spChange = in_array($_GET['change'] ?? '', ['replace', 'move', 'remove'], true) ? $_GET['change'] : '';
$spIn     = $spDraft['in'] ?? [];
?>
<?php if ($spPlan && $spPlan['ok']): /* ── Review: what will happen ── */ ?>
<section class="ui-card adm-card adm-card-wide" id="principal" aria-labelledby="spReviewT">
  <h2 class="ui-card__title" id="spReviewT"><?= $spE($spPlan['title']) ?></h2>
  <ul class="adm-points">
    <?php foreach ($spPlan['points'] as $p): ?><li><?= $spE($p) ?></li><?php endforeach; ?>
    <?php if (trim((string) ($spIn['reason'] ?? '')) !== ''): ?><li>Reason they’ll see: “<?= $spE(trim((string) $spIn['reason'])) ?>”</li><?php endif; ?>
  </ul>
  <div class="ui-actions">
    <?= sdUiPostButton($spPlan['button'], $spCsrf + ['action' => 'principal_apply', 'key' => sdPrincipalKey($spPlan)],
          $spPlan['in'] ? 'primary' : 'danger-solid', '', '', $spSelf) ?>
    <?= sdUiPostButton('Cancel', $spCsrf + ['action' => 'principal_cancel'], 'ghost', '', '', $spSelf) ?>
  </div>
</section>
<?php return; endif; ?>

<section class="ui-card adm-card adm-card-wide" aria-labelledby="spStatusT">
  <h2 class="ui-card__title" id="spStatusT">Status</h2>
  <ul class="adm-list">
    <li class="adm-list-row adm-status-row">
      <div>
        <div class="adm-strong">On SalesDesk <?= $spState === 'deactivated' ? sdUiPill('deactivated', 'Deactivated', 'red') : sdUiPill('active', 'Active') ?></div>
        <div class="adm-sub"><?php if ($spState === 'deactivated'): ?>
          Nobody can work in it since <?= $spE(date('j M Y, H:i', strtotime((string) $dealer['deactivated_at']))) ?>.<?= $dealer['deactivated_reason'] ? ' Reason: “' . $spE($dealer['deactivated_reason']) . '”.' : '' ?>
        <?php else: ?>Its principal and sales execs can work in it.<?php endif; ?></div>
      </div>
      <?php if (!$spSuper): ?>
      <span class="adm-sub">Only a superadmin can change this.</span>
      <?php elseif (!sdDealerStatusReady()): ?>
      <span class="adm-sub">Run <strong>0084</strong> in <a href="/app/admin/migrations">Database updates</a> to deactivate dealerships.</span>
      <?php elseif ($spState === 'deactivated'): ?>
      <?= sdUiPostButton('Activate', $spCsrf + ['action' => 'dealer_activate'], 'primary', 'fa-solid fa-power-off',
            sdUiConfirmAttrs('Activate ' . $spName . '?', (int) $dealer['deactivated_was_online']
                ? 'Its people can work in it again, and it goes back online with the cars that were on sale. Its principal and sales execs are told.'
                : 'Its people can work in it again. It stays offline, as it was before. Its principal and sales execs are told.', 'Activate', false), $spSelf) ?>
      <?php else: ?>
      <?= sdUiReasonSheet('Deactivate', $spCsrf + ['action' => 'dealer_deactivate'], ['action' => $spSelf, 'icon' => 'fa-solid fa-power-off',
            'title'  => 'Deactivate ' . $spName . '?',
            'detail' => 'Its cars come off SalesDesk, and its principal and sales execs can’t work in it until you activate it again. Nothing is deleted. ' . implode(' ', sdDealerDeactivateNotes($dealerId)),
            'help'   => 'If you add a reason, the principal sees it.']) ?>
      <?php endif; ?>
    </li>
    <li class="adm-list-row adm-status-row">
      <div>
        <div class="adm-strong">Shown to buyers <?= $dealer['is_active'] ? sdUiPill('active', 'Online') : sdUiPill('offline', 'Offline', 'grey') ?></div>
        <div class="adm-sub"><?= match ($spState) {
            'online'      => 'Buyers see the dealership and its cars.',
            'deactivated' => 'Hidden from buyers while it’s deactivated.',
            'suspended'   => 'Offline because its principal is suspended. It comes back when you reinstate them, or change the principal below and bring it online.',
            default       => 'Hidden from buyers, with its cars paused. Its people can still work in it.',
        } ?></div>
      </div>
      <?php if ($spState === 'online' && $spCan): ?>
      <?= sdUiPostButton('Take offline', $spCsrf + ['action' => 'deactivate'], 'secondary', '',
            sdUiConfirmAttrs('Take ' . $spName . ' offline?', 'Buyers can’t see it and its cars are paused. Its people keep working in it, and you can bring it back at any time.', 'Take offline'), $spSelf) ?>
      <?php elseif ($spState === 'offline' && $spCan): ?>
      <?= sdUiPostButton('Bring online', $spCsrf + ['action' => 'activate'], 'primary', '',
            sdUiConfirmAttrs('Bring ' . $spName . ' online?', 'Buyers see it, and its paused cars go back on sale (not the ones someone paused on purpose or SalesDesk holds).', 'Bring online', false), $spSelf) ?>
      <?php elseif ($spState === 'suspended' && $spWho): ?>
      <?= sdUiButton('Open the principal’s account', '/app/admin/users-view?id=' . (int) $spWho['id'] . '&tab=account', 'secondary') ?>
      <?php elseif (!$spCan): ?>
      <span class="adm-sub">Only a superadmin can change this.</span>
      <?php endif; ?>
    </li>
  </ul>
</section>

<section class="ui-card adm-card adm-card-wide" id="principal" aria-labelledby="spPrincipalT">
  <h2 class="ui-card__title" id="spPrincipalT">Principal</h2>
  <?php if ($spWho): ?>
  <div class="adm-principal-who">
      <div class="adm-strong"><a href="/app/admin/users-view?id=<?= (int) $spWho['id'] ?>"><?= $spE($spWho['name']) ?></a> <?= $spWho['status'] === 'active' ? '' : adminStatusBadge((string) $spWho['status']) ?></div>
      <div class="adm-sub"><?= $spE(implode(' · ', array_unique(array_filter([$spWho['name'] === $spWho['email'] ? '' : $spWho['email'], $spWho['phone'] ?? ''])))) ?></div>
      <div class="adm-sub"><?= $spWho['last_login'] ? 'Last signed in ' . $spE(date('j M Y', strtotime((string) $spWho['last_login']))) : 'Hasn’t signed in yet' ?></div>
  </div>
  <?php $spDeleg = sdPhase3Ready() ? sdActiveDelegation($dealerId) : null; ?>
  <p class="adm-muted">They run the dealership, and SalesDesk staff can only view it<?= $spDeleg ? '. Right now they let SalesDesk help, until ' . $spE(date('j M Y, H:i', strtotime((string) $spDeleg['expires_at']))) . ($spDeleg['note'] ? ' (“' . $spE($spDeleg['note']) . '”)' : '') : '' ?>.</p>
  <?php else: ?>
  <p class="adm-muted">No principal: SalesDesk runs this dealership.</p>
  <?php endif; ?>

  <?php if (!$spSuper): ?>
  <p class="adm-sub">Only a superadmin can change the principal.</p>
  <?php else: ?>
  <?php if ($spWho): ?>
  <nav class="ui-actions adm-principal-nav" aria-label="Change the principal">
    <?php foreach (['replace' => 'Replace', 'move' => 'Move to another dealership', 'remove' => 'Remove'] as $k => $label): ?>
    <a class="ui-btn ui-btn--<?= $spChange === $k ? 'secondary is-on' : 'secondary' ?>" href="<?= $spSelf ?>&amp;change=<?= $k ?>#principal"<?= $spChange === $k ? ' aria-current="true"' : '' ?>><?= $label ?></a>
    <?php endforeach; ?>
  </nav>
  <?php endif; ?>

  <?php if (!$spWho || $spChange === 'replace'): ?>
  <form method="post" action="<?= $spSelf ?>" class="adm-principal-form">
    <?= csrf_hidden_field() ?>
    <input type="hidden" name="action" value="principal_review">
    <input type="hidden" name="do" value="set">
    <h3 class="ui-section-title"><?= $spWho ? 'Who takes over from ' . $spE($spWho['name']) . '?' : 'Install a principal' ?></h3>
    <?= sdUiField('Email address', '<input class="ui-input" id="spEmail" name="email" type="email" required maxlength="255" autocomplete="off" value="' . $spE(($spIn['do'] ?? '') === 'set' ? $spIn['email'] : '') . '">', 'spEmail',
          'Someone with a dealer account, also if they run another dealership now. No account yet? Add their name and we’ll invite them.') ?>
    <div class="adm-grid-2">
      <?= sdUiField('First name (new account)', '<input class="ui-input" id="spFirst" name="first" maxlength="60" autocomplete="off" value="' . $spE($spIn['first'] ?? '') . '">', 'spFirst') ?>
      <?= sdUiField('Last name (optional)', '<input class="ui-input" id="spLast" name="last" maxlength="60" autocomplete="off" value="' . $spE($spIn['last'] ?? '') . '">', 'spLast') ?>
    </div>
    <?= sdUiButton('Continue', null, $spState === 'online' || $spWho ? 'primary' : 'secondary', '', ['type' => 'submit']) ?>
    <p class="adm-sub">You’ll see what changes before anything happens.</p>
  </form>
  <?php elseif ($spChange === 'move'): ?>
  <form method="post" action="<?= $spSelf ?>" class="adm-principal-form">
    <?= csrf_hidden_field() ?>
    <input type="hidden" name="action" value="principal_review">
    <input type="hidden" name="do" value="move">
    <h3 class="ui-section-title">Where does <?= $spE($spWho['name']) ?> go?</h3>
    <div class="ui-field">
      <label class="ui-field__label" for="spTo">Dealership</label>
      <select class="ui-input" id="spTo" name="to" required>
        <option value="">Choose…</option>
        <?php foreach (sdPrincipalTargets($dealerId) as $t): ?>
        <option value="<?= (int) $t['id'] ?>"<?= (int) ($spIn['to'] ?? 0) === (int) $t['id'] ? ' selected' : '' ?>><?= $spE($t['company_name'] . ($t['city'] ? ', ' . $t['city'] : '') . ' (' . ($t['user_id'] ? 'now ' . $t['principal'] : 'no principal') . ')') ?></option>
        <?php endforeach; ?>
      </select>
      <p class="ui-field__help"><?= $spE($spName) ?> has no principal after this, until you install someone.</p>
    </div>
    <?= sdUiButton('Continue', null, 'primary', '', ['type' => 'submit']) ?>
    <p class="adm-sub">You’ll see what changes before anything happens.</p>
  </form>
  <?php elseif ($spChange === 'remove'): ?>
  <form method="post" action="<?= $spSelf ?>" class="adm-principal-form">
    <?= csrf_hidden_field() ?>
    <input type="hidden" name="action" value="principal_review">
    <input type="hidden" name="do" value="remove">
    <h3 class="ui-section-title">Remove <?= $spE($spWho['name']) ?></h3>
    <?= sdUiField('Reason (optional)', '<textarea class="ui-input" id="spReason" name="reason" rows="2" maxlength="255">' . $spE($spIn['reason'] ?? '') . '</textarea>', 'spReason', 'If you add a reason, it goes into the email to them.') ?>
    <?= sdUiButton('Continue', null, 'primary', '', ['type' => 'submit']) ?>
    <p class="adm-sub">You’ll see what changes before anything happens.</p>
  </form>
  <?php endif; ?>
  <?php endif; ?>
</section>
