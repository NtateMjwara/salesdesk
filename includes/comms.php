<?php
/**
 * SalesDesk — Communications, part 1: inviting prospective brokers (0064, 0065; docs/decisions/communications.md).
 * Also the pieces every Communications email shares (the design, the signature, sending), used by announcements
 * (includes/announcements.php).
 *
 * Decided by Sfiso:
 *   - Superadmins, plus admins a superadmin allows (users.comms_access), use Admin → Communications. (12 Dec 2026)
 *   - An invite is a name, an email address and where the address came from. At most SD_COMMS_INVITES_PER_DAY (10)
 *     are sent a day across all admins; the count starts again the next day. (12 Dec 2026)
 *   - The email comes from "SalesDesk Team", replies go to support@, and it's signed "Sfiso, Founder, Salesdesk". (12–13 Dec)
 *   - Superadmins can edit the invite email's wording and the signature (comms_templates, 0065). (13 Dec 2026)
 *   - Invites are kept 7 days; the do-not-contact list forever. (13 Dec 2026)
 *
 * POPIA (s69 and s18): someone who isn't a customer may be approached once, to ask whether they'd like to hear from
 * us. So each address is invited once, ever (comms_invites.email_hash is unique), there are no reminders, the email
 * says where we got the address, and anyone who opts out goes on comms_suppressions (a hash only) and is never
 * invited again, whoever types them in later. Addresses that already have an account are skipped. After 7 days an
 * invite's name, address and source are cleared (sdCommsCleanupInvites(), hourly job); the hash stays, so the rules
 * above still hold and the opt-out link still works.
 *
 * Mutating functions return [bool $ok, string $message].
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/superadmin.php';
require_once __DIR__ . '/mailer.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailerException;

/** Invites sent a day, across all admins (Sfiso, 12 Dec 2026). */
const SD_COMMS_INVITES_PER_DAY = 10;

/** Days an invite's name, address and source are kept (Sfiso, 13 Dec 2026). */
const SD_COMMS_INVITE_KEEP_DAYS = 7;

// Sender, and the signature's built-in text (superadmins can change the signature in Admin → Communications → Email
// wording). Override in includes/config.php on the server if they change.
defined('SD_COMMS_FROM_NAME')       || define('SD_COMMS_FROM_NAME', 'SalesDesk Team');
defined('SD_COMMS_REPLY_TO')        || define('SD_COMMS_REPLY_TO', 'support@salesdesk.co.za');
defined('SD_COMMS_SIGNATURE_NAME')  || define('SD_COMMS_SIGNATURE_NAME', 'Sfiso');
defined('SD_COMMS_SIGNATURE_TITLE') || define('SD_COMMS_SIGNATURE_TITLE', 'Founder, Salesdesk');


// ============================================================
// READINESS AND ACCESS
// ============================================================

/** True once 0064 has run. */
function sdCommsReady(): bool
{
    try {
        return sdSchemaHas('users', 'comms_access') && sdSchemaHasTables('comms_invites', 'comms_suppressions');
    } catch (Throwable) {
        return false;
    }
}

/** True once 0065 has run (editable wording, the 7-day clean-up, announcements). */
function sdComms2Ready(): bool
{
    try {
        return sdCommsReady() && sdSchemaHas('comms_invites', 'joined_user_id', 'details_removed_at')
            && sdSchemaHasTables('comms_templates', 'comms_announcements', 'comms_announcement_dismissals', 'comms_email_queue', 'comms_email_prefs');
    } catch (Throwable) {
        return false;
    }
}

/** May this user use Communications? Active admins who are superadmins, or who were given access. */
function sdCommsCanUse(int $userId): bool
{
    if ($userId <= 0) {
        return false;
    }
    if (isSuperadmin($userId)) {
        return true;
    }
    if (!sdCommsReady()) {
        return false;
    }
    $st = Database::getInstance()->prepare("SELECT 1 FROM users WHERE id = ? AND role = 'admin' AND status = 'active' AND comms_access = 1 LIMIT 1");
    $st->execute([$userId]);
    return (bool) $st->fetchColumn();
}

/** Page guard for Communications pages. */
function requireComms(): void
{
    requireLogin();
    if (($_SESSION['user_role'] ?? '') !== 'admin' || !sdCommsCanUse((int) $_SESSION['user_id'])) {
        $_SESSION['flash_error'] = 'Communications is only for superadmins and admins they’ve given access to.';
        redirect(($_SESSION['user_role'] ?? '') === 'admin' ? adminHomePath() : '/');
    }
}

/** Has a superadmin given this admin Communications? (Superadmins have it anyway.) */
function sdCommsHasAccessFlag(int $userId): bool
{
    if (!sdCommsReady()) {
        return false;
    }
    $st = Database::getInstance()->prepare("SELECT comms_access FROM users WHERE id = ? AND role = 'admin' LIMIT 1");
    $st->execute([$userId]);
    return (int) $st->fetchColumn() === 1;
}

/** Give or take away an admin's Communications access. Superadmin action. @return array{0:bool,1:string} */
function sdCommsSetAccess(int $targetId, bool $grant, int $actorId): array
{
    if (!sdCommsReady()) {
        return [false, 'Run database update 0064 first (Admin → Database updates).'];
    }
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can change this.'];
    }
    $target = saGetAdmin($targetId);
    if (!$target) {
        return [false, 'That admin was not found.'];
    }
    if ($grant && $target['status'] !== 'active') {
        return [false, 'Reinstate this admin first.'];
    }
    $before = sdCommsHasAccessFlag($targetId);
    if ($before === $grant) {
        return [true, saAdminLabel($target) . ($grant ? ' can already use Communications.' : ' can’t use Communications.')];
    }
    Database::getInstance()->prepare("UPDATE users SET comms_access = ?, updated_at = NOW() WHERE id = ? AND role = 'admin'")
        ->execute([$grant ? 1 : 0, $targetId]);
    writeAuditLog($grant ? 'admin.comms_granted' : 'admin.comms_revoked', 'user', $targetId,
        ['comms_access' => $before ? 1 : 0], ['comms_access' => $grant ? 1 : 0], $actorId);
    return [true, saAdminLabel($target) . ($grant ? ' can now use Communications.' : ' can no longer use Communications.')];
}

