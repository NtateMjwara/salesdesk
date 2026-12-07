<?php
/**
 * SalesDesk — Dealer team management.
 * T3 owns this page post-migration (app/dealer/team.php).
 * T2 ships it with all se1 bug fixes already applied:
 *
 *   BUG-04 (fixed): reinstate now writes verified_by + verified_at.
 *   BUG-06 (fixed): suspend now cascades to exec's active car listings.
 *   se1:   All status changes INSERT into audit_logs with before/after data.
 *          Flash message on suspend includes count of paused listings.
 *          Reinstate restores paused listings to active.
 *
 * Actions (POST):
 *   approve   — pending → verified, fires sendSalesExecApproved()
 *   reject    — pending/verified → rejected, fires sendSalesExecRejected()
 *   suspend   — verified → suspended, pauses exec's active listings
 *   reinstate — suspended/rejected → verified, restores paused listings, fires sendSalesExecApproved()
 *   remove    — pending/verified/suspended → left (0057 audit, C2): unplaced again, cars off SalesDesk, leads Unassigned
 *
 * 0057 audit (B3/B4): suspending pauses the exec's cars at this dealership and ends their paid listings; reinstating
 * puts back only the cars the suspension paused (never a SalesDesk hold). includes/exec_lifecycle.php.
 *
 * Requires: dealer principal logged in (role=dealer, onboarding_completed=1).
 *
 * REFACTORED: The page-scoped <style> block (previously inline in this file)
 * has been removed entirely and replaced with the shared semantic classes
 * already defined in dealer.css §9 (Team management cards) plus the
 * additions in dealer-team-patch.css. This was the single biggest cause of
 * the mobile overflow: the old scoped CSS had its own grid-template-columns
 * for .exec-card with no matching media query, so it never collapsed below
 * 1024px. The shared .d-exec-card classes already have the full responsive
 * treatment (3-col → 2-col → stacked actions) defined in dealer.css.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/csrf.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/mailer.php';
require_once '../../includes/dealer_context.php';
require_once '../../includes/crm.php';   // 0027: release a departing exec's leads
require_once '../../includes/exec_seats.php';   // 0052: exec seats per plan (new pricing)
require_once '../../includes/exec_lifecycle.php';   // 0057 audit: one rule when an exec stops working; Remove from team

applyCachePolicy('auth');
$ws = requireDealerWorkspace();   // 0015: principal, or admin in a dealer workspace

$pdo          = Database::getInstance();
$principalId  = (int) $_SESSION['user_id'];   // the ACTOR (principal or operating admin) — stored as verified_by

// Verify this user is an active dealer principal with a verified dealer record.
$dealerStmt = $pdo->prepare("
    SELECT d.id AS dealer_id, d.company_name
    FROM dealers d
    WHERE d.id = ? AND d.is_active = 1
    LIMIT 1
");
$dealerStmt->execute([$ws['dealer_id']]);
$dealerRow = $dealerStmt->fetch();

if (!$dealerRow) {
    redirect('/app/dealer/dashboard');
}

$dealerId    = (int) $dealerRow['dealer_id'];
$dealerName  = $dealerRow['company_name'];

// ── Handle POST actions ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();

    $action = $_POST['action'] ?? '';
    $execId = (int) ($_POST['exec_id'] ?? 0);

    if (!$execId || !$action) {
        redirect('/app/dealer/team');
    }

    // Fetch exec row — must belong to this dealer.
    $execStmt = $pdo->prepare("
        SELECT se.id, se.user_id, se.verification_status, se.job_title,
               p.first_name, p.last_name, u.email
        FROM sales_executives se
        JOIN users u ON u.id = se.user_id
        LEFT JOIN profiles p ON p.user_id = se.user_id
        WHERE se.id = ? AND se.dealer_id = ?
        LIMIT 1
    ");
    $execStmt->execute([$execId, $dealerId]);
    $exec = $execStmt->fetch();

    if (!$exec) {
        redirect('/app/dealer/team');
    }

    $execUserId  = (int) $exec['user_id'];
    $execName    = trim(($exec['first_name'] ?? '') . ' ' . ($exec['last_name'] ?? ''));
    $execEmail   = $exec['email'];
    $prevStatus  = $exec['verification_status'];

    // Each action only from the states it makes sense in (a declined exec can't be suspended, and so on).
    $from = ['approve' => ['pending'], 'reject' => ['pending'], 'suspend' => ['verified'], 'reinstate' => ['suspended', 'rejected'],
             'remove' => ['pending', 'verified', 'suspended']];
    if (!in_array($prevStatus, $from[$action] ?? [], true)) {
        $_SESSION['flash_error'] = 'That can’t be done for this sales exec any more. The page has been refreshed.';
        redirect('/app/dealer/team');
    }
    if ($action === 'remove') {
        [$ok, $msg] = sdExecLeave($execId, $dealerId, $principalId, $ws['mode'] === 'principal' ? 'dealer' : 'admin',
            (string) ($_POST['removal_reason'] ?? ''));
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect('/app/dealer/team');
    }

    // 0052 (new pricing): approving or reinstating needs a free exec seat on the plan.
    if (in_array($action, ['approve', 'reinstate'], true) && ($seatErr = sdExecSeatGuard($dealerId, $execId))) {
        $_SESSION['flash_error'] = $seatErr;
        redirect('/app/dealer/team');
    }

    match ($action) {
        'approve'   => _doApprove($pdo, $execId, $execUserId, $execName, $execEmail, $prevStatus, $principalId, $dealerName, $dealerId),
        'reject'    => _doReject($pdo, $execId, $execUserId, $execName, $execEmail, $prevStatus, $principalId, $dealerName),
        'suspend'   => _doSuspend($pdo, $execId, $execUserId, $execName, $execEmail, $prevStatus, $principalId, $dealerName, $dealerId),
        'reinstate' => _doReinstate($pdo, $execId, $execUserId, $execName, $execEmail, $prevStatus, $principalId, $dealerName, $dealerId),
        default     => null,
    };

    redirect('/app/dealer/team');
}


// ── Load team roster (single JOIN — no N+1) ─────────────────
$rosterStmt = $pdo->prepare("
    SELECT
        se.id,
        se.user_id,
        se.verification_status,
        se.job_title,
        se.rejection_reason,
        se.verified_at,
        se.created_at,
        p.first_name,
        p.last_name,
        p.phone,
        p.avatar_url,
        u.email,
        COUNT(c.id)                                         AS total_cars,
        SUM(c.status = 'active')                            AS active_cars,
        COUNT(DISTINCT l.id)                                AS total_leads
    FROM sales_executives se
    JOIN users u ON u.id = se.user_id
    LEFT JOIN profiles p ON p.user_id = se.user_id
    LEFT JOIN cars c ON c.uploaded_by_exec_id = se.id
    LEFT JOIN leads l ON l.car_id = c.id
    WHERE se.dealer_id = ?
    GROUP BY se.id
    ORDER BY
        FIELD(se.verification_status, 'pending', 'verified', 'suspended', 'rejected', 'left'),
        se.created_at DESC
");
$rosterStmt->execute([$dealerId]);
$roster = $rosterStmt->fetchAll();

// Bucket by status for the section counts.
$counts = ['pending' => 0, 'verified' => 0, 'suspended' => 0, 'rejected' => 0];
foreach ($roster as $row) {
    $counts[$row['verification_status']] = ($counts[$row['verification_status']] ?? 0) + 1;
}

$csrf = generateCSRFToken();


// ═══════════════════════════════════════════════════════════
// ACTION HANDLERS
// ═══════════════════════════════════════════════════════════

function _doApprove(
    PDO $pdo, int $execId, int $execUserId, string $execName,
    string $execEmail, string $prevStatus, int $principalId, string $dealerName, int $dealerId
): void {
    $pdo->prepare("
        UPDATE sales_executives
        SET verification_status = 'verified',
            verified_by         = ?,
            verified_at         = NOW(),
            rejection_reason    = NULL,
            updated_at          = NOW()
        WHERE id = ?
    ")->execute([$principalId, $execId]);

    writeAuditLog(
        'sales_executive.approved',
        'sales_executive',
        $execId,
        ['verification_status' => $prevStatus],
        ['verification_status' => 'verified', 'verified_by' => $principalId]
    );

    sendSalesExecApproved($execEmail, $execName, $dealerName);
    sdExecSeatClear($execId);   // 0052
    $restored = sdExecRestoreCars($execId, $dealerId);   // 0057 audit: back after leaving: the cars their exit paused

    $_SESSION['flash_ok'] = "{$execName} has been approved and can now upload cars."
        . ($restored ? " {$restored} of their earlier car(s) are back on SalesDesk." : '');
}

function _doReject(
    PDO $pdo, int $execId, int $execUserId, string $execName,
    string $execEmail, string $prevStatus, int $principalId, string $dealerName
): void {
    $reason = trim($_POST['rejection_reason'] ?? '');

    $pdo->prepare("
        UPDATE sales_executives
        SET verification_status = 'rejected',
            verified_by         = ?,
            verified_at         = NOW(),
            rejection_reason    = ?,
            updated_at          = NOW()
        WHERE id = ?
    ")->execute([$principalId, $reason ?: null, $execId]);

    writeAuditLog(
        'sales_executive.rejected',
        'sales_executive',
        $execId,
        ['verification_status' => $prevStatus],
        ['verification_status' => 'rejected', 'rejection_reason' => $reason, 'verified_by' => $principalId]
    );

    sendSalesExecRejected($execEmail, $execName, $dealerName, $reason);
    $released = sdCrmReleaseExecLeads($execUserId);   // 0027

    $_SESSION['flash_ok'] = "{$execName}'s request has been declined."
        . ($released ? " Their {$released} open lead(s) are " . sdCrmBackToNobody($dealerId) . '.' : '');
}

/**
 * BUG-06 FIX: Suspend cascades to exec's active car listings.
 * Flash message includes count of paused listings.
 */
