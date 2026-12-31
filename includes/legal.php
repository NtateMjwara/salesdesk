<?php
/**
 * SalesDesk — legal details and live retention figures for /privacy and /terms (13 Dec 2026).
 * Decision doc: docs/decisions/legal-pages.md.
 *
 * SD_LEGAL holds the business details both pages show (POPIA s18 and ECTA s43 ask for them). An empty value is simply
 * left off the page, so fill in the registration number, address and directors when you have them and upload this
 * file again. SD_LEGAL_UPDATED is the "Last updated" date on both pages: change it whenever their wording changes.
 *
 * sdLegalFacts() reads the retention periods from the code and settings that actually apply them, so the privacy
 * page can't say something different from what the system does.
 */

declare(strict_types=1);

const SD_LEGAL = [
    'name'          => 'Salesdesk (Pty) Ltd',
    'trading_as'    => 'SalesDesk',
    'reg_no'        => '',   // CIPC registration number, e.g. 2026/123456/07
    'address'       => 'Cnr Brand Road & Swart Drive, President Park AH, Midrand, 1685',   // registered address (Sfiso, 18 Dec 2026); also the office on /contact
    'directors'     => '',   // director name(s), comma separated
    'country'       => 'South Africa',
    'website'       => 'salesdesk.co.za',
    'support_email' => 'support@salesdesk.co.za',
    'io_name'       => 'Sifiso Mtshwaga',
    'io_email'      => 'sfisom@salesdesk.co.za',
];

/** "Last updated" on /privacy and /terms. */
const SD_LEGAL_UPDATED = '2026-12-31';

/** "12 months", "2 years", "90 days": a number of days in words. */
function sdLegalDuration(int $days): string
{
    if ($days >= 365 && $days % 365 === 0) {
        $y = intdiv($days, 365);
        return $y === 1 ? '12 months' : $y . ' years';
    }
    if ($days >= 60 && $days % 30 === 0) {
        return intdiv($days, 30) . ' months';
    }
    return $days . ' day' . ($days === 1 ? '' : 's');
}

/**
 * The retention figures the privacy page states, from the code that applies them. Each has a fallback, so the
 * page works without the database or before a module's migration has run.
 */
