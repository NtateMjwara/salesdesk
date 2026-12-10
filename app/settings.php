<?php
/**
 * SalesDesk — Account Settings (Broker).
 * T4 owns this file. Route: /app/settings.php
 * Linked from the nav avatar on all authenticated pages.
 *
 * Sections:
 *   - Profile (name, phone, bio, avatar)
 *   - SalesDesk branding (display name, tagline, primary colour, logo)
 *   - Slug rename (one-time, D-02)
 *   - Password change
 */
require_once '../includes/security.php';
require_once '../includes/session.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/csrf.php';
require_once '../includes/ui.php';   // UX phase 3: shared components
require_once '../includes/stock_digest.php';   // 0031: weekly stock email on/off

applyCachePolicy('auth');
requireLogin();

$pdo    = Database::getInstance();
$userId = (int) $_SESSION['user_id'];
$role   = $_SESSION['user_role'] ?? 'broker';
$csrf   = generateCSRFToken();

// Role redirects — dealer and exec have their own settings pages
if ($role === 'dealer') {
    redirect('/app/dealer/settings');
}
if ($role === 'sales_exec') {
    redirect('/app/exec/settings');
}
if ($role === 'admin') {
    redirect('/app/admin/users');
}

// ── Load broker data ──────────────────────────────────────────
$dataStmt = $pdo->prepare("
    SELECT
        p.first_name, p.last_name, p.phone, p.bio, p.avatar_url,
        u.email,
        sd.id AS desk_id, sd.slug, sd.display_name, sd.tagline,
        sd.logo_url AS desk_logo, sd.primary_colour
    FROM users u
    LEFT JOIN profiles  p  ON p.user_id  = u.id
    LEFT JOIN salesdesks sd ON sd.user_id = u.id
    WHERE u.id = ?
    LIMIT 1
");
$dataStmt->execute([$userId]);
$data = $dataStmt->fetch();
if (!$data) redirect('/auth/register');

$deskId = (int) $data['desk_id'];

// UX phase 3: messages show as the app's toast (saved) or inline banner (problem), from layout-app.php.
$explicitSection = isset($_GET['section']);
$emailPrefs = sdStockDigestPrefs($userId);   // null before 0031: the Emails section stays hidden
$sections   = $emailPrefs !== null ? ['profile', 'desk', 'emails'] : ['profile', 'desk'];
$section = in_array($_GET['section'] ?? '', $sections, true) ? $_GET['section'] : 'profile';

// ── POST handler ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = $_POST['action'] ?? '';

    // ── Save profile ──────────────────────────────────────────
    if ($action === 'save_profile') {
        $firstName = trim($_POST['first_name'] ?? '');
        $lastName  = trim($_POST['last_name']  ?? '');
        $phone     = trim($_POST['phone']      ?? '');
        $bio       = trim($_POST['bio']        ?? '');

        if (!$firstName || !$lastName) {
            $_SESSION['flash_error'] = 'First and last name are required.';
            redirect('/app/settings?section=profile');
        }

        $avatarUrl = $data['avatar_url'];
        if (!empty($_FILES['avatar']['tmp_name']) && $_FILES['avatar']['error'] === UPLOAD_ERR_OK) {
            $maxBytes  = 2097152;
            $uploadDir = (defined('UPLOADS_PATH') ? UPLOADS_PATH : dirname(__DIR__) . '/uploads') . '/avatars/';
            if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

            if ($_FILES['avatar']['size'] <= $maxBytes) {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime  = finfo_file($finfo, $_FILES['avatar']['tmp_name']);
                finfo_close($finfo);
                if (in_array($mime, ['image/jpeg','image/png','image/webp'], true)) {
                    $ext  = match($mime) {'image/png' => '.png','image/webp' => '.webp', default => '.jpg'};
                    $name = generateUuidV4() . $ext;
                    if (move_uploaded_file($_FILES['avatar']['tmp_name'], $uploadDir . $name)) {
                        $avatarUrl = '/uploads/avatars/' . $name;
                    }
                } else {
                    $_SESSION['flash_error'] = 'Avatar must be JPG, PNG, or WebP.';
                    redirect('/app/settings?section=profile');
                }
            } else {
                $_SESSION['flash_error'] = 'Avatar must be under 2MB.';
                redirect('/app/settings?section=profile');
            }
        }

        $pdo->prepare("
            UPDATE profiles
            SET first_name=?, last_name=?, phone=?, bio=?, avatar_url=?, updated_at=NOW()
            WHERE user_id=?
        ")->execute([$firstName, $lastName, $phone ?: null, $bio ?: null, $avatarUrl, $userId]);

        $_SESSION['flash_ok'] = 'Profile updated.';
        redirect('/app/settings?section=profile');
    }

    // ── Save desk branding ────────────────────────────────────
    if ($action === 'save_desk') {
        $displayName   = trim($_POST['display_name'] ?? '');
        $tagline       = trim($_POST['tagline']      ?? '');
        $primaryColour = trim($_POST['primary_colour'] ?? '#0f4c9e');

        if (!$displayName) {
            $_SESSION['flash_error'] = 'Desk name is required.';
            redirect('/app/settings?section=desk');
        }

        if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $primaryColour)) {
            $primaryColour = '#0f4c9e';
        }

        // Handle desk logo upload
        $deskLogo = $data['desk_logo'];
        if (!empty($_FILES['desk_logo']['tmp_name']) && $_FILES['desk_logo']['error'] === UPLOAD_ERR_OK) {
            $maxBytes  = 2097152;
            $uploadDir = (defined('UPLOADS_PATH') ? UPLOADS_PATH : dirname(__DIR__) . '/uploads') . '/logos/';
            if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

            if ($_FILES['desk_logo']['size'] <= $maxBytes) {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime  = finfo_file($finfo, $_FILES['desk_logo']['tmp_name']);
                finfo_close($finfo);
                if (in_array($mime, ['image/jpeg','image/png','image/webp'], true)) {
                    $ext  = match($mime) {'image/png' => '.png','image/webp' => '.webp', default => '.jpg'};
                    $name = generateUuidV4() . $ext;
                    if (move_uploaded_file($_FILES['desk_logo']['tmp_name'], $uploadDir . $name)) {
                        $deskLogo = '/uploads/logos/' . $name;
                    }
                }
            }
        }

        $pdo->prepare("
            UPDATE salesdesks
            SET display_name=?, tagline=?, primary_colour=?, logo_url=?, updated_at=NOW()
            WHERE id=?
        ")->execute([$displayName, $tagline ?: null, $primaryColour, $deskLogo, $deskId]);

        $_SESSION['flash_ok'] = 'SalesDesk branding updated.';
        redirect('/app/settings?section=desk');
    }

    // ── 0031: weekly new-stock email on / off ─────────────────
    if ($action === 'stock_email') {
        [$ok, $msg] = sdStockDigestSetOptOut($userId, ($_POST['choice'] ?? '') !== 'on', 'settings');
        $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        redirect('/app/settings?section=emails');
    }

    // ── Rename slug (D-02) ────────────────────────────────────
    if ($action === 'rename_slug') {
        $newSlug = strtolower(trim($_POST['new_slug'] ?? ''));

        if (!preg_match('/^[a-z0-9][a-z0-9\-]{1,59}$/', $newSlug)) {
            $_SESSION['flash_error'] = 'Slug must be 2–60 characters: lowercase letters, numbers, and hyphens only.';
            redirect('/app/settings?section=desk');
        }

        if (sdIsReservedDeskSlug($newSlug)) {   // shared list: includes/functions.php
            $_SESSION['flash_error'] = 'That slug is reserved. Please choose another.';
            redirect('/app/settings?section=desk');
        }

        // Check availability (excluding self)
        $check = $pdo->prepare("SELECT id FROM salesdesks WHERE slug=? AND user_id!=? LIMIT 1");
        $check->execute([$newSlug, $userId]);
        if ($check->fetch()) {
            $_SESSION['flash_error'] = 'That slug is already taken. Please try a different one.';
            redirect('/app/settings?section=desk');
        }

        $oldSlug = $data['slug'];
        $pdo->prepare("UPDATE salesdesks SET slug=?, updated_at=NOW() WHERE id=?")->execute([$newSlug, $deskId]);

        writeAuditLog('salesdesk.slug_renamed', 'salesdesk', $deskId,
            ['slug' => $oldSlug], ['slug' => $newSlug]);

        $_SESSION['flash_ok'] = 'Your SalesDesk URL has been updated to: salesdesk.co.za/' . $newSlug . '/';
        redirect('/app/settings?section=desk');
    }
}

