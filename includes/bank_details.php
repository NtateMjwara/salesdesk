<?php
/**
 * SalesDesk — our own bank account: what every invoice asks people to pay into (28 Dec 2026)
 * Spec: docs/decisions/manual-payments.md, "Banking details".
 *
 *   sdBankDetails() is the only place invoices, emails and pages read it from:
 *     1. what a superadmin saved in Admin → Payments → Banking details (platform_config salesdesk_bank_*);
 *     2. else the built-in account in includes/bank.config.php (server only, never in git: the repository can be public);
 *     3. else null, and invoices ask people to contact SalesDesk for the details.
 *   The FNB account 62000000000 that database update 0005 put in as a placeholder never counts as real.
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

const SD_BANK_PLACEHOLDER = '62000000000';

/** field => [platform_config key, label, longest]. */
const SD_BANK_FIELDS = [
    'bank'    => ['salesdesk_bank_name',    'Bank',           60],
    'holder'  => ['salesdesk_bank_holder',  'Account holder', 100],
    'account' => ['salesdesk_bank_account', 'Account number', 20],
    'branch'  => ['salesdesk_bank_branch',  'Branch code',    10],
    'type'    => ['salesdesk_bank_type',    'Account type',   60],
    'swift'   => ['salesdesk_bank_swift',   'SWIFT code',     11],
];

/** The account built in on the server (includes/bank.config.php), or null. */
function sdBankBuiltIn(): ?array
{
    static $built = false;
    if ($built === false) {
        $built = null;
        $file  = __DIR__ . '/bank.config.php';
        if (is_file($file)) {
            try {
                $in = include $file;
                if (is_array($in) && !empty($in['account']) && !empty($in['bank'])) {
                    $built = [];
                    foreach (array_keys(SD_BANK_FIELDS) as $k) {
                        $built[$k] = trim((string) ($in[$k] ?? ''));
                    }
                }
            } catch (Throwable $e) {
                error_log('[SalesDesk bank details] ' . $e->getMessage());
            }
        }
    }
    return $built;
}

/** The account saved in the admin portal, or null when none has been. */
function sdBankSaved(): ?array
{
    $acct = trim(getPlatformConfig('salesdesk_bank_account', ''));
    if ($acct === '' || $acct === SD_BANK_PLACEHOLDER) {
        return null;
    }
    $out = [];
    foreach (SD_BANK_FIELDS as $k => [$key]) {
        $out[$k] = trim(getPlatformConfig($key, ''));
    }
    return $out;
}

/** @return array{bank:string,holder:string,account:string,branch:string,type:string,swift:string}|null */
function sdBankDetails(): ?array
{
    return sdBankSaved() ?? sdBankBuiltIn();
}

/** The name on our invoices. */
function sdBankHolder(): string
{
    $b = sdBankDetails();
    return $b && $b['holder'] !== '' ? $b['holder'] : 'SalesDesk (Pty) Ltd';
}

/** Label => value lines for an invoice, in order, with the payer's reference last. [] when we have no account yet. */
function sdBankLines(string $reference = ''): array
{
    $b = sdBankDetails();
    if (!$b) {
        return [];
    }
    $out = [];
    foreach (['bank', 'holder', 'account', 'branch', 'type'] as $k) {
        if ($b[$k] !== '') {
            $out[SD_BANK_FIELDS[$k][1]] = $b[$k];
        }
    }
    if ($reference !== '') {
        $out['Reference'] = $reference;
    }
    return $out;
}

/** The same lines as table rows for an email. */
function sdBankEmailRows(string $reference = ''): string
{
    $lines = sdBankLines($reference);
    if (!$lines) {
        return '<tr><td style="color:#1e293b;">Email support@salesdesk.co.za for our banking details.</td></tr>';
    }
    $html = '';
    foreach ($lines as $k => $v) {
        $mono  = in_array($k, ['Account number', 'Branch code', 'Reference'], true) ? 'font-family:monospace;' : '';
        $html .= '<tr><td style="color:#64748b;padding:2px 16px 2px 0;">' . htmlspecialchars($k) . '</td><td style="color:#1e293b;' . $mono
            . ($k === 'Reference' ? 'font-weight:700;' : '') . '">' . htmlspecialchars($v) . '</td></tr>';
    }
    return $html;
}

