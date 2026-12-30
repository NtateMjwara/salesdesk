<?php
/**
 * SalesDesk — Admin: Dealerships  (0012)
 * Route: /app/admin/dealerships
 *
 * Lists the dealerships this admin manages and lets them create new ones
 * without waiting for a dealer principal to sign up. A dealership created
 * here has dealers.user_id = NULL ("admin-managed"): it goes live at once,
 * shows up in the sales exec signup search, and everything that would
 * normally go to the principal (exec join requests, lead emails, nudges)
 * goes to its managing admins instead. See includes/admin_scope.php.
 *
 * Guards: requireRole('admin'), CSRF on every POST, audit log on create.
 */

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/private_sellers.php';   // 0071
require_once '../../includes/csrf.php';
require_once '../../includes/ui.php';
require_once '../../includes/admin_scope.php';
require_once '../../includes/dealer_status.php';   // 0084
require_once '../../includes/business.php';     // 0020: every dealership is a business org

applyCachePolicy('auth');
requireRole('admin');
adminRequireSchema('Dealerships');   // clear 'run migration' screen if the DB is behind

$pdo     = Database::getInstance();
$adminId = (int) $_SESSION['user_id'];
$old     = [];
$formError = '';

// ── POST: create dealership ───────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();

    if (($_POST['action'] ?? '') === 'create_dealer') {
        $old         = $_POST;
        $companyName = mb_substr(trim($_POST['company_name'] ?? ''), 0, 120);
        $verified    = ($_POST['verification_status'] ?? '') === 'verified';
        $isActive    = !empty($_POST['is_active']);

        if (mb_strlen($companyName) < 2) {
            $formError = 'Please enter the dealership name.';
        } else {
            $dupe = $pdo->prepare("SELECT id FROM dealers WHERE company_name = ? LIMIT 1");
            $dupe->execute([$companyName]);
            if ($dupe->fetch() && empty($_POST['confirm_duplicate'])) {
                $formError = 'A dealership with this exact name already exists. '
                           . 'Tick "Create anyway" if this is a different branch.';
            }
        }

        if (!$formError) {
            $pdo->beginTransaction();
            try {
                $addressId = adminSaveAddress(null, $_POST);
                $slug      = adminUniqueSlug('dealers', $companyName, 80);

                $pdo->prepare("
                    INSERT INTO dealers
                        (uuid, user_id, company_name, slug, logo_url, address_id, brand_focus,
                         verification_status, verified_at, is_active, created_by_admin_id,
                         created_at, updated_at)
                    VALUES (?, NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
                ")->execute([
                    generateUuidV4(),
                    $companyName,
                    $slug,
                    adminCleanUrl($_POST['logo_url'] ?? ''),
                    $addressId,
                    adminBrandFocusJson($_POST['brand_focus'] ?? ''),
                    $verified ? 'verified' : 'unverified',
                    $verified ? date('Y-m-d H:i:s') : null,
                    $isActive ? 1 : 0,
                    $adminId,
                ]);
                $dealerId = (int) $pdo->lastInsertId();

                $pdo->prepare("
                    INSERT INTO dealer_managers (dealer_id, admin_user_id, added_by, created_at)
                    VALUES (?, ?, ?, NOW())
                ")->execute([$dealerId, $adminId, $adminId]);

                writeAuditLog('dealer.created_by_admin', 'dealer', $dealerId, null, [
                    'company_name'        => $companyName,
                    'slug'                => $slug,
                    'verification_status' => $verified ? 'verified' : 'unverified',
                    'is_active'           => $isActive ? 1 : 0,
                ], $adminId);

                // 0020: the dealership's business account (org) is created with it.
                sdEnsureDealerOrganization($dealerId, $adminId);

                $pdo->commit();
                $_SESSION['flash_ok'] = "{$companyName} created. Sales execs can now apply to join it.";
                redirect('/app/admin/dealerships-view?id=' . $dealerId);
            } catch (Throwable $e) {
                $pdo->rollBack();
                $formError = adminDbErrorMessage($e, 'admin/dealerships create', 'create the dealership');
            }
        }
    }
}

