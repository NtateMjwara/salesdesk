<?php
/**
 * SalesDesk — PHPMailer wrapper & all transactional email helpers.
 * T1 owns this file entirely — one file, no exceptions.
 *
 * CONTRACT: Function signatures below are frozen once shipped.
 * Adding a parameter, changing a return type, or renaming requires
 * a PR touching all callers simultaneously and T1 approval.
 *
 * Functions defined:
 *
 *   CORE
 *     sendEmail(to, subject, body, replyTo?)
 *     emailLayout(subject, content)
 *
 *   AUTH
 *     sendVerificationOTP(to, otp)
 *     sendPasswordResetOTP(to, otp)
 *     sendPasswordChangedNotice(to)
 *     sendWelcomeEmail(to, displayName, role)
 *
 *   SALES EXEC
 *     sendSalesExecJoinRequest(principalEmail, dealerName, execEmail)
 *     sendSalesExecApproved(execEmail, execName, dealerName)
 *     sendSalesExecRejected(execEmail, execName, dealerName, reason)
 *
 *   DEALER VERIFICATION  (D-11)
 *     sendDealerVerified(dealer)
 *     sendDealerVerificationRejected(dealer, reason)
 *
 *   LEAD / BUYER  (D-03)
 *     sendBuyerConfirmation(lead, channel)   — wrapper; v2 adds SMS/WA
 *
 *   LEAD NOTIFICATIONS — supply side  (D-03 follow-up)
 *     sendNewLeadEmail(to, recipientName, roleLabel, lead)
 *     sendDealClosedEmail(to, recipientName, roleLabel, context)
 *
 *   COMMISSIONS  (D-08)
 *     sendDealerCommissionInvoice(dealer, lead, commission)
 *
 *   BROKER STOCK EMAIL  (0031)
 *     sendBrokerStockUpdateEmail(to, firstName, digest, unsubToken)
 *
 *   PAYOUTS  (p2, p3)
 *     sendPayoutPaidEmail(commission, referenceNumber)
 *     sendPayoutFailedEmail(commission)
 */

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailerException;

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/../vendor/PHPMailer-master/src/Exception.php';
require_once __DIR__ . '/../vendor/PHPMailer-master/src/PHPMailer.php';
require_once __DIR__ . '/../vendor/PHPMailer-master/src/SMTP.php';


// ============================================================
// CORE SENDER
// ============================================================

/**
 * Send a single HTML email via PHPMailer / SMTP.
 *
 * @param string      $to
 * @param string      $subject
 * @param string      $body     Full HTML body (inner content, wrapped by emailLayout)
 * @param string|null $replyTo
 */
function sendEmail(string $to, string $subject, string $body, ?string $replyTo = null): bool
{
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host       = SMTP_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = SMTP_USER;
        $mail->Password   = SMTP_PASS;
        $mail->SMTPSecure = (SMTP_SECURE === 'ssl')
            ? PHPMailer::ENCRYPTION_SMIME
            : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = SMTP_PORT;
        $mail->CharSet    = 'UTF-8';

        $mail->setFrom(SMTP_FROM, SMTP_FROM_NAME);
        $mail->addAddress($to);
        if ($replyTo) {
            $mail->addReplyTo($replyTo);
        }

        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = emailLayout($subject, $body);
        $mail->AltBody = strip_tags($body);

        $mail->send();
        return true;
    } catch (MailerException $e) {
        error_log('[SalesDesk Mailer] ' . $mail->ErrorInfo);
        return false;
    }
}


// ============================================================
// EMAIL LAYOUT WRAPPER
// ============================================================

/** $footer: replaces the account wording in the footer (emails to buyers, who have no account). */
function emailLayout(string $subject, string $content, ?string $footer = null): string
{
    $siteName = APP_NAME;
    $siteUrl  = SITE_URL;
    $year     = date('Y');
    $footer   = $footer ?? 'You received this email because an action was taken on your SalesDesk account.<br>
              If you did not request this, you can safely ignore this message.';

    return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>{$subject}</title>
</head>
<body style="margin:0;padding:0;background:#f3f4f8;font-family:'DM Sans',Arial,sans-serif;">
  <table width="100%" cellpadding="0" cellspacing="0" style="background:#f3f4f8;padding:32px 16px;">
    <tr><td align="center">
      <table width="100%" cellpadding="0" cellspacing="0" style="max-width:540px;">

        <tr>
          <td style="background:#0f4c9e;border-radius:12px 12px 0 0;padding:22px 30px;">
            <a href="{$siteUrl}" style="text-decoration:none;">
              <span style="font-size:22px;font-weight:800;color:#ffffff;font-family:Georgia,serif;">
                Sales<span style="color:#93c5fd;">Desk</span>
              </span>
              <span style="font-size:10px;font-weight:700;color:rgba(255,255,255,.5);
                           margin-left:8px;letter-spacing:.08em;">ZA</span>
            </a>
          </td>
        </tr>

        <tr>
          <td style="background:#ffffff;padding:30px 30px 26px;border:1px solid #e2e8f0;border-top:none;">
            {$content}
          </td>
        </tr>

        <tr>
          <td style="background:#f8faff;border:1px solid #e2e8f0;border-top:none;
                     border-radius:0 0 12px 12px;padding:16px 30px;text-align:center;">
            <p style="font-size:11px;color:#94a3b8;margin:0;line-height:1.6;">
              &copy; {$year} {$siteName} (Pty) Ltd &middot; South Africa<br>
              {$footer}
            </p>
          </td>
        </tr>

      </table>
    </td></tr>
  </table>
</body>
</html>
HTML;
}


// ============================================================
// AUTH EMAIL HELPERS
// ============================================================

function sendVerificationOTP(string $to, string $otp): bool
{
    $expMin = (int)(OTP_EXPIRY_SECONDS / 60);
    $body   = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">
  Verify your email address
</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 24px;">
  Thanks for signing up to SalesDesk. Enter the code below to activate your account.
</p>
<div style="background:#eff4ff;border:1px solid #dbeafe;border-radius:12px;
            padding:24px;text-align:center;margin:0 0 24px;">
  <p style="font-size:11px;font-weight:700;letter-spacing:.1em;color:#64748b;
            text-transform:uppercase;margin:0 0 8px;">Verification code</p>
  <p style="font-size:40px;font-weight:800;letter-spacing:.25em;color:#0f4c9e;
            font-family:monospace;margin:0;">{$otp}</p>
  <p style="font-size:12px;color:#94a3b8;margin:8px 0 0;">Expires in {$expMin} minutes</p>
</div>
<p style="font-size:13px;color:#94a3b8;line-height:1.6;margin:0;">
  If you did not create a SalesDesk account, you can safely ignore this email.
</p>
HTML;
    return sendEmail($to, 'Your SalesDesk verification code: ' . $otp, $body);
}

function sendPasswordResetOTP(string $to, string $otp): bool
{
    $expMin = (int)(OTP_EXPIRY_SECONDS / 60);
    $body   = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">
  Reset your password
</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 24px;">
  We received a request to reset your SalesDesk password. Use the code below.
</p>
<div style="background:#eff4ff;border:1px solid #dbeafe;border-radius:12px;
            padding:24px;text-align:center;margin:0 0 24px;">
  <p style="font-size:11px;font-weight:700;letter-spacing:.1em;color:#64748b;
            text-transform:uppercase;margin:0 0 8px;">Reset code</p>
  <p style="font-size:40px;font-weight:800;letter-spacing:.25em;color:#0f4c9e;
            font-family:monospace;margin:0;">{$otp}</p>
  <p style="font-size:12px;color:#94a3b8;margin:8px 0 0;">Expires in {$expMin} minutes</p>
</div>
<p style="font-size:13px;color:#94a3b8;line-height:1.6;margin:0;">
  If you did not request a password reset, your account is safe — no changes were made.
</p>
HTML;
    return sendEmail($to, 'Your SalesDesk password reset code: ' . $otp, $body);
}

/**
 * Superadmin invited a new admin (0014). The account already exists
 * with a random password; the invitee sets their own via reset.
 */
function sendAdminInvite(string $to, string $firstName, string $inviterName): bool
{
    $resetUrl = SITE_URL . '/auth/reset_password.php';
    $name     = htmlspecialchars($firstName, ENT_QUOTES, 'UTF-8');
    $inviter  = htmlspecialchars($inviterName, ENT_QUOTES, 'UTF-8');
    $email    = htmlspecialchars($to, ENT_QUOTES, 'UTF-8');
    $body     = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">You're a SalesDesk admin</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">
  Hi {$name}, {$inviter} has given you an admin account on SalesDesk for <strong>{$email}</strong>.
  Set your password to sign in — choose <em>Forgot password</em> and use this email address.
</p>
<a href="{$resetUrl}" style="display:inline-block;background:#0f4c9e;color:#fff;
   font-size:14px;font-weight:600;padding:12px 24px;border-radius:8px;text-decoration:none;">Set my password</a>
<p style="font-size:13px;color:#94a3b8;line-height:1.6;margin:24px 0 0;">
  If you weren't expecting this, reply to this email and we'll remove the account.
</p>
HTML;
    return sendEmail($to, 'Your SalesDesk admin account', $body);
}

