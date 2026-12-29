<?php
/**
 * SalesDesk — Sales executive verification guard.
 * T2 defines this interface contract. T3 calls it.
 *
 * USAGE — top of every app/exec/ page:
 *
 *   require_once '../../includes/security.php';
 *   require_once '../../includes/session.php';
 *   require_once '../../includes/functions.php';
 *   require_once '../../includes/exec_guard.php';
 *   applyCachePolicy('auth');
 *
 *   $exec = requireExecVerified(); // exits with status page if not verified
 *   // $exec['id']        — sales_executives.id
 *   // $exec['dealer_id'] — the exec's linked dealership
 *   // $exec['dealer_name'] — company name for display
 *   // $exec['job_title']
 *   // $exec['first_name'], $exec['last_name']
 *
 * CONTRACT (frozen — T2 owns, T3 calls):
 *   requireExecVerified(): array
 *     - Returns exec row array on success.
 *     - On failure: renders an appropriate HTML status page and exits.
 *       Never redirects silently — the user always sees an explanation.
 *     - Calls requireLogin() internally; no need to call it separately.
 *     - Gate is ALWAYS DB-level — never session-role-only.
 *
 * Status pages rendered on failure:
 *   pending   — "Awaiting approval" with dealer name
 *   rejected  — "Request declined" with reason + option to re-apply
 *   suspended — "Access suspended" with dealer contact prompt
 *   deactivated — SalesDesk deactivated the dealership (0084)
 *   left      — "No longer on the team" (0057 audit, C2): apply to another dealership or accept an invitation
 *   no record — "No dealership linked" with link back to dashboard
 */

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/schema.php';

/**
 * Require the logged-in user to be a verified sales executive.
 *
 * Performs a single DB query joining sales_executives, dealers, profiles.
 * If not verified, renders an inline status page (with full HTML) and exits.
 *
 * @return array  Exec row with keys: id, dealer_id, dealer_name, job_title,
 *                first_name, last_name, verification_status, rejection_reason
 */