/** The tabs at the top of every Communications page. */
function sdCommsTabs(string $active, int $actorId): array
{
    $tabs = [];
    // 0066: Messages first (the shared inbox), once the database update has run.
    if (sdComms2Ready() && sdSchemaHasTables('comms_threads', 'comms_messages')) {
        require_once __DIR__ . '/messages.php';
        $waiting = sdMsgNeedsReplyCount($actorId);
        $tabs['messages'] = ['label' => 'Messages', 'href' => '/app/admin/comms-messages'] + ($waiting ? ['count' => $waiting, 'alert' => true] : []);
    }
    // 0068: messages from the public contact page (/contact).
    if (sdSchemaHasTables('contact_messages')) {
        require_once __DIR__ . '/contact.php';
        $new = sdContactNeedsReplyCount();
        $tabs['contact'] = ['label' => 'Contact form', 'href' => '/app/admin/comms-contact'] + ($new ? ['count' => $new, 'alert' => true] : []);
    }
    $tabs += [
        'invites'       => ['label' => 'Broker invites', 'href' => '/app/admin/comms'],
        'announcements' => ['label' => 'Announcements', 'href' => '/app/admin/comms-announcements'],
    ];
    if (isSuperadmin($actorId)) {
        $tabs['wording'] = ['label' => 'Email wording', 'href' => '/app/admin/comms-wording'];
    }
    return $tabs;
}


// ============================================================
// EDITABLE WORDING (0065)
// ============================================================

/**
 * What a superadmin can change. key => field => [label, max length, required, rows (0 = one line), help].
 * {first_name} is filled in with the person's first name wherever it's used.
 */
const SD_COMMS_TEMPLATE_FIELDS = [
    'broker_invite' => [
        'subject'      => ['Subject', 150, true, 0, 'The email’s subject line.'],
        'eyebrow'      => ['Small heading', 40, false, 0, 'The orange words above the heading.'],
        'heading'      => ['Heading', 120, true, 0, ''],
        'message'      => ['Message', 3000, true, 8, 'Leave a blank line between paragraphs.'],
        'step1_title'  => ['Step 1 title', 60, false, 0, ''],
        'step1_text'   => ['Step 1 text', 300, false, 2, ''],
        'step2_title'  => ['Step 2 title', 60, false, 0, ''],
        'step2_text'   => ['Step 2 text', 300, false, 2, ''],
        'step3_title'  => ['Step 3 title', 60, false, 0, ''],
        'step3_text'   => ['Step 3 text', 300, false, 2, 'Leave a step’s title empty to leave the step out.'],
        'benefits'     => ['Ticked points', 300, false, 3, 'One per line, up to 4. Leave empty for none.'],
        'button'       => ['Button', 40, true, 0, 'The button takes them to sign-up with their email filled in.'],
        'button_note'  => ['Under the button', 200, false, 0, 'The link to copy is added after this.'],
        'closing'      => ['Closing line', 400, false, 2, 'Just above the signature.'],
    ],
    'signature' => [
        'name'  => ['Name', 60, true, 0, ''],
        'title' => ['Title', 80, false, 0, 'e.g. Founder, Salesdesk'],
    ],
];

/** The built-in wording. */
function sdCommsTemplateDefaults(string $key): array
{
    return match ($key) {
        'broker_invite' => [
            'subject'     => '{first_name}, an invitation to run your own car showroom on SalesDesk',
            'eyebrow'     => 'An invitation',
            'heading'     => 'Run your own car showroom, {first_name}.',
            'message'     => "Hi {first_name},\n\nI’m Sfiso, the founder of SalesDesk. I’d like to invite you to join us as a broker.\n\n"
                           . 'SalesDesk gives you your own online car showroom, stocked with cars from dealerships. You find the buyers; '
                           . 'the dealership does the selling. You don’t buy stock, and you don’t need a dealership of your own.',
            'step1_title' => 'Pick your cars',
            'step1_text'  => 'Choose from cars listed by dealerships across South Africa and put them on your own online showroom, your desk.',
            'step2_title' => 'Share your desk',
            'step2_text'  => 'Send it to your contacts and post it on social media. Buyers enquire straight from your desk.',
            'step3_title' => 'Earn commission',
            'step3_text'  => 'The dealership handles the test drive, the paperwork and the sale. When they close the deal, you’re paid.',
            'benefits'    => "Free to join\nNo stock to buy\nCommission paid into your own bank account",
            'button'      => 'Create my free desk',
            'button_note' => 'It takes about five minutes.',
            'closing'     => 'If you have any questions, just reply to this email. I’d be glad to hear from you.',
        ],
        'signature' => ['name' => SD_COMMS_SIGNATURE_NAME, 'title' => SD_COMMS_SIGNATURE_TITLE],
        default => [],
    };
}

/** The wording in use: saved text over the built-in text. */
function sdCommsTemplate(string $key, bool $fresh = false): array
{
    static $memo = [];
    if (!$fresh && isset($memo[$key])) {
        return $memo[$key];
    }
    $out = sdCommsTemplateDefaults($key);
    if (sdComms2Ready()) {
        $st = Database::getInstance()->prepare("SELECT fields FROM comms_templates WHERE tkey = ? LIMIT 1");
        $st->execute([$key]);
        $saved = json_decode((string) $st->fetchColumn(), true);
        if (is_array($saved)) {
            foreach ($out as $f => $_) {
                if (isset($saved[$f]) && is_string($saved[$f])) {
                    $out[$f] = $saved[$f];
                }
            }
        }
    }
    return $memo[$key] = $out;
}