/** Step-up code for a sensitive admin action (0014). */
function sendStepUpCode(string $to, string $otp): bool
{
    $expMin = (int) (OTP_EXPIRY_SECONDS / 60);
    $body   = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">Confirm it's you</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 24px;">
  Someone signed in as you is about to make a sensitive change in the SalesDesk admin panel
  (admins, payouts or the database). Enter this code to continue.
</p>
<div style="background:#eff4ff;border:1px solid #dbeafe;border-radius:12px;
            padding:24px;text-align:center;margin:0 0 24px;">
  <p style="font-size:40px;font-weight:800;letter-spacing:.25em;color:#0f4c9e;
            font-family:monospace;margin:0;">{$otp}</p>
  <p style="font-size:12px;color:#94a3b8;margin:8px 0 0;">Expires in {$expMin} minutes</p>
</div>
<p style="font-size:13px;color:#94a3b8;line-height:1.6;margin:0;">
  If this wasn't you, change your password immediately and tell another superadmin.
</p>
HTML;
    return sendEmail($to, 'SalesDesk admin confirmation code: ' . $otp, $body);
}

/** 0018: an unplaced sales exec is invited to join a dealership. */
function sendExecInvitation(string $to, string $firstName, string $companyName, string $message, int $days): bool
{
    $e    = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $url  = SITE_URL . '/app/exec/invitations.php';
    $name = $firstName !== '' ? $firstName : 'there';
    $note = $message !== ''
        ? '<p style="font-size:14px;color:#475569;line-height:1.6;margin:0 0 20px;padding:12px 14px;background:#f8fafc;border-left:3px solid #0f4c9e;">“' . $e($message) . '”</p>'
        : '';
    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">You're invited to join {$e($companyName)}</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 16px;">
  Hi {$e($name)}, {$e($companyName)} would like you on their sales team on SalesDesk. Accept and you're verified
  straight away — you can start listing their cars and earning on leads.
</p>
{$note}
<a href="{$url}" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:14px;font-weight:600;
   padding:12px 24px;border-radius:8px;text-decoration:none;">View invitation</a>
<p style="font-size:13px;color:#94a3b8;line-height:1.6;margin:24px 0 0;">
  The invitation is open for {$days} days. Not interested? Just decline it — nothing changes on your account.
</p>
HTML;
    return sendEmail($to, 'Invitation to join ' . $companyName . ' on SalesDesk', $body);
}

/** Someone is the principal of a dealership from now on (includes/dealer_principal.php). $leaves: the dealership they no longer run. */
function sendDealerHandover(string $to, string $firstName, string $companyName, string $summary, bool $invited, string $leaves = ''): bool
{
    $e       = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $ctaUrl  = SITE_URL . ($invited ? '/auth/reset_password.php' : '/auth/login.php');
    $ctaText = $invited ? 'Set my password' : 'Sign in';
    $how     = $invited
        ? 'An account has been created for <strong>' . $e($to) . '</strong> — choose <em>Forgot password</em> to set your password.'
        : 'Sign in with <strong>' . $e($to) . '</strong> to take over.';
    $gone = $leaves !== '' ? ' You no longer run ' . $e($leaves) . '.' : '';
    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">You’re the principal of {$e($companyName)}</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 16px;">
  Hi {$e($firstName)}, SalesDesk has put you in charge of {$e($companyName)}: {$e($summary)}{$gone}
</p>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">
  SalesDesk staff can only view your dealership. If you'd like help, you can let them in for 7 or 30 days
  from <em>Settings → SalesDesk access</em>. {$how}
</p>
<a href="{$ctaUrl}" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:14px;font-weight:600;
   padding:12px 24px;border-radius:8px;text-decoration:none;">{$ctaText}</a>
HTML;
    return sendEmail($to, 'Your dealership on SalesDesk: ' . $companyName, $body);
}

/** Someone is no longer a dealership's principal (includes/dealer_principal.php). */
function sendDealerPrincipalRemovedEmail(string $to, string $firstName, string $companyName, string $reason = ''): bool
{
    $e   = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $why = $reason !== '' ? '<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 16px;">Reason: “' . $e($reason) . '”</p>' : '';
    $hi  = $firstName !== '' ? 'Hi ' . $e($firstName) . ', ' : '';
    $url = SITE_URL . '/app/messages';
    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">You no longer run {$e($companyName)} on SalesDesk</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 16px;">
  {$hi}SalesDesk changed who runs {$e($companyName)}, so you can’t open it any more. You keep your SalesDesk account.
</p>
{$why}
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">If this isn’t right, sign in and write to us.</p>
<a href="{$url}" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:14px;font-weight:600;
   padding:12px 24px;border-radius:8px;text-decoration:none;">Write to SalesDesk</a>
HTML;
    return sendEmail($to, 'You no longer run ' . $companyName . ' on SalesDesk', $body);
}

/** 0084: a dealership was deactivated, or is active again (includes/dealer_status.php). To its principal. */
function sendDealerStatusEmail(string $to, string $firstName, string $companyName, bool $active, string $reason = '', bool $online = false): bool
{
    $e    = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $hi   = $firstName !== '' ? 'Hi ' . $e($firstName) . ', ' : '';
    $head = $active ? $e($companyName) . ' is active again' : $e($companyName) . ' is deactivated';
    $text = $active
        ? 'you and your team can work in ' . $e($companyName) . ' on SalesDesk again.' . ($online ? ' Its cars are back on sale.' : '')
        : 'SalesDesk has deactivated ' . $e($companyName) . '. Its cars are off SalesDesk, and you and your team can’t work in it for now. Nothing is deleted: when we activate it again, everything is where you left it.';
    $text = $hi !== '' ? $hi . $text : ucfirst($text);
    $why  = $reason !== '' ? '<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">Reason: “' . $e($reason) . '”</p>' : '';
    $url  = SITE_URL . ($active ? '/app/dealer/dashboard' : '/app/messages');
    $btn  = $active ? 'Open my dealership' : 'Write to SalesDesk';
    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">{$head}</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">{$text}</p>
{$why}
<a href="{$url}" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:14px;font-weight:600;
   padding:12px 24px;border-radius:8px;text-decoration:none;">{$btn}</a>
HTML;
    return sendEmail($to, $companyName . ($active ? ' is active again' : ' is deactivated') . ' on SalesDesk', $body);
}

/** CRM 0027: a lead was assigned to this person. Buyer first name only. */
function sendLeadAssignedEmail(string $to, string $firstName, string $carTitle, string $buyerFirst, string $url): bool
{
    if ($to === '') {
        return false;
    }
    $e     = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $hello = $firstName !== '' ? 'Hi ' . $e($firstName) . ', ' : '';
    $body  = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">A new lead is yours</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">
  {$hello}{$e($buyerFirst)} enquired about the <strong>{$e($carTitle)}</strong> and the lead has been assigned to you.
  Buyers who hear back quickly are far more likely to buy, so reach out as soon as you can.
</p>
<a href="{$e($url)}" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:14px;font-weight:600;
   padding:12px 24px;border-radius:8px;text-decoration:none;">Open the lead</a>
HTML;
    return sendEmail($to, 'New lead for you — ' . $carTitle, $body);
}

/** CRM 0027: an untouched lead or a follow-up that fell due. */
function sendCrmAlertEmail(string $to, string $firstName, string $subject, string $heading, string $message, string $url, string $cta): bool
{
    if ($to === '') {
        return false;
    }
    $e     = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $hello = $firstName !== '' ? 'Hi ' . $e($firstName) . ', ' : '';
    $body  = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">{$e($heading)}</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">{$hello}{$e($message)}</p>
<a href="{$e($url)}" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:14px;font-weight:600;
   padding:12px 24px;border-radius:8px;text-decoration:none;">{$e($cta)}</a>
HTML;
    return sendEmail($to, $subject, $body);
}

