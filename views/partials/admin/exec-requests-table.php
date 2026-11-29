<?php
/**
 * Admin partial — pending sales exec requests table.  (0012; UX phase 4: shared components)
 *
 * Expects:
 *   array $pending     rows from adminPendingExecApplications()
 *   bool  $showDealer  show the Dealership column (cross-dealership queue)
 *
 * Approve posts after the confirm sheet; Decline opens a reason sheet (sdUiReasonSheet). Both post
 * action=approve|reject, exec_id, reason to the current page.
 */
require_once __DIR__ . '/../../../includes/ui.php';
$showDealer = $showDealer ?? false;
$csrfIn     = [CSRF_TOKEN_NAME => generateCSRFToken()];
?>
<div class="ui-table-wrap adm-gap">
  <table class="ui-table">
    <thead>
      <tr>
        <th>Applicant</th>
        <?php if ($showDealer): ?><th>Dealership</th><?php endif; ?>
        <th>Job title</th>
        <th>Email</th>
        <th>Applied</th>
        <th><span class="sr-only">Actions</span></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($pending as $app):
      $appName = trim(($app['first_name'] ?? '') . ' ' . ($app['last_name'] ?? '')) ?: $app['email'];
      $rowIn   = $csrfIn + ['exec_id' => (int) $app['id']]; ?>
      <tr>
        <td class="is-primary">
          <span class="adm-stack"><span><?= htmlspecialchars($appName) ?></span>
          <span class="adm-sub"><?= htmlspecialchars($app['email']) ?><?= $app['phone'] ? ' · ' . htmlspecialchars($app['phone']) : '' ?></span></span>
        </td>
        <?php if ($showDealer): ?>
        <td data-label="Dealership">
          <a href="/app/admin/dealerships-view?id=<?= (int) $app['dealer_id'] ?>"><?= htmlspecialchars($app['dealer_name']) ?></a>
        </td>
        <?php endif; ?>
        <td data-label="Job title"><?= htmlspecialchars($app['job_title'] ?? '—') ?></td>
        <td data-label="Email"><?= $app['email_verified'] ? sdUiPill('verified') : sdUiPill('unverified', 'Not verified yet') ?></td>
        <td data-label="Applied"><?= date('d M Y', strtotime($app['created_at'])) ?></td>
        <td data-label=""><div class="ui-actions">
          <?= sdUiPostButton('Approve', $rowIn + ['action' => 'approve'], 'primary', '',
                sdUiConfirmAttrs('Approve ' . $appName . ' for ' . $app['dealer_name'] . '?', 'They’ll be emailed and can start uploading cars.', 'Approve', false)) ?>
          <?= sdUiReasonSheet('Decline', $rowIn + ['action' => 'reject'], [
                'title' => 'Decline ' . $appName . '?', 'detail' => 'They’ll be emailed. They can apply to another dealership.',
                'help' => 'If you add a reason, it goes into the email.', 'placeholder' => 'e.g. We couldn’t verify your details.']) ?>
        </div></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
