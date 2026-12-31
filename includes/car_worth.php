<?php
/**
 * SalesDesk — "What's my car worth?" (private sellers, phase 4; Sfiso, 31 Dec 2026: open to everyone, no sign-in).
 *
 * The middle half (25th to 75th percentile) of the asking prices of similar cars on SalesDesk: the same make and model
 * (one vehicle vocabulary), a year either side, used or demo, and similar kilometres (the same band as the car page's
 * price context, includes/price_context.php). Shown only with at least SD_PRICE_MIN_SIMILAR (5) such cars; otherwise
 * "Too few to compare". A guide from asking prices, never an offer, and never "overpriced".
 *
 * Public and not personal, so results go through sdCache() (2 minutes). No migration needed.
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/cache.php';
require_once __DIR__ . '/vehicle_vocab.php';
require_once __DIR__ . '/price_context.php';   // SD_PRICE_MIN_SIMILAR, sdPriceQuantile(), sdPublicCarSql() via vip_network

/** Round a rand amount to the nearest R 1 000. */
function sdCarWorthRound(float $v): int
{
    return (int) (round($v / 1000) * 1000);
}

/**
 * The estimate. Returns null when the input isn't usable, else
 * ['ok' => bool, 'count' => n, 'low' => R, 'high' => R, 'km_low' => km, 'km_high' => km, 'years' => 'Y–Y',
 *  'make' => canonical make, 'model' => canonical model].
 * 'ok' false = too few similar cars (count says how many).
 */
function sdCarWorthEstimate(string $make, string $model, int $year, ?int $km): ?array
{
    $make  = trim($make);
    $model = trim($model);
    if ($make === '' || $model === '' || $year < 1980 || $year > (int) date('Y') + 1 || ($km !== null && ($km < 0 || $km > 1500000))) {
        return null;
    }
    $norm  = sdVocabNormalise($make, $model);
    $make  = (string) ($norm['make'] ?? $make);
    $model = (string) ($norm['model'] ?? $model);
    $key   = 'car_worth_' . md5(strtolower($make . '|' . $model) . '|' . $year . '|' . ($km ?? 'x'));
    return sdCache($key, 120, static function () use ($make, $model, $year, $km) {
        $where  = ["c.status = 'active'", sdPublicCarSql('c'), 'd.is_active = 1', 'c.make = ?', 'c.model = ?',
                   'c.year BETWEEN ? AND ?', "c.condition_type IN ('used', 'demo')", 'c.price > 0'];
        $params = [$make, $model, $year - 1, $year + 1];
        if ($km !== null) {
            $band = max(20000, (int) round($km * 0.3));
            $where[] = 'c.mileage BETWEEN ? AND ?';
            array_push($params, max(0, $km - $band), $km + $band);
        }
        try {
            $st = Database::getInstance()->prepare("SELECT c.price, c.mileage FROM cars c JOIN dealers d ON d.id = c.dealer_id
                                                    WHERE " . implode(' AND ', $where) . " LIMIT 300");
            $st->execute($params);
            $rows = $st->fetchAll();
        } catch (Throwable $e) {
            error_log('[SalesDesk car worth] ' . $e->getMessage());
            $rows = [];
        }
        $out = ['ok' => false, 'count' => count($rows), 'make' => $make, 'model' => $model,
                'years' => ($year - 1) . '–' . ($year + 1)];
        if (count($rows) < SD_PRICE_MIN_SIMILAR) {
            return $out;
        }
        $prices = array_map(static fn($r) => (float) $r['price'], $rows);
        sort($prices);
        $kms = array_values(array_filter(array_map(static fn($r) => $r['mileage'] !== null ? (int) $r['mileage'] : null, $rows),
                                         static fn($v) => $v !== null));
        sort($kms);
        $low  = sdCarWorthRound(sdPriceQuantile($prices, 0.25));
        $high = sdCarWorthRound(sdPriceQuantile($prices, 0.75));
        if ($high <= $low) {
            $high = $low + 1000;
        }
        return array_merge($out, [
            'ok'      => true,
            'low'     => $low,
            'high'    => $high,
            'km_low'  => $kms ? (int) (round(sdPriceQuantile($kms, 0.25) / 1000) * 1000) : null,
            'km_high' => $kms ? (int) (round(sdPriceQuantile($kms, 0.75) / 1000) * 1000) : null,
        ]);
    });
}

/** "R 112 000" */
function sdCarWorthRand(int $v): string
{
    return 'R ' . number_format($v, 0, '.', ' ');
}
