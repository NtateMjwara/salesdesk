<?php
/**
 * SalesDesk — private sellers, phase 4 (0085): viewings, booked in a buyer↔seller conversation.
 * Decision: docs/decisions/private-sellers.md (Sfiso, 31 Dec 2026: "Viewing: in").
 *
 *   - One side suggests up to 3 times (daytime, 07:00–17:30, in the next 14 days, at least 2 hours ahead).
 *   - The other side picks one, or suggests other times (which turns the first suggestion down).
 *   - Booked: both are emailed with a calendar file (.ics, by a token link) and a Google Calendar link, and reminded
 *     that morning (comms_hourly job, from 06:00). Either side can say "Can't make it".
 *   - SalesDesk never holds an address: they agree where to meet in the conversation.
 *   - Every step is a line in the conversation (sender 'system'), so both see what happened.
 *   - When the car comes off SalesDesk, open viewings end and a buyer with a booked one is told.
 *
 * Times: the person picks South African times; stored in the server's time zone like every other DATETIME
 * (shown with sdLocalTime()). Guard: sdPrivatePhase4Ready().
 */

declare(strict_types=1);

require_once __DIR__ . '/private_messages.php';

const SD_PVIEW_DAYS        = 14;    // how far ahead a viewing can be
const SD_PVIEW_FIRST       = '07:00';
const SD_PVIEW_LAST        = '17:30';
const SD_PVIEW_LEAD_HOURS  = 2;     // at least this far ahead when suggested
const SD_PVIEW_REMIND_FROM = 6;     // the morning reminder goes out from this hour (SA time)

/** The days that can be picked: ['2027-01-09' => 'Sat 9 Jan', ...] (SA dates). */
function sdPrivateViewingDays(): array
{
    $tz  = new DateTimeZone(SD_LOCAL_TZ);
    $day = new DateTimeImmutable('today', $tz);
    $out = [];
    for ($i = 0; $i <= SD_PVIEW_DAYS; $i++) {
        $d = $day->modify('+' . $i . ' days');
        $out[$d->format('Y-m-d')] = $i === 0 ? 'Today, ' . $d->format('j M') : ($i === 1 ? 'Tomorrow, ' . $d->format('j M') : $d->format('D j M'));
    }
    return $out;
}

/** The times that can be picked, every half hour. */
function sdPrivateViewingTimes(): array
{
    $out = [];
    for ($t = strtotime('2000-01-01 ' . SD_PVIEW_FIRST); $t <= strtotime('2000-01-01 ' . SD_PVIEW_LAST); $t += 1800) {
        $out[] = date('H:i', $t);
    }
    return $out;
}

/** "Sat 9 Jan · 10:00" from a stored time. */
function sdPrivateViewingLabel(?string $stored): string
{
    return $stored ? sdLocalTime($stored, 'D j M · H:i') : '';
}

/** A picked SA date and time as a stored (server time zone) DATETIME, or null if it isn't allowed. */
function sdPrivateViewingParse(string $date, string $time): ?string
{
    if (!isset(sdPrivateViewingDays()[$date]) || !in_array($time, sdPrivateViewingTimes(), true)) {
        return null;
    }
    try {
        $at = new DateTimeImmutable($date . ' ' . $time, new DateTimeZone(SD_LOCAL_TZ));
    } catch (Throwable) {
        return null;
    }
    if ($at->getTimestamp() < time() + SD_PVIEW_LEAD_HOURS * 3600) {
        return null;
    }
    return $at->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
}

/** The viewing a conversation shows now: one suggested, or booked and not yet a few hours past. Null if none. */
function sdPrivateViewingCurrent(int $threadId): ?array
{
    if (!sdPrivatePhase4Ready()) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT * FROM private_viewings WHERE thread_id = ?
                                              AND (status = 'proposed' OR (status = 'booked' AND starts_at > NOW() - INTERVAL 3 HOUR))
                                            ORDER BY id DESC LIMIT 1");
    $st->execute([$threadId]);
    return $st->fetch() ?: null;
}

