<?php
/**
 * SalesDesk — is a dealership online, offline, suspended or deactivated? (0084, asked for by Sfiso, 29 Dec 2026)
 *
 *   Online / Offline  dealers.is_active: do buyers see it? Offline: its cars are paused and it's hidden, but its people
 *                     keep working in the portal. adminSetDealerOnline() (includes/admin_scope.php).
 *   Suspended         dealers.suspended_at: offline because its principal's account is suspended (0075,
 *                     suspendDealer() / reinstateDealer()). It comes back when the person is reinstated.
 *   Deactivated       dealers.deactivated_at: offline, and nobody at the dealership can work in SalesDesk: the principal
 *                     and the sales execs can sign in, but see that it is deactivated. Nothing is deleted. Superadmins only.
 *
 * Activating puts it back the way it was: online if it was online, offline if it was offline. A dealership whose
 * principal is suspended meanwhile stays offline until the principal is reinstated. Its cars follow the one rule in
 * includes/dealer_offline.php.
 *
 * Mutating functions return [bool $ok, string $message].
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/dealer_offline.php';

/** True once 0084 has run. */
function sdDealerStatusReady(): bool
{
    static $ready = null;
    return $ready ??= sdSchemaHas('dealers', 'deactivated_at') && sdDealerOfflineReady();
}

/** Columns for sdDealerState() in a SELECT over dealers (starts with a comma). */
function sdDealerStateCols(string $alias = 'd'): string
{
    return ", {$alias}.is_active"
        . (sdDealerOfflineReady() ? ", {$alias}.suspended_at" : ', NULL AS suspended_at')
        . (sdDealerStatusReady() ? ", {$alias}.deactivated_at" : ', NULL AS deactivated_at');
}

/** SQL: " AND d.deactivated_at IS NULL" (nothing before 0084). For alerts to people who can't act on them. */
function sdDealerNotDeactivatedSql(string $alias = ''): string
{
    return sdDealerStatusReady() ? ' AND ' . ($alias !== '' ? $alias . '.' : '') . 'deactivated_at IS NULL' : '';
}

/** 'online' | 'offline' | 'suspended' | 'deactivated', from a dealers row. */
function sdDealerState(array $d): string
{
    return match (true) {
        !empty($d['deactivated_at']) => 'deactivated',
        !empty($d['is_active'])      => 'online',
        !empty($d['suspended_at'])   => 'suspended',
        default                      => 'offline',
    };
}

/** The status pill for a dealers row: one wording everywhere in admin. */
function sdDealerStatePill(array $d): string
{
    require_once __DIR__ . '/ui.php';
    return match (sdDealerState($d)) {
        'deactivated' => sdUiPill('deactivated', 'Deactivated', 'red'),
        'suspended'   => sdUiPill('suspended', 'Principal suspended'),
        'online'      => sdUiPill('active', 'Online'),
        default       => sdUiPill('offline', 'Offline', 'grey'),
    };
}

/** " The dealership is still offline." after reinstating its principal, when something else keeps it off; or ''. */
function sdDealerNotOnlineText(int $dealerId): string
{
    $s = Database::getInstance()->prepare('SELECT d.id' . sdDealerStateCols('d') . ' FROM dealers d WHERE d.id = ?');
    $s->execute([$dealerId]);
    $d = $s->fetch();
    return !$d || sdDealerState($d) === 'online' ? '' : ' The dealership is still ' . sdDealerState($d) . '.';
}

/** WHERE fragment for the admin list's status filter, or '' for all. */
function sdDealerStateSql(string $state, string $alias = 'd'): string
{
    $not = sdDealerNotDeactivatedSql($alias);
    return match ($state) {
        'online'      => " AND {$alias}.is_active = 1",
        'offline'     => " AND {$alias}.is_active = 0{$not}",
        'deactivated' => sdDealerStatusReady() ? " AND {$alias}.deactivated_at IS NOT NULL" : ' AND 0',
        default       => '',
    };
}

/** Everyone who works at the dealership and should hear: principal or managing admins, and its verified execs. */
function sdDealerStatusTell(int $dealerId, int $actorId, string $type, string $title, string $forContacts, string $forExecs): void
{
    require_once __DIR__ . '/principal_controls.php';   // sdNotify()
    foreach (getDealerContacts($dealerId) as $c) {
        if ((int) $c['user_id'] !== $actorId) {
            sdNotify((int) $c['user_id'], $type, $title, $forContacts, ['dealer_id' => $dealerId,
                'link' => $c['is_admin'] ? '/app/admin/dealerships-view?id=' . $dealerId . '&tab=status' : '/app/dealer/dashboard']);
        }
    }
    $ex = Database::getInstance()->prepare("SELECT user_id FROM sales_executives WHERE dealer_id = ? AND verification_status = 'verified'");
    $ex->execute([$dealerId]);
    foreach ($ex->fetchAll(PDO::FETCH_COLUMN) as $uid) {
        sdNotify((int) $uid, $type, $title, $forExecs, ['dealer_id' => $dealerId, 'link' => '/app/exec/dashboard']);
    }
}

