<?php
/**
 * SalesDesk — Buyer demand (1 Dec 2026, on top of car requests 0036; plan setting 0037).
 *
 * Anonymous demand from car requests, for dealers, brokers and admins: "14 buyers want a bakkie up to R500 000".
 * Decided by Sfiso (1 Dec 2026):
 *   - Dealers and brokers see it in the portal (a page and a card on Today); admins get the full view.
 *   - Free plans see the top SD_DEMAND_TEASER groups; paid plans (plan settings demand_detail for brokers,
 *     biz_demand_detail for businesses) see everything, by province, make and budget.
 *   - Only live requests count (confirmed, still running).
 *   - A group with fewer than SD_DEMAND_MIN_GROUP buyers is never shown (folded into "Other"), so no one buyer's
 *     request can be recognised. Counts and criteria only: never an email address or anything about who asked.
 *
 * Spec: docs/decisions/buyer-experience.md §Buyer demand.
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/cache.php';
require_once __DIR__ . '/car_requests.php';

const SD_DEMAND_MIN_GROUP = 3;
const SD_DEMAND_TEASER    = 3;
/** Budget bands by the buyer's "up to" price; above the last one is "over R1 000 000". */
const SD_DEMAND_BANDS     = [150000, 250000, 350000, 500000, 750000, 1000000];
const SD_DEMAND_TOP       = 1000000;   // the last band

function sdBuyerDemandReady(): bool
{
    return sdCarRequestsReady();
}

/** The band a buyer's maximum falls in: its upper bound, or 0 for "over the last band". */
function sdDemandBand(int $max): int
{
    foreach (SD_DEMAND_BANDS as $hi) {
        if ($max <= $hi) {
            return $hi;
        }
    }
    return 0;
}

function sdDemandBandLabel(int $hi): string
{
    $r = static fn(int $n): string => 'R' . number_format($n, 0, '.', ' ');
    return $hi > 0 ? 'up to ' . $r($hi) : 'over ' . $r(SD_DEMAND_TOP);
}

/** "Bakkies" / "Toyota" for a group. */
function sdDemandWhatLabel(array $g): string
{
    return $g['body_type'] !== '' ? ucfirst(sdSearchLabel(['body_type' => [$g['body_type']]])) : $g['make'];
}

/** "Bakkies up to R500 000". */
function sdDemandGroupLabel(array $g): string
{
    return sdDemandWhatLabel($g) . ' ' . sdDemandBandLabel((int) $g['hi']);
}

/**
 * Live requests' criteria, aggregated. $province narrows to buyers in that province plus those happy with anywhere.
 * $minGroup = SD_DEMAND_MIN_GROUP for dealers and brokers; admins pass 1.
 *
 * @return array{ready: bool, total: int, groups: list<array>, other: int, by_province: list<array>, by_make: list<array>,
 *               by_band: list<array>, by_body: list<array>}
 */