$displayName  = trim(($data['first_name'] ?? '') . ' ' . ($data['last_name'] ?? ''));
$initials     = strtoupper(substr($data['first_name'] ?? 'B', 0, 1) . substr($data['last_name'] ?? '', 0, 1));

$pageTitle   = 'Settings';
$pageStyles  = ['/assets/css/settings.css'];
$pageScripts = ['/assets/js/broker-settings.js'];
$e      = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$colour = preg_match('/^#[0-9A-Fa-f]{6}$/', (string) ($data['primary_colour'] ?? '')) ? $data['primary_colour'] : '#0f4c9e';
$deskUrlShown = 'salesdesk.co.za/' . $data['slug'] . '/';
$csrfField = '<input type="hidden" name="csrf_token" value="' . $e($csrf) . '">';

$navItems = [
    'profile'  => ['label' => 'You', 'icon' => 'fa-solid fa-user', 'sub' => $displayName !== '' ? $displayName : 'Your name and photo', 'href' => '/app/settings?section=profile'],
    'desk'     => ['label' => 'Your desk', 'icon' => 'fa-solid fa-id-card', 'sub' => (string) $data['display_name'], 'href' => '/app/settings?section=desk'],
    'password' => ['label' => 'Password', 'icon' => 'fa-solid fa-key', 'sub' => 'We email you a link to set a new one', 'href' => '/auth/reset_password'],
];

