<?php
/**
 * SalesDesk — the Analytics report, shared by brokers, dealerships and execs (0074, docs/decisions/analytics.md).
 * The numbers come from includes/analytics.php; styles assets/css/analytics.css; the chart's pop-up assets/js/analytics.js.
 */

declare(strict_types=1);

require_once __DIR__ . '/analytics.php';
require_once __DIR__ . '/ui.php';

/** What the chart can show: key => [label, one, many]. */
const SD_AN_MEASURES = [
    'visits' => ['Visits', 'visit', 'visits'],
    'views'  => ['Car views', 'car view', 'car views'],
    'leads'  => ['Enquiries', 'enquiry', 'enquiries'],
    'sold'   => ['Sold', 'sold', 'sold'],
];

function sdAnNum(float|int|null $n): string
{
    return number_format((float) $n, 0, '.', ' ');
}

/** "3 enquiries" */
function sdAnCount(float|int $n, string $one, string $many): string
{
    return sdAnNum($n) . ' ' . ((int) $n === 1 ? $one : $many);
}

/**
 * "Up 12% on the week before", or "3 in the week before" when that was too few for a percentage, '' when there's nothing to
 * compare. $key: the period. Today isn't over, so it only says yesterday's number, never "Down 80%".
 */
function sdAnChange(float|int|null $now, float|int|null $prev, string $vs, string $key = ''): string
{
    if ($prev === null) {
        return '';
    }
    if ($key === '1') {
        return sdAnNum($prev) . ' yesterday';
    }
    if ($key !== '' && sdAnIsDay($key) && $prev < 10) {
        return sdAnNum($prev) . ' ' . $vs;
    }
    if ($prev < 10) {
        return sdAnNum($prev) . ' in ' . $vs;
    }
    $pct = (int) round(($now - $prev) / $prev * 100);
    return $pct === 0 ? 'Same as ' . $vs : ($pct > 0 ? 'Up ' : 'Down ') . sdAnNum(abs($pct)) . '% on ' . $vs;
}

/** Page address with some of the query changed. */
function sdAnUrl(string $path, array $params, array $change = []): string
{
    $q = array_filter(array_merge($params, $change), static fn($v): bool => $v !== null && $v !== '');
    return $path . ($q ? '?' . http_build_query($q) : '');
}

/** The period buttons: Day (with the day before and after) · Week · Month · 90 days · 6 months · Year · All time. */
function sdAnPeriodTabs(string $active, string $path, array $params): string
{
    $items = [];
    foreach (SD_AN_PERIODS as $k => [$label]) {
        $items[$k] = ['label' => $label, 'href' => sdAnUrl($path, $params, ['range' => (string) $k])];
    }
    if (!sdAnIsDay($active)) {
        return sdUiSegmented($items, $active, 'Period');
    }
    $day   = $active === '1' ? sdAnToday() : $active;
    $names = [sdAnToday() => 'Today', sdAnShift(sdAnToday(), -1) => 'Yesterday'];
    $link  = static fn(string $to, string $html, string $label): string => '<a class="ui-btn ui-btn--secondary" href="' . sdUiE(sdAnUrl($path, $params, ['range' => $to >= sdAnToday() ? '1' : $to])) . '" aria-label="'
        . $label . ', ' . sdUiE((new DateTimeImmutable($to))->format('j F Y')) . '">' . $html . '</a>';
    return sdUiSegmented($items, '1', 'Period') . '<nav class="an-day" aria-label="Which day">'
        . $link(sdAnShift($day, -1), '<i class="fa-solid fa-chevron-left" aria-hidden="true"></i><span>Day before</span>', 'Day before')
        . '<strong class="an-day__name">' . (isset($names[$day]) ? $names[$day] . ', ' : '') . sdUiE((new DateTimeImmutable($day))->format('D j M Y')) . '</strong>'
        . ($active === '1' ? '' : $link(sdAnShift($day, 1), '<span>Day after</span><i class="fa-solid fa-chevron-right" aria-hidden="true"></i>', 'Day after')) . '</nav>';
}

/** "3 Dec", "3 to 9 Dec", "December 2026": the days a bar covers. */
function sdAnBucketText(string $from, string $to, string $unit): string
{
    $a = new DateTimeImmutable($from);
    $b = new DateTimeImmutable($to);
    if ($from === $to) {
        return $a->format('D j M Y');
    }
    if ($unit === 'year' && $a->format('m-d') === '01-01' && $b->format('m-d') === '12-31') {
        return $a->format('Y');
    }
    if ($unit === 'month' && $a->format('j') === '1' && $b->format('Y-m-t') === $to) {
        return $a->format('F Y');
    }
    return $a->format($a->format('Y') === $b->format('Y') ? 'j M' : 'j M Y') . ' to ' . $b->format('j M Y');
}