function sdBuyerDemand(?string $province = null, int $minGroup = SD_DEMAND_MIN_GROUP): array
{
    $empty = ['ready' => false, 'total' => 0, 'groups' => [], 'other' => 0, 'by_province' => [], 'by_make' => [],
              'by_band' => [], 'by_body' => []];
    if (!sdBuyerDemandReady()) {
        return $empty;
    }
    $province = in_array($province, SD_REQ_PROVINCES, true) ? $province : null;
    try {
        // Anonymous aggregates only (no email, token or id leaves this query), so sdCache is allowed.
        $rows = sdCache('buyer_demand_rows', 120, static function (): array {
            return Database::getInstance()->query("
                SELECT COALESCE(body_type, '') AS body_type, COALESCE(make, '') AS make, price_max, COALESCE(province, '') AS province
                FROM car_requests
                WHERE status = 'active' AND email IS NOT NULL AND (expires_at IS NULL OR expires_at > NOW())
            ")->fetchAll(PDO::FETCH_ASSOC);
        });
    } catch (Throwable $e) {
        error_log('[SalesDesk buyer demand] ' . $e->getMessage());
        return $empty;
    }

    $groups = $prov = $make = $band = $body = [];
    $total  = 0;
    foreach ($rows as $r) {
        if ($province !== null && $r['province'] !== '' && $r['province'] !== $province) {
            continue;
        }
        $total++;
        $hi = sdDemandBand((int) $r['price_max']);
        // A group is the body type (or the make, when the buyer named only a make) and the budget band.
        $what = $r['body_type'] !== '' ? 'b:' . $r['body_type'] : ($r['make'] !== '' ? 'm:' . $r['make'] : '');
        if ($what !== '') {
            $k = $what . '|' . $hi;
            $groups[$k] ??= ['body_type' => $r['body_type'], 'make' => $r['body_type'] !== '' ? '' : $r['make'], 'hi' => $hi, 'count' => 0];
            $groups[$k]['count']++;
        }
        $p = $r['province'] !== '' ? $r['province'] : 'Anywhere in South Africa';
        $prov[$p] = ($prov[$p] ?? 0) + 1;
        if ($r['make'] !== '')      { $make[$r['make']] = ($make[$r['make']] ?? 0) + 1; }
        if ($r['body_type'] !== '') { $body[$r['body_type']] = ($body[$r['body_type']] ?? 0) + 1; }
        $band[$hi] = ($band[$hi] ?? 0) + 1;
    }

    // Biggest first; small groups never shown on their own.
    $groups = array_values($groups);
    usort($groups, static fn($a, $b) => [$b['count'], $a['hi']] <=> [$a['count'], $b['hi']]);
    $shown = array_values(array_filter($groups, static fn($g) => $g['count'] >= $minGroup));
    $other = array_sum(array_column($groups, 'count')) - array_sum(array_column($shown, 'count'));

    $list = static function (array $counts, callable $label, bool $sortByKey = false) use ($minGroup): array {
        if ($sortByKey) { ksort($counts); } else { arsort($counts); }
        $out = [];
        $smallN = 0;
        foreach ($counts as $k => $n) {
            if ($n >= $minGroup) { $out[] = ['key' => (string) $k, 'label' => $label($k), 'count' => $n]; }
            else                 { $smallN += $n; }
        }
        if ($smallN >= $minGroup) { $out[] = ['key' => '', 'label' => 'Other', 'count' => $smallN]; }
        return $out;
    };
    // Bands in price order, "over R1 000 000" (key 0) last.
    $bandSorted = $band;
    ksort($bandSorted);
    if (isset($bandSorted[0])) { $v = $bandSorted[0]; unset($bandSorted[0]); $bandSorted[0] = $v; }
    $bandList = [];
    foreach ($bandSorted as $hi => $n) {
        if ($n >= $minGroup) { $bandList[] = ['key' => (string) $hi, 'label' => ucfirst(sdDemandBandLabel((int) $hi)), 'count' => $n]; }
    }

    return [
        'ready'       => true,
        'total'       => $total,
        'groups'      => $shown,
        'other'       => $other >= $minGroup ? $other : 0,
        'by_province' => $province === null ? $list($prov, static fn($k) => (string) $k) : [],
        'by_make'     => $list($make, static fn($k) => (string) $k),
        'by_band'     => $bandList,
        'by_body'     => $list($body, static fn($k) => ucfirst(sdSearchLabel(['body_type' => [(string) $k]]))),
    ];
}

/**
 * How many cars fit a demand group, for one scope:
 *   ['dealer_id' => n]     a dealership's own cars
 *   ['salesdesk_id' => n]  a broker's desk
 *   ['market' => true, 'province' => ?string]  everything brokers can share (public, active)
 * "Fit" = same body type (or make), priced within the group's budget ("over R1 000 000": priced over it).
 */
function sdDemandStockCount(array $g, array $scope): int
{
    $w = ["c.status = 'active'", 'd.is_active = 1'];
    $v = [];
    if ($g['body_type'] !== '') {
        $w[] = 'c.body_type = ?';
        $v[] = $g['body_type'];
    } else {
        $vars = sdVocabMakeVariants($g['make']);
        $w[]  = 'c.make IN (' . implode(',', array_fill(0, count($vars), '?')) . ')';
        array_push($v, ...$vars);
    }
    $hi = (int) $g['hi'];
    if ($hi > 0) { $w[] = 'c.price <= ?'; $v[] = $hi; }
    else         { $w[] = 'c.price > ?';  $v[] = SD_DEMAND_TOP; }

    $join = 'JOIN dealers d ON d.id = c.dealer_id';
    if (!empty($scope['dealer_id'])) {
        $w[] = 'c.dealer_id = ?';
        $v[] = (int) $scope['dealer_id'];
    } elseif (!empty($scope['salesdesk_id'])) {
        $w[] = 'EXISTS (SELECT 1 FROM broker_inventory bi WHERE bi.car_id = c.id AND bi.salesdesk_id = ?)';
        $v[] = (int) $scope['salesdesk_id'];
    } else {
        $w[] = sdPublicCarSql('c');
        if (!empty($scope['province'])) {
            $join .= ' LEFT JOIN addresses a ON a.id = d.address_id';
            $w[]   = 'a.province = ?';
            $v[]   = (string) $scope['province'];
        }
    }
    try {
        $st = Database::getInstance()->prepare("SELECT COUNT(*) FROM cars c {$join} WHERE " . implode(' AND ', $w));
        $st->execute($v);
        return (int) $st->fetchColumn();
    } catch (Throwable $e) {
        error_log('[SalesDesk buyer demand] stock count: ' . $e->getMessage());
        return 0;
    }
}

/** "You have 3 cars that fit" (dealer pages). */
function sdDemandDealerStockText(int $n): string
{
    return $n === 0 ? 'You have no cars that fit' : 'You have ' . $n . ($n === 1 ? ' car that fits' : ' cars that fit');
}

/** Marketplace link for a group (broker portal): the same body type or make, within the budget. */
function sdDemandMarketplaceUrl(array $g, ?string $province = null): string
{
    $q = ['body' => $g['body_type'] !== '' ? $g['body_type'] : null, 'make' => $g['body_type'] === '' ? $g['make'] : null,
          'price_max' => (int) $g['hi'] > 0 ? (int) $g['hi'] : null, 'province' => $province];
    return '/app/broker/inventory?' . http_build_query(array_filter($q, static fn($x) => $x !== null && $x !== ''));
}
