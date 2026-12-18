<?php
/**
 * SalesDesk — the contact page (/contact) and its message form (0068, docs/decisions/contact-page.md).
 *
 * Decided by Sfiso (18 Dec 2026):
 *   - One public contact page: WhatsApp 064 206 3598, support@salesdesk.co.za, the Midrand office (by appointment
 *     only; also the registered address), hours Mon–Fri 08:00–17:00 and Sat 09:00–14:00 (WhatsApp the same).
 *   - A message form. Each message is saved and shown in Admin → Communications → Contact form, and emailed to
 *     support@. The team answers by email (senders have no account) and marks it replied.
 *   - Messages are kept 12 months, then deleted (the hourly Communications job, sdContactCleanupOld()).
 *   - Signed-in brokers, dealer principals and sales execs are sent to their Messages inbox instead (0066), so their
 *     conversation stays in one place.
 *   - Car questions belong on the car's page (the enquiry is the lead, it goes to the dealership): the form says so when
 *     a buyer picks "A car I'm interested in". SalesDesk's WhatsApp is for help with SalesDesk, not for cars.
 *
 * Spam: a hidden field people never fill in, a minimum time to fill the form in, 3 messages an hour and 6 a day from
 * one connection (IP address kept only in scrambled form), and the per-minute API limit. No CAPTCHA (third-party
 * cookies; the cookie policy has Strictly necessary and Functional only).
 *
 * Works before 0068 has run: the message is emailed to the team (and the sender gets their copy) but not saved.
 * Mutating functions return [bool $ok, string $message, ...].
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/messages.php';   // sdMsgCleanBody(), and comms.php (emails, sdCommsCanUse())

/** The details the page shows. */
const SD_CONTACT = [
    'whatsapp_display' => '064 206 3598',
    'whatsapp_intl'    => '27642063598',          // wa.me/{number}
    'phone_e164'       => '+27642063598',
    'email'            => 'support@salesdesk.co.za',
    'street'           => 'Cnr Brand Road & Swart Drive',
    'area'             => 'President Park AH',
    'city'             => 'Midrand',
    'postal_code'      => '1685',
    'province'         => 'Gauteng',
    'maps_query'       => 'Cnr Brand Road & Swart Drive, President Park AH, Midrand, 1685',
];

/** Opening hours, South African time. ISO day (1 = Monday … 7 = Sunday) => [opens, closes]. Public holidays: closed. */
const SD_CONTACT_HOURS = [
    1 => ['08:00', '17:00'],
    2 => ['08:00', '17:00'],
    3 => ['08:00', '17:00'],
    4 => ['08:00', '17:00'],
    5 => ['08:00', '17:00'],
    6 => ['09:00', '14:00'],
];

/** "I am" on the form. */
const SD_CONTACT_ROLES = [
    'buyer'  => 'Buying a car',
    'broker' => 'A broker',
    'dealer' => 'A dealership',
    'other'  => 'Something else',
];

/** What each kind of sender can write about. The first is the default. */
const SD_CONTACT_CAR   = 'A car I’m interested in';
const SD_CONTACT_VISIT = 'Book an office visit';
const SD_CONTACT_SUBJECTS = [
    'buyer'  => [SD_CONTACT_CAR, 'No reply to my enquiry', 'Help finding a car', 'My personal information (POPIA)', 'Something else'],
    'broker' => ['Joining SalesDesk', 'My desk', 'Leads and clients', 'Commission and payouts', 'Something else'],
    'dealer' => ['Listing our stock', 'Importing our cars automatically', 'Leads and sales execs', 'Invoices and payments', 'Something else'],
    'other'  => [SD_CONTACT_VISIT, 'Partnerships', 'Media and press', 'Something else'],
];

const SD_CONTACT_BODY_MAX  = 4000;
const SD_CONTACT_BODY_MIN  = 10;
const SD_CONTACT_PER_HOUR  = 3;     // from one connection
const SD_CONTACT_PER_DAY   = 6;
const SD_CONTACT_MIN_SECONDS = 3;   // a person takes longer than this to fill the form in

/** How long a message is kept after it was sent (Sfiso, 18 Dec 2026; POPIA). Then it is deleted. */
const SD_CONTACT_KEEP_MONTHS = 12;

