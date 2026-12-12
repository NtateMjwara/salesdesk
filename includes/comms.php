<?php
/**
 * SalesDesk — Communications, part 1: inviting prospective brokers (0064, docs/decisions/communications.md).
 *
 * Decided by Sfiso, 12 Dec 2026:
 *   - Superadmins, plus admins a superadmin allows (users.comms_access), use Admin → Communications.
 *   - An invite is a name, an email address and where the address came from. At most SD_COMMS_INVITES_PER_DAY (10)
 *     are sent a day across all admins; the count starts again the next day.
 *   - The email comes from "SalesDesk Team", is signed by Sfiso, Founder, and replies go to support@.
 *
 * POPIA (s69 and s18): someone who isn't a customer may be approached once, to ask whether they'd like to hear from
 * us. So each address is invited once, ever (comms_invites.email_hash is unique), there are no reminders, the email
 * says where we got the address, and anyone who opts out goes on comms_suppressions (a hash only) and is never
 * invited again, whoever types them in later. Addresses that already have an active account are skipped.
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

// Sender and signature. Override in includes/config.php on the server if they change.
defined('SD_COMMS_FROM_NAME')       || define('SD_COMMS_FROM_NAME', 'SalesDesk Team');
defined('SD_COMMS_REPLY_TO')        || define('SD_COMMS_REPLY_TO', 'support@salesdesk.co.za');
defined('SD_COMMS_SIGNATURE_NAME')  || define('SD_COMMS_SIGNATURE_NAME', 'Sfiso');
defined('SD_COMMS_SIGNATURE_TITLE') || define('SD_COMMS_SIGNATURE_TITLE', 'Founder, SalesDesk');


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
 * The invite email for one person. $links: 'join', 'optout'. Returns [subject, html, text].
 * Emails keep inline styles (the page CSP doesn't apply to them); everything is escaped.
 *
 * @return array{0:string,1:string,2:string}
 */