/** When the wording was last changed, and by whom, or null if it's the built-in text. */
function sdCommsTemplateMeta(string $key): ?array
{
    if (!sdComms2Ready()) {
        return null;
    }
    $st = Database::getInstance()->prepare("
        SELECT t.updated_at, TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS by_name
        FROM comms_templates t LEFT JOIN profiles p ON p.user_id = t.updated_by WHERE t.tkey = ? LIMIT 1");
    $st->execute([$key]);
    return $st->fetch() ?: null;
}

/**
 * Check typed wording. Returns [clean fields, errors keyed by field].
 *
 * @return array{0: array<string,string>, 1: array<string,string>}
 */
function sdCommsTemplateClean(string $key, array $in): array
{
    $clean = [];
    $errors = [];
    foreach (SD_COMMS_TEMPLATE_FIELDS[$key] ?? [] as $f => [$label, $max, $required, $rows]) {
        $v = str_replace(["\r\n", "\r"], "\n", (string) ($in[$f] ?? ''));
        $v = $rows ? trim(preg_replace("/\n{3,}/", "\n\n", $v) ?? '') : trim(preg_replace('/\s+/u', ' ', $v) ?? '');
        if ($required && $v === '') {
            $errors[$f] = $label . ' can’t be empty.';
        } elseif (mb_strlen($v) > $max) {
            $errors[$f] = $label . ' can be at most ' . $max . ' characters.';
        } elseif (preg_match_all('/\{([^}]*)\}/', $v, $m) && array_diff($m[1], ['first_name'])) {
            $errors[$f] = 'Only {first_name} can be filled in.';
        } elseif (preg_match('/<[a-z\/!]/i', $v)) {
            $errors[$f] = 'Type plain text: no HTML.';
        }
        if ($f === 'benefits' && count(array_filter(explode("\n", $v), static fn($l) => trim($l) !== '')) > 4) {
            $errors[$f] = 'Up to 4 ticked points.';
        }
        $clean[$f] = $v;
    }
    return [$clean, $errors];
}

/** Save wording (superadmins). @return array{0:bool,1:string,2:array} the third item is errors by field */
function sdCommsSaveTemplate(string $key, array $in, int $actorId): array
{
    if (!sdComms2Ready()) {
        return [false, 'Run database update 0065 first.', []];
    }
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can change the wording.', []];
    }
    if (!isset(SD_COMMS_TEMPLATE_FIELDS[$key])) {
        return [false, 'Unknown email.', []];
    }
    [$clean, $errors] = sdCommsTemplateClean($key, $in);
    if ($errors) {
        return [false, 'Nothing was saved. Fix the fields marked below.', $errors];
    }
    $before = sdCommsTemplate($key, true);
    Database::getInstance()->prepare("INSERT INTO comms_templates (tkey, fields, updated_by) VALUES (?, ?, ?)
                                      ON DUPLICATE KEY UPDATE fields = VALUES(fields), updated_by = VALUES(updated_by), updated_at = NOW()")
        ->execute([$key, json_encode($clean, JSON_UNESCAPED_UNICODE), $actorId]);
    writeAuditLog('comms.template_saved', 'comms_template', 0, ['key' => $key] + $before, ['key' => $key] + $clean, $actorId);
    sdCommsTemplate($key, true);
    return [true, $key === 'signature' ? 'Signature saved. Every Communications email uses it from now on.' : 'Invite email saved. Invites use it from now on.', []];
}

/** Go back to the built-in wording (superadmins). @return array{0:bool,1:string} */
function sdCommsResetTemplate(string $key, int $actorId): array
{
    if (!sdComms2Ready() || !isSuperadmin($actorId) || !isset(SD_COMMS_TEMPLATE_FIELDS[$key])) {
        return [false, 'That can’t be reset.'];
    }
    $before = sdCommsTemplate($key, true);
    Database::getInstance()->prepare("DELETE FROM comms_templates WHERE tkey = ?")->execute([$key]);
    writeAuditLog('comms.template_reset', 'comms_template', 0, ['key' => $key] + $before, ['key' => $key], $actorId);
    sdCommsTemplate($key, true);
    return [true, 'Back to the original wording.'];
}


// ============================================================
// THE SHARED EMAIL DESIGN
// ============================================================

/** Inline-style building blocks (emails keep inline styles; the page CSP doesn't apply to them). */
const SD_COMMS_FONT  = "font-family:'DM Sans',Helvetica,Arial,sans-serif;";
const SD_COMMS_SERIF = "font-family:Georgia,'Times New Roman',serif;";

function sdCommsE(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
}

/** Fill {first_name}. */
function sdCommsFill(string $text, string $firstName): string
{
    return str_replace('{first_name}', $firstName, $text);
}

/** Plain text → escaped paragraphs (blank line = new paragraph, single line break kept). */
function sdCommsParasHtml(string $text, string $color = '#334155', string $size = '16px'): string
{
    $html = '';
    foreach (preg_split("/\n\s*\n/", trim($text)) ?: [] as $p) {
        if (trim($p) !== '') {
            $html .= '<p style="margin:0 0 14px;font-size:' . $size . ';line-height:1.6;color:' . $color . ';">' . nl2br(sdCommsE(trim($p)), false) . '</p>';
        }
    }
    return $html;
}

/** One padded section of the white card. */
function sdCommsSection(string $inner, string $pad = '0 32px 8px'): string
{
    return '<tr><td style="background:#ffffff;padding:' . $pad . ';border-left:1px solid #e2e8f0;border-right:1px solid #e2e8f0;' . SD_COMMS_FONT . '">' . $inner . '</td></tr>';
}

/** Small heading + heading. $tone: 'orange' | 'red'. */
function sdCommsHeadingHtml(string $eyebrow, string $heading, string $tone = 'orange'): string
{
    $c = $tone === 'red' ? '#b91c1c' : '#c2410c';
    return ($eyebrow !== '' ? '<p style="margin:0 0 10px;font-size:12px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:' . $c . ';">' . sdCommsE($eyebrow) . '</p>' : '')
        . '<h1 style="margin:0 0 18px;' . SD_COMMS_SERIF . 'font-size:28px;line-height:1.2;font-weight:700;color:#0a1628;">' . sdCommsE($heading) . '</h1>';
}

/** The orange button, with an optional line under it. */
function sdCommsButtonHtml(string $label, string $url, string $noteHtml = ''): string
{
    $u = sdCommsE($url);
    return '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:12px 0 12px;"><tr><td style="border-radius:10px;background:#f26b1d;">'
        . '<a href="' . $u . '" style="display:inline-block;padding:15px 30px;' . SD_COMMS_FONT . 'font-size:16px;font-weight:700;color:#0a1628;text-decoration:none;border-radius:10px;">' . sdCommsE($label) . ' &rarr;</a>'
        . '</td></tr></table>'
        . ($noteHtml !== '' ? '<p style="margin:0;font-size:13px;line-height:1.6;color:#64748b;">' . $noteHtml . '</p>' : '');
}

/** The closing line and signature: the last section of the card. */
function sdCommsSignatureSection(string $closing): string
{
    $sig   = sdCommsTemplate('signature');
    $name  = sdCommsE($sig['name']);
    $title = sdCommsE($sig['title']);
    $init  = sdCommsE(mb_strtoupper(mb_substr($sig['name'], 0, 1)));
    $site  = sdCommsE(SITE_URL);
    $host  = sdCommsE((string) (parse_url(SITE_URL, PHP_URL_HOST) ?: 'salesdesk.co.za'));
    $reply = sdCommsE(SD_COMMS_REPLY_TO);
    return '<tr><td style="background:#ffffff;padding:0 32px 32px;border:1px solid #e2e8f0;border-top:none;border-radius:0 0 14px 14px;' . SD_COMMS_FONT . '">'
        . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-top:1px solid #e2e8f0;"><tr><td style="padding-top:22px;">'
        . ($closing !== '' ? '<p style="margin:0 0 16px;font-size:16px;line-height:1.6;color:#334155;">' . nl2br(sdCommsE($closing), false) . '</p>' : '')
        . '<table role="presentation" cellpadding="0" cellspacing="0"><tr>'
        . '<td valign="middle" style="padding-right:14px;"><div style="width:46px;height:46px;line-height:46px;border-radius:23px;background:#0f4c9e;color:#ffffff;' . SD_COMMS_SERIF . 'font-size:20px;font-weight:700;text-align:center;">' . $init . '</div></td>'
        . '<td valign="middle"><p style="margin:0;font-size:16px;font-weight:700;color:#0a1628;">' . $name . '</p>'
        . ($title !== '' ? '<p style="margin:0;font-size:14px;color:#475569;">' . $title . '</p>' : '')
        . '<p style="margin:2px 0 0;font-size:13px;"><a href="' . $site . '" style="color:#0f4c9e;text-decoration:none;">' . $host . '</a> <span style="color:#94a3b8;">&middot;</span> '
        . '<a href="mailto:' . $reply . '" style="color:#0f4c9e;text-decoration:none;">' . $reply . '</a></p></td>'
        . '</tr></table></td></tr></table></td></tr>';
}

/** The signature as plain text. */
function sdCommsSignatureText(): string
{
    $sig = sdCommsTemplate('signature');
    return $sig['name'] . ($sig['title'] !== '' ? "\n" . $sig['title'] : '') . "\n" . SITE_URL . ' | ' . SD_COMMS_REPLY_TO;
}

/**
 * A whole Communications email: the blue header, $sectionsHtml (rows from sdCommsSection() etc., ending with
 * sdCommsSignatureSection()), and the small print under the card ($footerHtml, trusted).
 */
function sdCommsEmailShell(string $subject, string $preheader, string $sectionsHtml, string $footerHtml): string
{
    $site = sdCommsE(SITE_URL);
    $year = date('Y');
    $s    = sdCommsE($subject);
    $pre  = sdCommsE($preheader);
    $font = SD_COMMS_FONT;
    $serif = SD_COMMS_SERIF;
    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="color-scheme" content="light">
  <title>{$s}</title>
</head>
<body style="margin:0;padding:0;background:#f3f4f8;">
  <div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#f3f4f8;">{$pre}</div>
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f8;padding:32px 12px;">
    <tr><td align="center">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:580px;">
        <tr>
          <td style="background:#0f4c9e;border-radius:14px 14px 0 0;padding:22px 32px;">
            <a href="{$site}" style="text-decoration:none;{$serif}font-size:23px;font-weight:800;color:#ffffff;">Sales<span style="color:#93c5fd;">Desk</span></a>
          </td>
        </tr>
        <tr><td style="background:#ffffff;height:34px;border-left:1px solid #e2e8f0;border-right:1px solid #e2e8f0;"></td></tr>
        {$sectionsHtml}
        <tr>
          <td style="padding:20px 24px 0;text-align:center;{$font}">
            {$footerHtml}
            <p style="margin:0;font-size:12px;line-height:1.6;color:#94a3b8;">&copy; {$year} SalesDesk &middot; South Africa</p>
          </td>
        </tr>
      </table>
    </td></tr>
  </table>
</body>
</html>
HTML;
}

/** A line of small print under the card. */
function sdCommsFooterLine(string $html): string
{
    return '<p style="margin:0 0 8px;font-size:12px;line-height:1.6;color:#64748b;">' . $html . '</p>';
}

/**
 * Send one Communications email: from SD_COMMS_FROM_NAME, replies to SD_COMMS_REPLY_TO (or to $replyTo, [email, name],
 * e.g. a contact form's sender so the team can answer with Reply), one-click unsubscribe headers (RFC 8058) when
 * $unsubscribeUrl is given. Returns [ok, error].
 *
 * @return array{0:bool,1:string}
 */
function sdCommsMail(string $to, string $subject, string $html, string $text, ?string $unsubscribeUrl = null, ?array $replyTo = null): array
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return [false, 'Not a valid email address.'];
    }
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = SMTP_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = SMTP_USER;
        $mail->Password   = SMTP_PASS;
        $mail->SMTPSecure = (SMTP_SECURE === 'ssl') ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = SMTP_PORT;
        $mail->CharSet    = 'UTF-8';
        $mail->Timeout    = 20;
        $mail->setFrom(SMTP_FROM, SD_COMMS_FROM_NAME);
        if ($replyTo && filter_var((string) ($replyTo[0] ?? ''), FILTER_VALIDATE_EMAIL)) {
            $mail->addReplyTo((string) $replyTo[0], (string) ($replyTo[1] ?? ''));
        } else {
            $mail->addReplyTo(SD_COMMS_REPLY_TO, SD_COMMS_FROM_NAME);
        }
        $mail->addAddress($to);
        if ($unsubscribeUrl) {
            $mail->addCustomHeader('List-Unsubscribe', '<' . $unsubscribeUrl . '>');
            $mail->addCustomHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        }
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = $html;
        $mail->AltBody = $text;
        $mail->send();
        return [true, ''];
    } catch (MailerException $ex) {
        error_log('[SalesDesk comms] ' . $mail->ErrorInfo);
        return [false, mb_substr($mail->ErrorInfo ?: $ex->getMessage(), 0, 250)];
    } catch (Throwable $ex) {
        error_log('[SalesDesk comms] ' . $ex->getMessage());
        return [false, 'The email could not be sent.'];
    }
}

