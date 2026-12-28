<?php
/**
 * SalesDesk — Admin: Manage one dealership  (0012)
 * Route: /app/admin/dealerships-view?id={dealer_id}[&tab=team|details|managers]
 *
 * Tabs:
 *   team      — pending sales exec requests (approve / decline) + roster
 *               (suspend / reinstate). Same rules as app/dealer/team.php.
 *   details   — name, location, brand focus, logo, verification, active flag
 *   managers  — co-managing admins (add by email, remove; never the last one)
 *
 * Scope: only reachable if the admin has a dealer_managers row for this
 * dealership (getManagedDealer). Every POST re-checks via the same getter.
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/ui.php';
require_once '../../includes/admin_scope.php';
require_once '../../includes/exec_lifecycle.php';   // 0057 audit: Remove from team
require_once '../../includes/business.php';     // 0020: business org + plan card
require_once '../../includes/entitlements.php'; // 0020: business plan (tab=business)
require_once '../../includes/invoicing.php';    // 0026: business billing (PayFast + invoices)

applyCachePolicy('auth');
requireRole('admin');
adminRequireSchema('Dealership');   // clear 'run migration' screen if the DB is behind

$pdo      = Database::getInstance();
$adminId  = (int) $_SESSION['user_id'];
$dealerId = (int) ($_GET['id'] ?? $_POST['dealer_id'] ?? 0);
$tab      = in_array($_GET['tab'] ?? '', ['team', 'details', 'business', 'managers', 'platform'], true) ? $_GET['tab'] : 'team';

$dealer = $dealerId ? getManagedDealer($adminId, $dealerId) : false;
if (!$dealer) {
    $_SESSION['flash_error'] = 'That dealership was not found, or you don\'t manage it.';
    redirect('/app/admin/dealerships');
}

$self = '/app/admin/dealerships-view?id=' . $dealerId;

// ── POST handlers ─────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = $_POST['action'] ?? '';

    // 2d: Enterprise — which dealerships belong to the business (superadmin;
    // the functions re-check)
    if (in_array($action, ['biz_attach', 'biz_detach', 'biz_rename', 'biz_owner'], true)) {
        $bizOrgId = sdDealerOrgId($dealerId);
        [$ok, $msg] = !$bizOrgId ? [false, 'Run 0020 Business orgs in Admin → Migrations first.'] : match ($action) {
            'biz_attach' => sdAttachDealership($bizOrgId, (int) ($_POST['attach_dealer_id'] ?? 0), $adminId),
            'biz_detach' => sdDetachDealership((int) ($_POST['detach_dealer_id'] ?? 0), $adminId),
            'biz_rename' => sdRenameBusiness($bizOrgId, (string) ($_POST['business_name'] ?? ''), $adminId),
            'biz_owner'  => sdSetBusinessOwner($bizOrgId, (int) ($_POST['owner_user_id'] ?? 0), $adminId),
        };
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($self . '&tab=business#dealerships');
    }

    // 2b: the business's broker network (Business tab) — managing admins
    if ($action === 'net_open' || $action === 'net_close') {
        [$ok, $msg] = adminSetNetworkOpen($adminId, $dealerId, $action === 'net_open');
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($self . '&tab=business#network');
    }
    if (($_POST['kind'] ?? '') === 'agent'
        && in_array($action, ['approve', 'reject', 'suspend', 'reinstate', 'remove', 'cancel'], true)) {
        $memberId = (int) ($_POST['member_id'] ?? $_POST['target_id'] ?? 0);
        $orgOfDealer = sdDealerOrgId($dealerId);
        $own = $pdo->prepare("SELECT 1 FROM organization_members WHERE id = ? AND organization_id = ?");
        $own->execute([$memberId, (int) $orgOfDealer]);
        [$ok, $msg] = $orgOfDealer && $own->fetchColumn()
            ? adminReviewAgent($adminId, $memberId, $action, (string) ($_POST['reason'] ?? ''))
            : [false, 'That broker isn’t in this dealership’s network.'];
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($self . '&tab=business#network');
    }

    // Sales exec review — approve / reject / suspend / reinstate / remove from the team (0057 audit)
    if (in_array($action, ['approve', 'reject', 'suspend', 'reinstate', 'remove_exec'], true)) {
        [$ok, $msg] = adminReviewSalesExec(
            $adminId,
            (int) ($_POST['exec_id'] ?? $_POST['target_id'] ?? 0),
            $action === 'remove_exec' ? 'remove' : $action,
            (string) ($_POST['reason'] ?? '')
        );
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($self . '&tab=team');
    }

    // Edit details
    if ($action === 'save_details') {
        $name = mb_substr(trim($_POST['company_name'] ?? ''), 0, 120);
        if (mb_strlen($name) < 2) {
            $_SESSION['flash_error'] = 'Please enter the dealership name.';
            redirect($self . '&tab=details');
        }
        $verified = ($_POST['verification_status'] ?? '') === 'verified';
        $before   = [
            'company_name'        => $dealer['company_name'],
            'verification_status' => $dealer['verification_status'],
        ];

        $pdo->beginTransaction();
        try {
            $addressId = adminSaveAddress($dealer['address_id'] ? (int) $dealer['address_id'] : null, $_POST);
            $slug      = $name !== $dealer['company_name']
                ? adminUniqueSlug('dealers', $name, 80, $dealerId)
                : $dealer['slug'];

            // Verification: admins can mark verified/unverified. A dealer
            // that is mid-CIPC review (pending/rejected) keeps that status
            // unless the admin explicitly ticks "verified".
            $newStatus = $verified
                ? 'verified'
                : (in_array($dealer['verification_status'], ['pending', 'rejected'], true)
                    ? $dealer['verification_status'] : 'unverified');

            $pdo->prepare("
                UPDATE dealers
                SET company_name = ?, slug = ?, logo_url = ?, address_id = ?, brand_focus = ?,
                    verification_status = ?,
                    verified_at = " . ($newStatus === 'verified' ? 'COALESCE(verified_at, NOW())' : 'NULL') . ",   -- decided in PHP: avoids collation error 1267
                    updated_at = NOW()
                WHERE id = ?
            ")->execute([
                $name, $slug,
                adminCleanUrl($_POST['logo_url'] ?? ''),
                $addressId,
                adminBrandFocusJson($_POST['brand_focus'] ?? ''),
                $newStatus,
                $dealerId,
            ]);
            writeAuditLog('dealer.updated_by_admin', 'dealer', $dealerId, $before,
                ['company_name' => $name, 'verification_status' => $newStatus], $adminId);
            sdSyncOrgFromDealer($dealerId);   // 0020: keep the business org in step
            $pdo->commit();
            $_SESSION['flash_ok'] = 'Dealership details saved.';
        } catch (Throwable $e) {
            $pdo->rollBack();
            $_SESSION['flash_error'] = adminDbErrorMessage($e, 'admin/dealership save');
        }
        redirect($self . '&tab=details');
    }

    // Take offline / bring back online (pauses / restores listings)
    if ($action === 'deactivate' || $action === 'activate') {
        if ($dealer['user_id']) {
            // Principal-linked dealership: suspension is tied to the principal's
            // login and handled from Users & Verifications, as before.
            $_SESSION['flash_error'] = 'This dealership has a principal — suspend it from Users & Verifications.';
        } else {
            [$ok, $msg] = adminSetDealerOnline($adminId, $dealerId, $action === 'activate');
            $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        }
        redirect($self . '&tab=details');
    }

    // 0017: platform controls (superadmin only) — listing holds, handover
    if (in_array($action, ['hold_listing', 'release_hold', 'handover'], true)) {
        if (!isSuperadmin($adminId)) {
            $_SESSION['flash_error'] = 'Only a superadmin can do that.';
            redirect($self . '&tab=platform');
        }
        if ($action === 'handover') {
            sdRequireStepUp($self . '&tab=platform');
            [$ok, $msg] = saHandoverToPrincipal($dealerId, (string) ($_POST['email'] ?? ''),
                (string) ($_POST['first_name'] ?? ''), (string) ($_POST['last_name'] ?? ''), $adminId);
        } else {
            $carId = (int) ($_POST['car_id'] ?? 0);
            $own   = $pdo->prepare("SELECT 1 FROM cars WHERE id = ? AND dealer_id = ?");
            $own->execute([$carId, $dealerId]);
            [$ok, $msg] = !$own->fetchColumn()
                ? [false, 'That listing isn’t at this dealership.']
                : ($action === 'hold_listing'
                    ? sdHoldListing($carId, (string) ($_POST['reason'] ?? ''), $adminId)
                    : sdReleaseHold($carId, $adminId));
        }
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($self . '&tab=platform');
    }

    // 0029: brand importers (e.g. Motus) per dealership; superadmin, re-checked in includes/imports.php
    if ($action === 'importer_on' || $action === 'importer_off') {
        require_once __DIR__ . '/../../includes/imports.php';
        [$ok, $msg] = sdSetDealerImporter($dealerId, (string) ($_POST['importer'] ?? ''), $action === 'importer_on', $adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($self . '&tab=platform#importers');
    }

    // 0015: View / Operate for a managing admin (superadmin only)
    if ($action === 'set_access') {
        if (!isSuperadmin($adminId)) {
            $_SESSION['flash_error'] = 'Only a superadmin can change what an admin may do here.';
        } else {
            [$ok, $msg] = saSetDealerAccess($dealerId, (int) ($_POST['admin_user_id'] ?? 0),
                (string) ($_POST['access'] ?? ''), $adminId);
            $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        }
        redirect($self . '&tab=managers');
    }

    // 0020: business plan + custom limits (superadmin; re-checked in entitlements.php)
    if (in_array($action, ['biz_set_plan', 'biz_set_limit', 'biz_clear_limit'], true)) {
        $bizBack = $self . '&tab=business#plan';
        if (!isSuperadmin($adminId)) {
            $_SESSION['flash_error'] = 'Only a superadmin can change plans and limits.';
            redirect($bizBack);
        }
        $bizOrgId = sdEnsureDealerOrganization($dealerId, $adminId);
        if (!$bizOrgId) {
            $_SESSION['flash_error'] = 'Run 0020 Business orgs in Admin → Migrations first.';
            redirect($bizBack);
        }
        $limitKey = (string) ($_POST['limit_key'] ?? '');
        [$ok, $msg] = match ($action) {
            'biz_set_plan'    => sdSetAccountPlan('organization', $bizOrgId, (string) ($_POST['plan_code'] ?? ''),
                                     (string) ($_POST['plan_status'] ?? ''), (string) ($_POST['plan_until'] ?? ''),
                                     (string) ($_POST['plan_note'] ?? ''), $adminId),
            'biz_set_limit'   => sdSetLimitOverride('organization', $bizOrgId, $limitKey,
                                     !empty($_POST['limit_unlimited']) ? null : (int) ($_POST['limit_value'] ?? -1),
                                     (string) ($_POST['limit_reason'] ?? ''), $adminId),
            'biz_clear_limit' => sdClearLimitOverride('organization', $bizOrgId, $limitKey, $adminId),
        };
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($bizBack);
    }

    // 0026: business billing — PayFast cancel + monthly invoices (superadmin; re-checked inside)
    if (in_array($action, ['biz_billing_cancel', 'inv_start', 'inv_stop', 'inv_paid', 'inv_void', 'inv_resend'], true)) {
        $bizBack = $self . '&tab=business#billing';
        if (!isSuperadmin($adminId)) {
            $_SESSION['flash_error'] = 'Only a superadmin can manage business billing.';
            redirect($bizBack);
        }
        $bizOrgId = (int) sdEnsureDealerOrganization($dealerId, $adminId);
        $invId    = (int) ($_POST['inv_id'] ?? 0);
        // An invoice action must be for this business.
        if ($invId && (($i = sdInvoice($invId)) === null || (int) $i['organization_id'] !== $bizOrgId)) {
            $_SESSION['flash_error'] = 'That invoice isn’t this business’s.';
            redirect($bizBack);
        }
        [$ok, $msg] = match ($action) {
            'biz_billing_cancel' => sdBillingCancel('organization', $bizOrgId, $adminId),
            'inv_start'          => sdStartInvoicing($bizOrgId, (string) ($_POST['plan_code'] ?? ''), $adminId),
            'inv_stop'           => sdStopInvoicing($bizOrgId, $adminId),
            'inv_paid'           => sdMarkInvoicePaid($invId, (string) ($_POST['reference'] ?? ''), $adminId),
            'inv_void'           => sdVoidInvoice($invId, (string) ($_POST['reason'] ?? ''), $adminId),
            'inv_resend'         => sdResendInvoice($invId, $adminId),
        };
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($bizBack);
    }

    // Co-managers — 0014: assigning admins is a superadmin action
    if (in_array($action, ['add_manager', 'remove_manager'], true) && !isSuperadmin($adminId)) {
        $_SESSION['flash_error'] = 'Only a superadmin can change who manages this.';
        redirect($self . '&tab=managers');
    }
    if ($action === 'add_manager') {
        [$ok, $msg] = adminAddManager('dealer', $dealerId, (string) ($_POST['email'] ?? ''), $adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($self . '&tab=managers');
    }
    if ($action === 'remove_manager') {
        $target = (int) ($_POST['admin_user_id'] ?? 0);
        [$ok, $msg] = adminRemoveManager('dealer', $dealerId, $target, $adminId);
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect($ok && $target === $adminId ? '/app/admin/dealerships' : $self . '&tab=managers');
    }

    redirect($self);
}

// ── Data ──────────────────────────────────────────────────────
$pending = adminPendingExecApplications($adminId, $dealerId);

$rosterStmt = $pdo->prepare("
    SELECT se.id, se.verification_status, se.job_title, se.rejection_reason,
           se.verified_at, se.created_at,
           u.email, p.first_name, p.last_name, p.phone,
           (SELECT COUNT(*) FROM cars c WHERE c.uploaded_by_exec_id = se.id AND c.status = 'active') AS active_cars
    FROM sales_executives se
    JOIN users u         ON u.id = se.user_id
    LEFT JOIN profiles p ON p.user_id = se.user_id
    WHERE se.dealer_id = ? AND se.verification_status != 'pending'
    ORDER BY FIELD(se.verification_status, 'verified', 'suspended', 'rejected'), se.created_at DESC
");
$rosterStmt->execute([$dealerId]);
$roster = $rosterStmt->fetchAll();

$statsStmt = $pdo->prepare("
    SELECT
        (SELECT COUNT(*) FROM cars  WHERE dealer_id = ? AND status = 'active') AS active_cars,
        (SELECT COUNT(*) FROM leads WHERE dealer_id = ?)                       AS total_leads,
        (SELECT COUNT(*) FROM leads WHERE dealer_id = ? AND status NOT IN ('closed','lost')) AS open_leads
");
$statsStmt->execute([$dealerId, $dealerId, $dealerId]);
$stats = $statsStmt->fetch();

$managers = adminListManagers('dealer', $dealerId);

// 0020: the dealership's business account (loaded for its tab only)
$biz = ['ready' => sdBusinessReady(), 'org' => null];
if ($tab === 'business' && $biz['ready']) {
    $bizOrgId = sdEnsureDealerOrganization($dealerId, $adminId);   // heals a missing org
    if ($bizOrgId) {
        $bo = $pdo->prepare("
            SELECT o.id, o.name, o.slug, o.verification_status, o.is_active, u.email AS owner_email
            FROM organizations o
            LEFT JOIN users u ON u.id = o.owner_user_id
            WHERE o.id = ?
        ");
        $bo->execute([$bizOrgId]);
        $biz['org'] = $bo->fetch() ?: null;
        $bd = $pdo->prepare("SELECT id, company_name FROM dealers WHERE organization_id = ? ORDER BY company_name");
        $bd->execute([$bizOrgId]);
        $biz['dealers'] = $bd->fetchAll();
        $bb = $pdo->prepare("SELECT COUNT(*) FROM organization_members m WHERE m.organization_id = ?" . sdVerifiedMemberSql('m'));
        $bb->execute([$bizOrgId]);
        $biz['brokers']     = (int) $bb->fetchColumn();
        $biz['plans_ready'] = sdPlansReady();
        $biz['plan']        = $biz['plans_ready'] ? sdAccountPlan('organization', $bizOrgId) : null;
        $biz['overrides']   = $biz['plans_ready'] ? sdLimitOverrides('organization', $bizOrgId) : [];
        $biz['plans']       = $biz['plans_ready'] ? array_filter(sdPlans('organization'), static fn ($p) => $p['is_active']) : [];
        $biz['keys']        = array_filter(SD_LIMIT_KEYS, static fn ($d) => $d['audience'] === 'organization');
        // 2d: Enterprise
        $biz['dealerships']  = sdOrgDealerships($bizOrgId);
        $biz['dealer_limit'] = sdOrgDealerLimit($bizOrgId);
        // 3b: downgrade window (over the dealership limit) + paused dealerships
        require_once __DIR__ . '/../../includes/plan_grace.php';
        $biz['grace']        = sdGraceReady() ? sdGraceOpen('organization', $bizOrgId, 'max_dealerships') : null;
        // 4a: VIP perks summary
        require_once __DIR__ . '/../../includes/vip_network.php';
        $biz['perks']        = sdVipReady() ? sdNetworkPerkSummary($bizOrgId) : null;
        // 4b: the business's latest announcements to its network
        require_once __DIR__ . '/../../includes/network_dashboard.php';
        $biz['anns']         = sdAnnouncements($bizOrgId, 3);
        // 0026: business billing
        $biz['inv_ready']    = sdInvoicingReady();
        $biz['invoices']     = sdOrgInvoices($bizOrgId, 12);
        $biz['bill_plans']   = array_filter(sdPlans('organization'), static fn ($p) => $p['is_active'] && !$p['is_default'] && (int) $p['price_cents'] > 0);
        $biz['attachable']   = isSuperadmin($adminId) ? sdAttachableDealerships($bizOrgId) : [];
        // 2b: network
        $biz['accepting']    = (int) ($pdo->query('SELECT accepting_applications FROM organizations WHERE id = ' . (int) $bizOrgId)->fetchColumn());
        $biz['pending']      = adminPendingAgentApplications($adminId, $bizOrgId);
        $biz['members']      = adminNetworkMembers($bizOrgId);
        $biz['broker_limit'] = entitlement('organization', $bizOrgId, 'max_network_brokers');
    }
}
$teamSize = count(array_filter($roster, fn($r) => $r['verification_status'] === 'verified'));

// ── Render ────────────────────────────────────────────────────
ob_start();
?>
<a class="ui-back" href="/app/admin/dealerships"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> All dealerships</a>

<div class="adm-detail-head">
  <h1 class="ui-title"><?= htmlspecialchars($dealer['company_name']) ?></h1>
  <?= adminStatusBadge($dealer['is_active'] ? 'active' : 'inactive') ?>
  <?= adminStatusBadge($dealer['verification_status']) ?>
  <span class="adm-detail-sub"><?= $dealer['user_id'] ? 'Principal: ' . htmlspecialchars($dealer['principal_email'] ?? '') : 'Admin-managed' ?></span>
  <?php $wsCtx = sdResolveDealerAccess($adminId, 'admin', $dealerId); ?>
  <?php if ($wsCtx && $dealer['is_active']): ?>
  <form method="POST" action="/app/admin/workspace" class="adm-head-action">
    <?= csrf_hidden_field() ?>
    <input type="hidden" name="action" value="enter">
    <input type="hidden" name="dealer_id" value="<?= (int) $dealerId ?>">
    <?php $wsCanWrite = in_array($wsCtx['mode'], ['operator', 'delegate'], true); ?>
    <button class="ui-btn <?= $wsCanWrite ? 'ui-btn--primary' : 'ui-btn--ghost' ?>" type="submit">
      <i class="fa-solid <?= $wsCtx['mode'] === 'delegate' ? 'fa-handshake' : ($wsCanWrite ? 'fa-screwdriver-wrench' : 'fa-eye') ?>"></i>
      <?= $wsCtx['mode'] === 'delegate' ? 'Help run (access granted)' : ($wsCanWrite ? 'Run in dealer portal' : 'View in dealer portal') ?>
    </button>
  </form>
  <?php endif; ?>
  <span class="<?= $wsCtx && $dealer['is_active'] ? 'adm-head-next' : 'adm-head-action' ?>"><?= sdUiButton('Analytics', '/app/admin/analytics-dealer?id=' . (int) $dealerId, 'secondary', 'fa-solid fa-chart-column') ?></span>
</div>

<div class="ui-stats">
  <div class="ui-stat"><span class="ui-stat__value"><?= count($pending) ?></span><span class="ui-stat__label">Pending requests</span></div>
  <div class="ui-stat"><span class="ui-stat__value"><?= $teamSize ?></span><span class="ui-stat__label">Sales execs</span></div>
  <div class="ui-stat"><span class="ui-stat__value"><?= (int) $stats['active_cars'] ?></span><span class="ui-stat__label">Live cars</span></div>
  <div class="ui-stat"><span class="ui-stat__value"><?= (int) $stats['open_leads'] ?></span><span class="ui-stat__label">Open leads</span></div>
</div>

<nav class="ui-seg" aria-label="Dealership sections"><div class="ui-seg__track">
  <?php $dvTabs = ['team' => 'Team & requests', 'details' => 'Details', 'business' => 'Business', 'managers' => 'Managers'];
        if (isSuperadmin($adminId)) { $dvTabs['platform'] = 'Platform controls'; } ?>
  <?php foreach ($dvTabs as $key => $label): ?>
  <a href="<?= $self ?>&amp;tab=<?= $key ?>" class="ui-seg__item<?= $tab === $key ? ' is-active' : '' ?>"
     <?= $tab === $key ? 'aria-current="page"' : '' ?>>
    <?= $label ?>
    <?php if ($key === 'team' && $pending): ?><span class="ui-seg__count"><?= count($pending) ?></span><?php endif; ?>
  </a>
  <?php endforeach; ?>
</div></nav>

<?php if ($tab === 'team'): ?>

  <h2 class="ui-card__title">Requests to join <span class="adm-detail-sub"><?= count($pending) ?></span></h2>
  <?php if (!$pending): ?>
    <div class="empty adm-gap"><span class="empty-icon">✓</span>No pending requests.</div>
  <?php else: ?>
    <?php $showDealer = false; include __DIR__ . '/../../views/partials/admin/exec-requests-table.php'; ?>
  <?php endif; ?>

  <h2 class="ui-card__title">Team <span class="adm-detail-sub"><?= count($roster) ?></span></h2>
  <?php if (!$roster): ?>
    <div class="empty"><span class="empty-icon"><i class="fa-solid fa-users"></i></span>No sales execs yet.</div>
  <?php else: ?>
  <div class="ui-table-wrap">
    <table class="ui-table">
      <thead><tr><th>Sales exec</th><th>Job title</th><th>Status</th><th>Live cars</th><th>Since</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($roster as $r):
        $rName = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')) ?: $r['email']; ?>
        <tr>
          <td>
            <div class="adm-strong"><?= htmlspecialchars($rName) ?></div>
            <div class="adm-sub"><?= htmlspecialchars($r['email']) ?><?= $r['phone'] ? ' · ' . htmlspecialchars($r['phone']) : '' ?></div>
          </td>
          <td class="adm-muted"><?= htmlspecialchars($r['job_title'] ?? '—') ?></td>
          <td>
            <?= adminStatusBadge($r['verification_status']) ?>
            <?php if ($r['rejection_reason']): ?><div class="adm-sub"><?= htmlspecialchars($r['rejection_reason']) ?></div><?php endif; ?>
          </td>
          <td class="adm-mono"><?= (int) $r['active_cars'] ?></td>
          <td class="adm-muted"><?= date('d M Y', strtotime($r['verified_at'] ?? $r['created_at'])) ?></td>
          <td><div class="adm-actions">
            <?php if ($r['verification_status'] === 'verified'): ?>
              <?= sdUiReasonSheet('Suspend', [CSRF_TOKEN_NAME => generateCSRFToken(), 'action' => 'suspend', 'exec_id' => (int) $r['id']], [
                    'title' => 'Suspend ' . $rName . '?', 'detail' => 'They can’t upload cars or get leads for this dealership until they’re reinstated. Their cars come off SalesDesk (paused) and their paid listings end. They’ll be emailed.',
                    'help' => 'If you add a reason, it goes into the email.']) ?>
            <?php endif; ?>
            <?php if (in_array($r['verification_status'], ['verified', 'suspended'], true) && sdExecLifecycleReady()): ?>
              <?= sdUiReasonSheet('Remove from team', [CSRF_TOKEN_NAME => generateCSRFToken(), 'action' => 'remove_exec', 'exec_id' => (int) $r['id']], [
                    'title' => 'Remove ' . $rName . ' from the team?', 'detail' => 'They can join another dealership. Their cars come off SalesDesk (paused), their paid listings end, and their open leads go ' . sdCrmBackToNobody($dealerId) . '.',
                    'help' => 'If you add a reason, it goes into the notice to them.']) ?>
            <?php endif; ?>
            <?php if (in_array($r['verification_status'], ['suspended', 'rejected'], true)): ?>
              <form method="POST" data-ui-confirm="Reinstate <?= htmlspecialchars($rName) ?>?" data-ui-confirm-detail="They’ll be emailed." data-ui-confirm-ok="Reinstate">
                <?= csrf_hidden_field() ?>
                <input type="hidden" name="dealer_id" value="<?= $dealerId ?>">
                <input type="hidden" name="exec_id" value="<?= (int) $r['id'] ?>">
                <input type="hidden" name="action" value="reinstate">
                <button class="ui-btn ui-btn--secondary" type="submit">Reinstate</button>
              </form>
            <?php endif; ?>
          </div></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php endif; ?>

<?php elseif ($tab === 'details'): ?>

  <div class="ui-card adm-card">
    <form method="POST" class="card-body">
      <?= csrf_hidden_field() ?>
      <input type="hidden" name="action" value="save_details">
      <input type="hidden" name="dealer_id" value="<?= $dealerId ?>">

      <div class="ui-field">
        <label class="ui-field__label" for="dd_name">Dealership name</label>
        <input class="ui-input" id="dd_name" name="company_name" required maxlength="120" value="<?= htmlspecialchars($dealer['company_name']) ?>">
      </div>
      <div class="adm-grid-2">
        <div class="ui-field">
          <label class="ui-field__label" for="dd_province">Province</label>
          <select class="ui-input" id="dd_province" name="province">
            <option value="">Select…</option>
            <?php foreach (SD_PROVINCES as $prov): ?>
            <option value="<?= $prov ?>" <?= ($dealer['province'] ?? '') === $prov ? 'selected' : '' ?>><?= $prov ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="ui-field">
          <label class="ui-field__label" for="dd_city">City / town</label>
          <input class="ui-input" id="dd_city" name="city" maxlength="80" value="<?= htmlspecialchars($dealer['city'] ?? '') ?>">
        </div>
        <div class="ui-field">
          <label class="ui-field__label" for="dd_suburb">Suburb</label>
          <input class="ui-input" id="dd_suburb" name="suburb" maxlength="80" value="<?= htmlspecialchars($dealer['suburb'] ?? '') ?>">
        </div>
        <div class="ui-field">
          <label class="ui-field__label" for="dd_street">Street address</label>
          <input class="ui-input" id="dd_street" name="street_line1" maxlength="120" value="<?= htmlspecialchars($dealer['street_line1'] ?? '') ?>">
        </div>
      </div>
      <div class="ui-field">
        <label class="ui-field__label" for="dd_brands">Brand focus <span class="ui-reason__opt">comma-separated</span></label>
        <input class="ui-input" id="dd_brands" name="brand_focus" value="<?= htmlspecialchars(adminBrandFocusText($dealer['brand_focus'])) ?>">
      </div>
      <div class="ui-field">
        <label class="ui-field__label" for="dd_logo">Logo URL</label>
        <input class="ui-input" id="dd_logo" name="logo_url" type="url" value="<?= htmlspecialchars($dealer['logo_url'] ?? '') ?>">
      </div>
      <div class="adm-checks">
        <label><input type="checkbox" name="verification_status" value="verified"
               <?= $dealer['verification_status'] === 'verified' ? 'checked' : '' ?>> Verified</label>
      </div>
      <div class="modal-actions">
        <button type="submit" class="ui-btn ui-btn--primary">Save details</button>
      </div>
    </form>
  </div>

  <?php if (!$dealer['user_id']): ?>
  <div class="ui-card adm-card adm-danger">
    <div class="card-body">
      <?php if ($dealer['is_active']): ?>
        <h2 class="ui-card__title">Take offline</h2>
        <p class="adm-muted">Hides the dealership from exec signup and pauses every live listing. Reversible.</p>
        <form method="POST" data-ui-confirm="Take <?= htmlspecialchars($dealer['company_name']) ?> offline and pause all its listings?">
          <?= csrf_hidden_field() ?>
          <input type="hidden" name="dealer_id" value="<?= $dealerId ?>">
          <input type="hidden" name="action" value="deactivate">
          <button class="ui-btn ui-btn--danger" type="submit">Take offline</button>
        </form>
      <?php else: ?>
        <h2 class="ui-card__title">Bring online</h2>
        <p class="adm-muted">Makes the dealership visible again and restores paused listings.</p>
        <form method="POST">
          <?= csrf_hidden_field() ?>
          <input type="hidden" name="dealer_id" value="<?= $dealerId ?>">
          <input type="hidden" name="action" value="activate">
          <button class="ui-btn ui-btn--secondary" type="submit">Bring online</button>
        </form>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

<?php elseif ($tab === 'business'): /* 0020 */ ?>

  <?php include __DIR__ . '/../../views/partials/admin/dealer-business-panel.php'; ?>

<?php elseif ($tab === 'platform' && isSuperadmin($adminId)): /* 0017 */ ?>

  <?php include __DIR__ . '/../../views/partials/admin/dealer-platform-controls.php'; ?>

<?php else: /* managers */ ?>

  <?php $managerEntityField = 'dealer_id'; $managerEntityId = $dealerId; $managerHasPrincipal = $dealer['user_id'] !== null; include __DIR__ . '/../../views/partials/admin/managers-panel.php'; ?>

<?php endif; ?>

<?php
$pageContent = ob_get_clean();
$pageTitle   = $dealer['company_name'] . ' | Admin';
$pageStyles  = ['/assets/css/admin.css'];
$pageScripts = ['/assets/js/admin.js'];
require_once '../../views/layout-app.php';