/** CRM 0027: the morning summary of a dealership's leads that need attention. */
function sendCrmDigestEmail(string $to, string $firstName, string $companyName, array $counts, string $url, string $unownedLabel = 'Unassigned'): bool
{
    if ($to === '') {
        return false;
    }
    $e     = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $hello = $firstName !== '' ? 'Morning ' . $e($firstName) . ', here' : 'Here';
    $rows  = '';
    foreach ([
        'untouched'  => ['Untouched (no contact yet)', '#dc2626'],
        'overdue'    => ['Overdue follow-ups',         '#dc2626'],
        'stale'      => ['Stale (nothing logged lately)', '#b45309'],
        'unassigned' => [$e($unownedLabel),          '#b45309'],   // "With the SalesDesk team" on dealerships SalesDesk runs (D4)
    ] as $key => [$label, $colour]) {
        $n = (int) ($counts[$key] ?? 0);
        if ($n > 0) {
            $rows .= '<tr><td style="padding:8px 0;font-size:14px;color:#475569;">' . $label . '</td>'
                   . '<td style="padding:8px 0;font-size:16px;font-weight:700;text-align:right;color:' . $colour . ';">' . $n . '</td></tr>';
        }
    }
    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">Your leads this morning</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 16px;">
  {$hello}’s what needs attention at <strong>{$e($companyName)}</strong> today:
</p>
<table cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;margin:0 0 20px;">{$rows}</table>
<a href="{$e($url)}" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:14px;font-weight:600;
   padding:12px 24px;border-radius:8px;text-decoration:none;">Open your leads</a>
HTML;
    return sendEmail($to, 'Your leads this morning — ' . $companyName, $body);
}

/**
 * 0031: the Monday email to a broker: new cars at the dealerships they work with that they can add
 * to their desk, and how many desk cars sold. $digest comes from sdStockDigestForBroker(). Sent with
 * List-Unsubscribe headers (one-click, RFC 8058) so mail apps show their own unsubscribe button.
 */
function sendBrokerStockUpdateEmail(string $to, string $firstName, array $digest, string $unsubToken): bool
{
    if ($to === '' || $unsubToken === '') {
        return false;
    }
    require_once __DIR__ . '/stock_digest.php';
    $e        = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $rand     = static fn(float $v): string => 'R&nbsp;' . number_format($v, 0, '.', '&nbsp;');
    $site     = rtrim(SITE_URL, '/');
    $market   = $site . '/app/broker/inventory?tab=market&sort=newest';
    $unsubUrl = $site . '/auth/email-preferences?t=' . rawurlencode($unsubToken);
    $oneClick = $site . '/api/email/stock-unsubscribe.php?t=' . rawurlencode($unsubToken);
    $newTotal = (int) ($digest['new_total'] ?? 0);
    $sold     = (int) ($digest['sold'] ?? 0);
    $hello    = $firstName !== '' ? 'Morning ' . $e($firstName) . '. ' : '';

    // Group by dealership, newest first, with caps per dealership and per email.
    $groups = [];
    foreach ($digest['new'] ?? [] as $car) {
        $groups[(int) $car['dealer_id']][] = $car;
    }
    $rows  = '';
    $shown = 0;
    foreach ($groups as $cars) {
        if ($shown >= SD_STOCK_DIGEST_CARS_SHOWN) {
            break;
        }
        $first = $cars[0];
        $place = $first['dealer_city'] ? ' · ' . $e($first['dealer_city']) : '';
        $rows .= '<tr><td colspan="2" style="padding:18px 0 6px;font-size:13px;font-weight:700;color:#0f172a;border-bottom:1px solid #e2e8f0;">'
               . $e($first['dealer_name']) . '<span style="font-weight:400;color:#64748b;">' . $place . ' · ' . count($cars) . ' new</span></td></tr>';
        $inGroup = 0;
        foreach ($cars as $car) {
            if ($inGroup >= SD_STOCK_DIGEST_PER_DEALER || $shown >= SD_STOCK_DIGEST_CARS_SHOWN) {
                break;
            }
            $inGroup++;
            $shown++;
            $title = trim($car['year'] . ' ' . $car['make'] . ' ' . $car['model']);
            $sub   = array_filter([
                $car['variant'] ?? '',
                $car['mileage'] !== null ? number_format((int) $car['mileage'], 0, '.', ' ') . ' km' : '',
                ucfirst((string) $car['condition_type']),
            ]);
            $link  = $site . '/app/broker/inventory?' . http_build_query(['tab' => 'market', 'sort' => 'newest', 'q' => $title]);
            $imgs  = json_decode((string) ($car['image_urls'] ?? '[]'), true);
            $img   = is_array($imgs) && !empty($imgs[0]) && is_string($imgs[0]) ? $imgs[0] : '';
            if ($img !== '' && str_starts_with($img, '/')) {
                $img = $site . $img;
            }
            $thumb = preg_match('#^https://#i', $img)
                ? '<img src="' . $e($img) . '" width="88" height="60" alt="" style="display:block;width:88px;height:60px;object-fit:cover;border-radius:6px;background:#e2e8f0;">'
                : '<div style="width:88px;height:60px;border-radius:6px;background:#e2e8f0;"></div>';
            $rows .= '<tr>'
                   . '<td width="100" style="padding:10px 12px 10px 0;vertical-align:top;"><a href="' . $e($link) . '">' . $thumb . '</a></td>'
                   . '<td style="padding:10px 0;vertical-align:top;font-size:14px;line-height:1.45;color:#475569;">'
                   . '<a href="' . $e($link) . '" style="font-weight:700;color:#0f4c9e;text-decoration:none;">' . $e($title) . '</a><br>'
                   . ($sub ? $e(implode(' · ', $sub)) . '<br>' : '')
                   . '<strong style="color:#0f172a;">' . $rand((float) $car['price']) . '</strong>'
                   . ' &middot; you earn <strong style="color:#15803d;">' . $rand(sdStockDigestCommission($car)) . '</strong>'
                   . '</td></tr>';
        }
        if (count($cars) > $inGroup) {
            $rows .= '<tr><td colspan="2" style="padding:0 0 8px;font-size:13px;color:#64748b;">and ' . (count($cars) - $inGroup) . ' more from this dealership in the Marketplace</td></tr>';
        }
    }

    $nDealers    = (int) ($digest['dealers'] ?? 0);
    $dealersText = $nDealers . ' dealership' . ($nDealers === 1 ? '' : 's');
    $cars        = '<strong>' . $newTotal . ' new car' . ($newTotal === 1 ? '' : 's') . '</strong>';
    $marketplace = ($digest['scope'] ?? 'mine') === 'marketplace';
    $intro = match (true) {
        $newTotal === 0 => $hello . 'No new cars came in at your dealerships this week.',
        $marketplace    => $hello . 'This week ' . $cars . ' came onto the SalesDesk Marketplace from ' . $dealersText
                           . '. Add a few to your desk and share them: once you have cars from a dealership, this email follows that dealership\'s new stock.',
        default         => $hello . 'This week ' . $cars . ' came in at ' . $dealersText . ' you work with. Add the ones you like to your desk and share them.',
    };
    $soldLine = $sold > 0
        ? '<p style="font-size:14px;color:#475569;line-height:1.6;margin:0 0 16px;padding:10px 14px;background:#f8faff;border-radius:8px;">'
          . $sold . ' car' . ($sold === 1 ? '' : 's') . ' on your desk sold this week. Sold cars come off your public desk automatically, so there’s nothing to tidy up.</p>'
        : '';
    $table  = $rows !== '' ? '<table cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;margin:0 0 22px;">' . $rows . '</table>' : '';
    $cta     = $newTotal > 0 ? 'See all new cars' : 'Open the Marketplace';
    $heading = $marketplace ? 'New on the Marketplace' : 'New cars for your desk';
    $body   = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">{$heading}</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 16px;">{$intro}</p>
{$soldLine}
{$table}
<a href="{$e($market)}" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:14px;font-weight:600;
   padding:12px 24px;border-radius:8px;text-decoration:none;">{$cta}</a>
<p style="font-size:12px;color:#94a3b8;line-height:1.6;margin:24px 0 0;">
  You get this every Monday as a SalesDesk broker. Prices exclude VAT.
  <a href="{$e($unsubUrl)}" style="color:#64748b;">Stop these emails</a> or change it in Settings → Emails.
</p>
HTML;
    $subject = match (true) {
        $newTotal === 0 => 'Your desk this week',
        $marketplace    => $newTotal . ' new car' . ($newTotal === 1 ? '' : 's') . ' on the Marketplace this week',
        default         => $newTotal . ' new car' . ($newTotal === 1 ? '' : 's') . ' for your desk this week',
    };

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
        $mail->setFrom(SMTP_FROM, SMTP_FROM_NAME);
        $mail->addAddress($to);
        $mail->addCustomHeader('List-Unsubscribe', '<' . $oneClick . '>');
        $mail->addCustomHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = emailLayout($subject, $body);
        $mail->AltBody = trim(html_entity_decode(strip_tags(str_replace(['<br>', '</tr>', '</p>'], ["\n", "\n", "\n\n"], $body)), ENT_QUOTES, 'UTF-8'))
                       . "\n\nSee all new cars: {$market}\nStop these emails: {$unsubUrl}";
        $mail->send();
        return true;
    } catch (MailerException $ex) {
        error_log('[SalesDesk Mailer] stock update: ' . $mail->ErrorInfo);
        return false;
    }
}