/** Round top for the chart's scale: 1, 2, 5 × 10ⁿ (or 4), always at least 4 so whole numbers sit on the lines. */
function sdAnScaleTop(float $max): int
{
    if ($max <= 4) {
        return 4;
    }
    $p = 10 ** (int) floor(log10($max));
    foreach ([1, 2, 4, 5, 6, 8, 10] as $m) {
        if ($max <= $m * $p) {
            return max(4, (int) ($m * $p));
        }
    }
    return (int) (10 * $p);
}

/** What's written under a bar, on one or two short lines. */
function sdAnTick(string $from, string $to, string $unit, bool $all, bool $first): string
{
    $a = new DateTimeImmutable($from);
    $b = new DateTimeImmutable($to);
    if ($all) {
        return $unit === 'year' ? $a->format('Y') : $a->format('M') . '<br>' . $a->format('Y');
    }
    if ($unit === 'day') {
        return $from === sdAnToday() ? 'Today' : $a->format('D') . '<br>' . $a->format($first || $a->format('j') === '1' ? 'j M' : 'j');
    }
    $f = $unit === '6 months' || $unit === 'year' ? 'j M y' : 'j M';   // these bars cover more than one year
    return $a->format($f) . ' –<br>' . $b->format($f);
}

/**
 * Column chart of one measure, with a pop-up per column and the same figures as a table underneath. One bar is one period;
 * the last (darker) is the one the numbers above are about. $since: the first day this was counted: a bar from before it says
 * "–", not 0.
 */
function sdAnChart(array $series, string $measure, array $period, ?string $since = null): string
{
    [$label, $one, $many] = SD_AN_MEASURES[$measure];
    $unit  = (string) $period['unit'];
    $all   = $period['key'] === 'all';
    $vals  = array_column($series, $measure);
    $total = array_sum($vals);
    if (!$total) {
        return '<p class="an-none">No ' . sdUiE($measure === 'sold' ? 'sales' : $many) . ' to show yet.</p>';
    }
    $top   = sdAnScaleTop((float) max($vals));
    $n     = count($series);
    $few   = $n <= 7;   // few enough to write every number on its bar
    $every = $few ? 1 : (int) ceil($n / 6);
    $cols  = $rows = '';
    foreach ($series as $i => $s) {
        $v    = (int) $s[$measure];
        $none = $since !== null && $s['to'] < $since;
        $text = sdAnBucketText($s['from'], $s['to'], $unit);
        $h    = $v > 0 ? max(2, round($v / $top * 180, 1)) : 0;
        $cols .= '<div class="an-col' . (!$all && $i === $n - 1 ? ' is-now' : '') . '" data-an-tip="' . sdUiE($text) . '" data-an-value="' . sdUiE($none ? 'Not counted yet' : sdAnCount($v, $one, $many)) . '">'
            . ($few ? '<span class="an-col__value">' . ($none ? '–' : sdAnNum($v)) . '</span>' : '')
            . '<div class="an-col__bar" data-sd-h="' . $h . '"></div>'
            . (($n - 1 - $i) % $every === 0 ? '<span class="an-col__tick">' . sdAnTick($s['from'], $s['to'], $unit, $all, $i === 0) . '</span>' : '') . '</div>';
        $rows .= '<tr><td class="is-primary" data-label="When">' . sdUiE($text) . '</td><td class="is-num" data-label="' . sdUiE($label) . '">' . ($none ? '–' : sdAnNum($v)) . '</td></tr>';
    }
    return '<div class="an-chart' . ($few ? ' is-few' : '') . '" role="img" aria-label="' . sdUiE($label . ' by ' . $unit . '. The figures are in the table below.') . '" data-an-chart>'
        . '<div class="an-chart__scale" aria-hidden="true"><span>' . sdAnNum($top) . '</span><span>' . sdAnNum($top / 2) . '</span><span>0</span></div>'
        . '<div class="an-chart__plot' . ($n > 20 ? ' is-dense' : '') . '">' . $cols . '</div></div>'
        . '<details class="an-table"><summary>Show as a table</summary><div class="ui-table-wrap"><table class="ui-table"><thead><tr><th scope="col">When</th><th scope="col" class="is-num">'
        . sdUiE($label) . '</th></tr></thead><tbody>' . $rows . '</tbody></table></div></details>';
}

