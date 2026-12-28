<?php
/**
 * SalesDesk — the new pricing, phase 8: going live (and back).
 * Spec: docs/decisions/pricing-model.md ("Phase 8 as built").
 *
 * Admin → Plans → New pricing has the switch. Going live, in one step (superadmin, confirmed with a fresh sign-in):
 *   1. Brokers paying online for Pro or Elite (R99 / R199): the Stitch or PayFast subscription is cancelled. If one
 *      can't be cancelled, nothing else happens and the switch stays off.
 *   2. The plan catalogue: Bronze, Silver, Gold and Elite are offered; broker Free, Pro, Elite and Enterprise are not;
 *      Bronze becomes the default broker plan. The kept business plans' taglines lose their network wording.
 *      What was there before is remembered, so switching off puts it back.
 *   3. The switch: platform_config new_pricing_live = 1 and new_pricing_live_since = now.
 *   4. Enterprise businesses move to Elite. Invoiced ones are invoiced no more: the plan runs to the date
 *      already paid for, and the Plan page offers the monthly auto-debit in its last week (sdGoLiveAutoDebit()). Since
 *      0079 plans are paid by EFT invoice again: they carry on being invoiced, at Elite's price from the next invoice.
 *   5. Every broker goes onto their tier's plan (the tier worked out each night since 0053), and is told once.
 *   6. Exec seats follow each business's plan straight away.
 *
 * Switching off restores the catalogue as it was, turns the switch off and puts brokers on a tier back on the old
 * default (Free). Cancelled subscriptions and the Enterprise → Elite moves are not undone.
 */

declare(strict_types=1);

require_once __DIR__ . '/pricing_model.php';
require_once __DIR__ . '/billing.php';

/** Days before an ended invoiced plan runs out when the auto-debit can be set up (paid invoices carry this grace). */
const SD_GOLIVE_AUTODEBIT_DAYS = 7;

/** Where the catalogue as it was before go-live is kept (platform_config), so switching off can put it back. */
const SD_GOLIVE_SNAPSHOT_KEY = 'new_pricing_plan_snapshot';


// ============================================================
// READINESS
// ============================================================

/**
 * What stops the new pricing going live. Empty = it can go live.
 * @return string[]
 */
function sdGoLiveBlockers(): array
{
    require_once __DIR__ . '/tiers.php';
    require_once __DIR__ . '/plan_credit.php';
    require_once __DIR__ . '/exec_seats.php';
    require_once __DIR__ . '/lead_confirm.php';
    require_once __DIR__ . '/pushes.php';
    $out = [];
    if (sdNewPricingLive()) {
        return ['The new pricing is already live.'];
    }
    $missing = [];
    if (!sdNewPricingReady())        { $missing[] = '0051'; }
    if (!sdPlanCreditReady() || !sdExecSeatsReady()) { $missing[] = '0052'; }
    if (!sdTiersReady())             { $missing[] = '0053'; }
    if (!sdLeadConfirmReady())       { $missing[] = '0054'; }
    if (!sdPushTierColumnReady())    { $missing[] = '0055'; }
    if ($missing) {
        $out[] = 'Run database update' . (count($missing) === 1 ? ' ' : 's ') . implode(', ', $missing) . ' in Admin → Database updates first.';
        return $out;
    }
    $check = sdGoLiveChecklist();
    if ($n = count($check['multi_dealership'])) {
        $out[] = $n . ' business account' . ($n === 1 ? ' holds' : 's hold') . ' more than one dealership. Split '
            . ($n === 1 ? 'it' : 'them') . ' first (see the checklist).';
    }
    $online = sdGoLiveOnlineEnterprise();
    if ($online) {
        $out[] = count($online) . ' Enterprise business' . (count($online) === 1 ? ' pays' : 'es pay') . ' by card subscription. Cancel '
            . (count($online) === 1 ? 'it' : 'them') . ' on the Business tab first, so nobody is charged for Enterprise after go-live.';
    }
    return $out;
}

/**
 * Worth knowing before going live, but not blocking.
 * @return string[]
 */
