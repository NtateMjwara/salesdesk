<?php
/**
 * SalesDesk — Compare up to 3 cars (buyer experience phase 4).
 *
 * The buyer ticks "Compare" on up to 3 car cards (the list lives in their browser, assets/js/public.js §Compare) and
 * opens /tools/compare/?ids=… . Each id can carry the desk the buyer saw it on ("47-sipho-d"), so the comparison's
 * links go back through that broker's desk (attribution is the desk in the URL). The page's address is the share link.
 * "Email this comparison" sends it to the buyer or someone else (sdCompareEmail), limited per IP address.
 *
 * Honest by design: only figures from the listings, the lowest price / mileage and newest year marked, the "Good price"
 * label from includes/price_context.php, and no made-up "best value" verdict.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/vip_network.php';
require_once __DIR__ . '/listing-helpers.php';
require_once __DIR__ . '/price_context.php';

const SD_COMPARE_MAX = 3;

/** "12,47-sipho-d,93" → [[12, ''], [47, 'sipho-d'], [93, '']] (at most 3, no repeats). */
function sdCompareParse(string $raw): array
{
    $out = [];
    foreach (explode(',', $raw) as $part) {
        if (!preg_match('/^\s*(\d{1,10})(?:-([a-z0-9][a-z0-9\-]{0,79}))?\s*$/', strtolower($part), $m)) {
            continue;
        }
        $id = (int) $m[1];
        if ($id > 0 && !isset($out[$id])) {
            $out[$id] = [$id, $m[2] ?? ''];
        }
        if (count($out) >= SD_COMPARE_MAX) {
            break;
        }
    }
    return array_values($out);
}

/** The ids string for a list of [id, desk]. */
function sdCompareIds(array $items): string
{
    return implode(',', array_map(static fn($i) => $i[0] . ($i[1] !== '' ? '-' . $i[1] : ''), $items));
}

/** The ids string for a URL, commas left readable ("12,47-sipho-d"). */
function sdCompareUrlIds(array $items): string
{
    return str_replace('%2C', ',', rawurlencode(sdCompareIds($items)));
}

/**
 * The cars to compare, in the order asked, each with 'url' (through the desk when it lists the car, else its first
 * desk, else the platform page), 'monthly' and 'price_ctx'. Cars that are sold or no longer public are left out.
 */