/** The signed-in admin's email address and first name. */
function sdCommsMe(int $userId): ?array
{
    $st = Database::getInstance()->prepare("SELECT u.email, p.first_name FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ? LIMIT 1");
    $st->execute([$userId]);
    return $st->fetch() ?: null;
}


// ============================================================
// ADDRESSES AND THE DAILY LIMIT
// ============================================================

function sdCommsNormaliseEmail(string $email): string
{
    return mb_strtolower(trim($email));
}

function sdCommsEmailHash(string $email): string
{
    return hash('sha256', sdCommsNormaliseEmail($email));
}

/** Has this person asked not to be contacted? */
function sdCommsSuppressed(string $email): bool
{
    $st = Database::getInstance()->prepare("SELECT 1 FROM comms_suppressions WHERE email_hash = ? LIMIT 1");
    $st->execute([sdCommsEmailHash($email)]);
    return (bool) $st->fetchColumn();
}

/** Invites sent today (all admins). The day is the database's day. */
function sdCommsSentToday(): int
{
    if (!sdCommsReady()) {
        return 0;
    }
    return (int) Database::getInstance()->query(
        "SELECT COUNT(*) FROM comms_invites WHERE status = 'sent' AND sent_at >= CURDATE() AND sent_at < CURDATE() + INTERVAL 1 DAY"
    )->fetchColumn();
}