/** The suggested times of a viewing still in the future: [1 => stored time, ...]. */
function sdPrivateViewingSlots(array $v): array
{
    $out = [];
    foreach ([1, 2, 3] as $n) {
        $s = $v['slot' . $n] ?? null;
        if ($s && strtotime((string) $s) > time() + 1800) {
            $out[$n] = (string) $s;
        }
    }
    return $out;
}

/** A line in the conversation that both sides see, and the other side's unread count goes up. */
function sdPrivateViewingNote(array $t, string $side, string $text): void
{
    $pdo   = Database::getInstance();
    $other = $side === 'buyer' ? 'seller' : 'buyer';
    $pdo->prepare("INSERT INTO private_messages (thread_id, sender, body, created_at) VALUES (?, 'system', ?, NOW())")
        ->execute([(int) $t['id'], $text]);
    $pdo->prepare("UPDATE private_threads SET {$other}_unread = {$other}_unread + 1, last_message_at = NOW() WHERE id = ?")
        ->execute([(int) $t['id']]);
}

/**
 * Suggest up to 3 times. $slots: [['date' => 'Y-m-d', 'time' => 'H:i'], ...]. Suggesting while the other side's
 * suggestion is waiting turns it down ("None suit me"); your own earlier suggestion is replaced. Returns [ok, message].
 */