/** Where contact form messages are emailed. Override in includes/config.php. */
defined('SD_CONTACT_TEAM_INBOX') || define('SD_CONTACT_TEAM_INBOX', SD_CONTACT['email']);

/** The inbox views: key => [label, WHERE]. */
const SD_CONTACT_VIEWS = [
    'new'     => ['Needs a reply', "c.status = 'new'"],
    'replied' => ['Replied', "c.status = 'replied'"],
    'closed'  => ['Closed', "c.status = 'closed'"],
    'all'     => ['All', '1 = 1'],
];


// ============================================================
// READINESS, DETAILS, HOURS
// ============================================================

/** True once 0068 has run. */
function sdContactReady(): bool
{
    try {
        return sdSchemaHasTables('contact_messages');
    } catch (Throwable) {
        return false;
    }
}

/** "https://wa.me/27642063598?text=…" */
function sdContactWhatsAppUrl(string $text = 'Hi SalesDesk, '): string
{
    return 'https://wa.me/' . SD_CONTACT['whatsapp_intl'] . ($text !== '' ? '?text=' . rawurlencode($text) : '');
}

/** "Cnr Brand Road & Swart Drive, President Park AH, Midrand, 1685" */
function sdContactAddressLine(): string
{
    $c = SD_CONTACT;
    return $c['street'] . ', ' . $c['area'] . ', ' . $c['city'] . ', ' . $c['postal_code'];
}

function sdContactMapsUrl(): string
{
    return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode(SD_CONTACT['maps_query']);
}

function sdContactDirectionsUrl(): string
{
    return 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode(SD_CONTACT['maps_query']);
}

/** Easter Sunday (Gregorian, anonymous algorithm), so the page doesn't depend on the calendar extension. */
function sdContactEaster(int $y): DateTimeImmutable
{
    $a = $y % 19; $b = intdiv($y, 100); $c = $y % 100; $d = intdiv($b, 4); $e = $b % 4;
    $f = intdiv($b + 8, 25); $g = intdiv($b - $f + 1, 3); $h = (19 * $a + $b - $d - $g + 15) % 30;
    $i = intdiv($c, 4); $k = $c % 4; $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
    $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $month = intdiv($h + $l - 7 * $m + 114, 31);
    $day   = (($h + $l - 7 * $m + 114) % 31) + 1;
    return new DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $month, $day), new DateTimeZone('Africa/Johannesburg'));
}

/**
 * South African public holidays in a year, 'Y-m-d' => name (Public Holidays Act: one that falls on a Sunday moves to
 * the Monday). One-off holidays the President declares aren't known in advance: add them to $extra in config if needed.
 */
function sdContactHolidays(int $y): array
{
    $fixed = [
        '01-01' => 'New Year’s Day', '03-21' => 'Human Rights Day', '04-27' => 'Freedom Day', '05-01' => 'Workers’ Day',
        '06-16' => 'Youth Day', '08-09' => 'National Women’s Day', '09-24' => 'Heritage Day',
        '12-16' => 'Day of Reconciliation', '12-25' => 'Christmas Day', '12-26' => 'Day of Goodwill',
    ];
    $out = [];
    foreach ($fixed as $md => $name) {
        $out["{$y}-{$md}"] = $name;
    }
    $easter = sdContactEaster($y);
    $out[$easter->modify('-2 days')->format('Y-m-d')] = 'Good Friday';
    $out[$easter->modify('+1 day')->format('Y-m-d')]  = 'Family Day';
    foreach ($out as $date => $name) {
        if ((int) date('N', strtotime($date)) === 7) {
            $mon = date('Y-m-d', strtotime($date . ' +1 day'));
            $out[$mon] = $out[$mon] ?? $name . ' (observed)';
        }
    }
    foreach ((defined('SD_CONTACT_EXTRA_HOLIDAYS') ? (array) SD_CONTACT_EXTRA_HOLIDAYS : []) as $date => $name) {
        if (str_starts_with((string) $date, (string) $y)) {
            $out[(string) $date] = (string) $name;
        }
    }
    return $out;
}