/** 0017: SalesDesk staff closed a deal for a principal — please confirm. */
function sendDealConfirmationRequest(string $to, string $companyName, string $carTitle, float $gross, int $leadId): bool
{
    $e    = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    $url  = SITE_URL . '/app/dealer/leads.php?id=' . $leadId;
    $amt  = 'R ' . number_format($gross, 2, '.', ' ');
    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">Please confirm a sale</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">
  SalesDesk marked the <strong>{$e($carTitle)}</strong> lead at {$e($companyName)} as sold while helping run your
  dealership. The broker commission would be <strong>{$amt}</strong>. Nothing is invoiced until you confirm —
  if it isn't right, dispute it and the lead goes back to negotiation.
</p>
<a href="{$url}" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:14px;font-weight:600;
   padding:12px 24px;border-radius:8px;text-decoration:none;">Review the sale</a>
HTML;
    return sendEmail($to, 'Please confirm a sale — ' . $carTitle, $body);
}

function sendPasswordChangedNotice(string $to): bool
{
    $loginUrl = SITE_URL . '/auth/login.php';
    $body     = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">Password changed</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">
  Your SalesDesk password was successfully changed.
</p>
<a href="{$loginUrl}" style="display:inline-block;background:#0f4c9e;color:#fff;
   font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">
  Log in →
</a>
<p style="font-size:13px;color:#94a3b8;margin:20px 0 0;">
  If you did not make this change, contact
  <a href="mailto:support@salesdesk.co.za" style="color:#0f4c9e;">support@salesdesk.co.za</a>
  immediately.
</p>
HTML;
    return sendEmail($to, 'Your SalesDesk password has been changed', $body);
}

/**
 * Welcome email. Copy differs by role.
 * For dealer role, $displayName should be the company_name (BUG-03 fix).
 */
function sendWelcomeEmail(string $to, string $displayName, string $role = 'broker'): bool
{
    $onboardUrl = SITE_URL . '/app/onboarding.php';
    $loginUrl   = SITE_URL . '/auth/login.php';

    if ($role === 'sales_exec') {
        $subject = 'Welcome to SalesDesk — your account is under review';
        $body    = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">
  Welcome to SalesDesk, {$displayName}!
</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 16px;">
  Your account has been created and your join request has been sent to the dealer principal.
  You will receive another email once they approve you.
</p>
<a href="{$loginUrl}" style="display:inline-block;background:#0f4c9e;color:#fff;
   font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">
  Check your status →
</a>
HTML;
    } elseif ($role === 'dealer') {
        // $displayName = company_name for dealers (BUG-03)
        $subject = 'Welcome to SalesDesk — set up your dealership';
        $body    = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">
  Welcome to SalesDesk!
</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 8px;">
  <strong>{$displayName}</strong> is now registered on SalesDesk.
</p>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">
  Complete your dealership profile to start listing cars and receiving leads from our broker network.
</p>
<a href="{$onboardUrl}" style="display:inline-block;background:#0f4c9e;color:#fff;
   font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">
  Set up my dealership →
</a>
HTML;
    } else {
        $subject = 'Welcome to SalesDesk — finish setting up your desk';
        $body    = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">
  Welcome to SalesDesk, {$displayName}!
</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 16px;">
  Your email has been verified. Complete your profile to start sharing cars and earning commission.
</p>
<a href="{$onboardUrl}" style="display:inline-block;background:#0f4c9e;color:#fff;
   font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">
  Set up my SalesDesk →
</a>
HTML;
    }

    return sendEmail($to, $subject, $body);
}


// ============================================================
// SALES EXECUTIVE EMAIL HELPERS
// ============================================================

function sendSalesExecJoinRequest(
    string $principalEmail,
    string $dealerName,
    string $execEmail,
    ?string $reviewUrl = null   // 0012: admins review at /app/admin/approvals
): bool {
    $teamUrl = $reviewUrl ?? (SITE_URL . '/app/dealer/team.php');
    $body    = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">
  New team join request
</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 8px;">
  A sales executive has requested to join <strong>{$dealerName}</strong>:
</p>
<div style="background:#f8faff;border:1px solid #e2e8f0;border-radius:10px;
            padding:14px 18px;margin:0 0 20px;">
  <p style="font-size:13px;color:#64748b;margin:0 0 3px;">Email address</p>
  <p style="font-size:15px;font-weight:600;color:#1e293b;font-family:monospace;margin:0;">
    {$execEmail}
  </p>
</div>
<a href="{$teamUrl}" style="display:inline-block;background:#0f4c9e;color:#fff;
   font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">
  Review request →
</a>
HTML;
    return sendEmail($principalEmail, 'New team join request — ' . $dealerName, $body);
}

function sendSalesExecApproved(string $execEmail, string $execName, string $dealerName): bool
{
    $dashUrl = SITE_URL . '/app/exec/dashboard.php';
    $body    = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#15803d;margin:0 0 8px;">You've been approved!</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 8px;">Hi {$execName},</p>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">
  Your request to join <strong>{$dealerName}</strong> has been
  <strong style="color:#15803d;">approved</strong>. You can now upload cars and manage leads.
</p>
<a href="{$dashUrl}" style="display:inline-block;background:#0f4c9e;color:#fff;
   font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">
  Go to my dashboard →
</a>
HTML;
    return sendEmail($execEmail, "You're approved — welcome to {$dealerName}", $body);
}

function sendSalesExecRejected(
    string $execEmail,
    string $execName,
    string $dealerName,
    string $reason = ''
): bool {
    $reasonBlock = $reason
        ? "<p style=\"font-size:13px;color:#7f1d1d;background:#fef2f2;border:1px solid #fecaca;"
          . "border-radius:8px;padding:12px 14px;margin:0 0 18px;\"><strong>Reason:</strong> "
          . htmlspecialchars($reason) . "</p>"
        : '';
    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#dc2626;margin:0 0 8px;">
  Join request declined
</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 12px;">Hi {$execName},</p>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 16px;">
  Your request to join <strong>{$dealerName}</strong> has been declined.
</p>
{$reasonBlock}
<p style="font-size:13px;color:#94a3b8;line-height:1.6;margin:0;">
  If you believe this is an error, contact your manager directly or reach us at
  <a href="mailto:support@salesdesk.co.za" style="color:#0f4c9e;">support@salesdesk.co.za</a>.
</p>
HTML;
    return sendEmail($execEmail, "Your join request for {$dealerName} was declined", $body);
}


// ============================================================
// DESK ORGANISATION AGENT EMAILS  (0013)
// Brokers apply to join a desk organisation (an admin-run online
// dealership) as agents; managing admins approve or decline.
// ============================================================

function sendAgentApplication(string $adminEmail, string $orgName, string $brokerEmail, ?string $reviewUrl = null): bool
{
    $orgName     = htmlspecialchars($orgName);
    $brokerEmail = htmlspecialchars($brokerEmail);
    $reviewUrl   = htmlspecialchars($reviewUrl ?? SITE_URL . '/app/admin/approvals?tab=agents');   // 2c: principals review in the dealer portal
    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">New network application</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 8px;">
  A broker has applied to join <strong>{$orgName}</strong>’s broker network:
</p>
<div style="background:#f8faff;border:1px solid #e2e8f0;border-radius:10px;padding:14px 18px;margin:0 0 20px;">
  <p style="font-size:13px;color:#64748b;margin:0 0 3px;">Email address</p>
  <p style="font-size:15px;font-weight:600;color:#1e293b;font-family:monospace;margin:0;">{$brokerEmail}</p>
</div>
<a href="{$reviewUrl}" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">
  Review application →
</a>
HTML;
    return sendEmail($adminEmail, 'New network application — ' . html_entity_decode($orgName), $body);
}

function sendAgentApproved(string $brokerEmail, string $brokerName, string $orgName, array $brands = []): bool
{
    $name     = htmlspecialchars($brokerName ?: 'there');
    $org      = htmlspecialchars($orgName);
    $brandTxt = $brands ? ' Its stock: ' . htmlspecialchars(implode(', ', $brands)) . '.' : '';
    $url      = SITE_URL . '/app/broker/networks';
    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#15803d;margin:0 0 8px;">You're in {$org}'s network</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 8px;">Hi {$name},</p>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">
  Your application to join <strong>{$org}</strong>'s broker network has been
  <strong style="color:#15803d;">approved</strong>.{$brandTxt}
  Leads on its cars now count towards the network, and your commission is still paid to you in full.
  You can keep sharing any car on SalesDesk.
</p>
<a href="{$url}" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">
  My networks →
</a>
HTML;
    return sendEmail($brokerEmail, "You're approved — welcome to {$orgName}'s network", $body);
}

/** 2c: a business invited a broker into its network. */
function sendNetworkInvite(string $brokerEmail, string $brokerName, string $orgName): bool
{
    $name = htmlspecialchars($brokerName ?: 'there');
    $org  = htmlspecialchars($orgName);
    $url  = SITE_URL . '/app/broker/networks';
    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">{$org} invited you to its network</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 8px;">Hi {$name},</p>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">
  <strong>{$org}</strong> would like you in its broker network. In a network, your leads on its cars
  count towards it and its name shows on your desk. You can still share any car on SalesDesk,
  and your commission is always paid to you in full.
</p>
<a href="{$url}" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">
  Accept or decline →
</a>
HTML;
    return sendEmail($brokerEmail, "{$orgName} invited you to its broker network", $body);
}