function sdCommsRemainingToday(): int
{
    return max(0, SD_COMMS_INVITES_PER_DAY - sdCommsSentToday());
}

/** The first word of a name, for the greeting. */
function sdCommsFirstName(string $name): string
{
    $first = strtok(trim($name), " \t");
    return ($first === false || $first === '') ? 'there' : $first;
}


// ============================================================
// THE INVITE EMAIL
// ============================================================

/**
 * The invite email for one person, in the wording a superadmin set (or the built-in wording). $links: 'join',
 * 'optout'. $tpl: wording to use instead of the saved one (the editor's preview). Returns [subject, html, text].
 * The small print (one-off, where we got the address, opting out) isn't editable: POPIA needs it.
 *
 * @return array{0:string,1:string,2:string}
 */
function sdCommsInviteEmail(string $name, string $source, array $links, ?array $tpl = null): array
{
    $t     = $tpl ?? sdCommsTemplate('broker_invite');
    $first = sdCommsFirstName($name);
    $fill  = static fn(string $k): string => sdCommsFill((string) ($t[$k] ?? ''), $first);
    $subject = $fill('subject');

    // Steps
    $stepsHtml = '';
    $stepsText = '';
    $n = 0;
    foreach ([1, 2, 3] as $i) {
        $title = trim($fill('step' . $i . '_title'));
        if ($title === '') {
            continue;
        }
        $n++;
        $text = trim($fill('step' . $i . '_text'));
        $stepsHtml .= '<tr><td width="44" valign="top" style="padding:0 0 18px;"><div style="width:32px;height:32px;line-height:32px;border-radius:16px;background:#e8f0fb;color:#0f4c9e;' . SD_COMMS_FONT . 'font-size:15px;font-weight:700;text-align:center;">' . $n . '</div></td>'
            . '<td valign="top" style="padding:0 0 18px;' . SD_COMMS_FONT . '"><p style="margin:0 0 2px;font-size:16px;font-weight:700;color:#0a1628;">' . sdCommsE($title) . '</p>'
            . ($text !== '' ? '<p style="margin:0;font-size:15px;line-height:1.55;color:#475569;">' . sdCommsE($text) . '</p>' : '') . '</td></tr>';
        $stepsText .= $n . '. ' . $title . ($text !== '' ? ': ' . $text : '') . "\n";
    }
    // Ticked points
    $benefits = array_values(array_filter(array_map('trim', explode("\n", $fill('benefits'))), static fn($l) => $l !== ''));
    $benHtml  = $benefits
        ? '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f8faff;border:1px solid #dbe6f6;border-radius:10px;margin:0 0 16px;"><tr><td style="padding:14px 18px;font-size:15px;line-height:1.8;color:#0f4c9e;font-weight:600;">'
          . implode('<br>', array_map(static fn($b) => '&#10003;&nbsp; ' . sdCommsE($b), $benefits)) . '</td></tr></table>'
        : '';

    $join  = sdCommsE($links['join']);
    $note  = trim($fill('button_note'));
    $noteHtml = ($note !== '' ? sdCommsE($note) . ' ' : '') . 'Or copy this link: <a href="' . $join . '" style="color:#0f4c9e;word-break:break-all;">' . $join . '</a>';

    $sections = sdCommsSection(sdCommsHeadingHtml(trim($fill('eyebrow')), $fill('heading')) . sdCommsParasHtml($fill('message')), '0 32px 12px')
        . ($stepsHtml !== '' ? sdCommsSection('<table role="presentation" width="100%" cellpadding="0" cellspacing="0">' . $stepsHtml . '</table>', '0 32px 6px') : '')
        . sdCommsSection($benHtml . sdCommsButtonHtml($fill('button'), $links['join'], $noteHtml), '0 32px 30px')
        . sdCommsSignatureSection(trim($fill('closing')));

    $footer = sdCommsFooterLine('This is a one-off invitation: we won’t email you again unless you join.<br>Where we got your address: ' . sdCommsE($source) . '.')
        . sdCommsFooterLine('<a href="' . sdCommsE($links['optout']) . '" style="color:#475569;text-decoration:underline;">Don’t contact me again</a>');

    $html = sdCommsEmailShell($subject, 'Your own online car showroom, stocked by dealerships. Free to join.', $sections, $footer);

    $text = trim($fill('message')) . "\n\n"
        . ($stepsText !== '' ? $stepsText . "\n" : '')
        . ($benefits ? implode('. ', $benefits) . ".\n\n" : '')
        . $fill('button') . ': ' . $links['join'] . "\n\n"
        . (trim($fill('closing')) !== '' ? trim($fill('closing')) . "\n\n" : '')
        . sdCommsSignatureText() . "\n\n"
        . "--\nThis is a one-off invitation: we won't email you again unless you join.\nWhere we got your address: {$source}.\n"
        . "Don't contact me again: {$links['optout']}\n";

    return [$subject, $html, $text];
}