/** Deactivate a dealership (superadmin). @return array{0:bool,1:string} */
function sdDealerDeactivate(int $dealerId, string $reason, int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can deactivate a dealership.'];
    }
    if (!sdDealerStatusReady()) {
        return [false, 'Run 0084 in Admin → Database updates first.'];
    }
    $reason = mb_substr(trim($reason), 0, 255);
    $pdo    = Database::getInstance();
    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare('SELECT id, company_name, is_active, suspended_at, deactivated_at, private_account_id FROM dealers WHERE id = ? FOR UPDATE');
        $s->execute([$dealerId]);
        $d = $s->fetch();
        if (!$d || $d['private_account_id'] !== null) {
            $pdo->rollBack();
            return [false, 'That dealership was not found.'];
        }
        if ($d['deactivated_at'] !== null) {
            $pdo->rollBack();
            return [true, $d['company_name'] . ' is already deactivated.'];
        }
        $wasOnline = (int) $d['is_active'] === 1;
        $paused    = $wasOnline ? sdDealerCarsOff($dealerId) : 0;   // already offline: its cars are paused and marked
        $pdo->prepare('UPDATE dealers SET is_active = 0, deactivated_at = NOW(), deactivated_by_user_id = ?, deactivated_reason = ?,
                              deactivated_was_online = ?, updated_at = NOW() WHERE id = ?')
            ->execute([$actorId, $reason !== '' ? $reason : null, $wasOnline ? 1 : 0, $dealerId]);
        $offers = 0;
        if (sdSchemaHasTables('private_offers')) {   // a seller must not accept an offer nobody there can act on
            $o = $pdo->prepare("UPDATE private_offers SET status = 'ended', answered_at = NOW() WHERE dealer_id = ? AND status = 'open'");
            $o->execute([$dealerId]);
            $offers = $o->rowCount();
        }
        writeAuditLog('dealer.deactivated', 'dealer', $dealerId, ['state' => sdDealerState($d)],
            ['state' => 'deactivated', 'reason' => $reason ?: null, 'cars_paused' => $paused, 'private_offers_ended' => $offers], $actorId);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('[SalesDesk sdDealerDeactivate] ' . $e->getMessage());
        return [false, 'Could not deactivate it. Nothing was changed.'];
    }

    $name = (string) $d['company_name'];
    $why  = $reason !== '' ? ' Reason: “' . $reason . '”.' : '';
    sdDealerStatusTell($dealerId, $actorId, 'dealer_deactivated', $name . ' is deactivated',
        'SalesDesk has deactivated ' . $name . '. Its cars are off SalesDesk and nobody can work in it for now. Nothing is deleted.' . $why,
        'SalesDesk has deactivated ' . $name . '. Its cars are off SalesDesk and you can’t work in it for now. Ask your dealership, or contact SalesDesk.');
    sdDealerStatusEmail($dealerId, $name, false, $reason);

    return [true, $name . ' is deactivated. ' . ($paused === 1 ? '1 car' : $paused . ' cars') . ' came off SalesDesk, and its team can’t work in it until you activate it.'
        . ($offers > 0 ? ' ' . $offers . ' open offer' . ($offers === 1 ? '' : 's') . ' on private cars ended.' : '')];
}