function sdCommsInviteEmail(string $name, string $source, array $links): array
{
    $e      = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $first  = sdCommsFirstName($name);
    $join   = $e($links['join']);
    $optout = $e($links['optout']);
    $site   = $e(SITE_URL);
    $host   = $e((string) (parse_url(SITE_URL, PHP_URL_HOST) ?: 'salesdesk.co.za'));
    $reply  = $e(SD_COMMS_REPLY_TO);
    $sigN   = $e(SD_COMMS_SIGNATURE_NAME);
    $sigT   = $e(SD_COMMS_SIGNATURE_TITLE);
    $sigI   = $e(mb_strtoupper(mb_substr(SD_COMMS_SIGNATURE_NAME, 0, 1)));
    $year   = date('Y');
    $src    = $e($source);
    $f      = $e($first);

    $subject = $first === 'there'
        ? 'An invitation to run your own car showroom on SalesDesk'
        : $first . ', an invitation to run your own car showroom on SalesDesk';

    $font  = "font-family:'DM Sans',Helvetica,Arial,sans-serif;";
    $serif = "font-family:Georgia,'Times New Roman',serif;";
    $step  = static fn(string $n, string $title, string $text): string => <<<HTML
<tr>
  <td width="44" valign="top" style="padding:0 0 18px;">
    <div style="width:32px;height:32px;line-height:32px;border-radius:16px;background:#e8f0fb;color:#0f4c9e;{$font}font-size:15px;font-weight:700;text-align:center;">{$n}</div>
  </td>
  <td valign="top" style="padding:0 0 18px;{$font}">
    <p style="margin:0 0 2px;font-size:16px;font-weight:700;color:#0a1628;">{$title}</p>
    <p style="margin:0;font-size:15px;line-height:1.55;color:#475569;">{$text}</p>
  </td>
</tr>
HTML;
    $steps = $step('1', 'Pick your cars', 'Choose from cars listed by dealerships across South Africa and put them on your own online showroom, your desk.')
           . $step('2', 'Share your desk', 'Send it to your contacts and post it on social media. Buyers enquire straight from your desk.')
           . $step('3', 'Earn commission', 'The dealership handles the test drive, the paperwork and the sale. When they close the deal, you’re paid.');

    $html = <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="color-scheme" content="light">
  <title>{$e($subject)}</title>
</head>
<body style="margin:0;padding:0;background:#f3f4f8;">
  <div style="display:none;max-height:0;overflow:hidden;opacity:0;color:#f3f4f8;">Your own online car showroom, stocked by dealerships. Free to join.</div>
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f8;padding:32px 12px;">
    <tr><td align="center">
      <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:580px;">

        <tr>
          <td style="background:#0f4c9e;border-radius:14px 14px 0 0;padding:22px 32px;">
            <a href="{$site}" style="text-decoration:none;{$serif}font-size:23px;font-weight:800;color:#ffffff;">Sales<span style="color:#93c5fd;">Desk</span></a>
          </td>
        </tr>

        <tr>
          <td style="background:#ffffff;padding:34px 32px 8px;border-left:1px solid #e2e8f0;border-right:1px solid #e2e8f0;{$font}">
            <p style="margin:0 0 10px;font-size:12px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;color:#c2410c;">An invitation</p>
            <h1 style="margin:0 0 18px;{$serif}font-size:28px;line-height:1.2;font-weight:700;color:#0a1628;">Run your own car showroom, {$f}.</h1>
            <p style="margin:0 0 14px;font-size:16px;line-height:1.6;color:#334155;">Hi {$f},</p>
            <p style="margin:0 0 14px;font-size:16px;line-height:1.6;color:#334155;">I’m {$sigN}, the founder of SalesDesk. I’d like to invite you to join us as a broker.</p>
            <p style="margin:0 0 26px;font-size:16px;line-height:1.6;color:#334155;">SalesDesk gives you your own online car showroom, stocked with cars from dealerships. You find the buyers; the dealership does the selling. You don’t buy stock, and you don’t need a dealership of your own.</p>
          </td>
        </tr>

        <tr>
          <td style="background:#ffffff;padding:0 32px 6px;border-left:1px solid #e2e8f0;border-right:1px solid #e2e8f0;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0">{$steps}</table>
          </td>
        </tr>

        <tr>
          <td style="background:#ffffff;padding:0 32px 30px;border-left:1px solid #e2e8f0;border-right:1px solid #e2e8f0;{$font}">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f8faff;border:1px solid #dbe6f6;border-radius:10px;">
              <tr><td style="padding:14px 18px;font-size:15px;line-height:1.8;color:#0f4c9e;font-weight:600;">
                &#10003;&nbsp; Free to join<br>
                &#10003;&nbsp; No stock to buy<br>
                &#10003;&nbsp; Commission paid into your own bank account
              </td></tr>
            </table>
            <table role="presentation" cellpadding="0" cellspacing="0" style="margin:28px 0 12px;">
              <tr><td style="border-radius:10px;background:#f26b1d;">
                <a href="{$join}" style="display:inline-block;padding:15px 30px;{$font}font-size:16px;font-weight:700;color:#0a1628;text-decoration:none;border-radius:10px;">Create my free desk &rarr;</a>
              </td></tr>
            </table>
            <p style="margin:0;font-size:13px;line-height:1.6;color:#64748b;">It takes about five minutes. Or copy this link: <a href="{$join}" style="color:#0f4c9e;word-break:break-all;">{$join}</a></p>
          </td>
        </tr>

        <tr>
          <td style="background:#ffffff;padding:0 32px 32px;border-left:1px solid #e2e8f0;border-right:1px solid #e2e8f0;border-bottom:1px solid #e2e8f0;border-radius:0 0 14px 14px;{$font}">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-top:1px solid #e2e8f0;">
              <tr><td style="padding-top:22px;">
                <p style="margin:0 0 16px;font-size:16px;line-height:1.6;color:#334155;">If you have any questions, just reply to this email. I’d be glad to hear from you.</p>
                <table role="presentation" cellpadding="0" cellspacing="0"><tr>
                  <td valign="middle" style="padding-right:14px;">
                    <div style="width:46px;height:46px;line-height:46px;border-radius:23px;background:#0f4c9e;color:#ffffff;{$serif}font-size:20px;font-weight:700;text-align:center;">{$sigI}</div>
                  </td>
                  <td valign="middle">
                    <p style="margin:0;font-size:16px;font-weight:700;color:#0a1628;">{$sigN}</p>
                    <p style="margin:0;font-size:14px;color:#475569;">{$sigT}</p>
                    <p style="margin:2px 0 0;font-size:13px;"><a href="{$site}" style="color:#0f4c9e;text-decoration:none;">{$host}</a> <span style="color:#94a3b8;">&middot;</span> <a href="mailto:{$reply}" style="color:#0f4c9e;text-decoration:none;">{$reply}</a></p>
                  </td>
                </tr></table>
              </td></tr>
            </table>
          </td>
        </tr>

        <tr>
          <td style="padding:20px 24px 0;text-align:center;{$font}">
            <p style="margin:0 0 8px;font-size:12px;line-height:1.6;color:#64748b;">This is a one-off invitation: we won’t email you again unless you join.<br>Where we got your address: {$src}.</p>
            <p style="margin:0 0 8px;font-size:12px;line-height:1.6;color:#64748b;"><a href="{$optout}" style="color:#475569;text-decoration:underline;">Don’t contact me again</a></p>
            <p style="margin:0;font-size:12px;line-height:1.6;color:#94a3b8;">&copy; {$year} SalesDesk &middot; South Africa</p>
          </td>
        </tr>

      </table>
    </td></tr>
  </table>
</body>
</html>
HTML;

    $text = "Hi {$first},\n\n"
        . "I'm " . SD_COMMS_SIGNATURE_NAME . ", the founder of SalesDesk. I'd like to invite you to join us as a broker.\n\n"
        . "SalesDesk gives you your own online car showroom, stocked with cars from dealerships. You find the buyers; the dealership does the selling. You don't buy stock, and you don't need a dealership of your own.\n\n"
        . "1. Pick your cars: choose from cars listed by dealerships across South Africa and put them on your desk.\n"
        . "2. Share your desk: send it to your contacts and post it on social media. Buyers enquire straight from your desk.\n"
        . "3. Earn commission: the dealership handles the test drive, the paperwork and the sale. When they close the deal, you're paid.\n\n"
        . "Free to join. No stock to buy. Commission paid into your own bank account.\n\n"
        . "Create your free desk: {$links['join']}\n\n"
        . "If you have any questions, just reply to this email.\n\n"
        . SD_COMMS_SIGNATURE_NAME . "\n" . SD_COMMS_SIGNATURE_TITLE . "\n" . SITE_URL . " | " . SD_COMMS_REPLY_TO . "\n\n"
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

/**
 * Send one Communications email: from SD_COMMS_FROM_NAME, replies to SD_COMMS_REPLY_TO, one-click unsubscribe
 * headers (RFC 8058) when $unsubscribeUrl is given. Returns [ok, error].
 *
 * @return array{0:bool,1:string}
 */
function sdCommsMail(string $to, string $subject, string $html, string $text, ?string $unsubscribeUrl = null): array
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
        $mail->addReplyTo(SD_COMMS_REPLY_TO, SD_COMMS_FROM_NAME);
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

/** Example invite, for the preview and the test email (links go nowhere). */
function sdCommsSampleInvite(string $name = 'Thandi Mokoena', string $source = 'referred by Lerato Dube, a SalesDesk broker'): array
{
    return sdCommsInviteEmail($name, $source, ['join' => SITE_URL . '/brokers', 'optout' => SITE_URL . '/brokers']);
}

/** Send the example invite to the admin's own address. Doesn't count towards the day's invites. */
function sdCommsSendTest(int $actorId): array
{
    $st = Database::getInstance()->prepare("SELECT u.email, p.first_name FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ? LIMIT 1");
    $st->execute([$actorId]);
    $me = $st->fetch();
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
 * Why this address can't be invited, or '' if it can.
 */
function sdCommsInviteBlocker(string $email): string
{
    $pdo = Database::getInstance();
    if (sdCommsSuppressed($email)) {
        return 'asked not to be contacted';
    }
    $st = $pdo->prepare("SELECT status FROM comms_invites WHERE email_hash = ? LIMIT 1");
    $st->execute([sdCommsEmailHash($email)]);
    $status = $st->fetchColumn();
    if ($status === 'sent') {
        return 'already invited (each address is invited once)';
    }
    if ($status === 'failed') {
        return 'an earlier invite failed: use Try again in the list below';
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
    writeAuditLog($ok ? 'comms.invite_sent' : 'comms.invite_failed', 'comms_invite', $id, null,
        ['email' => $row['email'], 'source' => $row['source']] + ($ok ? [] : ['error' => $err]), $actorId);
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

/** The sent invite a link's token belongs to, or null. */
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

/** Put an address on the do-not-contact list (a hash only). */
function sdCommsSuppress(string $email, string $reason = 'unsubscribed'): void
{
    Database::getInstance()->prepare("INSERT IGNORE INTO comms_suppressions (email_hash, reason) VALUES (?, ?)")
        ->execute([sdCommsEmailHash($email), $reason === 'manual' ? 'manual' : 'unsubscribed']);
}

/** "Don't contact me again", from the email's link or the mail app's button. @return array{0:bool,1:string} */
function sdCommsOptOut(string $token, string $via): array
{
    $inv = sdCommsInviteByToken($token);
    if (!$inv) {
        return [false, 'This link doesn’t work any more.'];
    }
    sdCommsSuppress((string) $inv['email']);
    if ($inv['unsubscribed_at'] === null) {
        Database::getInstance()->prepare("UPDATE comms_invites SET unsubscribed_at = NOW() WHERE id = ?")->execute([(int) $inv['id']]);
        writeAuditLog('comms.invite_optout', 'comms_invite', (int) $inv['id'], null, ['via' => $via], null);
    }
    return [true, 'Done. We won’t contact ' . $inv['email'] . ' again.'];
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
    sdCommsSuppress($email, 'manual');
    Database::getInstance()->prepare("UPDATE comms_invites SET unsubscribed_at = COALESCE(unsubscribed_at, NOW()) WHERE email_hash = ?")
        ->execute([sdCommsEmailHash($email)]);
    // The audit keeps the hash, not the address: the list itself holds no personal information.
    writeAuditLog('comms.suppressed', 'comms_suppression', 0, null, ['email_hash' => sdCommsEmailHash($email)], $actorId);
    return [true, $email . ' won’t be invited, now or later.'];
}


// ============================================================
// THE LIST
// ============================================================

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
        FROM comms_invites i
        LEFT JOIN users u ON u.email = i.email AND u.status = 'active'
    ")->fetch();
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
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT COUNT(*) FROM comms_invites i LEFT JOIN users u ON u.email = i.email AND u.status = 'active' WHERE {$sqlWhere}");
    $st->execute($params);
    $total = (int) $st->fetchColumn();

    $offset = max(0, ($page - 1) * $perPage);
    $st = $pdo->prepare("
        SELECT i.id, i.email, i.name, i.source, i.status, i.error, i.sent_at, i.opened_at, i.unsubscribed_at, i.created_at,
               u.id AS joined_user_id, u.created_at AS joined_at,
               TRIM(CONCAT(COALESCE(sp.first_name, ''), ' ', COALESCE(sp.last_name, ''))) AS sender_name, su.email AS sender_email
        FROM comms_invites i
        LEFT JOIN users u     ON u.email = i.email AND u.status = 'active'
        LEFT JOIN users su    ON su.id = i.sent_by
        LEFT JOIN profiles sp ON sp.user_id = i.sent_by
        WHERE {$sqlWhere}
        ORDER BY i.id DESC
        LIMIT {$perPage} OFFSET {$offset}
    ");
    $st->execute($params);
    return ['rows' => $st->fetchAll(), 'total' => $total];
}
