<?php
/**
 * SalesDesk — Sales Exec Settings.
 * T3 owns this file.
 *
 * REFACTORED: All inline style= attributes replaced with semantic CSS classes
 * defined in dealer.css §10 (Settings) and §DB (Dashboard additions).
 *
 * Changes from original:
 *   — inline 2-col grid → .d-settings-layout (CSS, stacks on mobile)
 *   — inline avatar row flex → .d-avatar-row (CSS, wraps on mobile)
 *   — inline .frow 2-col → uses existing .frow which now has mobile override
 *   — inline read-only email field → .d-readonly-field (has word-break)
 *   — inline sidebar cards → .d-settings-sidebar / .d-settings-info-card
 *   — flash alerts now scroll into view via JS on load
 *   — save button gets JS disabled state on submit to prevent double-submit
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/exec_guard.php';
require_once '../../includes/exec_lifecycle.php';   // 0057 audit: Leave this dealership

applyCachePolicy('auth');

$exec   = requireExecVerified();
$execId = (int) $exec['id'];
$userId = (int) $_SESSION['user_id'];
$pdo    = Database::getInstance();
$csrf   = generateCSRFToken();

// ── Load current profile ──────────────────────────────────────
$profileStmt = $pdo->prepare("
    SELECT p.first_name, p.last_name, p.phone, p.bio, p.avatar_url,
           se.job_title, u.email
    FROM profiles p
    JOIN users u ON u.id = p.user_id
    JOIN sales_executives se ON se.user_id = p.user_id
    WHERE p.user_id = ? AND se.id = ?
");
$profileStmt->execute([$userId, $execId]);
$profile = $profileStmt->fetch();
if (!$profile) redirect('/app/exec/dashboard');

$flashError = '';

// ── Handle POST ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = $_POST['action'] ?? '';

    if ($action === 'update_profile') {
        $firstName = trim($_POST['first_name'] ?? '');
        $lastName  = trim($_POST['last_name']  ?? '');
        $phone     = trim($_POST['phone']      ?? '');
        $bio       = trim($_POST['bio']        ?? '');
        $jobTitle  = trim($_POST['job_title']  ?? '');

        if (!$firstName || !$lastName) {
            $flashError = 'First and last name are required.';
        } else {
            $avatarUrl = $profile['avatar_url'];
            if (!empty($_FILES['avatar']['tmp_name']) && $_FILES['avatar']['error'] === UPLOAD_ERR_OK) {
                $maxBytes  = 2097152;
                $uploadDir = (defined('UPLOADS_PATH') ? UPLOADS_PATH : dirname(__DIR__, 2) . '/uploads') . '/avatars/';
                if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

                if ($_FILES['avatar']['size'] <= $maxBytes) {
                    $finfo = finfo_open(FILEINFO_MIME_TYPE);
                    $mime  = finfo_file($finfo, $_FILES['avatar']['tmp_name']);
                    finfo_close($finfo);

                    if (in_array($mime, ['image/jpeg','image/png','image/webp'], true)) {
                        $ext  = match($mime) { 'image/png' => '.png', 'image/webp' => '.webp', default => '.jpg' };
                        $name = generateUuidV4() . $ext;
                        if (move_uploaded_file($_FILES['avatar']['tmp_name'], $uploadDir . $name)) {
                            $avatarUrl = '/uploads/avatars/' . $name;
                        }
                    } else {
                        $flashError = 'Avatar must be JPG, PNG, or WebP.';
                    }
                } else {
                    $flashError = 'Avatar must be under 2MB.';
                }
            }

            if (!$flashError) {
                $pdo->prepare("
                    UPDATE profiles
                    SET first_name = ?, last_name = ?, phone = ?,
                        bio = ?, avatar_url = ?, updated_at = NOW()
                    WHERE user_id = ?
                ")->execute([$firstName, $lastName, $phone ?: null,
                             $bio ?: null, $avatarUrl, $userId]);

                $pdo->prepare("
                    UPDATE sales_executives
                    SET job_title = ?, updated_at = NOW()
                    WHERE id = ?
                ")->execute([$jobTitle ?: null, $execId]);

                writeAuditLog('exec.profile_updated', 'sales_executive', $execId, null,
                    ['first_name' => $firstName, 'last_name' => $lastName]);

                $profile['first_name'] = $firstName;
                $profile['last_name']  = $lastName;
                $profile['phone']      = $phone;
                $profile['bio']        = $bio;
                $profile['avatar_url'] = $avatarUrl;
                $profile['job_title']  = $jobTitle;

                // UX phase 2: redirect after saving, so a refresh can't send the form twice; the layout shows the toast.
                $_SESSION['flash_ok'] = 'Profile saved.';
                redirect('/app/exec/settings');
            }
        }
    }
}

$displayName = trim(($profile['first_name'] ?? '') . ' ' . ($profile['last_name'] ?? ''));
$initials    = strtoupper(
    substr($profile['first_name'] ?? 'E', 0, 1) .
    substr($profile['last_name']  ?? '',  0, 1)
);

$pageTitle  = 'Settings';
require_once __DIR__ . '/../../includes/ui.php';   // UX phase 2: shared components
$pageStyles = ['/assets/css/settings.css'];
$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$input = static fn(string $id, string $type, int $max, string $ph, string $auto = '', bool $req = false): string =>
    '<input class="ui-input" type="' . $type . '" id="' . $id . '" name="' . $id . '" maxlength="' . $max . '"'
    . ($ph !== '' ? ' placeholder="' . $ph . '"' : '') . ($auto !== '' ? ' autocomplete="' . $auto . '"' : '') . ($req ? ' required' : '')
    . ' value="' . $e($profile[$id] ?? '') . '">';

ob_start();
echo sdUiPageHeader('Your *settings*', 'Your profile, as brokers and buyers see it.');
?>
<div class="set-two">
  <div>
    <?php ob_start(); ?>
      <form method="POST" enctype="multipart/form-data" id="profileForm" data-ui-once>
        <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
        <input type="hidden" name="action" value="update_profile">
        <?= sdUiPhotoField('avatar', $profile['avatar_url'] ? 'Change photo' : 'Add a photo', $profile['avatar_url'],
              $e($initials), 'JPG, PNG or WebP, up to 2 MB.') ?>
        <div class="ui-fields-2">
          <?= sdUiField('First name', $input('first_name', 'text', 60, '', 'given-name', true), 'first_name') ?>
          <?= sdUiField('Last name', $input('last_name', 'text', 60, '', 'family-name', true), 'last_name') ?>
        </div>
        <div class="ui-fields-2">
          <?= sdUiField('Mobile number', $input('phone', 'tel', 20, '082 000 0000', 'tel'), 'phone') ?>
          <?= sdUiField('Job title', $input('job_title', 'text', 100, 'e.g. Senior Sales Executive', 'organization-title'), 'job_title') ?>
        </div>
        <?= sdUiField('About you',
              '<textarea class="ui-input" id="bio" name="bio" maxlength="400" rows="3" placeholder="A short intro brokers and buyers see">' . $e($profile['bio'] ?? '') . '</textarea>',
              'bio', 'Optional, up to 400 characters.') ?>
      </form>
    <?php echo sdUiCard('Your *profile*', ob_get_clean()); ?>
    <?= sdUiActionBar('<button class="ui-btn ui-btn--primary" type="submit" form="profileForm"><i class="fa-solid fa-check" aria-hidden="true"></i><span>Save changes</span></button>') ?>
  </div>
  <div>
    <?= sdUiCard('Your *dealership*',
        '<dl class="set-facts">'
        . '<div><dt>Dealership</dt><dd>' . $e($exec['dealer_name']) . '</dd></div>'
        . '<div><dt>Status</dt><dd>' . sdUiPill('verified', 'Approved') . '</dd></div>'
        . '</dl>'
        // 0057 audit (C2): leave without asking SalesDesk; then join another dealership.
        . (sdExecLifecycleReady()
            ? '<div class="ui-card__actions set-gap">' . sdUiReasonSheet('Leave this dealership', [CSRF_TOKEN_NAME => $csrf], [
                  'action' => '/app/exec/leave', 'icon' => 'fa-solid fa-door-open',
                  'title'  => 'Leave ' . $exec['dealer_name'] . '?',
                  'detail' => 'You leave the team and can then ask another dealership to join, or accept an invitation. Your cars come off SalesDesk (paused), any paid listings on them end, and your open leads go back to the dealership. The dealership is told.',
                  'help'   => 'Optional. The dealership sees it.', 'ok' => 'Leave the dealership']) . '</div>'
            : '<p class="set-note">To move to another dealership, contact SalesDesk.</p>')) ?>
    <?= sdUiCard('Sign-in',
        sdUiReadonly('Email address', (string) $profile['email'], 'Contact SalesDesk to change your email address.')
        . '<div class="ui-card__actions set-gap">' . sdUiButton('Change password', '/auth/reset_password', 'secondary', 'fa-solid fa-key') . '</div>') ?>
  </div>
</div>
<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
