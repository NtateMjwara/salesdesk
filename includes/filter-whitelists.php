<?php
/**
 * SalesDesk — Shared filter whitelists
 *
 * Single source of truth for fuel_type / transmission / drivetrain
 * filter values. These must match exactly what app/dealer/car-upload.php's
 * wizard writes to cars.fuel_type / cars.transmission / cars.drivetrain.
 *
 * WHY THIS FILE EXISTS: cars-for-sale/index.php and broker/index.php each
 * used to keep their own hardcoded copies of these arrays. They drifted —
 * cars-for-sale/index.php got a whitelist fix (matching car-upload.php's
 * real values) that broker/index.php never received, so broker storefront
 * filters were silently broken (checking a box that could never match a
 * real row). One shared file means that class of bug can't happen again:
 * fix it here once, both pages pick it up.
 *
 * If car-upload.php's wizard options ever change, update ONLY this file.
 */

declare(strict_types=1);

require_once __DIR__ . '/vehicle_vocab.php';

function sdFuelTypeWhitelist(): array
{
    return [
        'Petrol', 'Diesel', 'Electric', 'Hybrid', 'Plug-in Hybrid (PHEV)',
        'Hydrogen', 'LPG (Autogas)', 'CNG (Natural Gas)', 'Flex Fuel (E85/Ethanol)',
    ];
}

function sdTransmissionWhitelist(): array
{
    return ['Automatic', 'Manual', 'Semi-Automatic', 'DSG', 'CVT'];
}

function sdDrivetrainWhitelist(): array
{
    return ['FWD', 'RWD', 'AWD', '4WD'];
}

/**
 * Car makes (0013, 0033): the vehicle vocabulary's makes (includes/vehicle_vocab.php), the same list
 * List a car, Edit car, the importers and the organisation brand pickers use, so an org's brands always
 * match real cars.make values.
 */
function sdCarMakes(): array
{
    return sdVocabMakes();
}

/** Other spellings of each make (e.g. Volkswagen ↔ VW), for cars saved before 0033 tidied them. */
function sdCarMakeAliases(): array
{
    $out = [];
    foreach (sdVocabMakes() as $m) {
        $out[$m] = array_values(array_diff(sdVocabMakeVariants($m), [$m]));
    }
    return $out;
}

/** A brand plus all its spellings ("Range Rover", saved as a brand before 0033, means Land Rover). */
function sdMakeVariants(string $make): array
{
    return sdVocabMakeVariants($make);
}