/** Named bars, longest first as given: label => number. $notes: label => small text after the number. */
function sdAnBars(array $rows, array $notes = []): string
{
    $max = $rows ? max($rows) : 0;
    if ($max <= 0) {
        return '<p class="an-none">Nothing in this period yet.</p>';
    }
    $html = '<ul class="an-bars">';
    foreach ($rows as $label => $n) {
        $html .= '<li class="an-bars__row"><span class="an-bars__label">' . sdUiE($label) . '</span>'
            . '<span class="an-bars__value"><strong>' . sdAnNum($n) . '</strong>' . (isset($notes[$label]) ? ' <span>' . sdUiE($notes[$label]) . '</span>' : '') . '</span>'
            . '<span class="an-bars__track" aria-hidden="true"><span class="an-bars__fill" data-sd-w="' . ($n > 0 ? max(0.6, round($n / $max * 100, 1)) : 0) . '"></span></span></li>';
    }
    return $html . '</ul>';
}

/** A share, with a decimal only when it's small: "3.2%", "41%". */
function sdAnPct(float $part, float $whole): string
{
    $p = $part / $whole * 100;
    return ($p > 0 && $p < 10 ? rtrim(rtrim(number_format($p, 1, '.', ''), '0'), '.') : (string) round($p)) . '%';
}

/**
 * From list to sale: each step, with its share of an earlier one ($of). Shares of traffic only when traffic was counted for
 * the whole period (else the steps don't compare).
 */
function sdAnFunnel(array $r): string
{
    $n     = $r['now'];
    $whole = $r['since'] !== null && $r['since'] <= $r['period']['from'];
    $rows  = $notes = [];
    foreach ([
        ['Shown in a list', $n['shown'], 0, '', false],
        ['Opened', $n['views'], $n['shown'], 'cars shown', true],
        ['Tapped WhatsApp or Enquire', $n['whatsapp'] + $n['enquire'], $n['views'], 'cars opened', true],
        ['Enquiries', $n['leads'], $n['whatsapp'] + $n['enquire'], 'taps', true],
        ['Confirmed by the buyer', $n['confirmed'], $n['leads'], 'enquiries', false],
        ['Sold', $n['sold'], $n['leads'], 'enquiries', false],
    ] as [$label, $v, $of, $what, $traffic]) {
        if ($label === 'Confirmed by the buyer' && !sdLeadConfirmReady()) {
            continue;
        }
        $rows[$label] = $v;
        if ($of > 0 && $v <= $of && ($whole || !$traffic)) {
            $notes[$label] = sdAnPct((float) $v, (float) $of) . ' of ' . $what;
        }
    }
    return sdAnBars($rows, $notes) . (isset($rows['Confirmed by the buyer'])
        ? '<p class="ui-field__help">Confirmed: the buyer confirmed the enquiry with the code we emailed them.</p>' : '');
}

