<?php
/**
 * SalesDesk — Admin: SalesDesk leads (0057 audit, D4; decided by Sfiso, 7 Dec 2026).
 * Route: /app/admin/leads[?view=team|direct][&q=][&page=]
 *
 *   • SalesDesk team: open leads nobody owns on the dealerships SalesDesk runs. They belong to the Platform, not to
 *     any one admin: whoever can run the dealership picks one up in its workspace (log contact, assign to an exec).
 *   • Direct buyers: buyers who came straight to SalesDesk, not through a broker's desk. SalesDesk earns the whole
 *     commission on these; this is where staff follow them, the way a broker follows their own leads.
 *
 * Read-only, no buyer contact details; each row opens the lead in the dealership's workspace. Admins see the
 * dealerships they manage, superadmins all. See includes/platform_leads.php.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/ui.php';
require_once '../../includes/admin_scope.php';
require_once '../../includes/dealer_context.php';     // sdWorkspaceLink()
require_once '../../includes/platform_leads.php';

applyCachePolicy('auth');
requireRole('admin');

$adminId = (int) $_SESSION['user_id'];
$self    = '/app/admin/leads';
$view    = ($_GET['view'] ?? '') === 'direct' ? 'direct' : 'team';
$q       = trim((string) ($_GET['q'] ?? ''));
$crm     = sdCrmReady();
$counts  = sdPlatformLeadCounts($adminId);
$list    = sdPlatformLeads($adminId, $view, $q, (int) ($_GET['page'] ?? 1));
$hours   = sdCrmConfigInt('crm_untouched_business_hours', 2);
$url     = static fn(array $p): string => $self . (($qs = http_build_query(array_filter($p, static fn($v) => $v !== '' && $v !== null && $v !== 1))) ? '?' . $qs : '');

ob_start();
?>
<?= sdUiPageHeader('SalesDesk *leads*', 'Leads that belong to the platform, not to a broker or to any one admin') ?>

<?php if (!$crm): ?>
<p class="adm-viewnote"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
  <span>Run <strong>0027 CRM</strong> in <a href="/app/admin/migrations">Database updates</a> first.</span></p>
<?php endif; ?>

<?= sdUiSegmented([
    'team'   => ['label' => 'SalesDesk team', 'href' => $url(['view' => '']), 'count' => $counts['team'], 'alert' => $counts['team'] > 0],
    'direct' => ['label' => 'Direct buyers', 'href' => $url(['view' => 'direct']), 'count' => $counts['direct']],
], $view, 'SalesDesk leads') ?>

<p class="adm-muted adm-gap">
  <?php if ($view === 'team'): ?>
  Open leads on the dealerships SalesDesk runs that no sales exec has. They’re the SalesDesk team’s: anyone who can
  run the dealership picks one up. Open it to contact the buyer, log what happened, or hand it to a sales exec.
  <?php else: ?>
  Buyers who came straight to SalesDesk, not through a broker’s desk. When one buys, the dealership pays the whole
  commission to SalesDesk.
  <?php endif; ?>
</p>

<?= sdUiFilterBar([
    'action' => $self,
    'params' => ['view' => $view === 'direct' ? 'direct' : '', 'q' => $q],
    'search' => ['name' => 'q', 'placeholder' => 'Search car or dealership'],
    'keep'   => ['view'],
    'count'  => $list['total'],
    'noun'   => ['lead', 'leads'],
]) ?>

<?php if (!$list['leads']): ?>
<?= $q !== ''
    ? sdUiEmpty('Nothing matches “' . $q . '”', 'Try a make, model or dealership.', [['Clear search', $url(['view' => $view === 'direct' ? 'direct' : ''])]], 'fa-solid fa-magnifying-glass', 'no-results')
    : ($view === 'team'
        ? sdUiEmpty('Nothing waiting with the SalesDesk team', 'Every open lead on the dealerships SalesDesk runs is with a sales exec.', [], 'fa-solid fa-check', 'done')
        : sdUiEmpty('No direct buyers yet', 'Buyers who enquire on SalesDesk’s own car pages, not through a desk, show here.', [], 'fa-solid fa-inbox')) ?>
<?php else: ?>
<div class="ui-list lead-list">
  <?php foreach ($list['leads'] as $l):
    $car    = trim("{$l['year']} {$l['make']} {$l['model']}");
    $buyer  = strtok(trim((string) $l['buyer_name']), ' ') ?: 'Buyer details removed';
    $worker = sdPlatformLeadWorker($l);
    $comm   = $l['commission'];
    echo sdUiRow([
        'initials' => strtoupper(mb_substr($buyer, 0, 1)),
        'title'    => $buyer . ' · ' . $car,
        'sub'      => (string) $l['company_name'],
        'meta'     => array_values(array_filter([$worker, sdLeadAge((string) $l['created_at'])])),
        'extra'    => sdCrmRowFlags($l, $hours),
        'pill'     => sdLeadStatusPill((string) $l['status']),
        'value'    => $comm ? 'R ' . number_format((float) $comm['gross_amount'], 0, '.', ' ') . ($comm['status'] === 'paid' ? ' paid' : ' due') : null,
        'href'     => sdWorkspaceLink((int) $l['dealer_id'], '/app/dealer/leads?id=' . (int) $l['id']),
    ]);
  endforeach; ?>
</div>
<?= sdUiPager($list['page'], $list['pages'], static fn(int $p): string => $url(['view' => $view === 'direct' ? 'direct' : '', 'q' => $q, 'page' => $p])) ?>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'SalesDesk leads | Admin';
$pageStyles  = ['/assets/css/admin.css', '/assets/css/crm.css'];
require_once '../../views/layout-app.php';