// ── GET: my dealerships ───────────────────────────────────────
$search = trim($_GET['q'] ?? '');
$state  = in_array($_GET['status'] ?? '', ['online', 'offline', 'deactivated'], true) ? $_GET['status'] : '';
$sql = "
    SELECT d.id, d.company_name, d.slug, d.verification_status" . sdDealerStateCols('d') . ",
           d.user_id, d.created_at, pu.email AS principal_email,
           TRIM(CONCAT(COALESCE(pp.first_name, ''), ' ', COALESCE(pp.last_name, ''))) AS principal_name,
           a.city, a.province,
           (SELECT COUNT(*) FROM sales_executives se
             WHERE se.dealer_id = d.id AND se.verification_status = 'pending')  AS pending_execs,
           (SELECT COUNT(*) FROM sales_executives se
             WHERE se.dealer_id = d.id AND se.verification_status = 'verified') AS team_size,
           (SELECT COUNT(*) FROM cars c
             WHERE c.dealer_id = d.id AND c.status = 'active')                  AS active_cars
    FROM dealers d
    " . adminScopeJoin($adminId) . " dealer_managers dm ON dm.dealer_id = d.id AND dm.admin_user_id = ?   -- 0014: superadmins see all
    LEFT JOIN addresses a   ON a.id = d.address_id
    LEFT JOIN users pu      ON pu.id = d.user_id
    LEFT JOIN profiles pp   ON pp.user_id = d.user_id
";
$params = [$adminId];
$sql .= ' WHERE ' . sdNotPrivateDealerSql('d');   // 0071: private sellers' hidden rows are in Admin → Private cars
$sql .= sdDealerStateSql($state);
if ($search !== '') {
    $sql     .= " AND d.company_name LIKE ?";
    $params[] = '%' . $search . '%';
}
$sql .= " ORDER BY pending_execs DESC, d.company_name ASC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$dealers = $stmt->fetchAll();

$totalPending = array_sum(array_column($dealers, 'pending_execs'));
$openForm     = $formError !== '' || isset($_GET['new']);

// ── Render ────────────────────────────────────────────────────
ob_start();
?>
<?php
$csrfIn  = [CSRF_TOKEN_NAME => generateCSRFToken()];
$subLine = count($dealers) . ' ' . ($search !== '' || $state !== '' ? 'found' : (isSuperadmin($adminId) ? 'on the platform' : 'managed by you'))
         . ($totalPending > 0 ? ' · ' . (int) $totalPending . ' exec request' . ($totalPending === 1 ? '' : 's') . ' waiting' : '');
?>
<?= sdUiPageHeader('Dealerships', $subLine,
      ($totalPending > 0 ? sdUiButton('Review requests', '/app/admin/approvals?tab=execs', 'secondary') : '')
      . (isSuperadmin($adminId) && is_file(__DIR__ . '/westvaal-branches.php') ? sdUiButton('Westvaal branches', '/app/admin/westvaal-branches', 'secondary', 'fa-solid fa-code-branch') : '')
      . (isSuperadmin($adminId) && is_file(__DIR__ . '/hatfield-dealerships.php') ? sdUiButton('Hatfield dealerships', '/app/admin/hatfield-dealerships', 'secondary', 'fa-solid fa-code-branch') : '')
      . (isSuperadmin($adminId) && is_file(__DIR__ . '/cfao-dealerships.php') ? sdUiButton('CFAO dealerships', '/app/admin/cfao-dealerships', 'secondary', 'fa-solid fa-code-branch') : '')
      . (isSuperadmin($adminId) && is_file(__DIR__ . '/ntt-dealerships.php') ? sdUiButton('NTT dealerships', '/app/admin/ntt-dealerships', 'secondary', 'fa-solid fa-code-branch') : '')
      . (isSuperadmin($adminId) && is_file(__DIR__ . '/cmh-dealerships.php') ? sdUiButton('CMH dealerships', '/app/admin/cmh-dealerships', 'secondary', 'fa-solid fa-code-branch') : '')
      . (isSuperadmin($adminId) && is_file(__DIR__ . '/nmi-dealerships.php') ? sdUiButton('NMI dealerships', '/app/admin/nmi-dealerships', 'secondary', 'fa-solid fa-code-branch') : '')
      . (isSuperadmin($adminId) && is_file(__DIR__ . '/alpine-dealerships.php') ? sdUiButton('Alpine dealerships', '/app/admin/alpine-dealerships', 'secondary', 'fa-solid fa-code-branch') : '')
      . (isSuperadmin($adminId) && is_file(__DIR__ . '/bb-dealerships.php') ? sdUiButton('BB dealerships', '/app/admin/bb-dealerships', 'secondary', 'fa-solid fa-code-branch') : '')
      . (isSuperadmin($adminId) && is_file(__DIR__ . '/supergroup-dealerships.php') ? sdUiButton('Super Group dealerships', '/app/admin/supergroup-dealerships', 'secondary', 'fa-solid fa-code-branch') : '')
      . (isSuperadmin($adminId) && is_file(__DIR__ . '/smg-dealerships.php') ? sdUiButton('SMG dealerships', '/app/admin/smg-dealerships', 'secondary', 'fa-solid fa-code-branch') : '')
      . (isSuperadmin($adminId) && is_file(__DIR__ . '/eastvaal-dealerships.php') ? sdUiButton('Eastvaal dealerships', '/app/admin/eastvaal-dealerships', 'secondary', 'fa-solid fa-code-branch') : '')
      . (isSuperadmin($adminId) && is_file(__DIR__ . '/rola-dealerships.php') ? sdUiButton('Rola dealerships', '/app/admin/rola-dealerships', 'secondary', 'fa-solid fa-code-branch') : '')
      . (isSuperadmin($adminId) && is_file(__DIR__ . '/motus-dealerships.php') ? sdUiButton('Motus dealerships', '/app/admin/motus-dealerships', 'secondary', 'fa-solid fa-code-branch') : '')
      . sdUiButton('Add dealership', null, 'primary', 'fa-solid fa-plus', ['data-modal-open' => 'createDealerModal'])) ?>