/** A table from columns [key => [label, isNumber]] and rows [key => value or trusted HTML in 'html']. The first column leads the row on phones. */
function sdAnTable(array $cols, array $rows): string
{
    $html  = '<div class="ui-table-wrap"><table class="ui-table an-grid-table"><thead><tr>';
    foreach ($cols as [$label, $num]) {
        $html .= '<th scope="col"' . ($num ? ' class="is-num"' : '') . '>' . sdUiE($label) . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    $first = array_key_first($cols);
    foreach ($rows as $row) {
        $html .= '<tr>';
        foreach ($cols as $k => [$label, $num]) {
            $v     = $row[$k] ?? '';
            $html .= '<td class="' . ($k === $first ? 'is-primary' : ($num ? 'is-num' : '')) . '" data-label="' . ($k === $first ? '' : sdUiE($label)) . '">'
                . (is_array($v) ? $v['html'] : ($num ? sdAnNum((float) $v) : sdUiE($v))) . '</td>';
        }
        $html .= '</tr>';
    }
    return $html . '</tbody></table></div>';
}

/** Two lines in a table cell: a name (linked when there's somewhere to go) and a quieter line. */
function sdAnName(string $name, string $sub = '', ?string $href = null, string $pill = ''): array
{
    return ['html' => ($href ? '<a class="an-name" href="' . sdUiE($href) . '">' . sdUiE($name) . '</a>' : '<span class="an-name">' . sdUiE($name) . '</span>')
        . ($pill !== '' ? ' ' . $pill : '') . ($sub !== '' ? '<span class="an-name__sub">' . sdUiE($sub) . '</span>' : '')];
}

const SD_AN_COLS = ['shown' => ['Shown', true], 'views' => ['Opened', true], 'taps' => ['Taps', true], 'leads' => ['Enquiries', true], 'sold' => ['Sold', true]];

/** The cars doing best. */
function sdAnCarsTable(array $cars): string
{
    $rows = [];
    foreach ($cars as $c) {
        $pill   = $c['status'] !== 'active' ? sdUiPill((string) $c['status']) : '';
        $rows[] = ['car' => sdAnName(trim($c['year'] . ' ' . $c['make'] . ' ' . $c['model']), trim((string) $c['variant'] . ($c['variant'] ? ' · ' : '') . sdRand((float) $c['price'])), null, $pill)] + $c;
    }
    return sdAnTable(['car' => ['Car', false]] + SD_AN_COLS, $rows);
}

/**
 * The report, from the period buttons down.
 *
 * $o: path, params (query kept in every link), measure (chart), whose ('desk' | 'dealer' | 'exec'), interest (from
 *     sdAnInterest()), value (bool: show what the sold cars were worth), after (trusted HTML before the cars),
 *     visits (what "Visits" means here, when it isn't one person once a day).
 */
function sdAnReportHtml(array $r, array $o): string
{
    $p       = $r['period'];
    $n       = $r['now'];
    $path    = (string) $o['path'];
    $params  = ($o['params'] ?? []) + ['range' => $p['key']];
    $measure = isset(SD_AN_MEASURES[$o['measure'] ?? '']) ? (string) $o['measure'] : ($r['visits'] ? 'visits' : 'views');
    if (!$r['visits'] && $measure === 'visits') {
        $measure = 'views';
    }
    $chg  = static fn(string $k): string => sdAnChange($n[$k], $r['prev'][$k], $p['vs'], (string) $p['key']);
    $html = sdAnPeriodTabs((string) $p['key'], $path, array_diff_key($params, ['range' => 1]) + ($measure !== 'visits' ? ['show' => $measure] : []));

    if ($r['since'] === null) {
        $html .= '<p class="an-note">Traffic isn’t counted yet. Enquiries and sales are below.</p>';
    } elseif ($r['since'] > min($p['from'], $r['series'][0]['from'])) {
        $html .= '<p class="an-note">Traffic is counted from ' . date('j F Y', strtotime($r['since'])) . '. Enquiries and sales go back to the start.</p>';
    }
    if ($r['visits'] && ($r['visits_since'] ?? null) !== null && $r['visits_since'] > max($p['from'], (string) $r['since'])) {
        $html .= '<p class="an-note">Visits to SalesDesk are counted from ' . date('j F Y', strtotime($r['visits_since'])) . '.</p>';   // 0078
    }

    $html .= '<div class="ui-stats">'
        . ($r['visits'] ? sdUiStat(sdAnNum($n['visits']), 'Visits', $chg('visits') ?: ($o['visits'] ?? 'Each person counts once a day'), null, 'blue')
                        : sdUiStat(sdAnNum($n['shown']), 'Shown in lists', $chg('shown') ?: 'Each person counts once a day', null, 'blue'))
        . sdUiStat(sdAnNum($n['views']), 'Car views', $chg('views'), null, 'blue')
        . sdUiStat(sdAnNum($n['leads']), 'Enquiries', $chg('leads'), null, 'amber')
        . sdUiStat(sdAnNum($n['sold']), 'Sold', implode(' · ', array_filter([$chg('sold'), !empty($o['value']) && $n['sold'] > 0 ? sdRand($n['sold_value']) . ' in cars' : ''])), null, 'green')
        . '</div>';

    $tabs = [];
    foreach (SD_AN_MEASURES as $k => [$label]) {
        if ($k !== 'visits' || $r['visits']) {
            $tabs[$k] = ['label' => $label, 'href' => sdAnUrl($path, $params, ['show' => $k]) . '#trend'];
        }
    }
    $html .= '<section class="ui-card an-card" id="trend"><h2 class="an-card__title">' . sdUiE(SD_AN_MEASURES[$measure][0] . ' by ' . $p['unit']) . '</h2>'
        . sdUiSegmented($tabs, $measure, 'What the chart shows') . sdAnChart($r['series'], $measure, $p, $measure === 'visits' ? ($r['visits_since'] ?? $r['since']) : ($measure === 'views' ? $r['since'] : null)) . '</section>';

    $html .= '<div class="an-two"><section class="ui-card an-card"><h2 class="an-card__title">From list to sale</h2>' . sdAnFunnel($r) . '</section>'
        . '<section class="ui-card an-card"><h2 class="an-card__title">What people tapped</h2>'
        . sdAnBars(['WhatsApp' => $n['whatsapp'], 'Enquire' => $n['enquire'], 'Photos' => $n['photos'], 'Save' => $n['saves'], 'Share' => $n['shares']]) . '</section></div>';

    if ($r['visits']) {
        $src = $notes = [];
        $all = array_sum($r['sources']);
        foreach ($r['sources'] as $k => $v) {
            $src[SD_AN_SOURCES[$k] ?? $k] = $v;
            $notes[SD_AN_SOURCES[$k] ?? $k] = sdAnPct($v, $all);
        }
        $html .= '<section class="ui-card an-card"><h2 class="an-card__title">Where visitors came from</h2>' . sdAnBars($src, $notes) . '</section>';
    }
    if (!empty($o['interest']['make'])) {
        $html .= '<section class="ui-card an-card"><h2 class="an-card__title">What buyers open here</h2><p class="ui-card__sub">Car views by make, body type and price.</p><div class="an-three">';
        foreach (['make' => 'Make', 'body' => 'Body type', 'price' => 'Price'] as $k => $label) {
            $html .= '<div><h3 class="an-card__sub">' . $label . '</h3>' . sdAnBars($o['interest'][$k]) . '</div>';
        }
        $html .= '</div></section>';
    }
    $html .= $o['after'] ?? '';
    $html .= '<section class="an-block"><h2 class="ui-section-title">Cars doing best</h2>'
        . ($r['cars'] ? sdAnCarsTable($r['cars']) : '<p class="an-none">No cars were shown, opened or enquired about in this period yet.</p>') . '</section>';
    return $html . '<p class="ui-field__help an-how">Each person counts once a day for each car or desk. Bots, and people who work on SalesDesk, aren’t counted.</p>';
}

/** Average minutes to first contact, in words: "40 min", "5 hours", "3 days"; a dash when nobody has been contacted. */
function sdAnFirstContact(mixed $mins): string
{
    if ($mins === null) {
        return '–';
    }
    $m = max(1, (int) round((float) $mins));
    return $m < 90 ? $m . ' min' : ($m < 2880 ? round($m / 60) . ' hours' : round($m / 1440) . ' days');
}

/** Where the period's enquiries stand now, on the dealership's and the exec's own pages. */
function sdAnPipelineHtml(array $scope, array $period, string $sub = ''): string
{
    $rows = [];
    foreach (sdAnRows("SELECT l.status, COUNT(*) AS n FROM leads l WHERE {$scope['l'][0]} AND l.created_at >= ? AND l.created_at < ?
                       GROUP BY l.status ORDER BY FIELD(l.status, 'new', 'contacted', 'test_drive', 'negotiation', 'closed', 'lost')",
        [...$scope['l'][1], $period['from'], sdAnShift($period['to'], 1)]) as $r) {
        $rows[SD_UI_STATES[$r['status']][0] ?? $r['status']] = (int) $r['n'];
    }
    return $rows ? '<section class="ui-card an-card"><h2 class="an-card__title">Where this period’s enquiries are now</h2>'
        . ($sub !== '' ? '<p class="ui-card__sub">' . sdUiE($sub) . '</p>' : '') . sdAnBars($rows) . '</section>' : '';
}

/** Brokers' desks on these cars, "straight on SalesDesk" included. $broker: where a broker's own report is (?desk= is added). */
function sdAnBrokersSection(array $scope, array $period, string $title, string $broker, string $foot = ''): string
{
    $rows = [];
    foreach (sdAnBrokersOn($scope, $period, 10) as $id => $b) {
        if ($id !== 0 && !isset($b['name'])) {
            continue;
        }
        $rows[] = ['broker' => $id === 0
            ? sdAnName('Straight on SalesDesk', 'No broker')
            : sdAnName((string) $b['name'], (string) $b['broker'], $b['live'] ? $broker . '?' . http_build_query(['desk' => $id, 'range' => $period['key']]) : null)] + $b;
    }
    return '<section class="an-block"><h2 class="ui-section-title">' . sdUiE($title) . '</h2>'
        . ($rows ? sdAnTable(['broker' => ['Broker', false]] + SD_AN_COLS, $rows) : '<p class="an-none">No broker activity on these cars in this period yet.</p>')
        . ($foot !== '' ? '<p class="an-block__foot">' . $foot . '</p>' : '') . '</section>';
}

/**
 * A dealership's sales execs: traffic on the cars they listed; the enquiries assigned to them and their time to first
 * contact. $exec: where an exec's own report is (?id= is added), or null.
 */
function sdAnExecsSection(int $dealerId, array $scope, array $period, string $title, ?string $exec = null): string
{
    require_once __DIR__ . '/crm.php';
    $end     = sdAnShift($period['to'], 1);
    $crm     = sdCrmReady();
    $traffic = sdAnTrafficBy($scope, $period, 'exec_id');
    $leads   = [];
    $who = $crm ? 'l.assigned_user_id' : '(SELECT se.user_id FROM cars c JOIN sales_executives se ON se.id = c.uploaded_by_exec_id WHERE c.id = l.car_id)';
    foreach (sdAnRows("SELECT {$who} AS uid, COUNT(*) AS leads, " . ($crm ? 'AVG(TIMESTAMPDIFF(MINUTE, l.created_at, l.first_contact_at))' : 'NULL') . " AS mins
                       FROM leads l WHERE l.dealer_id = ? AND l.created_at >= ? AND l.created_at < ? GROUP BY uid", [$dealerId, $period['from'], $end]) as $x) {
        $leads[(int) $x['uid']] = $x;
    }
    $sold = array_column(sdAnRows("SELECT {$who} AS uid, COUNT(*) AS n FROM leads l WHERE l.dealer_id = ? AND l.status = 'closed'
                                   AND l.status_updated_at >= ? AND l.status_updated_at < ? GROUP BY uid", [$dealerId, $period['from'], $end]), 'n', 'uid');
    $execs = [];
    foreach (sdAnRows("SELECT se.id, se.user_id, se.job_title, se.verification_status, TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS name,
                              (SELECT COUNT(*) FROM cars c WHERE c.uploaded_by_exec_id = se.id AND c.dealer_id = se.dealer_id AND c.status = 'active') AS cars
                       FROM sales_executives se LEFT JOIN profiles p ON p.user_id = se.user_id
                       WHERE se.dealer_id = ? AND se.verification_status IN ('verified', 'suspended')", [$dealerId]) as $x) {
        $l       = $leads[(int) $x['user_id']] ?? ['leads' => 0, 'mins' => null];
        $execs[] = ['exec' => sdAnName((string) $x['name'], (string) $x['job_title'], $exec ? $exec . '?' . http_build_query(['id' => (int) $x['id'], 'range' => $period['key']]) : null,
                        $x['verification_status'] === 'verified' ? '' : sdUiPill('suspended')),
                    'cars' => $x['cars'], 'views' => $traffic[(int) $x['id']]['views'] ?? 0, 'leads' => $l['leads'], 'sold' => $sold[(int) $x['user_id']] ?? 0,
                    'time' => ['html' => sdUiE(sdAnFirstContact($l['mins']))]];
    }
    usort($execs, static fn(array $a, array $b): int => [$b['sold'], $b['leads'], $b['views']] <=> [$a['sold'], $a['leads'], $a['views']]);
    return $execs ? '<section class="an-block"><h2 class="ui-section-title">' . sdUiE($title) . '</h2>'
        . sdAnTable(['exec' => ['Sales exec', false], 'cars' => ['Live cars', true], 'views' => ['Car views', true], 'leads' => ['Enquiries', true], 'sold' => ['Sold', true], 'time' => ['First contact', true]], $execs) . '</section>' : '';
}

/** Average minutes to first contact on a scope's enquiries in the period, or null. */
function sdAnFirstContactMins(array $scope, array $period): mixed
{
    require_once __DIR__ . '/crm.php';
    return sdCrmReady() ? sdAnRows("SELECT AVG(TIMESTAMPDIFF(MINUTE, l.created_at, l.first_contact_at)) AS m FROM leads l WHERE {$scope['l'][0]} AND l.created_at >= ? AND l.created_at < ?",
        [...$scope['l'][1], $period['from'], sdAnShift($period['to'], 1)])[0]['m'] : null;
}
