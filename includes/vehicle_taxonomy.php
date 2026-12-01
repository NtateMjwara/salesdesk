<?php
/**
 * SalesDesk — Vehicle taxonomy for the public site (Dec 2026)
 * includes/vehicle_taxonomy.php
 *
 * THE one place the public pages get their vehicle lists and labels from: the homepage tiles, the hero
 * search, /cars-for-sale/, the desk storefront, the mobile menu and the active-filter chips all read it,
 * so a body type, a condition or a price step is named and ordered the same everywhere.
 *
 * Built on the vehicle vocabulary (includes/vehicle_vocab.php, 0033), which stays the source of what a
 * make, model or body type IS. This file adds how they are SHOWN: order, singular and plural labels,
 * and the filter option lists (conditions, provinces, fuel, transmission, drivetrain, price, mileage).
 *
 * Values sent in URLs never change here (body_type[]=SUV, condition=used, province=Gauteng …), only labels.
 */

declare(strict_types=1);

require_once __DIR__ . '/vehicle_vocab.php';
require_once __DIR__ . '/filter-whitelists.php';

/** Condition filter: URL value => label. '' is "any". */
const SD_TAX_CONDITIONS = ['' => 'Any', 'used' => 'Used', 'new' => 'New', 'demo' => 'Demo'];

/** South Africa's nine provinces, in the order the site lists them. */
const SD_TAX_PROVINCES = [
    'Gauteng', 'Western Cape', 'KwaZulu-Natal', 'Eastern Cape', 'Limpopo',
    'Mpumalanga', 'North West', 'Free State', 'Northern Cape',
];

/**
 * Body types in display order (most-searched first), with their singular and plural labels.
 * Keys are the vocabulary's canonical values (sdVocabBodyTypes()). The first eight are the homepage tiles.
 */
const SD_TAX_BODY_TYPES = [
    'SUV'           => ['SUV',           'SUVs & 4×4s'],
    'Bakkie'        => ['Bakkie',        'Bakkies'],
    'Hatchback'     => ['Hatchback',     'Hatchbacks'],
    'Sedan'         => ['Sedan',         'Sedans'],
    'Crossover'     => ['Crossover',     'Crossovers'],
    'MPV'           => ['MPV',           'Family & MPV'],
    'Coupe'         => ['Coupe',         'Coupes'],
    'Station Wagon' => ['Station wagon', 'Wagons'],
    'Convertible'   => ['Convertible',   'Convertibles'],
    'Minibus'       => ['Minibus',       'Minibuses'],
    'Van'           => ['Van',           'Vans'],
    'Truck'         => ['Truck',         'Trucks'],
];

/** Price steps for the min / max price selects (rand). */
const SD_TAX_PRICE_STEPS = [50000, 100000, 150000, 200000, 250000, 300000, 400000, 500000,
                            600000, 750000, 1000000, 1500000, 2000000];

/** Mileage steps for the min / max mileage selects (km). */
const SD_TAX_MILEAGE_STEPS = [10000, 30000, 50000, 80000, 100000, 150000, 200000];

/** Canonical body type for any stored spelling ("Hatch" → "Hatchback"). */
function sdTaxBodyCanonical(?string $raw): string
{
    return sdVocabBodyType($raw)[0];
}

/** "SUV" / "SUVs & 4×4s" for any stored spelling. Unknown types show tidied, as stored. */
function sdTaxBodyLabel(?string $raw, bool $plural = false): string
{
    $c = sdTaxBodyCanonical($raw);
    return SD_TAX_BODY_TYPES[$c][$plural ? 1 : 0] ?? $c;
}

/**
 * Sort body type values (as stored on cars) into the taxonomy's order; unknown ones last, A–Z.
 *
 * @param list<string> $values
 * @return list<string>
 */
function sdTaxSortBodyTypes(array $values): array
{
    $rank = array_flip(array_keys(SD_TAX_BODY_TYPES));
    usort($values, static function ($a, $b) use ($rank) {
        $ra = $rank[sdTaxBodyCanonical($a)] ?? 999;
        $rb = $rank[sdTaxBodyCanonical($b)] ?? 999;
        return [$ra, $a] <=> [$rb, $b];
    });
    return array_values(array_unique($values));
}

/** Fuel, transmission and drivetrain options (the same lists the filters whitelist). */
function sdTaxFuelTypes(): array     { return sdFuelTypeWhitelist(); }
function sdTaxTransmissions(): array { return sdTransmissionWhitelist(); }
function sdTaxDrivetrains(): array   { return sdDrivetrainWhitelist(); }

/** "R50k", "R1.5m". */
function sdTaxPriceLabel(int $rand): string
{
    return $rand >= 1000000
        ? 'R' . rtrim(rtrim(number_format($rand / 1000000, 2), '0'), '.') . 'm'
        : 'R' . number_format($rand / 1000) . 'k';
}

/** "30k km". */
function sdTaxKmLabel(int $km): string
{
    return number_format($km / 1000) . 'k km';
}

/**
 * A step list with the visitor's own values added (a URL may carry price_max=325000), sorted.
 *
 * @param list<int> $steps
 * @param list<?int> $current
 * @return list<int>
 */
function sdTaxStepsWith(array $steps, array $current): array
{
    foreach ($current as $v) {
        if ($v !== null && !in_array($v, $steps, true)) {
            $steps[] = $v;
        }
    }
    sort($steps);
    return $steps;
}