function sdGoLiveWarnings(): array
{
    $out = [];
    require_once __DIR__ . '/stitch_billing.php';
    if (!sdStitchBillingOn()) {
        $out[] = 'Stitch card subscriptions aren’t switched on, so Pro and Elite are sold through '
            . (sdBillingAvailable() ? 'PayFast' : '“Request”, with no online payment') . ' until they are (Admin → Stitch).';
    }
    $check = sdGoLiveChecklist();
    if ($check['networks']['network_only']) {
        $out[] = count($check['networks']['network_only']) . ' dealership' . (count($check['networks']['network_only']) === 1 ? ' has' : 's have')
            . ' network-only cars that open to every broker. Tell them beforehand.';
    }
    if ($check['over_exec_seats']) {
        $out[] = count($check['over_exec_seats']) . ' dealership' . (count($check['over_exec_seats']) === 1 ? ' has' : 's have')
            . ' more sales execs than their plan allows; the newest are paused at go-live.';
    }
    return $out;
}

/** The go-live checklist, worked out once per request (the Plans page shows it and the switch reads it). */
function sdGoLiveChecklist(): array
{
    static $check = null;
    return $check ??= sdNewPricingChecklist();
}

/** Enterprise subscriptions paid by card (Stitch / PayFast) that would keep charging: must be cancelled first. */
function sdGoLiveOnlineEnterprise(): array
{
    $st = Database::getInstance()->prepare("
        SELECT s.* FROM subscriptions s JOIN plans p ON p.id = s.plan_id
        WHERE p.code = 'business_enterprise' AND s.provider IN ('stitch', 'payfast') AND s.cancel_at_period_end = 0
          AND s.status IN ('active', 'past_due')
    ");
    $st->execute();
    return array_values(array_filter($st->fetchAll(), 'sdSubscriptionGrants'));
}

/** Brokers paying online for a plan retired at go-live (Pro R99, Elite R199) whose subscription still renews. */
function sdGoLivePayingBrokers(): array
{
    $st = Database::getInstance()->prepare("
        SELECT s.* FROM subscriptions s JOIN plans p ON p.id = s.plan_id
        WHERE s.account_type = 'broker' AND p.code IN ('broker_pro', 'broker_elite')
          AND s.provider IN ('stitch', 'payfast') AND s.cancel_at_period_end = 0 AND s.status IN ('active', 'past_due')
    ");
    $st->execute();
    return array_values(array_filter($st->fetchAll(), 'sdSubscriptionGrants'));
}


// ============================================================
// GO LIVE
// ============================================================

/**
 * Switch the new pricing on. Superadmin only; the page asks for a fresh sign-in first.
 *
 * @return array{0:bool,1:string}
 */
function sdGoLive(int $actorId): array
{
    if ($err = sdEntGuard($actorId)) {
        return [false, $err];
    }
    if ($blockers = sdGoLiveBlockers()) {
        return [false, 'The new pricing can’t go live yet. ' . implode(' ', $blockers)];
    }
    @set_time_limit(600);
    $pdo = Database::getInstance();

    // 1. Stop R99 / R199 card subscriptions first: if one can't be cancelled, nothing else changes.
    $cancelled = 0;
    foreach (sdGoLivePayingBrokers() as $sub) {
        [$ok, $msg] = sdBillingCancel('broker', (int) $sub['account_id'], $actorId);
        if (!$ok) {
            return [false, 'Nothing went live: the subscription of broker #' . (int) $sub['account_id'] . ' couldn’t be cancelled. '
                . $msg . ($cancelled ? " ({$cancelled} other subscription" . ($cancelled === 1 ? ' was' : 's were') . ' cancelled; they run to their paid-through date.)' : '')];
        }
        $cancelled++;
    }

    // 2. The catalogue, remembering what it was ("broker_free=11,broker_pro=10,…": offered, default; settings hold 255
    //    characters, so each replaced tagline is kept under its own key).
    $snapshot = [];
    $flags    = [];
    foreach (sdPlans(null, true) as $p) {
        $snapshot[$p['code']] = ['is_active' => $p['is_active'] ? 1 : 0, 'is_default' => $p['is_default'] ? 1 : 0, 'tagline' => $p['tagline']];
        $flags[] = $p['code'] . '=' . ($p['is_active'] ? 1 : 0) . ($p['is_default'] ? 1 : 0);
    }
    $pdo->beginTransaction();
    try {
        sdGoLiveSetConfig(SD_GOLIVE_SNAPSHOT_KEY, implode(',', $flags), $actorId);
        $flag = $pdo->prepare("UPDATE plans SET is_active = ?, is_default = ? WHERE code = ?");
        foreach (SD_NEW_PRICING_ONLY_PLANS as $code) {
            $flag->execute([1, $code === 'broker_bronze' ? 1 : 0, $code]);
        }
        foreach (SD_RETIRED_AT_GO_LIVE_PLANS as $code) {
            $flag->execute([0, 0, $code]);
        }
        $tag = $pdo->prepare("UPDATE plans SET tagline = ? WHERE code = ?");
        foreach (SD_NEW_PRICING_TAGLINES as $code => $text) {
            if (isset($snapshot[$code]) && stripos((string) $snapshot[$code]['tagline'], 'network') !== false) {
                sdGoLiveSetConfig('new_pricing_old_tagline_' . $code, mb_substr((string) $snapshot[$code]['tagline'], 0, 255), $actorId);
                $tag->execute([$text, $code]);
            }
        }
        // 3. The switch.
        sdGoLiveSetConfig('new_pricing_live', '1', $actorId);
        sdGoLiveSetConfig('new_pricing_live_since', date('Y-m-d H:i:s'), $actorId);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('[SalesDesk go-live] ' . $e->getMessage());
        sdPlatformConfigForget();
        return [false, 'Nothing went live: the plans couldn’t be updated. ' . ($cancelled ? "{$cancelled} broker subscription(s) were cancelled; they run to their paid-through date." : '')];
    }
    sdGoLiveForgetCaches();

    // 4–6. Accounts. Each step logs its own problems and carries on: the switch is on either way.
    $ent     = sdGoLiveMoveEnterprise($actorId);
    $brokers = sdGoLiveMoveBrokers($actorId);
    $seats   = sdGoLiveExecSeats();

    $summary = ['broker_subscriptions_cancelled' => $cancelled, 'enterprise_to_elite' => $ent, 'brokers' => $brokers, 'exec_seats' => $seats];
    writeAuditLog('pricing.went_live', 'platform', 0, ['live' => 0], ['live' => 1] + $summary, $actorId);

    return [true, 'The new pricing is live. Brokers: ' . $brokers['gold'] . ' Gold, ' . $brokers['silver'] . ' Silver, ' . $brokers['bronze']
        . ' Bronze (' . $brokers['moved'] . ' moved onto their tier’s plan, ' . $brokers['told'] . ' told). '
        . $ent . ' Enterprise business' . ($ent === 1 ? '' : 'es') . ' moved to Elite, '
        . $cancelled . ' broker card subscription' . ($cancelled === 1 ? '' : 's') . ' cancelled'
        . ($seats ? ", {$seats} sales exec" . ($seats === 1 ? '' : 's') . ' paused for want of a seat' : '') . '.'];
}

/** Enterprise → Elite. Returns how many businesses moved. */
function sdGoLiveMoveEnterprise(int $actorId): int
{
    $elite = sdPlanByCode('business_elite');
    $ent   = sdPlanByCode('business_enterprise');
    if (!$elite || !$ent) {
        return 0;
    }
    $pdo  = Database::getInstance();
    $rows = $pdo->prepare("SELECT * FROM subscriptions WHERE account_type = 'organization' AND plan_id = ?");
    $rows->execute([(int) $ent['id']]);
    $moved = 0;
    foreach ($rows->fetchAll() as $sub) {
        try {
            $orgId    = (int) $sub['account_id'];
            $invoiced = ($sub['provider'] ?? '') === 'invoice';
            $until    = (string) ($sub['current_period_end'] ?? '');
            $eft      = !sdOnlinePaymentsOn();   // 0079: no auto-debit, the invoices carry on
            if ($invoiced && !$eft) {
                // Invoiced no more: the plan runs to the date already paid for (open invoices stay payable), then the
                // Plan page offers the monthly auto-debit in the last week (sdGoLiveAutoDebit()).
                $pdo->prepare("UPDATE subscriptions SET plan_id = ?, amount_cents = ?, cancel_at_period_end = 1,
                                   note = 'Elite (was Enterprise): set up the monthly auto-debit', updated_by = ?, updated_at = NOW()
                               WHERE id = ?")
                    ->execute([(int) $elite['id'], (int) $elite['price_cents'], $actorId, (int) $sub['id']]);
            } else {
                $pdo->prepare("UPDATE subscriptions SET plan_id = ?, note = ?, updated_by = ?, updated_at = NOW() WHERE id = ?")
                    ->execute([(int) $elite['id'], mb_substr(trim(($sub['note'] ? $sub['note'] . ' · ' : '') . 'was Enterprise'), 0, 255), $actorId, (int) $sub['id']]);
            }
            writeAuditLog('plan.changed', 'organization', $orgId,
                ['plan' => 'business_enterprise', 'status' => $sub['status'], 'until' => $sub['current_period_end']],
                ['plan' => 'business_elite', 'status' => $sub['status'], 'until' => $sub['current_period_end'], 'note' => 'New pricing: Enterprise is now Elite'],
                $actorId);
            $when = $until !== '' ? date('j M Y', strtotime($until)) : '';
            sdBillingNotify('organization', $orgId, 'Your plan is now Elite',
                'Enterprise is now called Elite: ' . sdPriceText((int) $elite['price_cents']) . ' a month, with ' . number_format((int) sdPlanLimit($elite, 'included_credits'), 0, '.', ' ')
                . ' listing credits included every month once Elite renews, and up to 30 sales execs.'
                . ($invoiced && $eft ? ' Your next invoice is for Elite.' : '')
                . ($invoiced && !$eft && $when !== ''
                    ? ' Elite is paid by monthly auto-debit instead of invoices. Your plan is paid until ' . $when
                      . '. Set up the auto-debit on your Plan page from ' . date('j M Y', strtotime($until . ' -' . SD_GOLIVE_AUTODEBIT_DAYS . ' days')) . ' so it carries on without a break.'
                    : ''));
            sdPlanChangedRecheck('organization', $orgId);
            $moved++;
        } catch (Throwable $e) {
            error_log('[SalesDesk go-live] Enterprise business #' . $sub['account_id'] . ': ' . $e->getMessage());
        }
    }
    return $moved;
}

/**
 * Every broker onto their tier's plan (worked out nightly since 0053), each told once.
 * @return array{moved:int, bronze:int, silver:int, gold:int, told:int}
 */
function sdGoLiveMoveBrokers(int $actorId): array
{
    require_once __DIR__ . '/tiers.php';
    $out = ['moved' => 0, 'bronze' => 0, 'silver' => 0, 'gold' => 0, 'told' => 0];
    $pdo   = Database::getInstance();
    $tiers = [];
    foreach ($pdo->query("SELECT user_id, tier FROM broker_tiers")->fetchAll() as $r) {
        $tiers[(int) $r['user_id']] = isset(SD_TIERS[$r['tier']]) ? (string) $r['tier'] : 'bronze';
    }
    // Brokers with a desk or a tier, plus any broker still on a plan retired today (Free, Pro or Elite by hand).
    $ids = sdTierBrokerIds();
    foreach ($pdo->query("
        SELECT s.account_id FROM subscriptions s JOIN plans p ON p.id = s.plan_id
        WHERE s.account_type = 'broker' AND p.code IN ('broker_free', 'broker_pro', 'broker_elite')
    ")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $ids[] = (int) $id;
    }
    $ids = array_values(array_unique(array_map('intval', $ids)));
    sdPrimeAccounts('broker', $ids);
    $desks = array_flip(array_map('intval', $pdo->query("SELECT DISTINCT user_id FROM salesdesks")->fetchAll(PDO::FETCH_COLUMN)));
    $plans = sdPlans();

    foreach ($ids as $uid) {
        try {
            $tier = $tiers[$uid] ?? 'bronze';
            $sub  = sdSubscription('broker', $uid);
            $code = $sub ? (string) ($plans[(int) $sub['plan_id']]['code'] ?? '') : '';
            // Bronze is the default plan now, so a Bronze broker with no plan of their own needs nothing.
            if (($sub || $tier !== 'bronze') && $code !== SD_TIERS[$tier]['plan']) {
                if (sdTierApplyPlan($uid, $tier)) {
                    writeAuditLog('tier.changed', 'user', $uid, ['plan' => $code ?: null],
                        ['tier' => $tier, 'why' => 'go_live'], $actorId);
                    $out['moved']++;
                }
            }
            $out[$tier]++;
            if (isset($desks[$uid])) {
                $label = sdTierLabel($tier);
                sdTierNotify($uid, 'SalesDesk is now free for brokers',
                    'Your desk is ' . $label . '. Every tier is free: Bronze earns commission on the cars you choose, and on Silver and Gold '
                    . 'dealerships also pay to list cars on your desk, and you keep the full fee. Your tier follows your desk’s unique visitors '
                    . 'and confirmed leads.'
                    . ($code === 'broker_pro' || $code === 'broker_elite' ? ' Your ' . ($plans[(int) $sub['plan_id']]['name'] ?? 'paid') . ' subscription has been cancelled: you won’t be charged again.' : ''));
                $out['told']++;
            }
        } catch (Throwable $e) {
            error_log('[SalesDesk go-live] broker #' . $uid . ': ' . $e->getMessage());
        }
    }
    return $out;
}

/** Exec seats follow each business's plan now, not tonight. Returns how many execs were paused. */
function sdGoLiveExecSeats(): int
{
    require_once __DIR__ . '/exec_seats.php';
    if (!sdExecSeatsReady()) {
        return 0;
    }
    try {
        $line = implode(' ', sdExecSeatsDaily());
        return preg_match('/(\d+) paused/', $line, $m) ? (int) $m[1] : 0;
    } catch (Throwable $e) {
        error_log('[SalesDesk go-live] exec seats: ' . $e->getMessage());
        return 0;
    }
}


// ============================================================
// SWITCH OFF AGAIN
// ============================================================

/**
 * Switch the new pricing off: the catalogue as it was before go-live, brokers on a tier back on the old default (Free).
 * Cancelled card subscriptions and the Enterprise → Elite moves stay as they are.
 *
 * @return array{0:bool,1:string}
 */
function sdGoLiveSwitchOff(int $actorId): array
{
    if ($err = sdEntGuard($actorId)) {
        return [false, $err];
    }
    if (!sdNewPricingLive()) {
        return [false, 'The new pricing isn’t live.'];
    }
    $pdo      = Database::getInstance();
    $snapshot = [];
    foreach (explode(',', getPlatformConfig(SD_GOLIVE_SNAPSHOT_KEY, '')) as $item) {
        if (preg_match('/^([a-z_]+)=([01])([01])$/', trim($item), $m)) {
            $snapshot[$m[1]] = [(int) $m[2], (int) $m[3]];
        }
    }
    $pdo->beginTransaction();
    try {
        if ($snapshot) {
            $up = $pdo->prepare("UPDATE plans SET is_active = ?, is_default = ? WHERE code = ?");
            foreach ($snapshot as $code => [$active, $default]) {
                $up->execute([$active, $default, $code]);
            }
        } else {
            // No record of the catalogue before go-live: the plans as they were in phase 1.
            $flag = $pdo->prepare("UPDATE plans SET is_active = ?, is_default = ? WHERE code = ?");
            foreach (SD_NEW_PRICING_ONLY_PLANS as $code) {
                $flag->execute([0, 0, $code]);
            }
            foreach (['broker_free' => [1, 1], 'broker_pro' => [1, 0], 'business_enterprise' => [1, 0]] as $code => [$a, $d]) {
                $flag->execute([$a, $d, $code]);
            }
        }
        $tag = $pdo->prepare("UPDATE plans SET tagline = ? WHERE code = ? AND tagline = ?");
        foreach (SD_NEW_PRICING_TAGLINES as $code => $text) {
            $old = getPlatformConfig('new_pricing_old_tagline_' . $code, '');
            if ($old !== '') {   // only if nobody has edited it since go-live
                $tag->execute([$old, $code, $text]);
            }
        }
        sdGoLiveSetConfig('new_pricing_live', '0', $actorId);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('[SalesDesk go-live] switch off: ' . $e->getMessage());
        return [false, 'The new pricing couldn’t be switched off. Nothing was changed.'];
    }
    sdGoLiveForgetCaches();

    // Brokers on a tier go back to the default plan (no subscription row).
    $back = 0;
    $rows = $pdo->query("SELECT account_id FROM subscriptions WHERE account_type = 'broker' AND provider = 'tier'")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($rows as $uid) {
        try {
            $pdo->prepare("DELETE FROM subscriptions WHERE account_type = 'broker' AND account_id = ? AND provider = 'tier'")->execute([(int) $uid]);
            sdPlanChangedRecheck('broker', (int) $uid);
            $back++;
        } catch (Throwable $e) {
            error_log('[SalesDesk go-live] switch off, broker #' . $uid . ': ' . $e->getMessage());
        }
    }
    $restored = 0;
    require_once __DIR__ . '/exec_seats.php';
    if (sdExecSeatsReady()) {
        $line = implode(' ', sdExecSeatsDaily());
        $restored = preg_match('/(\d+) restored/', $line, $m) ? (int) $m[1] : 0;
    }
    writeAuditLog('pricing.switched_off', 'platform', 0, ['live' => 1], ['live' => 0, 'brokers_back_to_free' => $back, 'execs_restored' => $restored], $actorId);
    return [true, 'The new pricing is off. The plans are as they were before go-live, and ' . $back . ' broker' . ($back === 1 ? ' is' : 's are')
        . ' back on Free. Cancelled subscriptions and Enterprise businesses moved to Elite stay as they are.'];
}


// ============================================================
// AUTO-DEBIT FOR A PLAN THAT WAS INVOICED
// ============================================================

/**
 * Once live, a business whose invoiced plan has stopped (Enterprise moved to Elite at go-live, or invoicing stopped by
 * hand) can set up the monthly auto-debit in the plan's last SD_GOLIVE_AUTODEBIT_DAYS days, so it carries on without a
 * break and without paying twice. Null when this doesn't apply.
 *
 * @return array{until:int, from:int, open:bool}|null
 */
function sdGoLiveAutoDebit(?array $sub): ?array
{
    if (!sdOnlinePaymentsOn()) {
        return null;   // 0079: plans are paid by EFT, and the Plan page offers to carry on instead
    }
    if (!$sub || ($sub['provider'] ?? '') !== 'invoice' || !(int) ($sub['cancel_at_period_end'] ?? 0)
        || empty($sub['current_period_end']) || !sdSubscriptionGrants($sub) || !sdNewPricingLive()) {
        return null;
    }
    $until = (int) strtotime((string) $sub['current_period_end']);
    $from  = (int) strtotime(date('Y-m-d', $until) . ' -' . SD_GOLIVE_AUTODEBIT_DAYS . ' days');
    return ['until' => $until, 'from' => $from, 'open' => time() >= $from];
}


// ============================================================
// NEW DEALER PRICES (0080, 28 Dec 2026)
// ============================================================

/** After 0080: tell every business paying an old price, once, what its next invoice will be. */
function sdDealerPricesNotice(?int $actorId = null): array
{
    if (getPlatformConfig('dealer_prices_0080_told', '') !== '') {
        return ['Businesses were already told about the new prices.'];
    }
    $pdo  = Database::getInstance();
    $rows = $pdo->query("SELECT s.*, p.name AS plan_name, p.price_cents, l.limit_value AS credits FROM subscriptions s JOIN plans p ON p.id = s.plan_id
        LEFT JOIN plan_limits l ON l.plan_id = p.id AND l.limit_key = 'included_credits'
        WHERE s.account_type = 'organization' AND p.code IN ('business_pro', 'business_elite') AND s.status IN ('active', 'past_due') AND COALESCE(s.amount_cents, 0) < p.price_cents")->fetchAll();
    $told = 0;
    foreach ($rows as $s) {
        if (!sdSubscriptionGrants($s)) {
            continue;
        }
        $card  = in_array((string) $s['provider'], ['stitch', 'payfast'], true);
        $price = sdPriceText((int) $s['price_cents']);
        $body  = $s['plan_name'] . ' now costs ' . $price . ' a month and includes ' . number_format((int) $s['credits'], 0, '.', ' ') . ' listing credits every month. '
               . ($card ? 'Nothing changes for you now: your card subscription carries on at the price you signed up for, with the same credits as before. We’ll contact you before that changes.'
                        : 'The month you’ve paid for, and any invoice you already have, stay as they are. The new price starts with your next invoice. If you’d rather not carry on, stop the plan on your Plan page before then.');
        sdBillingNotify('organization', (int) $s['account_id'], 'New price for ' . $s['plan_name'], $body, true);
        $told++;
    }
    sdGoLiveSetConfig('dealer_prices_0080_told', date('Y-m-d'), (int) $actorId);
    return [$told . ' business' . ($told === 1 ? '' : 'es') . ' on a paid plan told about the new price.'];
}


// ============================================================
// HELPERS
// ============================================================

function sdGoLiveSetConfig(string $key, string $value, int $actorId): void
{
    Database::getInstance()->prepare("
        INSERT INTO platform_config (config_key, config_value, updated_by) VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE config_value = VALUES(config_value), updated_by = VALUES(updated_by)
    ")->execute([$key, $value, $actorId]);
    sdPlatformConfigForget($key);
}

/** The switch and the catalogue changed in this request: drop what was read before. */
function sdGoLiveForgetCaches(): void
{
    sdPlatformConfigForget();
    sdPlans(null, true);
    $cache =& sdEntPlanCache();
    $cache = [];
    require_once __DIR__ . '/cache.php';
    try {   // the public pages' short-lived figures (pricing catalogue, facet counts): only SalesDesk's own entries
        if (class_exists('APCUIterator') && function_exists('apcu_enabled') && apcu_enabled()) {
            apcu_delete(new APCUIterator('/^sd_/'));
        }
        foreach (glob(sdCacheDir() . '/sd_*.json') ?: [] as $f) {
            @unlink($f);
        }
    } catch (Throwable) {
        // the short public cache clears itself within minutes
    }
}