/** Activate it again: back the way it was. @return array{0:bool,1:string} */
function sdDealerActivate(int $dealerId, int $actorId): array
{
    require_once __DIR__ . '/superadmin.php';
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can activate a dealership.'];
    }
    if (!sdDealerStatusReady()) {
        return [false, 'Run 0084 in Admin → Database updates first.'];
    }
    $pdo = Database::getInstance();
    $pdo->beginTransaction();
    try {
        $s = $pdo->prepare('SELECT d.id, d.company_name, d.suspended_at, d.deactivated_at, d.deactivated_was_online, u.status AS principal_status
                            FROM dealers d LEFT JOIN users u ON u.id = d.user_id WHERE d.id = ? FOR UPDATE');
        $s->execute([$dealerId]);
        $d = $s->fetch();
        if (!$d) {
            $pdo->rollBack();
            return [false, 'That dealership was not found.'];
        }
        if ($d['deactivated_at'] === null) {
            $pdo->rollBack();
            return [true, $d['company_name'] . ' isn’t deactivated.'];
        }
        $suspended = $d['principal_status'] === 'suspended';
        $online    = (int) $d['deactivated_was_online'] === 1 && !$suspended;
        $back      = $still = 0;
        if ($online) {
            [$back, $still] = sdDealerCarsBack($dealerId);
        }
        // Its principal was suspended meanwhile: reinstating them brings it online, as after any suspension.
        $waits = (int) $d['deactivated_was_online'] === 1 && $suspended;
        $pdo->prepare('UPDATE dealers SET is_active = ?, suspended_at = IF(?, COALESCE(suspended_at, NOW()), suspended_at), deactivated_at = NULL,
                              deactivated_by_user_id = NULL, deactivated_reason = NULL, deactivated_was_online = 0, updated_at = NOW() WHERE id = ?')
            ->execute([$online ? 1 : 0, $waits ? 1 : 0, $dealerId]);
        writeAuditLog('dealer.activated', 'dealer', $dealerId, ['state' => 'deactivated', 'since' => $d['deactivated_at']],
            ['state' => $online ? 'online' : ($suspended ? 'suspended' : 'offline'), 'cars_restored' => $back], $actorId);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('[SalesDesk sdDealerActivate] ' . $e->getMessage());
        return [false, 'Could not activate it. Nothing was changed.'];
    }

    $name = (string) $d['company_name'];
    sdDealerStatusTell($dealerId, $actorId, 'dealer_activated', $name . ' is active again',
        'You can work in ' . $name . ' on SalesDesk again.' . ($online ? ' Its cars are back on sale.' : ''),
        'You can work in ' . $name . ' on SalesDesk again.');
    sdDealerStatusEmail($dealerId, $name, true, '', $online);

    return [true, $name . ' is active again. ' . match (true) {
        $online    => 'It’s online, with ' . ($back === 1 ? '1 car' : $back . ' cars') . ' back on sale.' . sdDealerStillPausedText($still),
        $suspended => 'It stays offline because its principal is suspended: reinstate them, or change the principal.',
        default    => 'It’s still offline, as it was before. Press Bring online when buyers may see it.',
    }];
}

/** Tell the principal by email (best effort). Managing admins only get the notification. */
function sdDealerStatusEmail(int $dealerId, string $name, bool $active, string $reason = '', bool $online = false): void
{
    require_once __DIR__ . '/mailer.php';
    foreach (getDealerContacts($dealerId) as $c) {
        if (!$c['is_admin'] && $c['email'] !== '') {
            try {
                sendDealerStatusEmail((string) $c['email'], (string) ($c['first_name'] ?? ''), $name, $active, $reason, $online);
            } catch (Throwable $e) {
                error_log('[SalesDesk dealer status email] ' . $e->getMessage());
            }
        }
    }
}

/** What a superadmin should know before deactivating it. @return list<string> */
function sdDealerDeactivateNotes(int $dealerId): array
{
    $pdo = Database::getInstance();
    $s = $pdo->prepare("SELECT (SELECT COUNT(*) FROM leads WHERE dealer_id = ? AND status NOT IN ('closed', 'lost')) AS leads,
                               (SELECT COUNT(*) FROM sales_executives WHERE dealer_id = ? AND verification_status = 'verified') AS execs");
    $s->execute([$dealerId, $dealerId]);
    $n   = $s->fetch();
    $out = [];
    if ((int) $n['leads'] > 0) {
        $out[] = (int) $n['leads'] . ' open lead' . ((int) $n['leads'] === 1 ? '' : 's') . ' will wait: nobody can work them while it’s deactivated.';
    }
    if ((int) $n['execs'] > 0) {
        $out[] = (int) $n['execs'] . ' sales exec' . ((int) $n['execs'] === 1 ? '' : 's') . ' can’t work until it’s active again (they can leave and join another dealership).';
    }
    if (sdSchemaHasTables('car_pushes')) {
        $p = $pdo->prepare("SELECT COUNT(*) FROM car_pushes p JOIN cars c ON c.id = p.car_id WHERE c.dealer_id = ? AND p.status = 'active'");
        $p->execute([$dealerId]);
        if (($k = (int) $p->fetchColumn()) > 0) {
            $out[] = $k . ' running paid listing' . ($k === 1 ? ' ends' : 's end') . ' within the hour, without credit back.';
        }
    }
    require_once __DIR__ . '/business.php';
    require_once __DIR__ . '/entitlements.php';
    $orgId = (int) (sdDealerOrgId($dealerId) ?? 0);
    $plan  = $orgId && sdPlansReady() ? sdAccountPlan('organization', $orgId) : null;
    if ($plan && empty($plan['is_default'])) {
        $out[] = 'Its business is on ' . ($plan['name'] ?? 'a paid plan') . '. Deactivating doesn’t change the plan or stop its invoices: do that on the Business tab.';
    }
    return $out;
}