/** The links in one invite. */
function sdCommsInviteLinks(string $token): array
{
    $t = rawurlencode($token);
    return [
        'join'        => SITE_URL . '/auth/invite?t=' . $t,
        'optout'      => SITE_URL . '/auth/invite-optout?t=' . $t,
        'unsubscribe' => SITE_URL . '/api/email/invite-unsubscribe.php?t=' . $t,
    ];
}

/** Example invite, for the preview and the test email (links go to the Brokers page). */
function sdCommsSampleInvite(string $name = 'Thandi Mokoena', string $source = 'referred by Lerato Dube, a SalesDesk broker', ?array $tpl = null): array
{
    return sdCommsInviteEmail($name, $source, ['join' => SITE_URL . '/brokers', 'optout' => SITE_URL . '/brokers'], $tpl);
}

/** Send the example invite to the admin's own address. Doesn't count towards the day's invites. */
function sdCommsSendTest(int $actorId): array
{
    $me = sdCommsMe($actorId);
    if (!$me) {
        return [false, 'Your account was not found.'];
    }
    [$subject, $html, $text] = sdCommsSampleInvite(trim((string) ($me['first_name'] ?? '')) ?: 'Thandi');
    [$ok, $err] = sdCommsMail((string) $me['email'], '[Test] ' . $subject, $html, $text);
    return $ok ? [true, 'A test invite is on its way to ' . $me['email'] . '. It doesn’t count towards today’s ' . SD_COMMS_INVITES_PER_DAY . '.']
               : [false, 'The test email could not be sent: ' . $err];
}


// ============================================================
// SENDING INVITES
// ============================================================

/**
 * Clean the rows typed into the form. Each row: name, email, source. Blank rows are dropped.
 *
 * @return array{rows: list<array{name:string,email:string,source:string}>, problems: list<string>}
 */
function sdCommsParseRows(array $names, array $emails, array $sources): array
{
    $rows = [];
    $problems = [];
    $n = max(count($names), count($emails), count($sources));
    for ($i = 0; $i < $n; $i++) {
        $name   = trim(preg_replace('/\s+/u', ' ', (string) ($names[$i] ?? '')) ?? '');
        $email  = sdCommsNormaliseEmail((string) ($emails[$i] ?? ''));
        $source = trim(preg_replace('/\s+/u', ' ', (string) ($sources[$i] ?? '')) ?? '');
        if ($name === '' && $email === '' && $source === '') {
            continue;
        }
        $label = $email !== '' ? $email : ($name !== '' ? $name : 'Row ' . ($i + 1));
        if ($name === '' || $email === '' || $source === '') {
            $problems[] = $label . ': fill in the name, email and where the address came from.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
            $problems[] = $label . ': that isn’t a valid email address.';
        } elseif (mb_strlen($name) > 120 || mb_strlen($source) > 200) {
            $problems[] = $label . ': the name (120 characters) or where it came from (200) is too long.';
        } elseif (preg_match('/[<>]|https?:/i', $name . ' ' . $source)) {
            $problems[] = $label . ': the name and where it came from can’t contain links or < >.';
        } else {
            $rows[] = ['name' => $name, 'email' => $email, 'source' => $source];
        }
    }
    return ['rows' => $rows, 'problems' => $problems];
}

/**
 * Why this address can't be invited, or '' if it can. A failed invite whose details were already cleared (7 days)
 * never reached them, so it's removed and the address can be invited afresh.
 */
function sdCommsInviteBlocker(string $email): string
{
    $pdo = Database::getInstance();
    if (sdCommsSuppressed($email)) {
        return 'asked not to be contacted';
    }
    $cleared = sdComms2Ready() ? 'details_removed_at' : 'NULL';
    $st = $pdo->prepare("SELECT id, status, {$cleared} AS cleared FROM comms_invites WHERE email_hash = ? LIMIT 1");
    $st->execute([sdCommsEmailHash($email)]);
    $inv = $st->fetch();
    if ($inv && $inv['status'] === 'sent') {
        return 'already invited (each address is invited once)';
    }
    if ($inv && $inv['status'] === 'failed') {
        if ($inv['cleared'] === null) {
            return 'an earlier invite failed: use Try again in the list below';
        }
        $pdo->prepare("DELETE FROM comms_invites WHERE id = ? AND status = 'failed'")->execute([(int) $inv['id']]);
    }
    $st = $pdo->prepare("SELECT 1 FROM users WHERE email = ? AND status <> 'pending' LIMIT 1");
    $st->execute([$email]);
    if ($st->fetchColumn()) {
        return 'already has a SalesDesk account';
    }
    return '';
}

/** Send one invite (new row, or a retry of a failed one). @return array{0:bool,1:string} */
function sdCommsDeliverInvite(array $row, int $actorId, ?int $retryId = null): array
{
    $pdo   = Database::getInstance();
    $token = bin2hex(random_bytes(24));
    $links = sdCommsInviteLinks($token);
    [$subject, $html, $text] = sdCommsInviteEmail($row['name'], $row['source'], $links);
    [$ok, $err] = sdCommsMail($row['email'], $subject, $html, $text, $links['unsubscribe']);

    $tokenHash = $ok ? hash('sha256', $token) : null;
    if ($retryId) {
        $pdo->prepare("UPDATE comms_invites SET status = ?, error = ?, token_hash = ?, sent_by = ?, sent_at = IF(? = 'sent', NOW(), NULL) WHERE id = ? AND status = 'failed'")
            ->execute([$ok ? 'sent' : 'failed', $ok ? null : $err, $tokenHash, $actorId, $ok ? 'sent' : 'failed', $retryId]);
        $id = $retryId;
    } else {
        $pdo->prepare("INSERT INTO comms_invites (email, email_hash, name, source, token_hash, status, error, sent_by, sent_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, " . ($ok ? 'NOW()' : 'NULL') . ")")
            ->execute([$row['email'], sdCommsEmailHash($row['email']), $row['name'], $row['source'], $tokenHash,
                       $ok ? 'sent' : 'failed', $ok ? null : $err, $actorId]);
        $id = (int) $pdo->lastInsertId();
    }
    // The audit keeps the invite's number, not the person's details: those are only kept 7 days.
    writeAuditLog($ok ? 'comms.invite_sent' : 'comms.invite_failed', 'comms_invite', $id, null, $ok ? null : ['error' => $err], $actorId);
    return [$ok, $ok ? 'sent' : 'not sent: ' . $err];
}

