<?php
/**
 * SalesDesk — price context from SalesDesk's own listings (buyer experience phase 3).
 *
 * Decided (Sfiso, 30 Nov 2026): show where a car's price sits among genuinely similar cars on SalesDesk, with
 * those cars listed, and a "Good price" label only when it's clearly below them. Never "overpriced" or "above
 * market". No licensed valuation data: everything comes from cars on sale here, so nothing shows unless there
 * are enough of them.
 *
 * Similar = same make and model (the vehicle vocabulary, 0033), a year either side, the same kind of car (new
 * against new; used and demo together) and, for used cars, mileage within 30% (at least 20 000 km either way).
 * At least SD_PRICE_MIN_SIMILAR of them, or no price context at all.
 *
 * "Good price" = at or below the cheapest quarter of the similar cars AND at least 7% under their middle price.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/vip_network.php';
require_once __DIR__ . '/listing-helpers.php';

const SD_PRICE_MIN_SIMILAR  = 5;      // fewer similar cars than this: say nothing
const SD_PRICE_GOOD_DISCOUNT = 0.07;  // at least this far under the middle price for "Good price"

/** The value at fraction $q (0–1) of a sorted list (linear between neighbours). */
function sdPriceQuantile(array $sorted, float $q): float
{
    $n = count($sorted);
    if ($n === 0) {
        return 0.0;
    }
    $pos = ($n - 1) * $q;
    $lo  = (int) floor($pos);
    $hi  = (int) ceil($pos);
    return (float) $sorted[$lo] + ($sorted[$hi] - $sorted[$lo]) * ($pos - $lo);
}

/**
 * Price context for a car, or null when there aren't enough similar cars.
 * $car needs id, make, model, year, mileage, price, condition_type. Links go to each car's first desk (as on
 * Cars for sale).
 * Returns [
 *   'count', 'min', 'max', 'median', 'p25', 'price', 'position' (0–100, where this car sits from cheapest to dearest),
 *   'median_pos' (0–100), 'good' (bool), 'below' (rand under the middle price, 0 if not under),
 *   'basis' (plain words: what "similar" meant), 'cars' (up to 6 of the most similar, cheapest first, with 'url'),
 * ]
 */
function sdPriceContext(array $car): ?array
{
    $price = (float) ($car['price'] ?? 0);
    $year  = (int) ($car['year'] ?? 0);
    if ($price <= 0 || $year <= 0 || trim((string) ($car['make'] ?? '')) === '' || trim((string) ($car['model'] ?? '')) === '') {
        return null;
    }
    $isNew   = ($car['condition_type'] ?? '') === 'new';
    $mileage = isset($car['mileage']) && $car['mileage'] !== '' && $car['mileage'] !== null ? (int) $car['mileage'] : null;

    $where  = ["c.status = 'active'", sdPublicCarSql('c'), 'd.is_active = 1', 'c.make = ?', 'c.model = ?',
               'c.year BETWEEN ? AND ?', 'c.id <> ?', 'c.price > 0'];
    $params = [$car['make'], $car['model'], $year - 1, $year + 1, (int) $car['id']];
    if ($isNew) {
        $where[] = "c.condition_type = 'new'";
        $basisKind = 'new';
        $basisKm   = '';
    } else {
        $where[] = "c.condition_type IN ('used', 'demo')";
        $basisKind = 'used or demo';
        $basisKm   = '';
        if ($mileage !== null) {
            $band     = max(20000, (int) round($mileage * 0.3));
            $loKm     = max(0, $mileage - $band);
            $hiKm     = $mileage + $band;
            $where[]  = 'c.mileage BETWEEN ? AND ?';
            array_push($params, $loKm, $hiKm);
            $basisKm  = number_format($loKm, 0, '.', ' ') . '–' . number_format($hiKm, 0, '.', ' ') . ' km';
        }
    }

    try {
        $st = Database::getInstance()->prepare("
            SELECT c.id, c.slug AS car_slug, c.make, c.model, c.variant, c.year, c.mileage, c.price, c.condition_type
            FROM cars c JOIN dealers d ON d.id = c.dealer_id
            WHERE " . implode(' AND ', $where) . "
            LIMIT 200
        ");
        $st->execute($params);
        $rows = $st->fetchAll();
    } catch (Throwable $e) {
        error_log('[SalesDesk price context] ' . $e->getMessage());
        return null;
    }
    if (count($rows) < SD_PRICE_MIN_SIMILAR) {
        return null;
    }

    $prices = array_map(static fn($r) => (float) $r['price'], $rows);
    sort($prices);
    $min    = $prices[0];
    $max    = $prices[count($prices) - 1];
    $median = sdPriceQuantile($prices, 0.5);
    $p25    = sdPriceQuantile($prices, 0.25);
    $span   = max($max, $price) - min($min, $price);
    $pos    = static fn(float $v): int => $span > 0 ? (int) round(($v - min($min, $price)) / $span * 100) : 50;
    $good   = $price <= $p25 && $price <= $median * (1 - SD_PRICE_GOOD_DISCOUNT);

    // The 6 most similar to show (closest year, then mileage), listed cheapest first.
    usort($rows, static function ($a, $b) use ($year, $mileage) {
        $da = abs((int) $a['year'] - $year) * 100000 + ($mileage !== null ? abs((int) $a['mileage'] - $mileage) : 0);
        $db = abs((int) $b['year'] - $year) * 100000 + ($mileage !== null ? abs((int) $b['mileage'] - $mileage) : 0);
        return $da <=> $db;
    });
    $show = array_slice($rows, 0, 6);
    usort($show, static fn($a, $b) => (float) $a['price'] <=> (float) $b['price']);
    $show = sdAttachFirstDesks(Database::getInstance(), $show);
    foreach ($show as &$s) {
        $s['url'] = html_entity_decode(sdCarUrl($s), ENT_QUOTES);
    }
    unset($s);

    return [
        'count'      => count($rows),
        'min'        => $min,
        'max'        => $max,
        'median'     => $median,
        'p25'        => $p25,
        'price'      => $price,
        'position'   => $pos($price),
        'median_pos' => $pos($median),
        'good'       => $good,
        'below'      => $price < $median ? (int) round(($median - $price) / 1000) * 1000 : 0,
        'basis'      => trim($car['make'] . ' ' . $car['model']) . ', ' . ($year - 1) . '–' . ($year + 1) . ', ' . $basisKind
                        . ($basisKm !== '' ? ', ' . $basisKm : ''),
        'cars'       => $show,
    ];
}