/** [opens, closes] on a date, or null when closed (Sunday, a public holiday). */
function sdContactHoursOn(DateTimeImmutable $day): ?array
{
    $hol = sdContactHolidays((int) $day->format('Y'));
    if (isset($hol[$day->format('Y-m-d')])) {
        return null;
    }
    return SD_CONTACT_HOURS[(int) $day->format('N')] ?? null;
}

/**
 * Open now? ['open' => bool, 'text' => "Open now · until 17:00" | "Closed now · we open tomorrow at 08:00"].
 * $now is for tests; South African time.
 */
function sdContactOpenStatus(?DateTimeImmutable $now = null): array
{
    $tz  = new DateTimeZone('Africa/Johannesburg');
    $now = ($now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);
    $hm  = $now->format('H:i');
    $today = sdContactHoursOn($now);
    if ($today && $hm >= $today[0] && $hm < $today[1]) {
        return ['open' => true, 'text' => 'Open now · until ' . $today[1]];
    }
    $holidays = sdContactHolidays((int) $now->format('Y'));
    $why = isset($holidays[$now->format('Y-m-d')]) ? 'Closed today for ' . $holidays[$now->format('Y-m-d')] : 'Closed now';
    for ($i = 0; $i < 14; $i++) {
        $day = $now->modify('+' . $i . ' days')->setTime(0, 0);
        $h   = sdContactHoursOn($day);
        if (!$h || ($i === 0 && $hm >= $h[0])) {
            continue;
        }
        $when = $i === 0 ? 'today' : ($i === 1 ? 'tomorrow' : 'on ' . $day->format('l'));
        return ['open' => false, 'text' => $why . ' · we open ' . $when . ' at ' . $h[0]];
    }
    return ['open' => false, 'text' => $why];
}


// ============================================================
// THE FORM
// ============================================================

/** The sender's IP address, scrambled (never kept as it is). */
function sdContactIpHash(): string
{
    return hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0') . '|contact|' . (defined('APP_NAME') ? APP_NAME : 'SalesDesk'));
}

/** A role and subject that exist (an unknown subject becomes the role's first). @return array{0:string,1:string} */
function sdContactRoleSubject(string $role, string $subject): array
{
    $role = array_key_exists($role, SD_CONTACT_ROLES) ? $role : 'buyer';
    if (in_array($subject, SD_CONTACT_SUBJECTS[$role], true)) {
        return [$role, $subject];
    }
    foreach (SD_CONTACT_SUBJECTS as $r => $list) {
        if (in_array($subject, $list, true)) {
            return [$r, $subject];
        }
    }
    return [$role, SD_CONTACT_SUBJECTS[$role][0]];
}

/**
 * Check what was sent. Returns [clean values, errors by field].
 * @return array{0:array<string,mixed>,1:array<string,string>}
 */
function sdContactClean(array $in): array
{
    $err = [];
    [$role, $subject] = sdContactRoleSubject((string) ($in['role'] ?? ''), (string) ($in['subject'] ?? ''));
    $one  = static fn(string $k, int $max): string => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($in[$k] ?? '')) ?? ''), 0, $max);
    $name  = $one('name', 100);
    $email = mb_strtolower($one('email', 190));
    $phone = $one('phone', 30);
    $when  = $subject === SD_CONTACT_VISIT ? $one('visit_when', 100) : '';
    $body  = sdMsgCleanBody((string) ($in['body'] ?? ''));

    if (mb_strlen($name) < 2) {
        $err['name'] = 'Please add your name.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $err['email'] = 'Please add an email address we can reply to.';
    }
    if ($phone !== '') {
        $digits = preg_replace('/\D/', '', $phone) ?? '';
        if (!preg_match('/^[0-9+()\-\s]+$/', $phone) || strlen($digits) < 9 || strlen($digits) > 15) {
            $err['phone'] = 'That doesn’t look like a phone number. Leave it empty if you’d rather not give one.';
        }
    }
    if (mb_strlen($body) < SD_CONTACT_BODY_MIN) {
        $err['body'] = 'Tell us a little more, so we can help.';
    } elseif (mb_strlen($body) > SD_CONTACT_BODY_MAX) {
        $err['body'] = 'A message can be at most ' . number_format(SD_CONTACT_BODY_MAX, 0, '.', ' ') . ' characters.';
    }
    if (empty($in['consent'])) {
        $err['consent'] = 'Please tick the box so we can reply.';
    }
    return [compact('role', 'subject', 'name', 'email', 'phone', 'when', 'body'), $err];
}

