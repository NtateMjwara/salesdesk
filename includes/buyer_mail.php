<?php
/**
 * SalesDesk — emails to buyers (buyer experience phase 4): comparison emails and car requests.
 *
 * Buyers have no account, so these emails carry their own footer (why the email came, how to stop it) instead of the
 * account wording, and car-request emails carry one-click unsubscribe headers (RFC 8058).
 *
 * The public forms that trigger an email are limited per hashed IP address (buyer_email_log, 0036), so they can't be
 * used to send spam. No email address is kept for that.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/mailer.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailerException;

/** True once 0036 has created the car request tables. */
function sdBuyerMailReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) Database::getInstance()->query(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'buyer_email_log'"
            )->fetchColumn();
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * May this visitor trigger another email of this kind? At most $perHour per IP address per hour. Records the send
 * when allowed. Before 0036 there is no log, so it allows it (the per-minute API limit still applies).
 */
function sdBuyerEmailAllowed(string $kind, int $perHour): bool
{
    if (!sdBuyerMailReady()) {
        return true;
    }
    $pdo  = Database::getInstance();
    $hash = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0') . '|' . (defined('APP_NAME') ? APP_NAME : 'SalesDesk'));
    $st   = $pdo->prepare("SELECT COUNT(*) FROM buyer_email_log WHERE kind = ? AND ip_hash = ? AND created_at > NOW() - INTERVAL 1 HOUR");
    $st->execute([$kind, $hash]);
    if ((int) $st->fetchColumn() >= $perHour) {
        return false;
    }
    $pdo->prepare("INSERT INTO buyer_email_log (kind, ip_hash, created_at) VALUES (?, ?, NOW())")->execute([$kind, $hash]);
    // Keep the log short: a day is plenty for hourly limits.
    if (random_int(1, 50) === 1) {
        $pdo->exec("DELETE FROM buyer_email_log WHERE created_at < NOW() - INTERVAL 1 DAY");
    }
    return true;
}

/**
 * Send an email to a buyer. $footer explains why they got it; $unsubscribeUrl (one-click POST endpoint) adds the
 * List-Unsubscribe headers mail apps turn into their own button.
 */
function sdBuyerMail(string $to, string $subject, string $bodyHtml, string $footer, ?string $unsubscribeUrl = null, ?string $altExtra = null): bool
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return false;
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
        $mail->setFrom(SMTP_FROM, SMTP_FROM_NAME);
        $mail->addAddress($to);
        if ($unsubscribeUrl) {
            $mail->addCustomHeader('List-Unsubscribe', '<' . $unsubscribeUrl . '>');
            $mail->addCustomHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        }
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body    = emailLayout(htmlspecialchars($subject, ENT_QUOTES, 'UTF-8'), $bodyHtml, $footer);
        $text = strip_tags(str_replace(['<br>', '</tr>', '<p', '</p>', '</li>', '<div', '</div>', '</h1>', '</td>'], ["\n", "\n\n", "\n\n<p", "\n\n", "\n", "\n<div", "", "\n\n", "  "], $bodyHtml));
        $text = preg_replace(["/[ \t]+\n/", "/\n[ \t]+/", "/\n{3,}/"], ["\n", "\n", "\n\n"], html_entity_decode($text, ENT_QUOTES, 'UTF-8'));
        $mail->AltBody = trim($text)
                       . ($altExtra ? "\n\n" . $altExtra : '');
        $mail->send();
        return true;
    } catch (MailerException $ex) {
        error_log('[SalesDesk buyer mail] ' . $mail->ErrorInfo);
        return false;
    } catch (Throwable $ex) {
        error_log('[SalesDesk buyer mail] ' . $ex->getMessage());
        return false;
    }
}

/** Absolute site URL for a path. */
function sdSiteUrl(string $path): string
{
    return rtrim(defined('SITE_URL') ? (string) SITE_URL : 'https://salesdesk.co.za', '/') . $path;
}
