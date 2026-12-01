<?php
/**
 * SalesDesk — Broker payouts and Stitch (0043; 1 Dec 2026).
 * Spec: docs/decisions/payments-stitch.md §Payouts.
 *
 * Sfiso first chose "Stitch sends payouts on approval". SalesDesk's Stitch account turned out to be Stitch EXPRESS, and
 * Express can't pay third parties: its only outgoing money is a withdrawal of SalesDesk's balance to SalesDesk's own
 * verified bank account (POST /api/v1/withdrawal). So broker payouts (commission and push fees) stay as they were:
 * a superadmin pays by EFT and records it in Admin → Payouts (four-eyes, step-up and bank encryption unchanged).
 *
 * The functions below keep Admin → Payouts and the daily job working without the "Pay with Stitch" button. If
 * SalesDesk later moves to a Stitch account with disbursements (Stitch's enterprise API), the first version of this
 * file is in git (commit 824fdfb, includes/stitch_payouts.php) and the 0043 columns (provider, provider_ref,
 * provider_status, provider_by; push_payouts 'processing') are still there for it.
 */

declare(strict_types=1);

require_once __DIR__ . '/stitch.php';
require_once __DIR__ . '/payouts.php';
require_once __DIR__ . '/push_earnings.php';

/** Can Stitch send broker payouts? Not on Stitch Express. */
function sdStitchPayoutsOn(): bool
{
    return false;
}

function sdStitchCanPayBank(?string $bankName): bool
{
    return false;
}

function sdStitchSendCommissionPayout(int $payoutId, int $actorId): array
{
    return [false, 'Stitch Express can’t pay brokers. Pay this one by EFT and record it.'];
}

function sdStitchSendPushPayout(int $payoutId, int $actorId): array
{
    return [false, 'Stitch Express can’t pay brokers. Pay this one by EFT and record it.'];
}

/** Daily: nothing is sent through Stitch, so nothing to check. */
function sdStitchReconcilePayouts(): array
{
    return [];
}

/** A short label for a payout marked as sent through Stitch (none are on Express). */
function sdStitchDisbursementLabel(string $state): string
{
    return 'Sent to Stitch';
}