<?= sdUiFilterBar([
    'action' => '/app/admin/dealerships',
    'params' => $_GET,
    'search' => ['name' => 'q', 'placeholder' => 'Search dealerships…'],
    'fields' => [['name' => 'status', 'label' => 'Status', 'options' => ['' => 'All', 'online' => 'Online', 'offline' => 'Offline', 'deactivated' => 'Deactivated']]],
    'count'  => count($dealers),
    'noun'   => ['dealership', 'dealerships'],
]) ?>

<?php if (!$dealers): ?>
<?= $search !== '' || $state !== ''
    ? sdUiEmpty('No dealerships match that.', '', [['Show all', '/app/admin/dealerships']], 'fa-solid fa-building', 'no-results')
    : sdUiEmpty('You don’t manage any dealerships yet.', 'Add one to get started, or ask a superadmin to assign you one.', [['Add dealership', '/app/admin/dealerships?new=1']], 'fa-solid fa-building') ?>
<?php else: ?>
<div class="ui-table-wrap">
  <table class="ui-table">
    <thead>
      <tr><th>Dealership</th><th>Location</th><th>Status</th><th>Principal</th><th class="is-num">Team</th><th class="is-num">Live cars</th><th><span class="sr-only">Actions</span></th></tr>
    </thead>
    <tbody>
    <?php $accessRows = sdResolveAdminDealerAccessMany($adminId, array_column($dealers, 'id'));   // perf: one batch ?>
    <?php foreach ($dealers as $d): $did = (int) $d['id']; ?>
      <tr>
        <td class="is-primary">
          <a class="adm-user" href="/app/admin/dealerships-view?id=<?= $did ?>"><span class="adm-user__text">
            <span class="adm-user__email"><?= htmlspecialchars($d['company_name']) ?></span>
            <?php if ((int) $d['pending_execs'] > 0): ?><span class="adm-sub"><?= (int) $d['pending_execs'] ?> exec request<?= (int) $d['pending_execs'] === 1 ? '' : 's' ?> waiting</span><?php endif; ?>
          </span></a>
        </td>
        <td data-label="Location"><?= htmlspecialchars(implode(', ', array_filter([$d['city'], $d['province']])) ?: '—') ?></td>
        <td data-label="Status"><span class="ui-actions">
          <?= sdDealerStatePill($d) ?>
          <?= $d['verification_status'] === 'verified' ? sdUiPill('verified') : '' ?></span>
        </td>
        <td data-label="Principal"><?= $d['user_id'] ? htmlspecialchars($d['principal_name'] ?: (string) $d['principal_email']) : '<span class="adm-muted">SalesDesk runs it</span>' ?></td>
        <td class="is-num" data-label="Team"><?= (int) $d['team_size'] ?></td>
        <td class="is-num" data-label="Live cars"><?= (int) $d['active_cars'] ?></td>
        <td data-label="">
          <div class="ui-actions">
            <?php if ($d['is_active'] && ($wsRow = $accessRows[$did] ?? null)): ?>
            <?= sdUiPostButton($wsRow['mode'] === 'operator' ? 'Open' : 'View portal', $csrfIn + ['action' => 'enter', 'dealer_id' => $did], 'ghost',
                  $wsRow['mode'] === 'operator' ? 'fa-solid fa-screwdriver-wrench' : 'fa-solid fa-eye', '', '/app/admin/workspace') ?>
            <?php endif; ?>
            <?= sdUiButton('Manage', '/app/admin/dealerships-view?id=' . $did, 'ghost') ?>
          </div>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php endif; ?>