function sdPrivateViewingPropose(int $accountId, int $threadId, array $slots): array
{
    if (!sdPrivatePhase4Ready()) {
        return [false, 'Viewings aren’t available yet.'];
    }
    $t = sdPrivateThreadFor($accountId, $threadId);
    if (!$t || $t['status'] !== 'open') {
        return [false, 'This conversation is closed.'];
    }
    $side = $t['side'];
    $cur  = sdPrivateViewingCurrent($threadId);
    if ($cur && $cur['status'] === 'booked') {
        return [false, 'A viewing is already booked. Say you can’t make it first, then suggest new times.'];
    }
    $times = [];
    foreach (array_slice($slots, 0, 3) as $s) {
        $date = (string) ($s['date'] ?? '');
        $time = (string) ($s['time'] ?? '');
        if ($date === '' && $time === '') {
            continue;
        }
        $at = sdPrivateViewingParse($date, $time);
        if ($at === null) {
            return [false, 'Please pick times between ' . SD_PVIEW_FIRST . ' and ' . SD_PVIEW_LAST . ' in the next '
                . SD_PVIEW_DAYS . ' days, at least ' . SD_PVIEW_LEAD_HOURS . ' hours from now.'];
        }
        $times[$at] = $at;
    }
    if (!$times) {
        return [false, 'Please pick at least one day and time.'];
    }
    sort($times);
    $times = array_values($times);
    $pdo = Database::getInstance();
    if ($cur) {
        $pdo->prepare("UPDATE private_viewings SET status = ?, decided_at = NOW() WHERE id = ? AND status = 'proposed'")
            ->execute([$cur['proposed_by'] === $side ? 'withdrawn' : 'declined', (int) $cur['id']]);
    }
    $pdo->prepare("INSERT INTO private_viewings (thread_id, proposed_by, slot1, slot2, slot3, status, ics_token, created_at)
                   VALUES (?, ?, ?, ?, ?, 'proposed', ?, NOW())")
        ->execute([$threadId, $side, $times[0], $times[1] ?? null, $times[2] ?? null, bin2hex(random_bytes(16))]);
    $id   = (int) $pdo->lastInsertId();
    $who  = $side === 'buyer' ? $t['buyer_name'] : $t['seller_name'];
    $n    = count($times);
    $note = $who . ' suggested ' . ($n === 1 ? 'a viewing time' : $n . ' viewing times')
          . ($cur && $cur['proposed_by'] !== $side ? ' instead' : '') . ': '
          . implode('; ', array_map('sdPrivateViewingLabel', $times)) . '.';
    sdPrivateViewingNote($t, $side, $note);
    writeAuditLog('private_viewing.proposed', 'private_viewing', $id, null, ['thread_id' => $threadId, 'side' => $side, 'slots' => $n], null);
    $other = $side === 'buyer' ? 'seller' : 'buyer';
    sdPrivateViewingEmail($t, $other, 'proposed', ['who' => $who, 'times' => $times]);
    $them = $side === 'buyer' ? $t['seller_name'] : $t['buyer_name'];
    return [true, 'Sent. ' . $them . ' picks ' . ($n === 1 ? 'it or suggests another' : 'one') . ', and we’ll email you.'];
}

/** The other side picks one of the suggested times. Returns [ok, message]. */
function sdPrivateViewingPick(int $accountId, int $threadId, int $viewingId, int $slot): array
{
    $t = sdPrivateThreadFor($accountId, $threadId);
    $v = $t ? sdPrivateViewingCurrent($threadId) : null;
    if (!$t || $t['status'] !== 'open' || !$v || (int) $v['id'] !== $viewingId || $v['status'] !== 'proposed') {
        return [false, 'Those times aren’t waiting any more.'];
    }
    if ($v['proposed_by'] === $t['side']) {
        return [false, 'The other side picks one of your times.'];
    }
    $slots = sdPrivateViewingSlots($v);
    if (!isset($slots[$slot])) {
        return [false, 'That time has passed. Suggest other times instead.'];
    }
    $at = $slots[$slot];
    $ok = Database::getInstance()->prepare("UPDATE private_viewings SET status = 'booked', starts_at = ?, decided_at = NOW() WHERE id = ? AND status = 'proposed'");
    $ok->execute([$at, $viewingId]);
    if ($ok->rowCount() !== 1) {
        return [false, 'Those times aren’t waiting any more.'];
    }
    $label = sdPrivateViewingLabel($at);
    sdPrivateViewingNote($t, $t['side'], 'Viewing booked: ' . $label . '. Agree here where to meet.');
    writeAuditLog('private_viewing.booked', 'private_viewing', $viewingId, null, ['starts_at' => $at], null);
    $v['starts_at'] = $at;
    foreach (['buyer', 'seller'] as $to) {
        sdPrivateViewingEmail($t, $to, 'booked', ['viewing' => $v]);
    }
    return [true, 'Viewing booked: ' . $label . '. It’s in your email with a calendar invite.'];
}

/**
 * Take back your suggestion, or say you can't make a booked viewing. Returns [ok, message].
 */
function sdPrivateViewingCancel(int $accountId, int $threadId, int $viewingId): array
{
    $t = sdPrivateThreadFor($accountId, $threadId);
    $v = $t ? sdPrivateViewingCurrent($threadId) : null;
    if (!$t || !$v || (int) $v['id'] !== $viewingId) {
        return [false, 'That viewing isn’t open any more.'];
    }
    $side = $t['side'];
    $who  = $side === 'buyer' ? $t['buyer_name'] : $t['seller_name'];
    $pdo  = Database::getInstance();
    if ($v['status'] === 'proposed') {
        if ($v['proposed_by'] !== $side) {
            return [false, 'Pick a time, or suggest other times.'];
        }
        $pdo->prepare("UPDATE private_viewings SET status = 'withdrawn', decided_at = NOW() WHERE id = ?")->execute([$viewingId]);
        sdPrivateViewingNote($t, $side, $who . ' took back the viewing times.');
        return [true, 'Your suggested times are taken back.'];
    }
    $pdo->prepare("UPDATE private_viewings SET status = 'cancelled', cancelled_by = ?, decided_at = NOW() WHERE id = ?")->execute([$side, $viewingId]);
    $label = sdPrivateViewingLabel((string) $v['starts_at']);
    sdPrivateViewingNote($t, $side, $who . ' can’t make the viewing on ' . $label . '. Suggest another time if you like.');
    writeAuditLog('private_viewing.cancelled', 'private_viewing', $viewingId, null, ['side' => $side], null);
    sdPrivateViewingEmail($t, $side === 'buyer' ? 'seller' : 'buyer', 'cancelled', ['who' => $who, 'label' => $label]);
    return [true, 'The viewing is off. ' . ($side === 'buyer' ? $t['seller_name'] : $t['buyer_name']) . ' is told.'];
}

/** The car came off SalesDesk: its open viewings end, and a buyer with a booked one still to come is told. */
function sdPrivateViewingsEnd(int $listingId): void
{
    if (!sdPrivatePhase4Ready()) {
        return;
    }
    $pdo = Database::getInstance();
    $sel = preg_replace('/^SELECT /', 'SELECT v.starts_at AS viewing_starts, ', sdPrivateThreadSelect());
    $st  = $pdo->prepare($sel . " JOIN private_viewings v ON v.thread_id = t.id
                          WHERE t.listing_id = ? AND v.status = 'booked' AND v.starts_at > NOW()");
    $st->execute([$listingId]);
    foreach ($st->fetchAll() as $t) {
        $t['seller_name'] = trim((string) $t['seller_name']) !== '' ? (string) $t['seller_name'] : 'The seller';
        sdPrivateViewingEmail($t, 'buyer', 'car_gone', ['label' => sdPrivateViewingLabel((string) $t['viewing_starts'])]);
    }
    $pdo->prepare("UPDATE private_viewings v JOIN private_threads t ON t.id = v.thread_id
                   SET v.status = IF(v.status = 'booked', 'cancelled', 'withdrawn'), v.decided_at = NOW()
                   WHERE t.listing_id = ? AND (v.status = 'proposed' OR (v.status = 'booked' AND v.starts_at > NOW()))")
        ->execute([$listingId]);
}

// ── Calendar ──────────────────────────────────────────────────

/** The viewing for a calendar link (id and token from the email), with its car, or null. */
function sdPrivateViewingByToken(int $id, string $token): ?array
{
    if (!sdPrivatePhase4Ready() || !preg_match('/^[a-f0-9]{32}$/', $token)) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT v.*, c.year, c.make, c.model FROM private_viewings v
                                            JOIN private_threads t ON t.id = v.thread_id JOIN cars c ON c.id = t.car_id
                                            WHERE v.id = ? AND v.status = 'booked'");
    $st->execute([$id]);
    $v = $st->fetch();
    return $v && hash_equals((string) $v['ics_token'], $token) ? $v : null;
}

/** The calendar file (.ics) for a booked viewing. No names, numbers or address. */
function sdPrivateViewingIcs(array $v): string
{
    $start = (new DateTimeImmutable((string) $v['starts_at'], new DateTimeZone(date_default_timezone_get())))->setTimezone(new DateTimeZone('UTC'));
    $esc   = static fn(string $s): string => addcslashes(str_replace(["\r", "\n"], ' ', $s), ',;\\');
    $car   = trim($v['year'] . ' ' . $v['make'] . ' ' . $v['model']);
    $lines = [
        'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//SalesDesk//Viewing//EN', 'METHOD:PUBLISH', 'BEGIN:VEVENT',
        'UID:viewing-' . (int) $v['id'] . '@salesdesk.co.za',
        'DTSTAMP:' . gmdate('Ymd\THis\Z'),
        'DTSTART:' . $start->format('Ymd\THis\Z'),
        'DTEND:' . $start->modify('+1 hour')->format('Ymd\THis\Z'),
        'SUMMARY:' . $esc('Viewing: ' . $car . ' (SalesDesk)'),
        'DESCRIPTION:' . $esc('Agree where to meet in your SalesDesk conversation: ' . sdSiteUrl('/account/')
            . ' Meet in daylight, somewhere public, and bring someone along. Never pay a deposit to hold a car.'),
        'BEGIN:VALARM', 'TRIGGER:-PT2H', 'ACTION:DISPLAY', 'DESCRIPTION:' . $esc('Viewing: ' . $car), 'END:VALARM',
        'END:VEVENT', 'END:VCALENDAR',
    ];
    return implode("\r\n", $lines) . "\r\n";
}

/** The calendar file's path (for the conversation); sdPrivateViewingIcsUrl() is the full link (for emails). */
function sdPrivateViewingIcsPath(array $v): string
{
    return '/account/viewing?v=' . (int) $v['id'] . '&k=' . rawurlencode((string) $v['ics_token']);
}

function sdPrivateViewingIcsUrl(array $v): string
{
    return sdSiteUrl(sdPrivateViewingIcsPath($v));
}

/** A Google Calendar "add event" link. */
function sdPrivateViewingGoogleUrl(array $v, string $car): string
{
    $start = (new DateTimeImmutable((string) $v['starts_at'], new DateTimeZone(date_default_timezone_get())))->setTimezone(new DateTimeZone('UTC'));
    return 'https://calendar.google.com/calendar/render?' . http_build_query([
        'action'  => 'TEMPLATE',
        'text'    => 'Viewing: ' . $car . ' (SalesDesk)',
        'dates'   => $start->format('Ymd\THis\Z') . '/' . $start->modify('+1 hour')->format('Ymd\THis\Z'),
        'details' => 'Agree where to meet in your SalesDesk conversation. Meet in daylight, somewhere public, and bring someone along.',
    ]);
}

// ── Emails and the morning reminder ──────────────────────────

/** Email one side about a viewing. $kind: proposed | booked | cancelled | reminder | car_gone. */
function sdPrivateViewingEmail(array $t, string $to, string $kind, array $x): void
{
    $accId = $to === 'buyer' ? (int) $t['buyer_account_id'] : (int) $t['seller_account_id'];
    if ($accId <= 0) {
        return;
    }
    $st = Database::getInstance()->prepare("SELECT email FROM buyer_accounts WHERE id = ?");
    $st->execute([$accId]);
    $email = (string) $st->fetchColumn();
    if ($email === '') {
        return;
    }
    $e     = static fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
    $car   = trim($t['year'] . ' ' . $t['make'] . ' ' . $t['model']);
    $them  = $to === 'buyer' ? $t['seller_name'] : $t['buyer_name'];
    $url   = sdPrivateThreadUrl($t, $to);
    $safe  = '<p style="font-size:13px;color:#64748b;line-height:1.6;margin:0;">Meet in daylight, somewhere public, and bring someone along. '
           . 'Never pay a deposit to “hold” a car, and wait until money has cleared before handing over keys.</p>';
    $p     = static fn(string $html): string => '<p style="font-size:15px;color:#334155;line-height:1.6;margin:0 0 14px;">' . $html . '</p>';
    $h1    = static fn(string $s) => '<h1 style="font-size:20px;color:#0f172a;margin:0 0 10px;">' . $e($s) . '</h1>';
    $footer = $to === 'seller' ? 'You’re selling a car on SalesDesk.' : 'You wrote to a private seller on SalesDesk.';
    switch ($kind) {
        case 'proposed':
            $list = '<ul style="font-size:15px;color:#334155;line-height:1.8;margin:0 0 14px;padding-left:20px;">'
                  . implode('', array_map(static fn($s) => '<li>' . $e(sdPrivateViewingLabel($s)) . '</li>', $x['times'])) . '</ul>';
            $subj = $x['who'] . ' suggested a viewing: ' . $car;
            $body = $h1($x['who'] . ' suggested a viewing') . $p('About ' . ($to === 'seller' ? 'your ' : 'the ') . $e($car) . '. Pick the time that suits you:')
                  . $list . sdPrivateMailButton($url, 'Pick a time') . $safe;
            break;
        case 'booked':
        case 'reminder':
            $v    = $x['viewing'];
            $when = sdPrivateViewingLabel((string) $v['starts_at']);
            $subj = ($kind === 'reminder' ? 'Today: viewing of the ' : 'Viewing booked: ') . $car . ', ' . $when;
            $body = $h1($kind === 'reminder' ? 'Your viewing is today' : 'Viewing booked')
                  . $p('<strong>' . $e($when) . '</strong>, with ' . $e($them) . ', for ' . ($to === 'seller' ? 'your ' : 'the ') . $e($car) . '.')
                  . $p('Agree in the conversation where to meet. SalesDesk doesn’t share addresses.')
                  . sdPrivateMailButton($url, 'Open the conversation')
                  . $p('<a href="' . $e(sdPrivateViewingIcsUrl($v)) . '" style="color:#0f4c9e;">Add to calendar</a> · '
                       . '<a href="' . $e(sdPrivateViewingGoogleUrl($v, $car)) . '" style="color:#0f4c9e;">Google Calendar</a>')
                  . $safe;
            break;
        case 'cancelled':
            $subj = 'Viewing off: ' . $car . ', ' . $x['label'];
            $body = $h1('The viewing is off') . $p($e($x['who']) . ' can’t make the viewing on ' . $e($x['label']) . '. You can suggest another time in the conversation.')
                  . sdPrivateMailButton($url, 'Open the conversation');
            break;
        case 'car_gone':
            $subj = 'Viewing off: the ' . $car . ' is no longer on SalesDesk';
            $body = $h1('The viewing is off') . $p($e($them) . ' took the ' . $e($car) . ' off SalesDesk, so the viewing on ' . $e($x['label']) . ' won’t happen.')
                  . sdPrivateMailButton(sdSiteUrl('/cars-for-sale/?seller=private'), 'See other private cars');
            break;
        default:
            return;
    }
    sdBuyerMail($email, $subj, $body, $footer, null);
}

/**
 * The morning reminder (comms_hourly job): viewings booked before today, starting later today, from 06:00 SA time.
 * Returns log lines.
 */
function sdPrivateViewingReminders(): array
{
    if (!sdPrivatePhase4Ready()) {
        return [];
    }
    $tz  = new DateTimeZone(SD_LOCAL_TZ);
    $now = new DateTimeImmutable('now', $tz);
    if ((int) $now->format('G') < SD_PVIEW_REMIND_FROM) {
        return ['Viewing reminders: waiting until ' . SD_PVIEW_REMIND_FROM . ':00.'];
    }
    $server   = new DateTimeZone(date_default_timezone_get());
    $dayStart = $now->setTime(0, 0)->setTimezone($server)->format('Y-m-d H:i:s');
    $dayEnd   = $now->setTime(23, 59, 59)->setTimezone($server)->format('Y-m-d H:i:s');
    $st =Database::getInstance()->prepare("SELECT v.* FROM private_viewings v JOIN private_threads t ON t.id = v.thread_id
                                            WHERE v.status = 'booked' AND v.reminded_at IS NULL AND t.status = 'open'
                                              AND v.starts_at BETWEEN GREATEST(NOW(), ?) AND ? AND v.decided_at < ?");
    $st->execute([$dayStart, $dayEnd, $dayStart]);
    $n = 0;
    foreach ($st->fetchAll() as $v) {
        $tq = Database::getInstance()->prepare(sdPrivateThreadSelect() . " WHERE t.id = ?");
        $tq->execute([(int) $v['thread_id']]);
        $t = $tq->fetch();
        if (!$t) {
            continue;
        }
        $t['seller_name'] = trim((string) $t['seller_name']) !== '' ? (string) $t['seller_name'] : 'The seller';
        $t['buyer_name']  = trim((string) $t['buyer_name']) !== '' ? (string) $t['buyer_name'] : 'A buyer';
        Database::getInstance()->prepare("UPDATE private_viewings SET reminded_at = NOW() WHERE id = ?")->execute([(int) $v['id']]);
        foreach (['buyer', 'seller'] as $to) {
            sdPrivateViewingEmail($t, $to, 'reminder', ['viewing' => $v]);
        }
        $n++;
    }
    return ['Viewing reminders sent: ' . $n . '.'];
}