if ($emailPrefs !== null) {   // 0031: shown once the migration has run
    $navItems = array_slice($navItems, 0, 2, true)
        + ['emails' => ['label' => 'Emails', 'icon' => 'fa-solid fa-envelope', 'sub' => 'Weekly new-stock email: ' . ($emailPrefs['opted_out'] ? 'off' : 'on'), 'href' => '/app/settings?section=emails']]
        + $navItems;
}

ob_start();
if ($section === 'profile'):
    ob_start(); ?>
      <form method="POST" enctype="multipart/form-data" id="profileForm" data-ui-once>
        <?= $csrfField ?><input type="hidden" name="action" value="save_profile">
        <?= sdUiPhotoField('avatar', $data['avatar_url'] ? 'Change photo' : 'Add a photo', $data['avatar_url'], $e($initials), 'Shown on your public car pages. JPG, PNG or WebP, up to 2 MB.') ?>
        <div class="ui-fields-2">
          <?= sdUiField('First name', '<input class="ui-input" type="text" id="first_name" name="first_name" required maxlength="60" autocomplete="given-name" value="' . $e($data['first_name'] ?? '') . '">', 'first_name') ?>
          <?= sdUiField('Last name', '<input class="ui-input" type="text" id="last_name" name="last_name" required maxlength="60" autocomplete="family-name" value="' . $e($data['last_name'] ?? '') . '">', 'last_name') ?>
        </div>
        <?= sdUiField('Mobile number', '<input class="ui-input" type="tel" id="phone" name="phone" maxlength="20" autocomplete="tel" placeholder="082 000 0000" value="' . $e($data['phone'] ?? '') . '">', 'phone') ?>
        <?= sdUiField('About you', '<textarea class="ui-input" id="bio" name="bio" maxlength="400" rows="3" placeholder="e.g. Helping Gauteng buyers find the right car since 2019">' . $e($data['bio'] ?? '') . '</textarea>', 'bio', 'Shown on your public desk page. Up to 400 characters.') ?>
        <?= sdUiReadonly('Email address', (string) $data['email'], 'Contact SalesDesk to change your email address.') ?>
      </form>
    <?php
    echo sdUiCard('About *you*', ob_get_clean())
        . sdUiActionBar('<button class="ui-btn ui-btn--primary" type="submit" form="profileForm"><i class="fa-solid fa-check" aria-hidden="true"></i><span>Save changes</span></button>');

