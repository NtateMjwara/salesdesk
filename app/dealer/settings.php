<?php
/**
 * SalesDesk — Dealer Settings.
 * T3 owns this file.
 *
 * REFACTORED: All inline style= layout attributes replaced with semantic
 * CSS classes defined in dealer-settings-patch.css.
 *
 * Problems fixed:
 *   — sidebar nav uses CSS class .settings-nav (was already mostly class-
 *     based; nav-pill active state and pending dot moved to CSS)
 *   — outer 2-col grid (200px sidebar + content) was inline → .d-settings-shell,
 *     stacks to a horizontal scrollable tab strip on tablet/mobile
 *   — logo upload row (avatar circle + button + hint) → .d-avatar-row,
 *     wraps on mobile instead of clipping the hint text
 *   — CIPC verification status block (icon + text + "view doc" button)
 *     → .cipc-block, stacks vertically on mobile so the button doesn't
 *     get squeezed to nothing
 *   — read-only slug / email fields → .d-readonly-field (word-break safe)
 *   — frow 2-col address/profile rows now rely on the global .frow mobile
 *     override already shipped in dealer-dashboard-patch.css (≤ 540px)
 *   — save button gets a JS disabled state on submit to prevent double-post
 *   — flash alerts get role="alert" + scroll-into-view on load
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';

require_once __DIR__ . '/../../includes/dealer_context.php';
require_once __DIR__ . '/../../includes/business.php';   // 0020: org mirrors the dealership

applyCachePolicy('auth');
// 0017: delegates may help run the dealership, but company / verification /
// address settings stay with the principal.
$ws = requireDealerWorkspace(['principal_only' => true]);   // 0015: principal, or admin in a dealer workspace
$staffWorkspace = sdInStaffWorkspace();   // admins never see / edit the principal's personal profile

$pdo    = Database::getInstance();
$userId = (int) $_SESSION['user_id'];
$csrf   = generateCSRFToken();

// ── Load current data ─────────────────────────────────────────
$dataStmt = $pdo->prepare("
    SELECT
        d.id AS dealer_id,
        d.company_name,
        d.slug,
        d.logo_url,
        d.brand_focus,
        d.verification_status,
        d.cipc_doc_url,
        d.verified_at,
        p.first_name,
        p.last_name,
        p.phone,
        u.email,
        a.province,
        a.municipality,
        a.city,
        a.suburb,
        a.street_line1,
        a.postal_code,
        d.address_id
    FROM dealers d
    LEFT JOIN users u ON u.id = d.user_id          -- 0015: admin-run dealerships have no principal
    LEFT JOIN profiles p ON p.user_id = d.user_id
    LEFT JOIN addresses a ON a.id = d.address_id
    WHERE d.id = ?
    LIMIT 1
");
$dataStmt->execute([$ws['dealer_id']]);
$data = $dataStmt->fetch();
if (!$data) redirect('/auth/register');

$dealerId = (int) $data['dealer_id'];

// UX phase 2: messages show as the app's toast (saved) or inline banner (problem) — layout-app.php.
$explicitSection = isset($_GET['section']);
$section = $_GET['section'] ?? 'company';
if ($staffWorkspace && in_array($section, ['profile', 'access'], true)) {
    $section = 'company';
}

// ── POST handler ──────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $action = $_POST['action'] ?? '';

    // ── Company profile ───────────────────────────────────────
    if ($action === 'save_company') {
        $companyName = trim($_POST['company_name'] ?? '');
        $brandFocus  = trim($_POST['brand_focus']  ?? '');

        if (!$companyName) {
            $_SESSION['flash_error'] = 'Dealership name is required.';
            redirect('/app/dealer/settings?section=company');
        }

        $brandJson = null;
        if ($brandFocus) {
            $brands    = array_values(array_filter(array_map('trim', explode(',', $brandFocus))));
            $brandJson = json_encode($brands);
        }

        // Handle logo upload
        $logoUrl = $data['logo_url'];
        if (!empty($_FILES['logo']['tmp_name']) && $_FILES['logo']['error'] === UPLOAD_ERR_OK) {
            $maxBytes  = 2097152;
            $uploadDir = (defined('UPLOADS_PATH') ? UPLOADS_PATH : dirname(__DIR__, 2) . '/uploads') . '/logos/';
            if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

            if ($_FILES['logo']['size'] <= $maxBytes) {
                $finfo = finfo_open(FILEINFO_MIME_TYPE);
                $mime  = finfo_file($finfo, $_FILES['logo']['tmp_name']);
                finfo_close($finfo);
                if (in_array($mime, ['image/jpeg','image/png','image/webp'], true)) {
                    $ext  = match($mime) { 'image/png' => '.png', 'image/webp' => '.webp', default => '.jpg' };
                    $name = generateUuidV4() . $ext;
                    if (move_uploaded_file($_FILES['logo']['tmp_name'], $uploadDir . $name)) {
                        $logoUrl = '/uploads/logos/' . $name;
                    }
                } else {
                    $_SESSION['flash_error'] = 'Logo must be JPG, PNG, or WebP.';
                    redirect('/app/dealer/settings?section=company');
                }
            } else {
                $_SESSION['flash_error'] = 'Logo must be under 2MB.';
                redirect('/app/dealer/settings?section=company');
            }
        }

        $pdo->prepare("
            UPDATE dealers
            SET company_name = ?, brand_focus = ?, logo_url = ?, updated_at = NOW()
            WHERE id = ?
        ")->execute([$companyName, $brandJson, $logoUrl, $dealerId]);
        sdSyncOrgFromDealer($dealerId);   // 0020: business org name/logo follow the dealership

        writeAuditLog('dealer.profile_updated', 'dealer', $dealerId, null,
            ['company_name' => $companyName]);

        $_SESSION['flash_ok'] = 'Company profile updated.';
        redirect('/app/dealer/settings?section=company');
    }

    // ── CIPC upload ───────────────────────────────────────────
    if ($action === 'upload_cipc') {
        if (empty($_FILES['cipc_doc']['tmp_name']) || $_FILES['cipc_doc']['error'] !== UPLOAD_ERR_OK) {
            $_SESSION['flash_error'] = 'Please select a PDF file to upload.';
            redirect('/app/dealer/settings?section=verification');
        }

        $maxBytes  = defined('MAX_PDF_SIZE_BYTES') ? MAX_PDF_SIZE_BYTES : 5242880;
        $uploadDir = (defined('UPLOADS_PATH') ? UPLOADS_PATH : dirname(__DIR__, 2) . '/uploads') . '/cipc/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0755, true);

        if ($_FILES['cipc_doc']['size'] > $maxBytes) {
            $_SESSION['flash_error'] = 'Document must be under 5MB.';
            redirect('/app/dealer/settings?section=verification');
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $_FILES['cipc_doc']['tmp_name']);
        finfo_close($finfo);

        if ($mime !== 'application/pdf') {
            $_SESSION['flash_error'] = 'Only PDF files are accepted.';
            redirect('/app/dealer/settings?section=verification');
        }

        $filename = generateUuidV4() . '.pdf';
        if (move_uploaded_file($_FILES['cipc_doc']['tmp_name'], $uploadDir . $filename)) {
            $pdo->prepare("
                UPDATE dealers
                SET cipc_doc_url = ?, verification_status = 'pending', updated_at = NOW()
                WHERE id = ?
            ")->execute(['/uploads/cipc/' . $filename, $dealerId]);

            writeAuditLog('dealer.cipc_submitted', 'dealer', $dealerId, null,
                ['verification_status' => 'pending']);

            $_SESSION['flash_ok'] = 'CIPC document submitted for review. We\'ll notify you once verified.';
        } else {
            $_SESSION['flash_error'] = 'Upload failed — please try again.';
        }
        redirect('/app/dealer/settings?section=verification');
    }

    // ── Address ───────────────────────────────────────────────
    if ($action === 'save_address') {
        $province    = trim($_POST['province']     ?? '');
        $municipality= trim($_POST['municipality'] ?? '');
        $city        = trim($_POST['city']         ?? '');
        $suburb      = trim($_POST['suburb']       ?? '');
        $street      = trim($_POST['street_line1'] ?? '');
        $postal      = trim($_POST['postal_code']  ?? '');

        if ($data['address_id']) {
            $pdo->prepare("
                UPDATE addresses
                SET province=?, municipality=?, city=?, suburb=?,
                    street_line1=?, postal_code=?, updated_at=NOW()
                WHERE id=?
            ")->execute([$province, $municipality ?: null, $city ?: null,
                         $suburb ?: null, $street ?: null, $postal ?: null,
                         $data['address_id']]);
        } else {
            $pdo->prepare("
                INSERT INTO addresses (province, municipality, city, suburb, street_line1, postal_code, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())
            ")->execute([$province, $municipality ?: null, $city ?: null,
                         $suburb ?: null, $street ?: null, $postal ?: null]);
            $addressId = (int) $pdo->lastInsertId();
            $pdo->prepare("UPDATE dealers SET address_id=? WHERE id=?")->execute([$addressId, $dealerId]);
        }
        sdSyncOrgFromDealer($dealerId);   // 0020

        $_SESSION['flash_ok'] = 'Address updated.';
        redirect('/app/dealer/settings?section=address');
    }

    // ── 0017: SalesDesk access (principal only) ───────────────
    if (in_array($action, ['grant_access', 'revoke_access'], true)) {
        if ($staffWorkspace) {
            $_SESSION['flash_error'] = 'Only the principal can change SalesDesk’s access.';
        } else {
            [$ok, $msg] = $action === 'grant_access'
                ? sdGrantDelegation($dealerId, $userId, (int) ($_POST['days'] ?? 0), (string) ($_POST['note'] ?? ''))
                : sdRevokeDelegation($dealerId, $userId);
            $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
        }
        redirect('/app/dealer/settings?section=access');
    }

    // ── Account holder profile ────────────────────────────────
    // 0015: the principal's personal profile is theirs alone.
    if ($action === 'save_profile' && $staffWorkspace) {
        $_SESSION['flash_error'] = 'The account holder profile can only be changed by the dealer principal.';
        redirect('/app/dealer/settings?section=company');
    }
    if ($action === 'save_profile') {
        $firstName = trim($_POST['first_name'] ?? '');
        $lastName  = trim($_POST['last_name']  ?? '');
        $phone     = trim($_POST['phone']      ?? '');

        if (!$firstName || !$lastName) {
            $_SESSION['flash_error'] = 'First and last name are required.';
            redirect('/app/dealer/settings?section=profile');
        }

        $pdo->prepare("
            UPDATE profiles
            SET first_name=?, last_name=?, phone=?, updated_at=NOW()
            WHERE user_id=?
        ")->execute([$firstName, $lastName, $phone ?: null, $userId]);

        $_SESSION['flash_ok'] = 'Profile updated.';
        redirect('/app/dealer/settings?section=profile');
    }
}

// ── Brand focus for display ───────────────────────────────────
$brandFocusDisplay = '';
if ($data['brand_focus']) {
    $brands = json_decode($data['brand_focus'], true);
    if (is_array($brands)) {
        $brandFocusDisplay = implode(', ', $brands);
    }
}

$pageTitle = 'Settings';
require_once __DIR__ . '/../../includes/ui.php';   // UX phase 2: shared components
$pageStyles = ['/assets/css/settings.css'];
$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$vstatus = $data['verification_status'];
[$vIcon, $vTone, $vLabel, $vMsg] = match ($vstatus) {
    'verified' => ['fa-circle-check', 'green', 'Verified',     'Your dealership is verified and shows a badge in broker search.'],
    'pending'  => ['fa-clock',        'amber', 'Under review', 'We’re checking your CIPC document and will email you when it’s done.'],
    'rejected' => ['fa-circle-xmark', 'red',   'Not accepted', 'We couldn’t accept the document you sent. Please upload a clear copy.'],
    default    => ['fa-circle-info',  'grey',  'Not verified', 'Upload your CIPC certificate to get verified and rank higher in broker search.'],
};
$place = trim(implode(', ', array_filter([$data['city'] ?? '', $data['province'] ?? ''])));

$navItems = [
    'company'      => ['label' => 'Company',      'icon' => 'fa-solid fa-building',      'sub' => $data['company_name']],
    'verification' => ['label' => 'Verification', 'icon' => 'fa-solid fa-shield-halved', 'sub' => $vLabel,
                       'pill' => $vstatus === 'pending' ? sdUiPill('pending', 'In review') : ($vstatus === 'verified' ? '' : sdUiPill('grey', 'To do', 'amber'))],
    'address'      => ['label' => 'Address',      'icon' => 'fa-solid fa-location-dot',  'sub' => $place !== '' ? $place : 'Not set yet'],
];
if (!$staffWorkspace) {
    $navItems['profile'] = ['label' => 'You', 'icon' => 'fa-solid fa-user', 'sub' => 'Name, number and password'];
    if (sdPhase3Ready()) {
        $navItems['access'] = ['label' => 'SalesDesk access', 'icon' => 'fa-solid fa-handshake', 'sub' => 'Let SalesDesk help for a while'];   // 0017
    }
}
foreach ($navItems as $k => &$it) {
    $it['href'] = '/app/dealer/settings?section=' . $k;
}
unset($it);
if (!isset($navItems[$section])) {
    $section = 'company';
}

$saveBar = static fn(string $formId, string $label = 'Save changes'): string => sdUiActionBar(
    '<button class="ui-btn ui-btn--primary" type="submit" form="' . $formId . '"><i class="fa-solid fa-check" aria-hidden="true"></i><span>' . $label . '</span></button>'
);
$csrfField = '<input type="hidden" name="csrf_token" value="' . $e($csrf) . '">';

ob_start();
if ($section === 'company'):
    ob_start(); ?>
      <form method="POST" enctype="multipart/form-data" id="companyForm" data-ui-once>
        <?= $csrfField ?><input type="hidden" name="action" value="save_company">
        <?= sdUiPhotoField('logo', $data['logo_url'] ? 'Change logo' : 'Add logo', $data['logo_url'],
              '<i class="fa-solid fa-building" aria-hidden="true"></i>', 'JPG, PNG or WebP, up to 2 MB.', true) ?>
        <?= sdUiField('Dealership name', '<input class="ui-input" type="text" id="company_name" name="company_name" required maxlength="120" value="' . $e($data['company_name']) . '">', 'company_name') ?>
        <?= sdUiField('Brands you sell', '<input class="ui-input" type="text" id="brand_focus" name="brand_focus" maxlength="255" placeholder="e.g. Toyota, Ford, Volkswagen" value="' . $e($brandFocusDisplay) . '">',
              'brand_focus', 'Separate them with commas. Brokers see this when looking for dealerships to work with.') ?>
        <?= sdUiReadonly('Your page on SalesDesk', 'salesdesk.co.za/dealers/' . $data['slug'], 'Contact SalesDesk to change this address.') ?>
      </form>
    <?php
    echo sdUiCard('Company *profile*', ob_get_clean()) . $saveBar('companyForm');

elseif ($section === 'verification'):
    ob_start(); ?>
      <div class="set-status set-status--<?= $vTone ?>">
        <i class="fa-solid <?= $vIcon ?>" aria-hidden="true"></i>
        <div class="set-status__text">
          <strong><?= $e($vLabel) ?></strong>
          <span><?= $e($vMsg) ?></span>
          <?php if ($vstatus === 'verified' && $data['verified_at']): ?><span>Verified on <?= $e(date('j F Y', strtotime($data['verified_at']))) ?>.</span><?php endif; ?>
        </div>
        <?php if ($data['cipc_doc_url']): ?>
        <a class="ui-btn ui-btn--ghost" href="<?= $e($data['cipc_doc_url']) ?>" target="_blank" rel="noopener">View document <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
        <?php endif; ?>
      </div>
      <?php if ($vstatus !== 'verified'): ?>
      <form method="POST" enctype="multipart/form-data" id="cipcForm" data-ui-once>
        <?= $csrfField ?><input type="hidden" name="action" value="upload_cipc">
        <label class="set-file" for="cipc_doc">
          <i class="fa-solid fa-file-pdf" aria-hidden="true"></i>
          <span class="set-file__title" data-ui-filename-text><?= $vstatus === 'rejected' ? 'Choose a new CIPC certificate' : 'Choose your CIPC certificate' ?></span>
          <span class="set-file__hint">Your company registration certificate from cipc.co.za · PDF, up to 5 MB</span>
          <input class="sr-only" type="file" id="cipc_doc" name="cipc_doc" accept="application/pdf" required data-ui-filename>
        </label>
      </form>
      <?php else: ?>
      <p class="set-note">Need to update your certificate? Contact SalesDesk.</p>
      <?php endif; ?>
    <?php
    echo sdUiCard('CIPC *verification*', ob_get_clean())
        . ($vstatus !== 'verified' ? sdUiActionBar('<button class="ui-btn ui-btn--primary" type="submit" form="cipcForm"><i class="fa-solid fa-upload" aria-hidden="true"></i><span>Send for verification</span></button>') : '');

elseif ($section === 'address'):
    $provinces = ['Eastern Cape','Free State','Gauteng','KwaZulu-Natal','Limpopo','Mpumalanga','North West','Northern Cape','Western Cape'];
    $provOpts = '<option value="">Choose a province</option>';
    foreach ($provinces as $p) {
        $provOpts .= '<option value="' . $e($p) . '"' . ($data['province'] === $p ? ' selected' : '') . '>' . $e($p) . '</option>';
    }
    $text = static fn(string $id, int $max, string $ph, string $auto = ''): string => '<input class="ui-input" type="text" id="' . $id . '" name="' . $id . '" maxlength="' . $max . '" placeholder="' . $ph . '"'
        . ($auto !== '' ? ' autocomplete="' . $auto . '"' : '') . ' value="' . $e($data[$id] ?? '') . '">';
    ob_start(); ?>
      <form method="POST" id="addressForm" data-ui-once>
        <?= $csrfField ?><input type="hidden" name="action" value="save_address">
        <?= sdUiField('Street address', $text('street_line1', 120, 'e.g. 20 Commissioner Street', 'address-line1'), 'street_line1') ?>
        <div class="ui-fields-2">
          <?= sdUiField('Suburb', $text('suburb', 80, 'e.g. Boksburg North'), 'suburb') ?>
          <?= sdUiField('City or town', $text('city', 80, 'e.g. Boksburg', 'address-level2'), 'city') ?>
        </div>
        <div class="ui-fields-2">
          <?= sdUiField('Province', '<select class="ui-input" id="province" name="province" required>' . $provOpts . '</select>', 'province') ?>
          <?= sdUiField('Postal code', $text('postal_code', 10, 'e.g. 1459', 'postal-code'), 'postal_code') ?>
        </div>
        <?= sdUiField('Municipality', $text('municipality', 80, 'e.g. Ekurhuleni'), 'municipality') ?>
      </form>
    <?php
    echo sdUiCard('Dealership *address*', ob_get_clean(), 'Brokers see your area when they look for dealerships, and buyers see it on your cars.')
        . $saveBar('addressForm', 'Save address');

elseif ($section === 'profile'):
    ob_start(); ?>
      <form method="POST" id="profileForm" data-ui-once>
        <?= $csrfField ?><input type="hidden" name="action" value="save_profile">
        <div class="ui-fields-2">
          <?= sdUiField('First name', '<input class="ui-input" type="text" id="first_name" name="first_name" required maxlength="60" autocomplete="given-name" value="' . $e($data['first_name'] ?? '') . '">', 'first_name') ?>
          <?= sdUiField('Last name', '<input class="ui-input" type="text" id="last_name" name="last_name" required maxlength="60" autocomplete="family-name" value="' . $e($data['last_name'] ?? '') . '">', 'last_name') ?>
        </div>
        <?= sdUiField('Mobile number', '<input class="ui-input" type="tel" id="phone" name="phone" maxlength="20" autocomplete="tel" placeholder="082 000 0000" value="' . $e($data['phone'] ?? '') . '">', 'phone') ?>
        <?= sdUiReadonly('Email address', (string) $data['email'], 'Contact SalesDesk to change your email address.') ?>
      </form>
    <?php
    echo sdUiCard('About *you*', ob_get_clean(), 'The dealership’s account holder.') . $saveBar('profileForm');
    echo sdUiCard('Password', '<div class="ui-card__actions">' . sdUiButton('Change password', '/auth/reset_password', 'secondary', 'fa-solid fa-key') . '</div>',
        'We email you a link to set a new one.');

elseif ($section === 'access'):
    $activeDeleg = sdActiveDelegation($dealerId);
    $delegHist   = sdDelegationHistory($dealerId, 5);
    $staffFeed   = sdStaffChangesFeed($dealerId, 25);
    ob_start(); ?>
      <?php if ($activeDeleg): ?>
      <div class="set-status set-status--blue">
        <i class="fa-solid fa-handshake" aria-hidden="true"></i>
        <div class="set-status__text">
          <strong>SalesDesk can help run your dealership</strong>
          <span>Until <?= $e(date('j M Y, H:i', strtotime($activeDeleg['expires_at']))) ?>.</span>
          <?php if ($activeDeleg['note']): ?><span>You asked: “<?= $e($activeDeleg['note']) ?>”</span><?php endif; ?>
        </div>
        <form method="POST" class="set-inline" <?= sdUiConfirmAttrs('Switch off SalesDesk’s access now?', 'They go back to view only straight away.', 'Switch off', false) ?>>
          <?= $csrfField ?><input type="hidden" name="action" value="revoke_access">
          <button class="ui-btn ui-btn--secondary" type="submit">Switch off now</button>
        </form>
      </div>
      <?php else: ?>
      <div class="set-status set-status--grey">
        <i class="fa-regular fa-eye" aria-hidden="true"></i>
        <div class="set-status__text"><strong>View only</strong><span>SalesDesk can see your dealership but can’t change anything.</span></div>
      </div>
      <?php endif; ?>
      <form method="POST" id="accessForm" data-ui-once>
        <?= $csrfField ?><input type="hidden" name="action" value="grant_access">
        <?= sdUiField($activeDeleg ? 'Extend or change: what should they do?' : 'What would you like them to do?',
              '<input class="ui-input" id="accessNote" name="note" maxlength="255" placeholder="e.g. Upload our new stock from the website">', 'accessNote') ?>
        <fieldset class="set-days">
          <legend class="ui-field__label">For how long</legend>
          <label class="set-day"><input class="sr-only" type="radio" name="days" value="7" checked><span>7 days</span></label>
          <label class="set-day"><input class="sr-only" type="radio" name="days" value="30"><span>30 days</span></label>
        </fieldset>
        <div class="ui-card__actions"><button class="ui-btn ui-btn--primary" type="submit">Let SalesDesk in</button></div>
      </form>
    <?php
    echo sdUiCard('SalesDesk *access*', ob_get_clean(),
        'SalesDesk staff can always view your dealership to support you. To have them do work for you, like uploading stock, running imports or working your leads, let them in for a while. They can’t change these settings, every change they make is listed below, and any sale they close needs your OK before it’s invoiced.');

    ob_start();
    if (!$staffFeed): ?>
      <p class="set-note">Nothing yet. SalesDesk staff haven’t opened or changed your dealership.</p>
    <?php else: ?>
      <ul class="set-log">
        <?php foreach ($staffFeed as $row):
          $who = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')) ?: (string) ($row['email'] ?? 'SalesDesk'); ?>
        <li><span class="set-log__when"><?= $e(date('j M, H:i', strtotime($row['created_at']))) ?></span>
          <span><strong><?= $e($who) ?></strong> · <?= $e(sdActionLabel($row['action'])) ?></span></li>
        <?php endforeach; ?>
      </ul>
    <?php endif;
    if ($delegHist): ?>
      <h3 class="set-subhead">Access you’ve given</h3>
      <ul class="set-log">
        <?php foreach ($delegHist as $h): ?>
        <li><span class="set-log__when"><?= $e(date('j M Y', strtotime($h['starts_at']))) ?></span>
          <span><?= (int) round((strtotime($h['expires_at']) - strtotime($h['starts_at'])) / 86400) ?> days
            · <?= $h['is_active'] ? 'active' : ($h['revoked_at'] ? 'switched off ' . $e(date('j M', strtotime($h['revoked_at']))) : 'ended') ?>
            <?= $h['note'] ? ' · “' . $e($h['note']) . '”' : '' ?></span></li>
        <?php endforeach; ?>
      </ul>
    <?php endif;
    echo sdUiCard('Changes by *SalesDesk*', ob_get_clean());
endif;
$sectionHtml = ob_get_clean();

ob_start();
echo sdUiPageHeader('Dealership *settings*', $staffWorkspace ? 'You’re working in this dealership as SalesDesk staff.' : 'Your dealership’s details, verification and account.');
echo sdUiSettings($navItems, $section, $explicitSection, $sectionHtml, '/app/dealer/settings');
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
