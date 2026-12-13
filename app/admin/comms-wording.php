<?php
/**
 * SalesDesk — Admin → Communications → Email wording (0065, includes/comms.php). Superadmins only.
 * Route: /app/admin/comms-wording
 *
 * Edit the broker invite email (subject, headings, message, steps, ticked points, button, closing line) and the
 * signature every Communications email ends with. {first_name} is filled in for each person. The small print under
 * the invite (one-off, where we got the address, opting out) isn't editable: POPIA needs it. Preview shows the
 * typed text before it's saved; "Back to the original" restores the built-in wording.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/ui.php';
require_once '../../includes/comms.php';

applyCachePolicy('auth');
requireComms();
requireSuperadmin();

$actorId = (int) $_SESSION['user_id'];
$self    = '/app/admin/comms-wording';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    $key    = ($_POST['tkey'] ?? '') === 'signature' ? 'signature' : 'broker_invite';
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'reset') {
        [$ok, $msg] = sdCommsResetTemplate($key, $actorId);
    } else {
        [$ok, $msg, $errors] = sdCommsSaveTemplate($key, (array) ($_POST['f'] ?? []), $actorId);
        if (!$ok && $errors) {
            $_SESSION['comms_wording'] = ['key' => $key, 'values' => (array) ($_POST['f'] ?? []), 'errors' => $errors];
        }
    }
    $_SESSION[$ok ? 'flash_ok' : 'flash_error'] = $msg;
    redirect($self . '#' . ($key === 'signature' ? 'cwSignature' : 'cwInvite'));
}

$ready = sdComms2Ready();
$kept  = $_SESSION['comms_wording'] ?? null;
unset($_SESSION['comms_wording']);
$csrf  = generateCSRFToken();
$e     = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

/** One editor form. */
$editor = static function (string $key, string $title, string $intro, string $anchor) use ($kept, $csrf, $e, $self): string {
    $values = ($kept['key'] ?? '') === $key ? array_map('strval', $kept['values']) + sdCommsTemplate($key) : sdCommsTemplate($key);
    $errors = ($kept['key'] ?? '') === $key ? $kept['errors'] : [];
    $meta   = sdCommsTemplateMeta($key);
    $html   = '<section class="ui-card cw-card" id="' . $anchor . '" aria-labelledby="' . $anchor . 'T">'
        . '<h2 class="ui-card__title" id="' . $anchor . 'T">' . sdUiTitleText($title) . '</h2>'
        . '<p class="cw-intro">' . $e($intro) . '</p>'
        . '<p class="cw-meta">' . ($meta ? 'Changed ' . $e(date('j M Y, H:i', strtotime((string) $meta['updated_at']))) . (trim((string) $meta['by_name']) !== '' ? ' by ' . $e($meta['by_name']) : '') : 'Using the original wording.') . '</p>'
        . '<form method="post" action="' . $self . '" class="cw-form">'
        . '<input type="hidden" name="csrf_token" value="' . $e($csrf) . '"><input type="hidden" name="tkey" value="' . $e($key) . '">';
    foreach (SD_COMMS_TEMPLATE_FIELDS[$key] as $f => [$label, $max, $required, $rows, $help]) {
        $id = 'cw' . $key . $f;
        $control = $rows
            ? '<textarea class="ui-input cw-text" id="' . $id . '" name="f[' . $f . ']" rows="' . $rows . '" maxlength="' . $max . '"' . ($required ? ' required' : '') . '>' . $e($values[$f] ?? '') . '</textarea>'
            : '<input class="ui-input" id="' . $id . '" name="f[' . $f . ']" maxlength="' . $max . '"' . ($required ? ' required' : '') . ' value="' . $e($values[$f] ?? '') . '">';
        $html .= '<div class="cw-field cw-field--' . $e($f) . '">' . sdUiField($label . ($required ? '' : ' (optional)'), $control, $id, $help, $errors[$f] ?? '') . '</div>';
    }
    $html .= '<div class="cw-actions">'
        . sdUiButton('Save', null, 'primary', 'fa-solid fa-check', ['type' => 'submit', 'name' => 'action', 'value' => 'save'])
        . ($key === 'broker_invite' ? sdUiButton('Preview', null, 'secondary', 'fa-solid fa-eye', ['type' => 'submit', 'formaction' => '/app/admin/comms-preview', 'formtarget' => '_blank', 'formnovalidate' => true]) : '')
        . '</div></form>';
    if ($meta) {
        $html .= '<div class="cw-reset">' . sdUiPostButton('Back to the original', ['csrf_token' => $csrf, 'action' => 'reset', 'tkey' => $key], 'ghost', 'fa-solid fa-rotate-right',
            sdUiConfirmAttrs('Go back to the original wording?', 'Your changes to this ' . ($key === 'signature' ? 'signature' : 'email') . ' are replaced by the built-in text.', 'Go back', false), $self) . '</div>';
    }
    return $html . '</section>';
};

ob_start();
?>
<?= sdUiPageHeader('*Communications*', 'Change what the broker invite says, and the signature at the end of every Communications email.') ?>
<?= sdUiSegmented(sdCommsTabs('wording', $actorId), 'wording', 'Communications') ?>

<?php if (!$ready): ?>
<?= sdUiEmpty('Email wording isn’t on yet', 'Run database update 0065 in Database updates first.', [['Database updates', '/app/admin/migrations']], 'fa-solid fa-pen') ?>
<?php else: ?>

<p class="cw-tip"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> Type <strong>{first_name}</strong> anywhere and each person sees their own first name. The small print under the invite (that it’s one-off, where we got their address, and the “Don’t contact me again” link) can’t be changed: POPIA needs it.</p>

<?= $editor('broker_invite', 'Broker *invite*', 'Sent once to each person you invite. Check it with Preview before saving.', 'cwInvite') ?>
<?= $editor('signature', '*Signature*', 'At the end of every Communications email: invites and announcements. The website and ' . SD_COMMS_REPLY_TO . ' are added under it.', 'cwSignature') ?>

<?php endif; ?>
<?php
$pageContent = ob_get_clean();
$pageTitle   = 'Email wording';
$pageStyles  = ['/assets/css/comms.css'];
require_once '../../views/layout-app.php';