elseif ($section === 'desk'):
    ob_start(); ?>
      <form method="POST" enctype="multipart/form-data" id="deskForm" data-ui-once>
        <?= $csrfField ?><input type="hidden" name="action" value="save_desk">
        <?= sdUiPhotoField('desk_logo', $data['desk_logo'] ? 'Change logo' : 'Add a logo', $data['desk_logo'], '<i class="fa-solid fa-id-card" aria-hidden="true"></i>', 'JPG, PNG or WebP, up to 2 MB.', true) ?>
        <?= sdUiField('Desk name', '<input class="ui-input" type="text" id="display_name" name="display_name" required maxlength="120" value="' . $e($data['display_name'] ?? '') . '">', 'display_name') ?>
        <?= sdUiField('Tagline', '<input class="ui-input" type="text" id="tagline" name="tagline" maxlength="255" placeholder="e.g. Your trusted Gauteng car broker" value="' . $e($data['tagline'] ?? '') . '">', 'tagline', 'Shown under your name on your public page.') ?>
        <div class="ui-field">
          <label class="ui-field__label" for="primary_colour">Brand colour</label>
          <span class="bs-colour">
            <input type="color" id="primary_colour" name="primary_colour" value="<?= $e($colour) ?>" data-colour-input>
            <output class="bs-colour__hex" for="primary_colour" data-colour-hex><?= $e($colour) ?></output>
          </span>
          <p class="ui-field__help">Used on your public car pages and share links.</p>
        </div>
      </form>
    <?php
    echo sdUiCard('Your *desk*', ob_get_clean(), 'How your public page looks to buyers.')
        . sdUiActionBar('<button class="ui-btn ui-btn--primary" type="submit" form="deskForm"><i class="fa-solid fa-check" aria-hidden="true"></i><span>Save desk</span></button>');

    ob_start(); ?>
      <p class="set-note">Your link today: <a href="/<?= $e($data['slug']) ?>/" target="_blank" rel="noopener"><?= $e($deskUrlShown) ?></a></p>
      <form method="POST" id="slugForm" data-ui-once <?= sdUiConfirmAttrs('Change your desk link?', 'Links you’ve already shared stop working, so share the new one. This can’t be undone.', 'Change link') ?>>
        <?= $csrfField ?><input type="hidden" name="action" value="rename_slug">
        <div class="ui-field">
          <label class="ui-field__label" for="new_slug">New link</label>
          <span class="bs-slug"><span class="bs-slug__prefix" aria-hidden="true">salesdesk.co.za/</span>
            <input class="ui-input" type="text" id="new_slug" name="new_slug" maxlength="60" placeholder="your-desk-name" autocomplete="off" autocapitalize="none"
                   required data-slug-input></span>
          <p class="ui-field__help" data-slug-hint aria-live="polite">2 to 60 characters: lowercase letters, numbers and hyphens.</p>
        </div>
        <div class="alert alert-warn"><i class="fa-solid fa-triangle-exclamation alert-icon" aria-hidden="true"></i>
          <div><strong>Do this once.</strong> Old links stop working, so anyone with your current link needs the new one.</div></div>
        <div class="ui-card__actions"><button class="ui-btn ui-btn--danger" type="submit" data-slug-submit><i class="fa-solid fa-link" aria-hidden="true"></i><span>Change my link</span></button></div>
      </form>
    <?php
    echo sdUiCard('Your desk *link*', ob_get_clean());
elseif ($section === 'emails'):
    $stockOn = !$emailPrefs['opted_out'];
    $lastSent = $emailPrefs['last_sent_at'] ? date('j M Y', strtotime((string) $emailPrefs['last_sent_at'])) : '';
    echo sdUiCard('Weekly *new stock*',
        '<p class="ui-card__sub">Every Monday morning we email you the cars that came in that week at the dealerships you work with '
        . (sdNetworksRetired() ? '(the ones you have cars from)' : '(the ones you have cars from, and your networks’ dealerships)') . ', and how many of your desk cars sold. Until you have any, it lists what’s new on the whole Marketplace. Sold cars leave your public desk by themselves.</p>'
        . '<div class="ui-card__actions">' . sdUiPill($stockOn ? 'active' : 'paused', $stockOn ? 'On' : 'Off')
        . sdUiPostButton($stockOn ? 'Turn off' : 'Turn on', ['csrf_token' => $csrf, 'action' => 'stock_email', 'choice' => $stockOn ? 'off' : 'on'],
            $stockOn ? 'secondary' : 'primary', $stockOn ? 'fa-solid fa-bell-slash' : 'fa-solid fa-bell')
        . '</div>'
        . '<p class="ui-field__help">' . ($lastSent !== '' ? 'Last sent ' . $e($lastSent) . '. ' : '')
        . 'Lead, sale and payout emails always arrive; this is the only one you can switch off.</p>');
endif;
$sectionHtml = ob_get_clean();

ob_start();
echo sdUiPageHeader('Your *settings*', 'Your profile, your desk and your emails.');
echo sdUiSettings($navItems, $section, $explicitSection, $sectionHtml, '/app/settings');
$pageContent = ob_get_clean();
require_once '../views/layout-app.php';
