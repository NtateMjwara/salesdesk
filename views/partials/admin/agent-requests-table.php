<?php
/**
 * Admin partial — pending business network applications.  (0013, plans 2b; UX phase 4: shared components)
 *
 * Expects:
 *   array $agentPending  rows from adminPendingAgentApplications()
 *   bool  $showOrg       show the Network column (cross-org queue)
 *
 * Approve / Decline post kind=agent, action=approve|reject, member_id, reason to the current page.
 */
require_once __DIR__ . '/../../../includes/ui.php';
$showOrg = $showOrg ?? false;
$csrfIn  = [CSRF_TOKEN_NAME => generateCSRFToken()];
?>
<div class="ui-table-wrap adm-gap">
  <table class="ui-table">
    <thead>
      <tr>
        <th>Broker</th>
        <?php if ($showOrg): ?><th>Network</th><?php endif; ?>
        <th>Desk</th>
        <th>Track record</th>
        <th>Applied</th>
        <th><span class="sr-only">Actions</span></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($agentPending as $app):
      $appName = trim(($app['first_name'] ?? '') . ' ' . ($app['last_name'] ?? '')) ?: $app['email'];
      $rowIn   = $csrfIn + ['kind' => 'agent', 'member_id' => (int) $app['id']]; ?>
      <tr>
        <td class="is-primary">
          <span class="adm-stack"><span><?= htmlspecialchars($appName) ?></span>
          <span class="adm-sub"><?= htmlspecialchars($app['email']) ?><?= $app['phone'] ? ' · ' . htmlspecialchars($app['phone']) : '' ?></span></span>
        </td>
        <?php if ($showOrg): ?>
        <td data-label="Network"><?php if (!empty($app['dealer_id'])): ?><a href="/app/admin/dealerships-view?id=<?= (int) $app['dealer_id'] ?>&amp;tab=business"><?= htmlspecialchars($app['org_name']) ?></a><?php else: ?><?= htmlspecialchars($app['org_name']) ?><?php endif; ?></td>
        <?php endif; ?>
        <td data-label="Desk">
          <?php if ($app['desk_slug']): ?>
            <a href="/<?= htmlspecialchars($app['desk_slug']) ?>/" target="_blank" rel="noopener"><?= htmlspecialchars($app['desk_name']) ?></a>
          <?php else: ?>—<?php endif; ?>
        </td>
        <td data-label="Track record"><span class="adm-stack"><span><?= (int) $app['desk_cars'] ?> car<?= (int) $app['desk_cars'] === 1 ? '' : 's' ?> · <?= (int) $app['total_leads'] ?> lead<?= (int) $app['total_leads'] === 1 ? '' : 's' ?></span>
          <?php if (!empty($app['other_networks'])): ?><span class="adm-sub">In <?= (int) $app['other_networks'] ?> other network<?= (int) $app['other_networks'] === 1 ? '' : 's' ?></span><?php endif; ?></span></td>
        <td data-label="Applied"><?= date('d M Y', strtotime($app['applied_at'])) ?></td>
        <td data-label=""><div class="ui-actions">
          <?= sdUiPostButton('Approve', $rowIn + ['action' => 'approve'], 'primary', '',
                sdUiConfirmAttrs('Add ' . $appName . ' to ' . $app['org_name'] . '’s network?', 'They’ll be emailed.', 'Approve', false)) ?>
          <?= sdUiReasonSheet('Decline', $rowIn + ['action' => 'reject'], [
                'title' => 'Decline ' . $appName . '?', 'detail' => 'They’ll be emailed. They can still list and share any car.',
                'help' => 'If you add a reason, it goes into the email.', 'placeholder' => 'e.g. We only take brokers based in Gauteng.']) ?>
        </div></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