/**
 * Invite the rows (already cleaned by sdCommsParseRows). Rows past today's limit aren't sent.
 *
 * @return array{sent:int, results: list<array{email:string, ok:bool, note:string}>}
 */
function sdCommsSendInvites(array $rows, int $actorId): array
{
    $out = ['sent' => 0, 'results' => []];
    if (!sdCommsReady() || !sdCommsCanUse($actorId)) {
        return $out;
    }
    $pdo  = Database::getInstance();
    $seen = [];
    foreach ($rows as $row) {
        $email = $row['email'];
        if (isset($seen[$email])) {
            $out['results'][] = ['email' => $email, 'ok' => false, 'note' => 'listed twice, sent once'];
            continue;
        }
        $seen[$email] = true;

        // One at a time under a lock, so two admins sending at once can't go past the day's limit or invite one
        // address twice.
        $lock = (int) $pdo->query("SELECT GET_LOCK('sd_comms_invites', 30)")->fetchColumn();
        try {
            if (!$lock) {
                $out['results'][] = ['email' => $email, 'ok' => false, 'note' => 'not sent: busy, try again in a minute'];
                continue;
            }
            if (sdCommsRemainingToday() <= 0) {
                $out['results'][] = ['email' => $email, 'ok' => false, 'note' => 'not sent: today’s ' . SD_COMMS_INVITES_PER_DAY . ' invites are used up, add it again tomorrow'];
                continue;
            }
            $blocker = sdCommsInviteBlocker($email);
            if ($blocker !== '') {
                $out['results'][] = ['email' => $email, 'ok' => false, 'note' => 'skipped: ' . $blocker];
                continue;
            }
            [$ok, $note] = sdCommsDeliverInvite($row, $actorId);
            $out['sent'] += $ok ? 1 : 0;
            $out['results'][] = ['email' => $email, 'ok' => $ok, 'note' => $note];
        } finally {
            if ($lock) {
                $pdo->query("SELECT RELEASE_LOCK('sd_comms_invites')");
            }
        }
    }
    return $out;
}

/** Try a failed invite again. @return array{0:bool,1:string} */
function sdCommsRetryInvite(int $inviteId, int $actorId): array
{
    if (!sdCommsReady() || !sdCommsCanUse($actorId)) {
        return [false, 'Communications isn’t available.'];
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT * FROM comms_invites WHERE id = ? LIMIT 1");
    $st->execute([$inviteId]);
    $inv = $st->fetch();
    if (!$inv || $inv['status'] !== 'failed') {
        return [false, 'That invite isn’t waiting to be sent again.'];
    }
    if ($inv['email'] === null) {
        return [false, 'That invite’s details were cleared after ' . SD_COMMS_INVITE_KEEP_DAYS . ' days. Add the person again.'];
    }
    $lock = (int) $pdo->query("SELECT GET_LOCK('sd_comms_invites', 30)")->fetchColumn();
    if (!$lock) {
        return [false, 'Busy sending other invites. Try again in a minute.'];
    }
    try {
        if (sdCommsRemainingToday() <= 0) {
            return [false, 'Today’s ' . SD_COMMS_INVITES_PER_DAY . ' invites are used up. Try again tomorrow.'];
        }
        if (sdCommsSuppressed((string) $inv['email'])) {
            return [false, $inv['email'] . ' asked not to be contacted.'];
        }
        [$ok, $note] = sdCommsDeliverInvite(['name' => $inv['name'], 'email' => $inv['email'], 'source' => $inv['source']], $actorId, (int) $inv['id']);
        return [$ok, $inv['email'] . ': ' . $note . '.'];
    } finally {
        $pdo->query("SELECT RELEASE_LOCK('sd_comms_invites')");
    }
}


// ============================================================
// THE PERSON WHO GOT THE INVITE
// ============================================================

/** The sent invite a link's token belongs to, or null. (Its email is null once the details are cleared.) */
function sdCommsInviteByToken(string $token): ?array
{
    if (!sdCommsReady() || !preg_match('/^[a-f0-9]{48}$/', $token)) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT * FROM comms_invites WHERE token_hash = ? AND status = 'sent' LIMIT 1");
    $st->execute([hash('sha256', $token)]);
    return $st->fetch() ?: null;
}

/** They followed the link: note the first time. */
function sdCommsMarkOpened(array $invite): void
{
    if ($invite['opened_at'] === null) {
        Database::getInstance()->prepare("UPDATE comms_invites SET opened_at = NOW() WHERE id = ? AND opened_at IS NULL")
            ->execute([(int) $invite['id']]);
        writeAuditLog('comms.invite_opened', 'comms_invite', (int) $invite['id'], null, null, null);
    }
}

/** Someone finished signing up: if they were invited, record it (auth/authentication.php, finaliseOnboarding()). */
function sdCommsMarkJoined(string $email, int $userId): void
{
    if ($email === '' || $userId <= 0 || !sdComms2Ready()) {
        return;
    }
    Database::getInstance()->prepare("UPDATE comms_invites SET joined_user_id = ? WHERE email_hash = ? AND joined_user_id IS NULL")
        ->execute([$userId, sdCommsEmailHash($email)]);
}

/** Put an address hash on the do-not-contact list. */
function sdCommsSuppressHash(string $hash, string $reason = 'unsubscribed'): void
{
    Database::getInstance()->prepare("INSERT IGNORE INTO comms_suppressions (email_hash, reason) VALUES (?, ?)")
        ->execute([$hash, $reason === 'manual' ? 'manual' : 'unsubscribed']);
}

/** "Don't contact me again", from the email's link or the mail app's button. Works after the details are cleared. */
function sdCommsOptOut(string $token, string $via): array
{
    $inv = sdCommsInviteByToken($token);
    if (!$inv) {
        return [false, 'This link doesn’t work any more.'];
    }
    sdCommsSuppressHash((string) $inv['email_hash']);
    if ($inv['unsubscribed_at'] === null) {
        Database::getInstance()->prepare("UPDATE comms_invites SET unsubscribed_at = NOW() WHERE id = ?")->execute([(int) $inv['id']]);
        writeAuditLog('comms.invite_optout', 'comms_invite', (int) $inv['id'], null, ['via' => $via], null);
    }
    return [true, 'Done. We won’t contact ' . ($inv['email'] ?? 'you') . ' again.'];
}

/** An admin adds an address someone asked us not to contact (by phone, say). @return array{0:bool,1:string} */
function sdCommsSuppressManual(string $email, int $actorId): array
{
    if (!sdCommsReady() || !sdCommsCanUse($actorId)) {
        return [false, 'Communications isn’t available.'];
    }
    $email = sdCommsNormaliseEmail($email);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return [false, 'That isn’t a valid email address.'];
    }
    if (sdCommsSuppressed($email)) {
        return [true, $email . ' is already on the do-not-contact list.'];
    }
    sdCommsSuppressHash(sdCommsEmailHash($email), 'manual');
    Database::getInstance()->prepare("UPDATE comms_invites SET unsubscribed_at = COALESCE(unsubscribed_at, NOW()) WHERE email_hash = ?")
        ->execute([sdCommsEmailHash($email)]);
    // The audit keeps the hash, not the address: the list itself holds no personal information.
    writeAuditLog('comms.suppressed', 'comms_suppression', 0, null, ['email_hash' => sdCommsEmailHash($email)], $actorId);
    return [true, $email . ' won’t be invited, now or later.'];
}