/**
 * 0026: a monthly business invoice (Enterprise, paid by EFT). $inv is a
 * business_invoices row. Prices exclude VAT (SalesDesk isn't VAT-registered).
 */
function sendBusinessInvoice(string $to, array $inv): bool
{
    $num     = htmlspecialchars((string) $inv['invoice_number']);
    $billed  = htmlspecialchars((string) $inv['billed_to']);
    $plan    = htmlspecialchars((string) $inv['plan_name']);
    $amount  = 'R ' . number_format(((int) $inv['amount_cents']) / 100, 2, '.', ',');
    $period  = date('j M Y', strtotime((string) $inv['period_start'])) . ' – ' . date('j M Y', strtotime($inv['period_end'] . ' -1 day'));
    $issued  = date('j M Y', strtotime((string) $inv['issued_at']));
    $due     = date('j M Y', strtotime((string) $inv['due_at']));
    // 0079: our account and the payer's account number; an invoice for a plan that starts when it's paid says so.
    require_once __DIR__ . '/account_payments.php';
    $ref     = sdPayReference('organization', (int) $inv['organization_id'], (string) $inv['invoice_number']);
    $refH    = htmlspecialchars($ref);
    $bank    = sdBankEmailRows($ref);
    $order   = (int) ($inv['starts_on_payment'] ?? 0) === 1 && $inv['status'] === 'open';
    $got     = $inv['status'] === 'open' ? sdItemReceived('invoice', (int) $inv['id']) : 0;
    $gotRow  = $got > 0 ? '<tr><td style="padding:8px 16px;font-size:14px;color:#1e293b;">Already received</td><td style="padding:8px 16px;font-size:14px;font-family:monospace;text-align:right;color:#1e293b;">&minus; R '
             . number_format($got / 100, 2, '.', ',') . '</td></tr>' : '';
    $amount  = 'R ' . number_format(((int) $inv['amount_cents'] - $got) / 100, 2, '.', ',');
    if ($order) {
        $period = 'One month from the day your payment arrives';
    }
    $payBy   = $order ? 'Pay by EFT to start your plan' : "Pay by EFT by {$due}";
    $paid    = $inv['status'] === 'paid';
    $payHtml = $paid ? '<p style="font-size:15px;color:#15803d;font-weight:700;margin:0 0 18px;">Paid from the money on your account. Thank you, there’s nothing to pay.</p>'
        : '<p style="font-size:13px;color:#475569;line-height:1.6;margin:0 0 6px;"><strong>' . $payBy . '</strong>, using <strong>' . $refH . '</strong> as the reference:</p>'
          . '<table cellpadding="0" cellspacing="0" style="font-size:13px;margin:0 0 18px;">' . $bank . '</table>';
    $dueText = $paid ? 'Amount paid' : 'Amount due';
    $url     = SITE_URL . '/app/billing/invoice?id=' . (int) $inv['id'];
    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 4px;">Invoice {$num}</h2>
<p style="font-size:13px;color:#94a3b8;margin:0 0 18px;">Issued {$issued} · due {$due}</p>
<table cellpadding="0" cellspacing="0" width="100%" style="font-size:13px;border-collapse:collapse;margin:0 0 18px;">
  <tr><td style="color:#64748b;padding:4px 0;width:40%;">Billed to</td><td style="color:#1e293b;font-weight:600;">{$billed}</td></tr>
  <tr><td style="color:#64748b;padding:4px 0;">Plan</td><td style="color:#1e293b;">SalesDesk {$plan} (monthly)</td></tr>
  <tr><td style="color:#64748b;padding:4px 0;">Period</td><td style="color:#1e293b;">{$period}</td></tr>
</table>
<table cellpadding="0" cellspacing="0" width="100%" style="border-collapse:collapse;background:#f8faff;border:1px solid #e2e8f0;border-radius:10px;margin:0 0 18px;">
  {$gotRow}
  <tr><td style="padding:12px 16px;font-size:14px;font-weight:700;color:#1e293b;">{$dueText}</td>
      <td style="padding:12px 16px;font-size:16px;font-family:monospace;font-weight:800;text-align:right;color:#0f4c9e;">{$amount}</td></tr>
</table>
{$payHtml}
<a href="{$url}" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">View or print the invoice →</a>
<p style="font-size:12px;color:#94a3b8;line-height:1.6;margin:18px 0 0;">Prices exclude VAT. Questions about this invoice? Reply to this email.</p>
HTML;
    return sendEmail($to, "SalesDesk invoice {$inv['invoice_number']} — {$amount}", $body);
}

/** Plans 4b: a business's announcement to its network brokers. */
function sendNetworkAnnouncement(string $brokerEmail, string $brokerName, string $orgName, string $title, string $message): bool
{
    $name  = htmlspecialchars($brokerName ?: 'there');
    $org   = htmlspecialchars($orgName);
    $head  = htmlspecialchars($title);
    $text  = nl2br(htmlspecialchars($message));
    $url   = SITE_URL . '/app/broker/networks';
    $body  = <<<HTML
<p style="font-size:12px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:#64748b;margin:0 0 6px;">{$org} · network announcement</p>
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 12px;">{$head}</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 8px;">Hi {$name},</p>
<div style="font-size:15px;color:#334155;line-height:1.65;margin:0 0 20px;background:#f8faff;border:1px solid #e2e8f0;border-radius:8px;padding:14px 16px;">{$text}</div>
<a href="{$url}" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">
  Open My networks →
</a>
<p style="font-size:12px;color:#94a3b8;line-height:1.6;margin:18px 0 0;">You’re getting this because you’re in {$org}’s broker network on SalesDesk.</p>
HTML;
    return sendEmail($brokerEmail, "{$orgName}: {$title}", $body);
}

function sendAgentRejected(string $brokerEmail, string $brokerName, string $orgName, string $reason = ''): bool
{
    $name        = htmlspecialchars($brokerName ?: 'there');
    $org         = htmlspecialchars($orgName);
    $reasonBlock = $reason
        ? '<p style="font-size:13px;color:#7f1d1d;background:#fef2f2;border:1px solid #fecaca;'
          . 'border-radius:8px;padding:12px 14px;margin:0 0 18px;"><strong>Reason:</strong> '
          . htmlspecialchars($reason) . '</p>'
        : '';
    $url  = SITE_URL . '/app/broker/networks';
    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#dc2626;margin:0 0 8px;">Application declined</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 12px;">Hi {$name},</p>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 16px;">
  Your application to join <strong>{$org}</strong>'s broker network was declined. You can keep
  sharing any car on SalesDesk, or apply to another network.
</p>
{$reasonBlock}
<a href="{$url}" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">
  See networks →
</a>
HTML;
    return sendEmail($brokerEmail, "Your application to {$orgName} was declined", $body);
}


// ============================================================
// DEALER VERIFICATION HELPERS  (D-11)
// Called by admin panel when approving/rejecting CIPC verification.
//
// $dealer array must contain: email, company_name
// ============================================================

/**
 * Notify a dealer their CIPC verification was approved.
 *
 * @param array $dealer  Must have keys: email, company_name
 */
function sendDealerVerified(array $dealer): bool
{
    $to          = $dealer['email'];
    $companyName = htmlspecialchars($dealer['company_name'] ?? 'your dealership');
    $dashUrl     = SITE_URL . '/app/dealer/dashboard.php';

    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#15803d;margin:0 0 8px;">
  ✓ Dealership verified
</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 12px;">
  <strong>{$companyName}</strong> has been verified on SalesDesk.
</p>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">
  Your dealership now displays a verified badge in broker search results and will be
  ranked higher in the marketplace.
</p>
<a href="{$dashUrl}" style="display:inline-block;background:#0f4c9e;color:#fff;
   font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">
  Go to dashboard →
</a>
HTML;

    return sendEmail($to, "{$companyName} is now verified on SalesDesk", $body);
}

/**
 * Notify a dealer their CIPC verification was rejected.
 *
 * @param array  $dealer  Must have keys: email, company_name
 * @param string $reason  Rejection reason from admin
 */