function requireExecVerified(): array
{
    requireLogin();

    if (($_SESSION['user_role'] ?? '') !== 'sales_exec') {
        http_response_code(403);
        exit('Access denied.');
    }

    $userId = (int) $_SESSION['user_id'];
    $pdo    = Database::getInstance();

    $stmt = $pdo->prepare("
        SELECT
            se.id,
            se.dealer_id,
            se.job_title,
            se.verification_status,
            se.rejection_reason,
            d.company_name   AS dealer_name," . (sdSchemaHas('dealers', 'deactivated_at') ? ' d.deactivated_at,' : ' NULL AS deactivated_at,') . "
            p.first_name,
            p.last_name
        FROM sales_executives se
        JOIN dealers d  ON d.id  = se.dealer_id
        LEFT JOIN profiles p ON p.user_id = se.user_id
        WHERE se.user_id = ?
        LIMIT 1
    ");
    $stmt->execute([$userId]);
    $exec = $stmt->fetch();

    // No record at all — exec signed up but skipped dealership selection.
    if (!$exec) {
        _renderStatusPage(
            'no_record',
            '',
            '',
            ''
        );
    }

    if ($exec['verification_status'] === 'verified' && $exec['deactivated_at'] !== null) {   // 0084
        _renderStatusPage('deactivated', $exec['dealer_name'] ?? '', $exec['first_name'] ?? '', '');
    }
    if ($exec['verification_status'] === 'verified') {
        return $exec;
    }

    // Not verified — render status-appropriate page and exit.
    _renderStatusPage(
        $exec['verification_status'],
        $exec['dealer_name']     ?? '',
        $exec['first_name']      ?? '',
        $exec['rejection_reason'] ?? ''
    );
}


/**
 * Render a full HTML status page and exit.
 * Called when exec is pending, rejected, suspended, or has no dealership.
 *
 * @param string $status          'pending'|'rejected'|'suspended'|'no_record'
 * @param string $dealerName      Company name
 * @param string $firstName       Exec's first name (for greeting)
 * @param string $rejectionReason Populated for rejected/suspended
 */
function _renderStatusPage(
    string $status,
    string $dealerName,
    string $firstName,
    string $rejectionReason
): never {
    $greeting = $firstName ? htmlspecialchars($firstName) : 'there';

    // 0018: unplaced execs may have invitations from dealerships waiting.
    $inviteCount = 0;
    if (in_array($status, ['no_record', 'rejected', 'pending', 'left'], true) && function_exists('sdExecInvitations')) {
        try { $inviteCount = count(sdExecInvitations((int) ($_SESSION['user_id'] ?? 0))); } catch (Throwable) {}
    }
    $dealer   = $dealerName ? htmlspecialchars($dealerName) : 'your dealership';

    $config = match ($status) {
        'pending' => [
            'icon'    => 'fa-clock',
            'iconBg'  => 'is-amber',
            'title'   => 'Awaiting approval',
            'message' => "Your request to join <strong>{$dealer}</strong> is pending. "
                       . "The dealership will review your request and you'll receive an email once approved.",
            // 0057 audit (C1, C3): change your mind and ask another dealership instead.
            'actions' => '<a href="/app/exec/dashboard" class="btn btn-ghost guard-btn">Refresh status</a>'
                       . '<a href="/auth/register?reapply=1" class="btn btn-ghost guard-btn guard-btn--gap">Choose a different dealership</a>',
        ],
        'left' => [
            'icon'    => 'fa-door-open',
            'iconBg'  => 'is-grey',
            'title'   => 'Not on a team',
            'message' => "You're no longer on <strong>{$dealer}</strong>'s team."
                       . ($rejectionReason ? " Reason: <em>" . htmlspecialchars($rejectionReason) . "</em>" : '')
                       . " Ask to join another dealership, or accept an invitation from one.",
            'actions' => '<a href="/auth/register?reapply=1" class="btn btn-primary guard-btn">'
                       . '<i class="fa-solid fa-arrow-right"></i> Join a dealership</a>'
                       . '<a href="/auth/login.php?action=logout" class="btn btn-ghost guard-btn guard-btn--gap">Sign out</a>',
        ],
        'rejected' => [
            'icon'    => 'fa-xmark-circle',
            'iconBg'  => 'is-red',
            'title'   => 'Request declined',
            'message' => "Your request to join <strong>{$dealer}</strong> was declined."
                       . ($rejectionReason
                            ? " Reason: <em>" . htmlspecialchars($rejectionReason) . "</em>"
                            : ''),
            'actions' => '<a href="/auth/register?reapply=1" class="btn btn-primary guard-btn">'
                       . '<i class="fa-solid fa-rotate-right"></i> Apply to a different dealership</a>'
                       . '<a href="/auth/login.php?action=logout" class="btn btn-ghost guard-btn guard-btn--gap">Sign out</a>',
        ],
        'suspended' => [
            'icon'    => 'fa-pause-circle',
            'iconBg'  => 'is-grey',
            'title'   => 'Access suspended',
            'message' => "Your access to <strong>{$dealer}</strong> has been temporarily suspended. "
                       . ($rejectionReason
                            ? "Reason: <em>" . htmlspecialchars(rtrim((string) $rejectionReason, '. ')) . "</em>. "
                            : '')
                       . "Please contact your dealer principal for details.",
            'actions' => '<a href="/auth/login.php?action=logout" class="btn btn-ghost guard-btn">Sign out</a>',
        ],
        'deactivated' => [
            'icon'    => 'fa-power-off',
            'iconBg'  => 'is-grey',
            'title'   => 'Dealership deactivated',
            'message' => "SalesDesk has deactivated <strong>{$dealer}</strong>, so you can't work in it for now. "
                       . "Your cars and leads are kept. Ask your dealership, or write to SalesDesk.",
            'actions' => '<a href="/app/messages" class="btn btn-primary guard-btn">Write to SalesDesk</a>'
                       . '<a href="/auth/login.php?action=logout" class="btn btn-ghost guard-btn guard-btn--gap">Sign out</a>',
        ],
        default => [ // no_record
            'icon'    => 'fa-building-circle-xmark',
            'iconBg'  => 'is-grey',
            'title'   => 'No dealership linked',
            'message' => "Your account isn't linked to a dealership yet. "
                       . "Complete your onboarding to connect with a dealer.",
            'actions' => '<a href="/auth/register.php" class="btn btn-primary guard-btn">'
                       . '<i class="fa-solid fa-arrow-right"></i> Complete setup</a>',
        ],
    };

    http_response_code($status === 'no_record' ? 200 : 403);
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= htmlspecialchars($config['title']) ?> | SalesDesk</title>
  <?php require_once __DIR__ . '/assets.php'; ?>
  <link rel="stylesheet" href="<?= sdAsset('/assets/css/fonts-app.css') ?>">
  <link rel="stylesheet" href="<?= sdAsset('/assets/css/global.css') ?>">
  <link rel="stylesheet" href="<?= sdAsset('/assets/css/components.css') ?>">
  <link rel="stylesheet" href="<?= sdAsset('/assets/css/icons.css') ?>">
  <link rel="stylesheet" href="<?= sdAsset('/assets/css/exec-guard.css') ?>">
</head>
<body>
<div class="status-card">
  <div class="brand">
    <div class="brand-logo"><i class="fa-solid fa-car-side"></i></div>
    <div class="brand-name">Sales<em>Desk</em></div>
  </div>
  <div class="status-icon <?= $config['iconBg'] ?>">
    <i class="fa-solid <?= $config['icon'] ?>"></i>
  </div>
  <div class="status-title">Hi, <em><?= $greeting ?></em></div>
  <p class="status-message"><?= $config['message'] ?></p>
  <?php foreach (['flash_ok', 'flash_error'] as $fk): if (!empty($_SESSION[$fk])): ?>
  <p class="status-message guard-flash"><strong><?= htmlspecialchars((string) $_SESSION[$fk]) ?></strong></p>
  <?php unset($_SESSION[$fk]); endif; endforeach; ?>
  <?php if ($inviteCount > 0): ?>
  <p class="status-message"><strong><?= $inviteCount ?> dealership<?= $inviteCount === 1 ? ' has' : 's have' ?> invited you to join.</strong></p>
  <div class="guard-invite"><a href="/app/exec/invitations" class="btn btn-primary guard-btn">
    <i class="fa-regular fa-envelope-open"></i> View invitation<?= $inviteCount === 1 ? '' : 's' ?></a></div>
  <?php endif; ?>
  <div><?= $config['actions'] ?></div>
  <?php if (in_array($status, ['pending', 'suspended', 'deactivated'], true) && $dealerName !== '' && sdSchemaHas('sales_executives', 'left_at')):
      /* 0057 audit (C2, C3): withdraw a request, or leave the dealership, without asking SalesDesk */
      require_once __DIR__ . '/csrf.php'; ?>
  <details class="guard-leave">
    <summary><?= $status === 'pending' ? 'Withdraw my request' : 'Leave ' . $dealer ?></summary>
    <form method="post" action="/app/exec/leave">
      <?= csrf_hidden_field() ?>
      <p class="status-message"><?= $status === 'pending'
          ? 'The dealership is told you no longer want to join. You can then ask another dealership.'
          : 'You leave the team and can join another dealership. Your cars stay off SalesDesk and any paid listings on them end. The dealership is told.' ?></p>
      <button class="btn btn-ghost guard-btn" type="submit"><?= $status === 'pending' ? 'Withdraw request' : 'Leave the dealership' ?></button>
    </form>
  </details>
  <?php endif; ?>
</div>
</body>
</html>
    <?php
    exit;
}