// ============================================================
// THE 7-DAY CLEAN-UP (hourly job, and whenever the Communications page opens)
// ============================================================

/** Record who joined, then clear the name, address, source and error of invites older than 7 days. */
function sdCommsCleanupInvites(): array
{
    if (!sdComms2Ready()) {
        return ['Invite clean-up: waiting for database update 0065.'];
    }
    $pdo = Database::getInstance();
    $pdo->exec("UPDATE comms_invites i JOIN users u ON u.email = i.email AND u.status = 'active'
                SET i.joined_user_id = u.id WHERE i.joined_user_id IS NULL AND i.email IS NOT NULL");
    $n = $pdo->exec("UPDATE comms_invites SET email = NULL, name = NULL, source = NULL, error = NULL, details_removed_at = NOW()
                     WHERE details_removed_at IS NULL AND created_at < NOW() - INTERVAL " . SD_COMMS_INVITE_KEEP_DAYS . " DAY");
    return ['Invite clean-up: cleared the details of ' . (int) $n . ' invite' . ((int) $n === 1 ? '' : 's') . ' older than ' . SD_COMMS_INVITE_KEEP_DAYS . ' days.'];
}


// ============================================================
// THE LIST
// ============================================================

/** SQL for "who joined" from an invite row i (an account recorded at sign-up, or one with the address). */
function sdCommsJoinedSql(): string
{
    return sdComms2Ready()
        ? "LEFT JOIN users u ON (u.id = i.joined_user_id) OR (i.joined_user_id IS NULL AND i.email IS NOT NULL AND u.email = i.email AND u.status = 'active')"
        : "LEFT JOIN users u ON u.email = i.email AND u.status = 'active'";
}

/** Counts for the page. */
function sdCommsInviteStats(): array
{
    $z = ['sent' => 0, 'opened' => 0, 'joined' => 0, 'optout' => 0, 'failed' => 0];
    if (!sdCommsReady()) {
        return $z;
    }
    $r = Database::getInstance()->query("
        SELECT SUM(i.status = 'sent') AS sent,
               SUM(i.status = 'sent' AND i.opened_at IS NOT NULL) AS opened,
               SUM(i.status = 'sent' AND u.id IS NOT NULL) AS joined,
               SUM(i.unsubscribed_at IS NOT NULL) AS optout,
               SUM(i.status = 'failed') AS failed
        FROM comms_invites i " . sdCommsJoinedSql())->fetch();
    foreach ($z as $k => $_) {
        $z[$k] = (int) ($r[$k] ?? 0);
    }
    return $z;
}

/** One page of invites, newest first, with who sent them and whether they've joined. */
function sdCommsInviteList(string $view, string $q, int $page, int $perPage = 30): array
{
    if (!sdCommsReady()) {
        return ['rows' => [], 'total' => 0];
    }
    $where  = ['1=1'];
    $params = [];
    $where[] = match ($view) {
        'joined' => "i.status = 'sent' AND u.id IS NOT NULL",
        'opened' => "i.status = 'sent' AND i.opened_at IS NOT NULL AND u.id IS NULL",
        'optout' => 'i.unsubscribed_at IS NOT NULL',
        'failed' => "i.status = 'failed'",
        default  => '1=1',
    };
    if ($q !== '') {
        $where[]  = '(i.email LIKE ? OR i.name LIKE ? OR i.source LIKE ?)';
        $like     = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $params   = array_merge($params, [$like, $like, $like]);
    }
    $sqlWhere = implode(' AND ', $where);
    $joined   = sdCommsJoinedSql();
    $cleared  = sdComms2Ready() ? 'i.details_removed_at' : 'NULL';
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT COUNT(*) FROM comms_invites i {$joined} WHERE {$sqlWhere}");
    $st->execute($params);
    $total = (int) $st->fetchColumn();

    $offset = max(0, ($page - 1) * $perPage);
    $st = $pdo->prepare("
        SELECT i.id, i.email, i.name, i.source, i.status, i.error, i.sent_at, i.opened_at, i.unsubscribed_at, i.created_at,
               {$cleared} AS details_removed_at, u.id AS joined_user_id, u.created_at AS joined_at,
               TRIM(CONCAT(COALESCE(sp.first_name, ''), ' ', COALESCE(sp.last_name, ''))) AS sender_name, su.email AS sender_email
        FROM comms_invites i
        {$joined}
        LEFT JOIN users su    ON su.id = i.sent_by
        LEFT JOIN profiles sp ON sp.user_id = i.sent_by
        WHERE {$sqlWhere}
        ORDER BY i.id DESC
        LIMIT {$perPage} OFFSET {$offset}
    ");
    $st->execute($params);
    return ['rows' => $st->fetchAll(), 'total' => $total];
}