function sendDealerVerificationRejected(array $dealer, string $reason): bool
{
    $to          = $dealer['email'];
    $companyName = htmlspecialchars($dealer['company_name'] ?? 'your dealership');
    $supportUrl  = 'mailto:support@salesdesk.co.za';

    $reasonBlock = $reason
        ? "<p style=\"font-size:13px;color:#7f1d1d;background:#fef2f2;border:1px solid #fecaca;"
          . "border-radius:8px;padding:12px 14px;margin:0 0 18px;\"><strong>Reason:</strong> "
          . htmlspecialchars($reason) . "</p>"
        : '';

    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#dc2626;margin:0 0 8px;">
  Verification update — action required
</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 12px;">
  We reviewed the CIPC documentation submitted for <strong>{$companyName}</strong>
  and were unable to complete verification at this time.
</p>
{$reasonBlock}
<p style="font-size:14px;color:#475569;line-height:1.65;margin:0 0 20px;">
  <strong>Next steps:</strong> Please re-upload a clear copy of your CIPC certificate
  from your dealer dashboard. If you need assistance, reply to this email or contact us at
  <a href="{$supportUrl}" style="color:#0f4c9e;">support@salesdesk.co.za</a>.
</p>
HTML;

    return sendEmail($to, "Verification update for {$companyName} — action required", $body);
}


// ============================================================
// BUYER CONFIRMATION  (D-03)
//
// MVP: channel is always 'email'.
// v2 upgrade: swap implementation to add 'sms' / 'whatsapp'
// without touching lead submit logic.
//
// Contract: T4 calls this — never calls sendEmail() directly
// from the lead submit handler.
// ============================================================

/**
 * Send buyer a confirmation after lead submission.
 *
 * @param array  $lead    Must have: buyer_name, buyer_email, dealer_name (from join),
 *                        car_make, car_model, car_year (from join)
 * @param string $channel 'email' (MVP) | 'sms' | 'whatsapp' (v2)
 */
function sendBuyerConfirmation(array $lead, string $channel = 'email'): bool
{
    // v2 hook: check channel and delegate to appropriate sender.
    if ($channel !== 'email') {
        // Placeholder: future SMS/WhatsApp dispatch.
        // TODO v2: integrate Twilio or local SA provider here.
        error_log("[SalesDesk mailer] sendBuyerConfirmation: channel '{$channel}' not yet implemented. Falling back to email.");
    }

    // MVP: email only.
    $to         = $lead['buyer_email'] ?? '';
    $buyerName  = htmlspecialchars($lead['buyer_name']  ?? 'there');
    $dealerName = htmlspecialchars($lead['dealer_name'] ?? 'the dealer');
    $carLabel   = htmlspecialchars(
        ($lead['car_year']  ?? '') . ' ' .
        ($lead['car_make']  ?? '') . ' ' .
        ($lead['car_model'] ?? '')
    );

    // No email address = nothing to send (buyer_email is optional).
    if (!$to || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return true; // Silently succeed — phone-only buyers don't get email.
    }

    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">
  We received your enquiry!
</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 8px;">
  Hi {$buyerName},
</p>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">
  <strong>{$dealerName}</strong> has received your enquiry about the <strong>{$carLabel}</strong>
  and will be in touch with you shortly.
</p>
<div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:10px;
            padding:14px 18px;margin:0 0 20px;">
  <p style="font-size:13px;color:#166534;margin:0;">
    ✓ Your details have been securely submitted. The dealer's response usually arrives within
    24 hours during business days.
  </p>
</div>
<p style="font-size:13px;color:#94a3b8;line-height:1.6;margin:0;">
  Your information will not be shared with third parties. If you have any concerns,
  contact us at
  <a href="mailto:support@salesdesk.co.za" style="color:#0f4c9e;">support@salesdesk.co.za</a>.
</p>
HTML;

    return sendEmail($to, "Enquiry received — {$carLabel}", $body);
}


// ============================================================
// LEAD NOTIFICATIONS — supply side  (D-03 follow-up)
//
// Rationale: sendBuyerConfirmation() covers the buyer. Until now,
// the broker, dealer principal, and (where relevant) the uploading
// sales exec only received in-app notifications rows — no email.
// These two functions close that gap.
//
// Both functions are intentionally role-generic (one function,
// three possible callers) rather than three near-duplicate
// functions, since the underlying content is identical and only
// the greeting / dashboard link differ per role.
//
// Contract: callers pass $roleLabel as one of 'broker' | 'dealer' |
// 'sales_exec'. Any other value falls back to the broker dashboard
// link but otherwise still sends — fail-soft, not fail-closed,
// to avoid silently dropping a notification on an unexpected value.
// ============================================================

/**
 * Notify a broker, dealer principal, or sales exec that a new lead
 * came in on a car they're connected to. Same content for all three
 * roles — only the greeting and the dashboard link differ.
 *
 * @param string $to            Recipient email address
 * @param string $recipientName Display name for the greeting (falls back to "there")
 * @param string $roleLabel     'broker' | 'dealer' | 'sales_exec' | 'platform' (MIGRATION 0012)
 * @param array  $lead          Must have: buyer_name, buyer_phone, buyer_intent,
 *                               car_make, car_model, car_year
 *                               Optional: desk_name, link (same-site path to the lead, 0057 audit)
 */