function sdCompareLoad(array $items): array
{
    if (!$items) {
        return [];
    }
    $ids = array_map(static fn($i) => (int) $i[0], $items);
    $ph  = implode(',', array_fill(0, count($ids), '?'));
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("
        SELECT c.id, c.slug AS car_slug, c.make, c.model, c.variant, c.year, c.price, c.mileage, c.condition_type,
               c.body_type, c.colour, c.transmission, c.fuel_type, c.drivetrain, c.engine_capacity_cc, c.power_kw,
               c.torque_nm, c.fuel_consumption_l100km, c.doors, c.seats, c.previous_owners, c.service_history,
               c.has_service_book, c.warranty_type, c.warranty_expiry_date, c.service_plan_expiry_date, c.image_urls,
               d.company_name AS dealer_name, d.verification_status AS dealer_verified, a.city AS dealer_city,
               a.province AS dealer_province
        FROM cars c
        JOIN dealers d        ON d.id = c.dealer_id
        LEFT JOIN addresses a ON a.id = d.address_id
        WHERE c.id IN ({$ph}) AND c.status = 'active' AND d.is_active = 1 AND " . sdPublicCarSql('c') . "
    ");
    $st->execute($ids);
    $byId = [];
    foreach (sdAttachFirstDesks($pdo, $st->fetchAll()) as $row) {
        $byId[(int) $row['id']] = $row;
    }

    // A desk asked for in the link counts only if that desk really lists the car.
    $deskSt = $pdo->prepare("
        SELECT sd.slug, sd.display_name FROM broker_inventory bi JOIN salesdesks sd ON sd.id = bi.salesdesk_id
        WHERE bi.car_id = ? AND sd.slug = ? AND sd.is_active = 1 LIMIT 1
    ");
    $out = [];
    foreach ($items as [$id, $desk]) {
        if (!isset($byId[$id])) {
            continue;
        }
        $car = $byId[$id];
        if ($desk !== '') {
            $deskSt->execute([$id, $desk]);
            if ($d = $deskSt->fetch()) {
                $car['desk_slug'] = $d['slug'];
                $car['desk_name'] = $d['display_name'];
            }
        }
        $car['url']       = html_entity_decode(sdCarUrl($car), ENT_QUOTES);
        $car['monthly']   = function_exists('estimateMonthlyPayment') ? estimateMonthlyPayment((float) $car['price']) : null;
        $car['price_ctx'] = sdPriceContext($car);
        $out[] = $car;
    }
    return $out;
}

/**
 * The comparison table: [label, value per car (string, '' = not given), 'best' => index set of the best ones or []].
 * Only objective bests: lowest price, lowest mileage, newest year.
 */
function sdCompareRows(array $cars): array
{
    $km   = static fn($v) => $v === null || $v === '' ? '' : number_format((int) $v, 0, '.', ' ') . ' km';
    $rand = static fn($v) => 'R ' . number_format((float) $v, 0, '.', ' ');
    $yes  = static fn($v) => (int) $v ? 'Yes' : '';   // 0 also means "not given" for older listings
    $date = static fn($v) => $v ? date('M Y', strtotime((string) $v)) : '';
    $hist = ['full' => 'Full', 'partial' => 'Partial', 'none' => 'None'];                 // 'unknown' shows nothing
    $warr = ['manufacturer' => 'Manufacturer', 'dealer' => 'Dealer', 'extended' => 'Extended'];   // 'none' is also the default
    $defs = [
        ['Price',           static fn($c) => $rand($c['price']),                      'min', 'price'],
        ['Est. per month',  static fn($c) => $c['monthly'] ? $rand(round($c['monthly'])) : '', null, null],
        ['Price compared',  static fn($c) => $c['price_ctx'] ? ($c['price_ctx']['good'] ? 'Good price' : 'Within the range of similar cars') : '', null, null],
        ['Year',            static fn($c) => (string) $c['year'],                     'max', 'year'],
        ['Mileage',         static fn($c) => $km($c['mileage']),                      'min', 'mileage'],
        ['Condition',       static fn($c) => ucfirst((string) $c['condition_type']),  null, null],
        ['Body',            static fn($c) => (string) $c['body_type'],                null, null],
        ['Fuel',            static fn($c) => (string) $c['fuel_type'],                null, null],
        ['Gearbox',         static fn($c) => (string) $c['transmission'],             null, null],
        ['Drive',           static fn($c) => (string) $c['drivetrain'],               null, null],
        ['Engine',          static fn($c) => $c['engine_capacity_cc'] ? number_format((int) $c['engine_capacity_cc'], 0, '.', ' ') . ' cc' : '', null, null],
        ['Power',           static fn($c) => $c['power_kw'] ? (int) $c['power_kw'] . ' kW' : '', null, null],
        ['Torque',          static fn($c) => $c['torque_nm'] ? (int) $c['torque_nm'] . ' Nm' : '', null, null],
        ['Fuel use',        static fn($c) => $c['fuel_consumption_l100km'] ? rtrim(rtrim(number_format((float) $c['fuel_consumption_l100km'], 1), '0'), '.') . ' l/100 km' : '', null, null],
        ['Seats',           static fn($c) => $c['seats'] ? (string) (int) $c['seats'] : '', null, null],
        ['Doors',           static fn($c) => $c['doors'] ? (string) (int) $c['doors'] : '', null, null],
        ['Colour',          static fn($c) => (string) $c['colour'],                   null, null],
        ['Previous owners', static fn($c) => $c['previous_owners'] !== null && $c['previous_owners'] !== '' ? (string) (int) $c['previous_owners'] : '', null, null],
        ['Service history', static fn($c) => $hist[$c['service_history'] ?? ''] ?? '', null, null],
        ['Service book',    static fn($c) => $yes($c['has_service_book']),            null, null],
        ['Warranty',        static fn($c) => trim(($warr[$c['warranty_type'] ?? ''] ?? '') . ($c['warranty_expiry_date'] ? ' until ' . $date($c['warranty_expiry_date']) : '')), null, null],
        ['Service plan',    static fn($c) => $c['service_plan_expiry_date'] ? 'Until ' . $date($c['service_plan_expiry_date']) : '', null, null],
        ['Dealership',      static fn($c) => trim($c['dealer_name'] . ($c['dealer_city'] ? ', ' . $c['dealer_city'] : '')), null, null],
    ];
    $rows = [];
    foreach ($defs as [$label, $fmt, $best, $key]) {
        $vals = array_map($fmt, $cars);
        if (!array_filter($vals, static fn($v) => $v !== '')) {
            continue;   // nobody gave it: leave the row out
        }
        $bestIdx = [];
        if ($best && count($cars) > 1) {
            $nums = [];
            foreach ($cars as $i => $c) {
                if ($c[$key] !== null && $c[$key] !== '') $nums[$i] = (float) $c[$key];
            }
            if (count($nums) > 1 && count(array_unique($nums)) > 1) {
                $target  = $best === 'min' ? min($nums) : max($nums);
                $bestIdx = array_keys(array_filter($nums, static fn($n) => $n === $target));
            }
        }
        $differs = count(array_unique($vals)) > 1;
        $rows[]  = ['label' => $label, 'values' => $vals, 'best' => $bestIdx, 'differs' => $differs];
    }
    return $rows;
}

/**
 * Email a comparison (to the buyer or someone they choose). Nothing about the recipient is kept.
 * Returns [ok, message].
 */
function sdCompareEmail(array $items, string $to, string $fromName): array
{
    require_once __DIR__ . '/buyer_mail.php';
    $to       = trim($to);
    $fromName = trim(preg_replace('/[^\p{L}\p{N} \'\.\-]/u', '', $fromName) ?? '');
    $fromName = mb_substr($fromName, 0, 40);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return [false, 'Please enter a valid email address.'];
    }
    $cars = sdCompareLoad($items);
    if (count($cars) < 2) {
        return [false, 'Add at least two cars that are still for sale to compare.'];
    }
    if (!sdBuyerEmailAllowed('compare', 5)) {
        return [false, 'That’s a lot of emails from here. Please try again in an hour.'];
    }

    $e    = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    $link = sdSiteUrl('/tools/compare/?ids=' . sdCompareUrlIds((array_map(static fn($c) => [(int) $c['id'], (string) ($c['desk_slug'] ?? '')], $cars))));
    $rows = '';
    foreach ($cars as $c) {
        $title = trim($c['year'] . ' ' . $c['make'] . ' ' . $c['model']);
        $bits  = array_filter([
            $c['mileage'] !== null ? number_format((int) $c['mileage'], 0, '.', ' ') . ' km' : '',
            (string) $c['transmission'], (string) $c['fuel_type'], (string) $c['dealer_city'],
        ]);
        $good  = $c['price_ctx'] && $c['price_ctx']['good'] ? ' <span style="font-size:12px;font-weight:700;color:#0b6b3a;">Good price</span>' : '';
        $rows .= '<tr><td style="padding:12px 0;border-bottom:1px solid #e2e8f0;">'
               . '<a href="' . $e(sdSiteUrl($c['url'] . '?via=salesdesk')) . '" style="font-size:15px;font-weight:700;color:#0f172a;text-decoration:none;">' . $e($title) . '</a>'
               . ($c['variant'] ? '<div style="font-size:13px;color:#64748b;">' . $e($c['variant']) . '</div>' : '')
               . '<div style="font-size:13px;color:#64748b;">' . $e(implode(' · ', $bits)) . '</div></td>'
               . '<td style="padding:12px 0;border-bottom:1px solid #e2e8f0;text-align:right;white-space:nowrap;font-size:15px;font-weight:700;color:#0f172a;">'
               . 'R&nbsp;' . number_format((float) $c['price'], 0, '.', '&nbsp;') . $good . '</td></tr>';
    }
    $who  = $fromName !== '' ? $e($fromName) . ' shared' : 'Here is';
    $body = '<h1 style="font-size:20px;color:#0f172a;margin:0 0 8px;">' . $who . ' a comparison of ' . count($cars) . ' cars</h1>'
          . '<p style="font-size:14px;color:#475569;line-height:1.6;margin:0 0 12px;">Side by side on SalesDesk, with every spec the dealers listed.</p>'
          . '<table width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 20px;">' . $rows . '</table>'
          . '<a href="' . $e($link) . '" style="display:inline-block;background:#0f4c9e;color:#fff;font-size:14px;font-weight:600;padding:12px 24px;border-radius:8px;text-decoration:none;">See the full comparison</a>'
          . '<p style="font-size:12px;color:#94a3b8;line-height:1.6;margin:20px 0 0;">Prices are the dealers’ asking prices.</p>';
    $footer = 'Someone sent you this comparison from SalesDesk. We don’t keep your email address, and you won’t hear from us again because of it.';
    $ok = sdBuyerMail($to, ($fromName !== '' ? $fromName . ' shared a car comparison' : 'Your car comparison') . ' — SalesDesk', $body, $footer, null, 'See the full comparison: ' . $link);
    return $ok ? [true, 'Sent to ' . $to . '.'] : [false, 'We couldn’t send the email right now. Please try again later.'];
}