function sdLegalFacts(): array
{
    $f = [
        'lead_days'        => 365,   // buyer details on leads (Admin → Settings: popia_retention_days)
        'lock_months'      => 6,     // client locks (0067)
        'msg_years'        => 2,     // conversations with the SalesDesk team (0066)
        'contact_months'   => 12,    // contact form messages (0068)
        'invite_days'      => 7,     // invite details (0065)
        'request_days'     => 90,    // a car request stays on this long unless renewed (0036)
        'request_pending'  => 7,     // an unconfirmed car request is deleted after this
        'visitor_days'     => 90,    // the visitor cookie, visitor records and car views
        'desk_visit_days'  => 180,   // unique desk visitor counts (0053)
        'recent_days'      => 30,    // "Recently viewed"
        'ref_days'         => 90,    // the broker who brought a buyer: how long it's remembered (0081)
        'ref_hold_days'    => 30,    // ... and how long another broker can't take them
        'match_days'       => 7,     // matching another browser on the same connection (0082)
        'audit_ip_months'  => 12,    // IP address and browser on the audit log
        'login_days'       => 30,    // failed sign-in attempts
        'buyer_months'     => 24,    // a buyer account nobody signed in to for this long is deleted (0070)
        'buyer_device_days'=> 180,   // a device stays signed in to a buyer account
        'buyer_code_mins'  => 15,    // a sign-in code works this long
        'private_cars'     => 2,     // a private seller lists at most this many cars at a time (0071)
        'private_declined_days' => 90, // a private car turned down and not changed is removed after this (0071)
        'private_still_days'  => 14,   // a private seller is asked "still for sale?" this often (0072)
        'private_answer_days' => 7,    // no answer in this long and the car is hidden (0072)
        'private_hidden_days' => 60,   // a car hidden this long is removed (0072)
        'private_offer_days'  => 30,   // a seller's details on an accepted offer are cleared this long after the outcome (0072)
        'pmsg_days'           => 30,   // conversations with a private seller are deleted this long after the car comes off (0073)
        'pmsg_idle_months'    => 12,   // ... or after this long with no message (0073)
        'preport_months'      => 12,   // a report's detail is cleared this long after it's handled (0073)
        'trade_hours'         => 48,   // a trade-in's first look for the dealership the buyer enquired with (0073)
        'print_days'          => 30,   // photo fingerprints of a sold car are deleted this long after it sold (0085)
    ];
    $inc = __DIR__;
    try {
        require_once $inc . '/config.php';
        require_once $inc . '/database.php';
        require_once $inc . '/functions.php';
        $f['lead_days'] = getPlatformConfigInt('popia_retention_days',
            defined('DEFAULT_POPIA_RETENTION_DAYS') ? (int) DEFAULT_POPIA_RETENTION_DAYS : 365);
    } catch (Throwable) {
        // keep the default
    }
    foreach ([
        'lock_months'     => [$inc . '/client_locks.php', 'SD_CLIENT_LOCK_MONTHS'],
        'msg_years'       => [$inc . '/messages.php', 'SD_MSG_KEEP_YEARS'],
        'contact_months'  => [$inc . '/contact.php', 'SD_CONTACT_KEEP_MONTHS'],
        'invite_days'     => [$inc . '/comms.php', 'SD_COMMS_INVITE_KEEP_DAYS'],
        'request_days'    => [$inc . '/car_requests.php', 'SD_REQ_TTL_DAYS'],
        'request_pending' => [$inc . '/car_requests.php', 'SD_REQ_PENDING_DAYS'],
        'desk_visit_days' => [$inc . '/desk_visits.php', 'SD_DESK_VISIT_KEEP_DAYS'],
        'ref_days'          => [$inc . '/broker_memory.php', 'SD_MEM_KEEP_DAYS'],
        'ref_hold_days'     => [$inc . '/broker_memory.php', 'SD_MEM_HOLD_DAYS'],
        'match_days'        => [$inc . '/broker_memory.php', 'SD_MEM_MATCH_DAYS'],
        'buyer_months'      => [$inc . '/buyer_accounts.php', 'SD_BUYER_UNUSED_MONTHS'],
        'buyer_device_days' => [$inc . '/buyer_accounts.php', 'SD_BUYER_SESSION_DAYS'],
        'buyer_code_mins'   => [$inc . '/buyer_accounts.php', 'SD_BUYER_CODE_MINUTES'],
    ] as $k => [$file, $const]) {
        try {
            if (!defined($const)) {
                require_once $file;
            }
            if (defined($const)) {
                $f[$k] = (int) constant($const);
            }
        } catch (Throwable) {
            // keep the default
        }
    }
    try {
        require_once $inc . '/visitor.php';
        if (defined('VISITOR_COOKIE_DAYS')) {
            $f['visitor_days'] = (int) VISITOR_COOKIE_DAYS;
        }
        if (defined('RECENTLY_VIEWED_DAYS')) {
            $f['recent_days'] = (int) RECENTLY_VIEWED_DAYS;
        }
    } catch (Throwable) {
        // keep the defaults
    }
    return $f;
}

/** "13 December 2026" */
function sdLegalUpdatedText(): string
{
    return date('j F Y', strtotime(SD_LEGAL_UPDATED));
}

/** The business details line used on both pages: only the parts that are filled in. */
function sdLegalIdentityLines(): array
{
    $l = SD_LEGAL;
    $out = [['Business', $l['name'] . ', trading as ' . $l['trading_as'] . ', a private company registered in ' . $l['country']]];
    if ($l['reg_no'] !== '') {
        $out[] = ['Registration number', $l['reg_no']];
    }
    if ($l['directors'] !== '') {
        $out[] = ['Directors', $l['directors']];
    }
    if ($l['address'] !== '') {
        $out[] = ['Physical address', $l['address']];
    }
    $out[] = ['Website', $l['website']];
    $out[] = ['Email', $l['support_email']];
    return $out;
}

/**
 * "On this page": a sticky list beside the text on desktop, and a closed list you tap to open on phones and tablets
 * (two copies of the same links; CSS shows one). $toc is [anchor id => label].
 */
function sdLegalToc(array $toc): string
{
    $items = '';
    foreach ($toc as $id => $label) {
        $items .= '<li><a href="#' . htmlspecialchars((string) $id) . '">' . htmlspecialchars((string) $label) . '</a></li>';
    }
    return '<nav class="lg-toc" aria-label="On this page"><p class="lg-toc__title">On this page</p>'
         . '<ol class="lg-toc__list">' . $items . '</ol></nav>'
         . '<details class="lg-toc-m"><summary class="lg-toc-m__sum">On this page</summary>'
         . '<nav aria-label="On this page"><ol class="lg-toc__list">' . $items . '</ol></nav></details>';
}