function sendNewLeadEmail(
    string $to,
    string $recipientName,
    string $roleLabel,
    array $lead
): bool {
    if (!$to || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $name     = htmlspecialchars($recipientName ?: 'there');
    $carLabel = htmlspecialchars(
        trim(
            ($lead['car_year']  ?? '') . ' ' .
            ($lead['car_make']  ?? '') . ' ' .
            ($lead['car_model'] ?? '')
        )
    );
    // CRM (0027): brokers get status only: the buyer's first name, no phone.
    $isBroker   = !in_array($roleLabel, ['sales_exec', 'dealer', 'platform'], true);
    $buyerName  = htmlspecialchars($isBroker ? sdBuyerFirstName($lead['buyer_name'] ?? null) : ($lead['buyer_name'] ?? '—'));
    $buyerPhone = htmlspecialchars($lead['buyer_phone'] ?? '—');
    $contactBlock = $isBroker
        ? <<<HTML
  <p style="font-size:13px;color:#475569;margin:0 0 10px;">The dealership contacts {$buyerName} directly. You'll see every stage on your leads page, and your commission when it closes.</p>
HTML
        : <<<HTML
  <p style="font-size:13px;color:#64748b;margin:0 0 4px;">Phone</p>
  <p style="font-size:15px;font-weight:600;color:#1e293b;font-family:monospace;margin:0 0 10px;">{$buyerPhone}</p>
HTML;
    $intentCopy = match ($lead['buyer_intent'] ?? 'browsing') {
        'within_30d' => '🔥 Looking to buy within 30 days',
        'one_to_3mo' => '🗓️ Looking to buy in 1–3 months',
        default      => '👀 Just browsing for now',
    };
    $deskLine = !empty($lead['desk_name'])
        ? '<p style="font-size:13px;color:#64748b;margin:0 0 16px;">Via <strong>'
          . htmlspecialchars($lead['desk_name']) . '</strong></p>'
        : '';

    // MIGRATION 0012: platform-attributed lead (no broker). Called
    // from api/leads/submit.php with $to = 'sales@salesdesk.co.za',
    // $recipientName = 'SalesDesk Team'. No confirmed internal
    // admin lead-review URL exists in the reviewed codebase, so the
    // CTA button is omitted entirely rather than link to a guessed,
    // possibly-nonexistent route — update $dashboardUrl below once
    // that route is confirmed.
    $platformNote = $roleLabel === 'platform'
        ? '<p style="font-size:13px;color:#94a3b8;line-height:1.6;margin:0 0 16px;">'
          . 'This lead has no broker attribution — it came in via the platform browse page.</p>'
        : '';

    $dashboardUrl = match ($roleLabel) {
        'sales_exec' => SITE_URL . '/app/exec/leads',
        'dealer'     => SITE_URL . '/app/dealer/leads',
        'platform'   => null,
        default      => SITE_URL . '/app/broker/leads', // 'broker' and any unexpected value
    };
    // 0057 audit (D1): open the lead itself. $lead['link'] is a same-site path (an admin's goes through the workspace).
    if ($dashboardUrl !== null && !empty($lead['link']) && preg_match('#^/(?!/)[A-Za-z0-9/_\-.?=&%]*$#', (string) $lead['link'])) {
        $dashboardUrl = SITE_URL . $lead['link'];
    }
    $dashboardUrl = $dashboardUrl !== null ? htmlspecialchars($dashboardUrl) : null;
    $ctaBlock = $dashboardUrl
        ? <<<HTML
<a href="{$dashboardUrl}" style="display:inline-block;background:#0f4c9e;color:#fff;
   font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">
  View lead →
</a>
HTML
        : '';

    $heading = $roleLabel === 'platform' ? 'New lead — no broker attribution' : "New lead: {$carLabel}";
    $subjectPrefix = $roleLabel === 'platform' ? 'New platform lead' : 'New lead';

    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">
  {$heading}
</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 4px;">
  Hi {$name},
</p>
{$deskLine}
{$platformNote}
<div style="background:#f8faff;border:1px solid #e2e8f0;border-radius:10px;
            padding:14px 18px;margin:0 0 16px;">
  <p style="font-size:13px;color:#64748b;margin:0 0 4px;">Buyer</p>
  <p style="font-size:15px;font-weight:600;color:#1e293b;margin:0 0 10px;">{$buyerName}</p>
{$contactBlock}
  <p style="font-size:13px;color:#475569;margin:0;">{$intentCopy}</p>
</div>
{$ctaBlock}
HTML;

    return sendEmail($to, "{$subjectPrefix} — {$carLabel}", $body);
}

/**
 * Notify a broker or sales exec that a deal closed on their lead.
 * Deliberately lighter-weight than sendDealerCommissionInvoice() —
 * no banking details here, since neither role is the invoice payee.
 *
 * @param string $to            Recipient email address
 * @param string $recipientName Display name for the greeting
 * @param string $roleLabel     'broker' | 'sales_exec'
 * @param array  $context       Must have: buyer_name, car_make, car_model, car_year
 *                               Optional: net_amount — shown only when roleLabel === 'broker',
 *                               since the exec doesn't receive the commission directly.
 */
function sendDealClosedEmail(
    string $to,
    string $recipientName,
    string $roleLabel,
    array $context
): bool {
    if (!$to || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
    }

    $name     = htmlspecialchars($recipientName ?: 'there');
    $carLabel = htmlspecialchars(
        trim(
            ($context['car_year']  ?? '') . ' ' .
            ($context['car_make']  ?? '') . ' ' .
            ($context['car_model'] ?? '')
        )
    );
    // CRM (0027): brokers see the buyer's first name only.
    $buyerName = htmlspecialchars($roleLabel === 'broker'
        ? sdBuyerFirstName($context['buyer_name'] ?? null)
        : ($context['buyer_name'] ?? '—'));

    $earningsBlock = '';
    if ($roleLabel === 'broker' && isset($context['net_amount'])) {
        $net = formatZAR((float) $context['net_amount']);
        $earningsBlock = <<<HTML
<div style="background:#f0fdf4;border:1px solid #bbf7d0;border-radius:10px;
            padding:14px 18px;margin:0 0 16px;">
  <p style="font-size:13px;color:#166534;margin:0;">
    Commission of <strong>{$net}</strong> has been created and is pending approval.
  </p>
</div>
HTML;
    }

    $dashboardUrl = $roleLabel === 'sales_exec'
        ? SITE_URL . '/app/exec/leads.php'
        : SITE_URL . '/app/broker/earnings.php';

    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#15803d;margin:0 0 8px;">
  Deal closed ✓
</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 8px;">
  Hi {$name},
</p>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 16px;">
  The deal on the <strong>{$carLabel}</strong> with <strong>{$buyerName}</strong> has been marked closed.
</p>
{$earningsBlock}
<a href="{$dashboardUrl}" style="display:inline-block;background:#0f4c9e;color:#fff;
   font-size:15px;font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">
  View details →
</a>
HTML;

    return sendEmail($to, "Deal closed — {$carLabel}", $body);
}


// ============================================================
// COMMISSION INVOICE  (D-08)
//
// Sends invoice to dealer when a deal is closed.
// Invoice format: sequential INV-{YYYY}-{zero-padded commission id}
// No PDF for MVP — HTML email only.
//
// $dealer     — must have: email, company_name
// $lead       — must have: uuid, buyer_name, car_make, car_model, car_year, car_price
// $commission — must have: id, gross_amount, platform_fee, net_amount
// ============================================================

/**
 * Send a commission invoice to the dealer on deal close.
 *
 * @param array $dealer
 * @param array $lead
 * @param array $commission
 */
function sendDealerCommissionInvoice(
    array $dealer,
    array $lead,
    array $commission
): bool {
    $to          = $dealer['email'];
    $companyName = htmlspecialchars($dealer['company_name'] ?? 'Your Dealership');

    $prefix      = getPlatformConfig('invoice_number_prefix', 'INV');
    $invoiceNum  = $prefix . '-' . date('Y') . '-' . str_pad((string)($commission['id'] ?? 0), 5, '0', STR_PAD_LEFT);

    $carLabel    = htmlspecialchars(
        ($lead['car_year']  ?? '') . ' ' .
        ($lead['car_make']  ?? '') . ' ' .
        ($lead['car_model'] ?? '')
    );
    $buyerName   = htmlspecialchars($lead['buyer_name'] ?? '—');
    $leadRef     = $lead['uuid']        ?? '—';
    $gross       = 'R ' . number_format((float)($commission['gross_amount']  ?? 0), 2);
    $fee         = 'R ' . number_format((float)($commission['platform_fee']  ?? 0), 2);
    $net         = 'R ' . number_format((float)($commission['net_amount']    ?? 0), 2);
    // 4a: network bonus (part of the gross) shown as its own line
    $bonusAmt    = (float) ($commission['network_bonus'] ?? 0);
    $bonusRow    = $bonusAmt > 0
        ? '<tr style="border-bottom:1px solid #e2e8f0;"><td style="padding:6px 16px 10px 32px;font-size:12px;color:#64748b;">'
          . 'incl. network bonus (your broker network)</td><td style="padding:6px 16px 10px;font-size:12px;font-family:monospace;'
          . 'text-align:right;color:#64748b;">R ' . number_format($bonusAmt, 2) . '</td></tr>'
        : '';
    $salePrice   = isset($lead['car_price'])
        ? 'R ' . number_format((float)$lead['car_price'], 2)
        : '—';
    // A platform sale (lead with no broker): the full commission is due to
    // SalesDesk, so there is no broker share and no fee line to show.
    $isPlatform  = !empty($commission['is_platform']);
    $grossLabel  = $isPlatform ? 'Commission (platform sale, no broker)' : 'Broker commission (gross)';
    $feeRow      = $isPlatform ? '' : <<<HTML
  <tr style="border-bottom:1px solid #e2e8f0;">
    <td style="padding:10px 16px;font-size:13px;color:#475569;">SalesDesk platform fee</td>
    <td style="padding:10px 16px;font-size:13px;font-family:monospace;text-align:right;
               color:#dc2626;">&minus; {$fee}</td>
  </tr>
HTML;

    $today       = date('d F Y');

    // Our account (includes/bank_details.php) and the dealership's account number as the reference (0079).
    require_once __DIR__ . '/account_payments.php';
    $orgOf = $pdoRef = null;
    if (!empty($commission['id'])) {
        $pdoRef = Database::getInstance()->prepare('SELECT d.organization_id, c.dealer_paid_at FROM commissions c JOIN dealers d ON d.id = c.dealer_id WHERE c.id = ?');
        $pdoRef->execute([(int) $commission['id']]);
        $orgOf = $pdoRef->fetch() ?: null;
    }
    $payRef   = $orgOf && $orgOf['organization_id'] ? sdPayReference('organization', (int) $orgOf['organization_id'], $invoiceNum) : $invoiceNum;
    $bankRows = sdBankEmailRows($payRef);
    $payHtml  = !empty($orgOf['dealer_paid_at'])
        ? '<p style="font-size:15px;color:#15803d;font-weight:700;margin:0 0 20px;">Paid from the money on your account. Thank you, there’s nothing to pay.</p>'
        : '<div style="background:#fffbeb;border:1px solid #fde68a;border-radius:10px;padding:14px 18px;margin:0 0 20px;">'
          . '<p style="font-size:13px;font-weight:700;color:#92400e;margin:0 0 8px;">Pay by EFT within 7 days</p>'
          . '<table cellpadding="0" cellspacing="0" style="font-size:13px;">' . $bankRows . '</table></div>';
    // 0043: "Pay now" through Stitch (the dealer signs in and pays on the invoice page). EFT stays below.
    $payOnline = '';
    require_once __DIR__ . '/stitch_payments.php';
    if (sdStitchPaymentsOn() && !empty($commission['id']) && empty($orgOf['dealer_paid_at'])) {
        $payUrl    = htmlspecialchars(SITE_URL . '/app/billing/commission?id=' . (int) $commission['id']);
        $payOnline = '<p style="margin:0 0 16px;"><a href="' . $payUrl . '" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:15px;'
                   . 'font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">Pay now online</a></p>';
    }

    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 4px;">
  Commission Invoice
</h2>
<p style="font-size:13px;color:#94a3b8;margin:0 0 20px;font-family:monospace;">
  {$invoiceNum}
</p>

<!-- Invoice meta -->
<table cellpadding="0" cellspacing="0" width="100%"
       style="font-size:13px;border-collapse:collapse;margin:0 0 20px;">
  <tr>
    <td style="color:#64748b;padding:4px 0;width:40%;">Invoice date</td>
    <td style="color:#1e293b;font-weight:600;">{$today}</td>
  </tr>
  <tr>
    <td style="color:#64748b;padding:4px 0;">Billed to</td>
    <td style="color:#1e293b;font-weight:600;">{$companyName}</td>
  </tr>
  <tr>
    <td style="color:#64748b;padding:4px 0;">Lead reference</td>
    <td style="color:#1e293b;font-family:monospace;font-size:11px;">{$leadRef}</td>
  </tr>
  <tr>
    <td style="color:#64748b;padding:4px 0;">Vehicle</td>
    <td style="color:#1e293b;font-weight:600;">{$carLabel}</td>
  </tr>
  <tr>
    <td style="color:#64748b;padding:4px 0;">Buyer</td>
    <td style="color:#1e293b;">{$buyerName}</td>
  </tr>
  <tr>
    <td style="color:#64748b;padding:4px 0;">Sale price</td>
    <td style="color:#1e293b;">{$salePrice}</td>
  </tr>
</table>

<!-- Commission breakdown -->
<table cellpadding="0" cellspacing="0" width="100%"
       style="border-collapse:collapse;background:#f8faff;border:1px solid #e2e8f0;
              border-radius:10px;overflow:hidden;margin:0 0 20px;">
  <tr style="background:#eff4ff;border-bottom:1px solid #bfdbfe;">
    <td style="padding:10px 16px;font-size:11px;font-weight:700;letter-spacing:.06em;
               text-transform:uppercase;color:#64748b;" colspan="2">
      Commission breakdown
    </td>
  </tr>
  <tr style="border-bottom:1px solid #e2e8f0;">
    <td style="padding:10px 16px;font-size:13px;color:#475569;">{$grossLabel}</td>
    <td style="padding:10px 16px;font-size:13px;font-family:monospace;text-align:right;
               color:#1e293b;">{$gross}</td>
  </tr>
  {$bonusRow}
  {$feeRow}
  <tr style="background:#f0fdf4;">
    <td style="padding:12px 16px;font-size:14px;font-weight:700;color:#1e293b;">
      Amount due to SalesDesk
    </td>
    <td style="padding:12px 16px;font-size:16px;font-family:monospace;font-weight:800;
               text-align:right;color:#0f4c9e;">{$gross}</td>
  </tr>
</table>

{$payOnline}
{$payHtml}

<p style="font-size:13px;color:#94a3b8;line-height:1.6;margin:0;">
  Questions?
  <a href="mailto:accounts@salesdesk.co.za" style="color:#0f4c9e;">accounts@salesdesk.co.za</a>
</p>
HTML;

    return sendEmail(
        $to,
        "Commission Invoice {$invoiceNum} — {$carLabel}",
        $body
    );
}


// ============================================================
// PAYOUT EMAIL HELPERS  (p2, p3)
// ============================================================

/**
 * Notify a broker that their payout has been processed.
 *
 * @param array  $commission  Full commission row from getCommissionById()
 * @param string $reference   EFT reference number entered by admin
 */
function sendPayoutPaidEmail(array $commission, string $reference): bool
{
    $to        = $commission['broker_email'] ?? '';
    if (!$to || !filter_var($to, FILTER_VALIDATE_EMAIL)) return false;

    $brokerName = htmlspecialchars(
        trim(($commission['broker_first'] ?? '') . ' ' . ($commission['broker_last'] ?? ''))
        ?: 'there'
    );
    $carLabel   = htmlspecialchars(
        ($commission['car_year']  ?? '') . ' ' .
        ($commission['car_make']  ?? '') . ' ' .
        ($commission['car_model'] ?? '')
    );
    $gross      = formatZAR((float) ($commission['gross_amount'] ?? 0));
    $fee        = formatZAR((float) ($commission['platform_fee'] ?? 0));
    $net        = formatZAR((float) ($commission['net_amount']   ?? 0));
    $ref        = htmlspecialchars($reference);
    $earningsUrl = SITE_URL . '/app/broker/earnings.php';

    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#15803d;margin:0 0 8px;">
  Commission paid ✓
</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 8px;">
  Hi {$brokerName},
</p>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">
  Your commission for the <strong>{$carLabel}</strong> has been paid via EFT.
</p>

<!-- Payout breakdown -->
<table cellpadding="0" cellspacing="0" width="100%"
       style="border-collapse:collapse;background:#f8faff;border:1px solid #e2e8f0;
              border-radius:10px;overflow:hidden;margin:0 0 20px;">
  <tr style="background:#eff4ff;border-bottom:1px solid #bfdbfe;">
    <td colspan="2" style="padding:10px 16px;font-size:11px;font-weight:700;
                            letter-spacing:.06em;text-transform:uppercase;color:#64748b;">
      Payout summary
    </td>
  </tr>
  <tr style="border-bottom:1px solid #e2e8f0;">
    <td style="padding:10px 16px;font-size:13px;color:#475569;">Gross commission</td>
    <td style="padding:10px 16px;font-size:13px;font-family:monospace;text-align:right;color:#1e293b;">{$gross}</td>
  </tr>
  <tr style="border-bottom:1px solid #e2e8f0;">
    <td style="padding:10px 16px;font-size:13px;color:#475569;">SalesDesk platform fee</td>
    <td style="padding:10px 16px;font-size:13px;font-family:monospace;text-align:right;color:#dc2626;">&minus; {$fee}</td>
  </tr>
  <tr style="background:#f0fdf4;border-bottom:1px solid #bbf7d0;">
    <td style="padding:12px 16px;font-size:14px;font-weight:700;color:#1e293b;">Net paid to you</td>
    <td style="padding:12px 16px;font-size:18px;font-family:monospace;font-weight:800;
               text-align:right;color:#15803d;">{$net}</td>
  </tr>
  <tr>
    <td style="padding:10px 16px;font-size:13px;color:#475569;">EFT reference</td>
    <td style="padding:10px 16px;font-size:13px;font-family:monospace;text-align:right;color:#1e293b;">{$ref}</td>
  </tr>
</table>

<p style="font-size:13px;color:#64748b;line-height:1.6;margin:0 0 18px;">
  Please allow 1–2 business days for the EFT to clear in your account. Contact us at
  <a href="mailto:accounts@salesdesk.co.za" style="color:#0f4c9e;">accounts@salesdesk.co.za</a>
  if the payment hasn't arrived after 3 business days.
</p>

<a href="{$earningsUrl}"
   style="display:inline-block;background:#0f4c9e;color:#fff;font-size:15px;
          font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">
  View earnings →
</a>
HTML;

    return sendEmail($to, "Commission paid — {$net} for {$carLabel}", $body);
}


/**
 * Notify a broker that their payout failed and ask them to check bank details.
 *
 * @param array $commission  Full commission row from getCommissionById()
 */
function sendPayoutFailedEmail(array $commission): bool
{
    $to        = $commission['broker_email'] ?? '';
    if (!$to || !filter_var($to, FILTER_VALIDATE_EMAIL)) return false;

    $brokerName  = htmlspecialchars(
        trim(($commission['broker_first'] ?? '') . ' ' . ($commission['broker_last'] ?? ''))
        ?: 'there'
    );
    $carLabel    = htmlspecialchars(
        ($commission['car_year']  ?? '') . ' ' .
        ($commission['car_make']  ?? '') . ' ' .
        ($commission['car_model'] ?? '')
    );
    $net         = formatZAR((float) ($commission['net_amount'] ?? 0));
    $earningsUrl = SITE_URL . '/app/broker/earnings.php';

    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#dc2626;margin:0 0 8px;">
  Action required — payout unsuccessful
</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 8px;">
  Hi {$brokerName},
</p>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">
  We were unable to process your commission payout of <strong>{$net}</strong> for the
  <strong>{$carLabel}</strong>.
</p>
<div style="background:#fef2f2;border:1px solid #fecaca;border-radius:10px;
            padding:14px 18px;margin:0 0 20px;">
  <p style="font-size:13px;color:#7f1d1d;margin:0;">
    <strong>What to do:</strong> Please verify your banking details in your SalesDesk
    account. Once confirmed, our team will retry the payment within 1 business day.
  </p>
</div>
<a href="{$earningsUrl}"
   style="display:inline-block;background:#0f4c9e;color:#fff;font-size:15px;
          font-weight:600;padding:12px 26px;border-radius:8px;text-decoration:none;">
  Check bank details →
</a>
<p style="font-size:13px;color:#94a3b8;margin:18px 0 0;">
  Questions? Email <a href="mailto:accounts@salesdesk.co.za" style="color:#0f4c9e;">accounts@salesdesk.co.za</a>
  and quote your lead reference.
</p>
HTML;

    return sendEmail($to, "Action required — commission payout failed for {$carLabel}", $body);
}


// ── Internal helper used by mailer helpers ─────────────────
// (Avoids requiring functions.php in mailer to prevent circular deps)
if (!function_exists('getPlatformConfig')) {
    function getPlatformConfig(string $key, string $default = ''): string
    {
        static $cache = [];
        if (!isset($cache[$key])) {
            try {
                $pdo  = Database::getInstance();
                $stmt = $pdo->prepare("SELECT config_value FROM platform_config WHERE config_key = ?");
                $stmt->execute([$key]);
                $row         = $stmt->fetch();
                $cache[$key] = $row ? $row['config_value'] : null;
            } catch (Throwable) {
                $cache[$key] = null;
            }
        }
        return $cache[$key] ?? $default;
    }
}