<!-- ══ Create dealership modal ══ -->
<div class="modal-bg<?= $openForm ? ' open' : '' ?>" id="createDealerModal">
  <div class="modal adm-modal-wide">
    <div class="modal-title">Add a dealership</div>
    <p class="modal-sub">
      Goes live straight away — no dealer principal needed. You'll review sales exec requests for it.
    </p>

    <?php if ($formError): ?>
    <div class="alert alert-error"><span class="alert-icon">!</span><div><?= htmlspecialchars($formError) ?></div></div>
    <?php endif; ?>

    <form method="POST" autocomplete="off">
      <?= csrf_hidden_field() ?>
      <input type="hidden" name="action" value="create_dealer">

      <div class="ui-field">
        <label class="ui-field__label" for="dl_name">Dealership name</label>
        <input class="ui-input" id="dl_name" name="company_name" required maxlength="120"
               value="<?= htmlspecialchars($old['company_name'] ?? '') ?>" placeholder="e.g. Sandton Toyota">
      </div>

      <div class="adm-grid-2">
        <div class="ui-field">
          <label class="ui-field__label" for="dl_province">Province</label>
          <select class="ui-input" id="dl_province" name="province">
            <option value="">Select…</option>
            <?php foreach (SD_PROVINCES as $prov): ?>
            <option value="<?= $prov ?>" <?= ($old['province'] ?? '') === $prov ? 'selected' : '' ?>><?= $prov ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="ui-field">
          <label class="ui-field__label" for="dl_city">City / town</label>
          <input class="ui-input" id="dl_city" name="city" maxlength="80" value="<?= htmlspecialchars($old['city'] ?? '') ?>">
        </div>
        <div class="ui-field">
          <label class="ui-field__label" for="dl_suburb">Suburb <span class="ui-reason__opt">optional</span></label>
          <input class="ui-input" id="dl_suburb" name="suburb" maxlength="80" value="<?= htmlspecialchars($old['suburb'] ?? '') ?>">
        </div>
        <div class="ui-field">
          <label class="ui-field__label" for="dl_street">Street address <span class="ui-reason__opt">optional</span></label>
          <input class="ui-input" id="dl_street" name="street_line1" maxlength="120" value="<?= htmlspecialchars($old['street_line1'] ?? '') ?>">
        </div>
      </div>

      <div class="ui-field">
        <label class="ui-field__label" for="dl_brands">Brand focus <span class="ui-reason__opt">comma-separated</span></label>
        <input class="ui-input" id="dl_brands" name="brand_focus" value="<?= htmlspecialchars($old['brand_focus'] ?? '') ?>" placeholder="Toyota, Lexus">
      </div>

      <div class="ui-field">
        <label class="ui-field__label" for="dl_logo">Logo URL <span class="ui-reason__opt">optional</span></label>
        <input class="ui-input" id="dl_logo" name="logo_url" type="url" value="<?= htmlspecialchars($old['logo_url'] ?? '') ?>" placeholder="https://…">
      </div>

      <div class="adm-checks">
        <label><input type="checkbox" name="verification_status" value="verified"
               <?= ($old['verification_status'] ?? '') === 'verified' ? 'checked' : '' ?>> Mark as verified (I've checked their CIPC details)</label>
        <label><input type="checkbox" name="is_active" value="1"
               <?= !$old || !empty($old['is_active']) ? 'checked' : '' ?>> Active — visible to sales execs</label>
        <?php if ($formError && str_contains($formError, 'already exists')): ?>
        <label><input type="checkbox" name="confirm_duplicate" value="1"> Create anyway</label>
        <?php endif; ?>
      </div>

      <div class="modal-actions">
        <button type="button" class="ui-btn ui-btn--ghost" data-modal-close>Cancel</button>
        <button type="submit" class="ui-btn ui-btn--primary">Create dealership</button>
      </div>
    </form>
  </div>
</div>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Dealerships | Admin';
$pageStyles  = ['/assets/css/admin.css'];
$pageScripts = ['/assets/js/admin.js'];
require_once '../../views/layout-app.php';