function _doSuspend(
    PDO $pdo, int $execId, int $execUserId, string $execName,
    string $execEmail, string $prevStatus, int $principalId, string $dealerName, int $dealerId
): void {
    $reason = trim($_POST['suspension_reason'] ?? '');

    $pdo->prepare("
        UPDATE sales_executives
        SET verification_status = 'suspended',
            rejection_reason    = ?,
            updated_at          = NOW()
        WHERE id = ?
    ")->execute([$reason ?: null, $execId]);

    // BUG-06 FIX, 0057 audit (B3): their cars at this dealership come off every desk and their paid listings end.
    $stopped     = sdExecStopCars($execId, $dealerId, $principalId);
    $pausedCount = $stopped['paused'];

    writeAuditLog(
        'sales_executive.suspended',
        'sales_executive',
        $execId,
        ['verification_status' => $prevStatus],
        [
            'verification_status' => 'suspended',
            'rejection_reason'    => $reason,
            'cars_paused'         => $pausedCount,
            'listings_ended'      => $stopped['ended'],
        ]
    );

    $released = sdCrmReleaseExecLeads($execUserId);   // 0027
    $_SESSION['flash_ok'] = "{$execName} has been suspended." . sdExecExitSummary($stopped, $released, $dealerId);
}

/**
 * BUG-04 FIX: Reinstate writes verified_by + verified_at (previously missing).
 * Also restores exec's paused listings to active.
 */
function _doReinstate(
    PDO $pdo, int $execId, int $execUserId, string $execName,
    string $execEmail, string $prevStatus, int $principalId, string $dealerName, int $dealerId
): void {
    // BUG-04 FIX: verified_by and verified_at were not written on reinstate.
    $pdo->prepare("
        UPDATE sales_executives
        SET verification_status = 'verified',
            verified_by         = ?,
            verified_at         = NOW(),
            rejection_reason    = NULL,
            updated_at          = NOW()
        WHERE id = ?
    ")->execute([$principalId, $execId]);

    // 0057 audit (B4): restore only the cars the suspension paused, at this dealership, never a SalesDesk hold.
    $restoredCount = sdExecRestoreCars($execId, $dealerId);
    sdExecSeatClear($execId);   // 0052: reinstated by hand, no longer waiting for a seat

    writeAuditLog(
        'sales_executive.reinstated',
        'sales_executive',
        $execId,
        ['verification_status' => $prevStatus],
        [
            'verification_status' => 'verified',
            'verified_by'         => $principalId,
            'cars_restored'       => $restoredCount,
        ]
    );

    sendSalesExecApproved($execEmail, $execName, $dealerName);

    $carNote = $restoredCount > 0
        ? " {$restoredCount} listing(s) restored to active."
        : '';
    $_SESSION['flash_ok'] = $prevStatus === 'rejected'
        ? "{$execName} has been approved and can now list cars."
        : "{$execName} has been reinstated.{$carNote}";
}


// ═══════════════════════════════════════════════════════════
// HELPERS
// ═══════════════════════════════════════════════════════════

function initials(string $name): string
{
    $parts = array_filter(explode(' ', $name));
    if (count($parts) >= 2) {
        return strtoupper(substr($parts[0], 0, 1) . substr(end($parts), 0, 1));
    }
    return strtoupper(substr($name, 0, 2)) ?: '??';
}

// ═══════════════════════════════════════════════════════════
// PAGE OUTPUT — captured for layout-app.php
// ═══════════════════════════════════════════════════════════

$pageTitle = 'Team';
require_once __DIR__ . '/../../includes/ui.php';   // UX phase 2: shared components
$pageStyles = ['/assets/css/team.css'];

$byStatus = ['pending' => [], 'verified' => [], 'suspended' => [], 'rejected' => [], 'left' => []];
foreach ($roster as $row) {
    $byStatus[$row['verification_status']][] = $row;
}
$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

/**
 * Decline / Suspend: a reason sheet (a bottom sheet on phones, a dropdown on desktop) — works without
 * JavaScript, and the person's name and what will happen are on the sheet itself.
 */
$reasonSheet = static function (array $exec, string $name, string $action, string $label, string $icon, string $field,
                                string $detail, string $help, string $placeholder) use ($csrf, $e): string {
    $id = $field . '_' . (int) $exec['id'];
    return '<details class="ui-filter__panel team-sheet" data-ui-sheet>'
        . '<summary class="ui-btn ui-btn--secondary"><i class="' . $icon . '" aria-hidden="true"></i><span>' . $e($label) . '</span></summary>'
        . '<div class="ui-sheet" role="group" aria-label="' . $e($label . ' ' . $name) . '">'
        . '<div class="ui-sheet__grip" aria-hidden="true"></div>'
        . '<div class="ui-sheet__head"><strong>' . $e($label . ' ' . $name) . '?</strong></div>'
        . '<form method="POST"><input type="hidden" name="csrf_token" value="' . $e($csrf) . '">'
        . '<input type="hidden" name="action" value="' . $e($action) . '"><input type="hidden" name="exec_id" value="' . (int) $exec['id'] . '">'
        . '<div class="ui-sheet__body"><p class="team-sheet__detail">' . $e($detail) . '</p>'
        . '<div class="ui-field"><label class="ui-field__label" for="' . $id . '">Reason <span class="team-opt">(optional)</span></label>'
        . '<textarea class="ui-input" id="' . $id . '" name="' . $e($field) . '" maxlength="255" rows="3" placeholder="' . $e($placeholder) . '"></textarea>'
        . '<p class="ui-field__help">' . $e($help) . '</p></div></div>'
        . '<div class="ui-sheet__foot"><button class="ui-btn ui-btn--danger-solid" type="submit">' . $e($label) . '</button></div>'
        . '</form></div></details>';
};

$simpleAction = static function (array $exec, string $action, string $label, string $icon, string $variant, string $confirm = '') use ($csrf, $e): string {
    return '<form method="POST" class="team-form"' . ($confirm !== '' ? ' ' . $confirm : '') . '>'
        . '<input type="hidden" name="csrf_token" value="' . $e($csrf) . '"><input type="hidden" name="action" value="' . $e($action) . '">'
        . '<input type="hidden" name="exec_id" value="' . (int) $exec['id'] . '">'
        . '<button class="ui-btn ui-btn--' . $variant . '" type="submit"><i class="' . $icon . '" aria-hidden="true"></i><span>' . $e($label) . '</span></button></form>';
};

$canRemove = sdExecLifecycleReady();   // 0057
$removeSheet = static function (array $exec, string $name) use ($reasonSheet): string {
    return $reasonSheet($exec, $name, 'remove', 'Remove from team', 'fa-solid fa-door-open', 'removal_reason',
        'They leave your team and can join another dealership. Their cars come off SalesDesk (paused) and their paid listings end; '
        . 'their open leads go ' . sdCrmBackToNobody() . '. Their history stays.',
        'Included in the notice to them.', 'e.g. No longer works here');
};
$member = static function (array $exec) use ($e, $reasonSheet, $simpleAction, $canRemove, $removeSheet): string {
    $name   = trim(($exec['first_name'] ?? '') . ' ' . ($exec['last_name'] ?? '')) ?: 'Unnamed';
    $status = $exec['verification_status'];
    $meta   = '<a href="mailto:' . $e($exec['email']) . '">' . $e($exec['email']) . '</a>'
            . ($exec['job_title'] ? '<span>' . $e($exec['job_title']) . '</span>' : '');
    $facts  = [];
    if ($status === 'pending' || $status === 'rejected') {
        $facts[] = 'Asked to join ' . date('j M Y', strtotime($exec['created_at']));
    }
    if ($status === 'verified') {
        $facts[] = (int) $exec['active_cars'] . ' live car' . ((int) $exec['active_cars'] === 1 ? '' : 's');
        $facts[] = (int) $exec['total_leads'] . ' lead' . ((int) $exec['total_leads'] === 1 ? '' : 's');
        if ($exec['verified_at']) {
            $facts[] = 'On the team since ' . date('j M Y', strtotime($exec['verified_at']));
        }
    }
    if ($status === 'suspended') {
        $facts[] = (int) $exec['total_cars'] . ' car' . ((int) $exec['total_cars'] === 1 ? '' : 's') . ' listed';
        $facts[] = (int) $exec['total_leads'] . ' lead' . ((int) $exec['total_leads'] === 1 ? '' : 's');
    }
    $actions = match ($status) {
        'pending'   => $simpleAction($exec, 'approve', 'Approve', 'fa-solid fa-check', 'primary')
                     . $reasonSheet($exec, $name, 'reject', 'Decline', 'fa-solid fa-xmark', 'rejection_reason',
                         'They get an email saying their request was declined.', 'Included in the email to them.',
                         'e.g. Position filled, please try again next month'),
        'verified'  => $reasonSheet($exec, $name, 'suspend', 'Suspend', 'fa-solid fa-pause', 'suspension_reason',
                         'They can’t list or manage cars until you reinstate them. '
                         . ((int) $exec['active_cars'] > 0 ? (int) $exec['active_cars'] . ' live car' . ((int) $exec['active_cars'] === 1 ? '' : 's') . ' will come off SalesDesk (paused) and their paid listings end' : 'They have no live cars')
                         . ', and their open leads go ' . sdCrmBackToNobody() . '.',
                         'Only you can see this.', 'e.g. On leave, pending review')
                     . ($canRemove ? $removeSheet($exec, $name) : ''),
        'suspended' => $simpleAction($exec, 'reinstate', 'Reinstate', 'fa-solid fa-rotate-left', 'secondary',
                         sdUiConfirmAttrs('Reinstate ' . $name . '?', 'They can list cars again, and the cars the suspension paused go live again. Paid listings that ended stay ended.', 'Reinstate', false))
                     . ($canRemove ? $removeSheet($exec, $name) : ''),
        'rejected'  => $simpleAction($exec, 'reinstate', 'Approve after all', 'fa-solid fa-rotate-left', 'secondary',
                         sdUiConfirmAttrs('Approve ' . $name . ' after all?', 'They join your team and get an email saying they’re approved.', 'Approve', false)),
        default     => '',
    };
    return '<article class="team-member team-member--' . $e($status) . '">'
        . '<span class="team-member__avatar" aria-hidden="true">' . $e(initials($name)) . '</span>'
        . '<div class="team-member__main">'
        . '<p class="team-member__name">' . $e($name) . ' ' . ($status === 'left' ? sdUiPill('left', 'Left the team', 'grey') : sdUiPill($status, $status === 'rejected' ? 'Declined' : ($status === 'verified' ? 'Active' : null))) . '</p>'
        . '<p class="team-member__meta">' . $meta . '</p>'
        . ($facts ? '<p class="team-member__facts">' . $e(implode(' · ', $facts)) . '</p>' : '')
        . (in_array($status, ['suspended', 'rejected', 'left'], true) && $exec['rejection_reason']
            ? '<p class="team-member__reason"><strong>Reason:</strong> ' . $e($exec['rejection_reason']) . '</p>' : '')
        . '</div>'
        . ($actions !== '' ? '<div class="team-member__actions">' . $actions . '</div>' : '')
        . '</article>';
};

$subParts = [count($byStatus['verified']) . ' on the team'];
if ($byStatus['pending']) {
    $subParts[] = count($byStatus['pending']) . ' waiting for you';
}
$past = array_merge($byStatus['suspended'], $byStatus['rejected'], $byStatus['left']);
$seatSum = sdExecSeatsSummary($dealerId);   // 0052 (new pricing): seats shown once it's live
if ($seatSum['live'] && $seatSum['seats'] !== null) {
    $subParts[] = $seatSum['used'] . ' of ' . $seatSum['seats'] . ' exec seat' . ($seatSum['seats'] === 1 ? '' : 's') . ' in use';
}

ob_start();
?>

<?= sdUiPageHeader('Your *team*', $dealerName . ' · ' . implode(' · ', $subParts)) ?>

<?php if (empty($roster)): ?>
<?= sdUiEmpty(
    'No sales executives yet',
    'Ask your sales team to sign up at ' . preg_replace('#^https?://#', '', SITE_URL) . ' as a sales executive and pick ' . $dealerName
    . '. Each request appears here for you to approve; nobody joins without you.',
    [],
    'fa-solid fa-user-tie'
) ?>
<?php else: ?>

<?php if ($byStatus['pending']): ?>
<section class="team-section team-section--pending" aria-labelledby="teamPending">
  <h2 class="team-section__title" id="teamPending">Waiting for your approval <?= sdUiPill('pending', (string) count($byStatus['pending'])) ?></h2>
  <p class="team-section__hint">Approve to let them list cars for <?= $e($dealerName) ?>. They get an email either way.</p>
  <div class="team-list"><?php foreach ($byStatus['pending'] as $exec) { echo $member($exec); } ?></div>
</section>
<?php endif; ?>

<section class="team-section" aria-labelledby="teamActive">
  <h2 class="team-section__title" id="teamActive">On the team</h2>
  <?php if ($byStatus['verified']): ?>
  <div class="team-list"><?php foreach ($byStatus['verified'] as $exec) { echo $member($exec); } ?></div>
  <?php else: ?>
  <?= sdUiEmpty('Nobody approved yet', $byStatus['pending'] ? 'Approve the requests above to build your team.' : 'Approved sales executives appear here.', [], 'fa-solid fa-users', 'none') ?>
  <?php endif; ?>
</section>

<?php if ($past): ?>
<details class="team-past">
  <summary><span><?= $byStatus['left'] ? 'Suspended, declined and past members' : 'Suspended and declined' ?></span> <?= sdUiPill('grey', (string) count($past), 'grey') ?><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
  <div class="team-list"><?php foreach ($past as $exec) { echo $member($exec); } ?></div>
</details>
<?php endif; ?>

<?php endif; ?>

<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