/** Has this connection sent too many? Returns the reason, or null. */
function sdContactLimit(): ?string
{
    $wait = 'You’ve sent a few messages already. Please try again later, or WhatsApp us on ' . SD_CONTACT['whatsapp_display'] . '.';
    if (!sdContactReady()) {
        // Before 0068 there's no table to count in: count this browser's messages instead.
        $sent = array_filter((array) ($_SESSION['contact_sent_at'] ?? []), static fn($t) => (int) $t > time() - 3600);
        return count($sent) >= SD_CONTACT_PER_HOUR ? $wait : null;
    }
    $st = Database::getInstance()->prepare("SELECT
            SUM(created_at > NOW() - INTERVAL 1 HOUR), COUNT(*)
        FROM contact_messages WHERE ip_hash = ? AND created_at > NOW() - INTERVAL 1 DAY");
    $st->execute([sdContactIpHash()]);
    [$hour, $day] = array_map('intval', (array) $st->fetch(PDO::FETCH_NUM));
    return ($hour >= SD_CONTACT_PER_HOUR || $day >= SD_CONTACT_PER_DAY) ? $wait : null;
}

/**
 * A message from the form: check it, save it (once 0068 has run), email the team and send the sender their copy.
 * $userId: the signed-in person, if any. Returns [ok, message, errors, clean values].
 *
 * @return array{0:bool,1:string,2:array<string,string>,3:array<string,mixed>}
 */
function sdContactSubmit(array $in, ?int $userId = null): array
{
    [$v, $err] = sdContactClean($in);
    if ($err) {
        return [false, 'Please check the highlighted fields.', $err, $v];
    }
    if ($why = sdContactLimit()) {
        return [false, $why, [], $v];
    }

    $id = 0;
    if (sdContactReady()) {
        $pdo = Database::getInstance();
        $pdo->prepare("INSERT INTO contact_messages (role, subject, name, email, phone, visit_when, body, user_id, ip_hash, created_at)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())")
            ->execute([$v['role'], $v['subject'], $v['name'], $v['email'], $v['phone'] !== '' ? $v['phone'] : null,
                $v['when'] !== '' ? $v['when'] : null, $v['body'], $userId ?: null, sdContactIpHash()]);
        $id = (int) $pdo->lastInsertId();
        // Never the sender's details or words in the audit log: only that a message came in, and what it's about.
        writeAuditLog('contact.message_received', 'contact_message', $id, null, ['role' => $v['role'], 'subject' => $v['subject']], $userId ?: null);
    } else {
        $_SESSION['contact_sent_at'] = array_merge((array) ($_SESSION['contact_sent_at'] ?? []), [time()]);
    }

    // The team mailbox: replying to this email answers the sender.
    if (filter_var(SD_CONTACT_TEAM_INBOX, FILTER_VALIDATE_EMAIL)) {
        [$subject, $html, $text] = sdContactEmailToTeam($v, $id);
        [$ok, $mailErr] = sdCommsMail(SD_CONTACT_TEAM_INBOX, $subject, $html, $text, null, [$v['email'], $v['name']]);
        if (!$ok) {
            error_log('[SalesDesk contact] team email failed for message ' . $id . ': ' . $mailErr);
            if ($id === 0) {
                return [false, 'Your message couldn’t be sent just now. Please email ' . SD_CONTACT['email'] . ' or WhatsApp us on ' . SD_CONTACT['whatsapp_display'] . '.', [], $v];
            }
        }
    }
    // The sender's copy.
    [$subject, $html, $text] = sdContactEmailToSender($v);
    [$ok, $mailErr] = sdCommsMail($v['email'], $subject, $html, $text);
    if (!$ok) {
        error_log('[SalesDesk contact] copy to sender failed for message ' . $id . ': ' . $mailErr);
    }
    return [true, 'Message sent', [], $v];
}


// ============================================================
// EMAILS
// ============================================================

/** "Thandi" from "Thandi Mokoena". */
function sdContactFirstName(string $name): string
{
    return (string) (preg_split('/\s+/u', trim($name))[0] ?? '');
}

/** Hours as one line, e.g. "Mon–Fri 08:00–17:00, Sat 09:00–14:00". */
function sdContactHoursLine(): string
{
    return 'Mon–Fri ' . SD_CONTACT_HOURS[1][0] . '–' . SD_CONTACT_HOURS[1][1] . ', Sat ' . SD_CONTACT_HOURS[6][0] . '–' . SD_CONTACT_HOURS[6][1];
}

/** The email to the team mailbox. Returns [subject, html, text]. */
function sdContactEmailToTeam(array $v, int $id): array
{
    $role    = SD_CONTACT_ROLES[$v['role']] ?? $v['role'];
    $subject = 'Contact form: ' . $v['subject'] . ' (' . $v['name'] . ')';
    $rows = [
        ['From', $v['name'] . ' <' . $v['email'] . '>'],
        ['They are', $role],
    ];
    if ($v['phone'] !== '') {
        $rows[] = ['Phone', $v['phone']];
    }
    if ($v['when'] !== '') {
        $rows[] = ['Preferred visit time', $v['when']];
    }
    $table = '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:0 0 14px;font-size:14px;line-height:1.6;color:#334155;">';
    foreach ($rows as [$k, $val]) {
        $table .= '<tr><td style="padding:0 14px 2px 0;color:#64748b;white-space:nowrap;vertical-align:top;">' . sdCommsE($k) . '</td><td style="padding:0 0 2px;">' . sdCommsE($val) . '</td></tr>';
    }
    $table .= '</table>';
    $link = $id > 0 ? SITE_URL . '/app/admin/comms-contact-view?id=' . $id : '';
    $sections = sdCommsSection(sdCommsHeadingHtml('Contact form', $v['subject']) . $table . sdMsgQuoteHtml($v['body']), '0 32px 8px')
        . sdCommsSection($link !== ''
            ? sdCommsButtonHtml('Open in SalesDesk', $link, 'Reply to this email to answer ' . sdCommsE(sdContactFirstName($v['name'])) . ', then mark it replied in Admin → Communications → Contact form.')
            : '<p style="margin:0 0 16px;font-size:13px;line-height:1.6;color:#64748b;">Reply to this email to answer. (Database update 0068 hasn’t run, so this message isn’t saved in SalesDesk.)</p>', '0 32px 24px');
    $footer = sdCommsFooterLine('Sent from the contact page on ' . sdCommsE((string) (parse_url(SITE_URL, PHP_URL_HOST) ?: 'salesdesk.co.za')) . '. Deleted from SalesDesk after ' . SD_CONTACT_KEEP_MONTHS . ' months.');
    $html = sdCommsEmailShell($subject, sdMsgExcerpt($v['body'], 110), $sections, $footer);
    $text = "Contact form: {$v['subject']}\n\n";
    foreach ($rows as [$k, $val]) {
        $text .= "{$k}: {$val}\n";
    }
    $text .= "\n{$v['body']}\n\n" . ($link !== '' ? "Reply to this email to answer, then mark it replied: {$link}\n" : "Reply to this email to answer.\n");
    return [$subject, $html, $text];
}

/** The sender's copy. Returns [subject, html, text]. */
function sdContactEmailToSender(array $v): array
{
    $first   = sdContactFirstName($v['name']);
    $subject = 'We’ve got your message';
    $visit   = $v['subject'] === SD_CONTACT_VISIT;
    $intro   = 'Thanks for writing to SalesDesk. A real person on our team will reply to this address within one working day ('
             . sdContactHoursLine() . ').';
    $visitTx = 'We’ll confirm a time for your visit by email. Visits are by appointment only, so please wait for our confirmation before you come in.';
    $sections = sdCommsSection(sdCommsHeadingHtml('Message received', $subject)
            . '<p style="margin:0 0 14px;font-size:16px;line-height:1.6;color:#334155;">' . ($first !== '' ? 'Hi ' . sdCommsE($first) . ', ' : '') . sdCommsE($intro) . '</p>'
            . ($visit ? '<p style="margin:0 0 14px;font-size:16px;line-height:1.6;color:#334155;">' . sdCommsE($visitTx) . '</p>' : '')
            . '<p style="margin:0 0 8px;font-size:14px;color:#64748b;">What you sent us, about “' . sdCommsE($v['subject']) . '”:</p>'
            . sdMsgQuoteHtml($v['body']), '0 32px 8px')
        . sdCommsSection('<p style="margin:0 0 16px;font-size:15px;line-height:1.6;color:#334155;">Need us sooner? WhatsApp us on <a href="'
            . sdCommsE(sdContactWhatsAppUrl('')) . '" style="color:#0f4c9e;">' . sdCommsE(SD_CONTACT['whatsapp_display']) . '</a>, or just reply to this email.</p>', '0 32px 8px')
        . sdCommsSignatureSection('The SalesDesk team');
    $footer = sdCommsFooterLine('You’re getting this because you sent us a message on the SalesDesk contact page. We keep your message for '
        . SD_CONTACT_KEEP_MONTHS . ' months, then delete it. <a href="' . sdCommsE(SITE_URL . '/privacy') . '" style="color:#64748b;">Privacy policy</a>');
    $html = sdCommsEmailShell($subject, 'Thanks for writing to SalesDesk. We’ll reply within one working day.', $sections, $footer);
    $text = ($first !== '' ? "Hi {$first},\n\n" : '') . $intro . "\n\n" . ($visit ? $visitTx . "\n\n" : '')
        . "What you sent us, about \"{$v['subject']}\":\n\n{$v['body']}\n\nNeed us sooner? WhatsApp us on " . SD_CONTACT['whatsapp_display'] . ", or just reply to this email.\n\n"
        . sdCommsSignatureText() . "\n\n--\nYou're getting this because you sent us a message on the SalesDesk contact page. We keep your message for "
        . SD_CONTACT_KEEP_MONTHS . " months, then delete it.\n";
    return [$subject, $html, $text];
}


// ============================================================
// THE TEAM'S INBOX (Admin → Communications → Contact form)
// ============================================================

/** WHERE for a view and a search. @return array{0:string,1:array} */
function sdContactInboxWhere(string $view, string $q): array
{
    $where  = [(SD_CONTACT_VIEWS[$view] ?? SD_CONTACT_VIEWS['new'])[1]];
    $params = [];
    $q = trim(mb_substr($q, 0, 80));
    if ($q !== '') {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
        $where[] = '(c.subject LIKE ? OR c.name LIKE ? OR c.email LIKE ? OR c.phone LIKE ?)';
        array_push($params, $like, $like, $like, $like);
    }
    return [implode(' AND ', $where), $params];
}

/** One page of the inbox. "Needs a reply" is oldest first, so nobody waits longest. */
function sdContactInbox(string $view, string $q, int $limit = 50, int $offset = 0): array
{
    if (!sdContactReady()) {
        return [];
    }
    [$where, $params] = sdContactInboxWhere($view, $q);
    $st = Database::getInstance()->prepare("
        SELECT c.*, hp.first_name AS handled_first
        FROM contact_messages c LEFT JOIN profiles hp ON hp.user_id = c.handled_by
        WHERE {$where}
        ORDER BY " . ($view === 'new' ? 'c.created_at ASC' : 'c.created_at DESC') . ", c.id DESC
        LIMIT " . max(1, $limit) . " OFFSET " . max(0, $offset));
    $st->execute($params);
    return $st->fetchAll();
}

/** How many in each view (with the search). @return array<string,int> */
function sdContactInboxCounts(string $q = ''): array
{
    $out = array_fill_keys(array_keys(SD_CONTACT_VIEWS), 0);
    if (!sdContactReady()) {
        return $out;
    }
    [$where, $params] = sdContactInboxWhere('all', $q);
    $st = Database::getInstance()->prepare("SELECT c.status, COUNT(*) FROM contact_messages c WHERE {$where} GROUP BY c.status");
    $st->execute($params);
    foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $status => $n) {
        $out[$status === 'new' ? 'new' : $status] = (int) $n;
        $out['all'] += (int) $n;
    }
    return $out;
}

/** Messages waiting for a reply (the Communications menu count and tab). */
function sdContactNeedsReplyCount(): int
{
    if (!sdContactReady()) {
        return 0;
    }
    return (int) Database::getInstance()->query("SELECT COUNT(*) FROM contact_messages WHERE status = 'new'")->fetchColumn();
}

/** One message, with the names of whoever read and handled it. */
function sdContactGet(int $id): ?array
{
    if ($id <= 0 || !sdContactReady()) {
        return null;
    }
    $st = Database::getInstance()->prepare("
        SELECT c.*, rp.first_name AS read_first, hp.first_name AS handled_first
        FROM contact_messages c
        LEFT JOIN profiles rp ON rp.user_id = c.read_by
        LEFT JOIN profiles hp ON hp.user_id = c.handled_by
        WHERE c.id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** The first time someone on the team opens it. */
function sdContactMarkRead(array $c, int $adminId): void
{
    if ($c['read_at'] === null) {
        Database::getInstance()->prepare("UPDATE contact_messages SET read_at = NOW(), read_by = ? WHERE id = ? AND read_at IS NULL")
            ->execute([$adminId, (int) $c['id']]);
    }
}

/**
 * Mark a message replied or closed (with a note of what was done), or back to "needs a reply".
 * @return array{0:bool,1:string}
 */
function sdContactSetStatus(int $id, int $adminId, string $status, string $note = ''): array
{
    if (!in_array($status, ['new', 'replied', 'closed'], true)) {
        return [false, 'Something went wrong. Please try again.'];
    }
    $c = sdContactGet($id);
    if (!$c) {
        return [false, 'That message wasn’t found. It may have been deleted after ' . SD_CONTACT_KEEP_MONTHS . ' months.'];
    }
    $note = mb_substr(trim(sdMsgCleanBody($note)), 0, 1000);
    if ($status === 'new') {
        Database::getInstance()->prepare("UPDATE contact_messages SET status = 'new', handled_at = NULL, handled_by = NULL WHERE id = ?")->execute([$id]);
    } else {
        Database::getInstance()->prepare("UPDATE contact_messages SET status = ?, handled_at = NOW(), handled_by = ?, team_note = COALESCE(?, team_note) WHERE id = ?")
            ->execute([$status, $adminId, $note !== '' ? $note : null, $id]);
    }
    writeAuditLog('contact.message_' . ($status === 'new' ? 'reopened' : $status), 'contact_message', $id, ['status' => $c['status']], ['status' => $status], $adminId);
    return [true, match ($status) {
        'replied' => 'Marked as replied.',
        'closed'  => 'Closed without a reply.',
        default   => 'Back in Needs a reply.',
    }];
}

/** The date a message will be deleted. */
function sdContactDeleteDate(array $c): string
{
    return date('j M Y', strtotime((string) $c['created_at'] . ' +' . SD_CONTACT_KEEP_MONTHS . ' months'));
}

/**
 * Delete messages sent more than SD_CONTACT_KEEP_MONTHS ago. The audit log keeps only that they existed (it never had
 * their text or the sender's details). Run by the hourly Communications job; returns log lines.
 */
function sdContactCleanupOld(int $batch = 500): array
{
    if (!sdContactReady()) {
        return ['Contact form clean-up: waiting for database update 0068.'];
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("DELETE FROM contact_messages WHERE created_at < NOW() - INTERVAL " . SD_CONTACT_KEEP_MONTHS . " MONTH ORDER BY id LIMIT " . max(1, $batch));
    $st->execute();
    $n = $st->rowCount();
    if ($n === 0) {
        return ['Contact form clean-up: no messages older than ' . SD_CONTACT_KEEP_MONTHS . ' months.'];
    }
    writeAuditLog('contact.messages_deleted', 'contact_message', 0, null, ['count' => $n, 'older_than_months' => SD_CONTACT_KEEP_MONTHS], null);
    return ['Contact form clean-up: deleted ' . $n . ' message' . ($n === 1 ? '' : 's') . ' older than ' . SD_CONTACT_KEEP_MONTHS . ' months'
        . ($n === $batch ? ' (more next run).' : '.')];
}