/**
 * A superadmin changes where customers pay. Every superadmin is told, in the portal and by email, because a changed
 * bank account is what a thief would want. The page asks for a step-up code first.
 *
 * @return array{0:bool,1:string}
 */
function sdBankSave(array $in, int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can change SalesDesk’s banking details.'];
    }
    $new = [];
    foreach (SD_BANK_FIELDS as $k => [, , $max]) {
        $new[$k] = mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) ($in[$k] ?? ''))), 0, $max);
    }
    $new['account'] = (string) preg_replace('/\D/', '', $new['account']);
    $new['branch']  = (string) preg_replace('/\D/', '', $new['branch']);
    $new['swift']   = strtoupper((string) preg_replace('/\s/', '', $new['swift']));
    if ($new['bank'] === '' || $new['holder'] === '') {
        return [false, 'Enter the bank and the account holder.'];
    }
    if (!preg_match('/^\d{7,16}$/', $new['account']) || $new['account'] === SD_BANK_PLACEHOLDER) {
        return [false, 'Enter the account number, digits only.'];
    }
    if (!preg_match('/^\d{5,6}$/', $new['branch'])) {
        return [false, 'Enter the 5 or 6 digit branch code.'];
    }
    if ($new['swift'] !== '' && !preg_match('/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/', $new['swift'])) {
        return [false, 'A SWIFT code has 8 or 11 letters and numbers. Leave it empty if you’re not sure.'];
    }
    $old = sdBankDetails();
    if ($old == $new) {
        return [true, 'Nothing changed.'];
    }
    $st = Database::getInstance()->prepare("INSERT INTO platform_config (config_key, config_value, updated_by) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE config_value = VALUES(config_value), updated_by = VALUES(updated_by)");
    foreach (SD_BANK_FIELDS as $k => [$key]) {
        $st->execute([$key, $new[$k], $actorId]);
    }
    sdPlatformConfigForget();
    sdBankChanged($old, $new, $actorId);
    return [true, 'Banking details saved. Every invoice, new or already sent, now shows this account when it’s opened.'];
}

/** Go back to the built-in account. */
function sdBankUseBuiltIn(int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can change SalesDesk’s banking details.'];
    }
    $built = sdBankBuiltIn();
    if (!$built) {
        return [false, 'There’s no built-in account on this server (includes/bank.config.php).'];
    }
    $old = sdBankSaved();
    if (!$old) {
        return [true, 'The built-in account is already in use.'];
    }
    $st = Database::getInstance()->prepare("UPDATE platform_config SET config_value = '', updated_by = ? WHERE config_key = ?");
    foreach (SD_BANK_FIELDS as [$key]) {
        $st->execute([$actorId, $key]);
    }
    sdPlatformConfigForget();
    sdBankChanged($old, $built, $actorId);
    return [true, 'Back on the built-in account.'];
}

/** Audit the change (last 4 digits only) and tell every superadmin. */
function sdBankChanged(?array $old, array $new, int $actorId): void
{
    $short = static fn(?array $b): ?array => $b ? ['bank' => $b['bank'], 'holder' => $b['holder'], 'account' => '···' . substr($b['account'], -4), 'branch' => $b['branch']] : null;
    writeAuditLog('bank_details.changed', 'platform', 0, $short($old), $short($new), $actorId);
    try {
        require_once __DIR__ . '/plan_grace.php';
        require_once __DIR__ . '/mailer.php';
        $pdo = Database::getInstance();
        $who = $pdo->prepare('SELECT email FROM users WHERE id = ?');
        $who->execute([$actorId]);
        $by   = (string) $who->fetchColumn();
        $text = 'Customers are now asked to pay into ' . $new['bank'] . ' account ···' . substr($new['account'], -4) . ' (' . $new['holder'] . '). Changed by ' . $by . '. '
              . 'If you didn’t expect this, check Admin → Payments → Banking details now.';
        foreach (sdGraceSuperadminIds() as $sa) {
            sdGraceNotifyUser($sa, 'SalesDesk’s banking details were changed', $text, '/app/admin/banking');
            $who->execute([$sa]);
            sendEmail((string) $who->fetchColumn(), 'SalesDesk’s banking details were changed',
                '<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 12px;">Banking details changed</h2><p style="font-size:15px;color:#475569;line-height:1.65;">'
                . htmlspecialchars($text) . '</p>');
        }
    } catch (Throwable $e) {
        error_log('[SalesDesk bank details] notify: ' . $e->getMessage());
    }
}
