<?php
/**
 * SalesDesk — a dealership's principal: install, replace, move, remove (asked for by Sfiso, 29 Dec 2026).
 *
 * The principal is dealers.user_id: one person per dealership, one dealership per person. Superadmins change it on
 * Admin → Dealerships → the dealership → Status & principal, after a review page that says what will happen, and a
 * confirmation code. It replaces the 0017 handover (saHandoverToPrincipal()), which could only fill an empty place.
 *
 *   install  a dealership SalesDesk runs gets a principal
 *   replace  another person takes the current principal's place
 *   move     the principal goes to another dealership, whose own principal (if any) loses their place
 *   remove   the dealership is run by SalesDesk again
 *
 * Whoever loses their place keeps their account (dealer role) but can't open the dealership from that moment: access is
 * worked out from dealers.user_id on every request. Their open leads there go back to Unassigned, SalesDesk access they
 * granted ends, and the business they owned gets a new owner (or none, with several dealerships). Cars, team, leads,
 * commission, plan, account number and invoices belong to the dealership and stay as they are. A deal waiting for the
 * principal to confirm keeps waiting for the next one: nobody else may confirm it.
 *
 * Being online, offline or deactivated doesn't change, except that a dealership that was off because its principal was
 * suspended is simply Offline once that person is gone: a superadmin brings it online.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/superadmin.php';
require_once __DIR__ . '/principal_controls.php';
require_once __DIR__ . '/business.php';
require_once __DIR__ . '/crm.php';
require_once __DIR__ . '/dealer_status.php';

const SD_PRINCIPAL_CHANGES = ['set', 'move', 'remove'];

/** One person, for this module's screens and messages, or null. */
function sdPrincipalPerson(?int $userId): ?array
{
    if (!$userId) {
        return null;
    }
    $s = Database::getInstance()->prepare("SELECT u.id, u.email, u.role, u.status, u.last_login, p.first_name, p.last_name, p.phone
                                           FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ?");
    $s->execute([$userId]);
    $u = $s->fetch();
    return $u ? $u + ['name' => trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? '')) ?: (string) $u['email']] : null;
}

/** The dealership row this module works with, or null (a private seller's hidden row isn't a dealership). */
function sdPrincipalDealer(int $dealerId): ?array
{
    $s = Database::getInstance()->prepare('SELECT d.id, d.company_name, d.user_id, d.organization_id' . sdDealerStateCols('d') . ' FROM dealers d WHERE d.id = ?'
        . (sdSchemaHas('dealers', 'private_account_id') ? ' AND d.private_account_id IS NULL' : ''));
    $s->execute([$dealerId]);
    return $s->fetch() ?: null;
}

/** Dealerships a principal can be moved to: every one except $exceptId, with who is there now. */
function sdPrincipalTargets(int $exceptId): array
{
    $s = Database::getInstance()->prepare("
        SELECT d.id, d.company_name, a.city, d.user_id, COALESCE(NULLIF(TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))), ''), u.email) AS principal
        FROM dealers d
        LEFT JOIN addresses a ON a.id = d.address_id
        LEFT JOIN users u ON u.id = d.user_id
        LEFT JOIN profiles p ON p.user_id = d.user_id
        WHERE d.id <> ?" . (sdSchemaHas('dealers', 'private_account_id') ? ' AND d.private_account_id IS NULL' : '') . "
        ORDER BY d.company_name, d.id");
    $s->execute([$exceptId]);
    return $s->fetchAll();
}

/**
 * Work out a change without making it.
 *
 * $in: do ('set' | 'move' | 'remove'), email / first / last (set), to (move: the dealership), reason (remove).
 *
 * @return array{ok:bool, error:string, dealer:array, out:?array, in:?array, from:?array, invite:bool, title:string,
 *               points:list<string>, button:string}
 *   dealer  the dealership whose principal changes; out the principal losing their place there
 *   in      the person coming in (id null = no account yet, invited); from the dealership they leave behind
 */
function sdPrincipalPlan(int $dealerId, array $in): array
{
    $bad  = static fn (string $why): array => ['ok' => false, 'error' => $why, 'dealer' => [], 'out' => null, 'in' => null, 'from' => null,
                                               'invite' => false, 'title' => '', 'points' => [], 'button' => ''];
    $do = (string) ($in['do'] ?? '');
    $d  = sdPrincipalDealer($dealerId);
    if (!$d || !in_array($do, SD_PRINCIPAL_CHANGES, true)) {
        return $bad('That dealership was not found.');
    }
    $person = null;
    $from   = null;
    $invite = false;

    if ($do === 'move') {
        if (!$d['user_id']) {
            return $bad($d['company_name'] . ' has no principal to move.');
        }
        $from   = $d;
        $person = sdPrincipalPerson((int) $d['user_id']);
        $d      = sdPrincipalDealer((int) ($in['to'] ?? 0));
        if (!$d || (int) $d['id'] === (int) $from['id']) {
            return $bad('Choose the dealership they move to.');
        }
    } elseif ($do === 'set') {
        $email = strtolower(trim((string) ($in['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $bad('Enter the principal’s email address.');
        }
        $user = getUserByEmail($email);
        if ($user) {
            if ($user['role'] !== 'dealer') {
                return $bad($email . ' is a ' . str_replace('_', ' ', (string) $user['role']) . ' account. A principal needs a dealer account, so use another email address.');
            }
            $person = sdPrincipalPerson((int) $user['id']);
            if ((int) $d['user_id'] === (int) $user['id']) {
                return $bad($person['name'] . ' is already the principal of ' . $d['company_name'] . '.');
            }
            $has = Database::getInstance()->prepare('SELECT id FROM dealers WHERE user_id = ? LIMIT 1');
            $has->execute([(int) $user['id']]);
            $from = ($has = (int) $has->fetchColumn()) ? sdPrincipalDealer($has) : null;
        } else {
            $first = mb_substr(trim((string) ($in['first'] ?? '')), 0, 60);
            $last  = mb_substr(trim((string) ($in['last'] ?? '')), 0, 60);
            if ($first === '') {
                return $bad('There’s no account for ' . $email . ' yet. Add their first name and we’ll invite them.');
            }
            $invite = true;
            $person = ['id' => null, 'email' => $email, 'first_name' => $first, 'last_name' => $last, 'name' => trim($first . ' ' . $last), 'status' => 'active'];
        }
    } elseif (!$d['user_id']) {
        return $bad($d['company_name'] . ' has no principal.');
    }
    if ($person && $person['status'] !== 'active') {
        return $bad($person['name'] . '’s account is ' . ($person['status'] === 'suspended' ? 'suspended. Reactivate it first.' : 'not active yet. They need to confirm their email address first, or you can activate it in Users.'));
    }
    $out  = sdPrincipalPerson($d['user_id'] !== null ? (int) $d['user_id'] : null);
    $name = (string) $d['company_name'];

    // What will happen, in the order people ask about it.
    $points = [];
    if ($person) {
        $points[] = $invite
            ? 'There’s no account for ' . $person['email'] . ' yet, so we create one and email them to set a password.'
            : $person['name'] . ' (' . $person['email'] . ') gets an email and runs ' . $name . ' from their own account.';
        $points[] = 'SalesDesk staff can only view ' . $name . ', unless the new principal lets them help.';
    }
    if ($out) {
        $points[] = $out['name'] . ' (' . $out['email'] . ') can’t open ' . $name . ' any more, from that moment, and is told by email. They keep their account.';
        $points   = array_merge($points, sdPrincipalExitPoints($d, $out, $person !== null));
    }
    if (!$person) {
        $points[] = 'SalesDesk runs ' . $name . ' from then on. Superadmins can work in it straight away, and other managing admins once you let them operate on the Managers tab.';
    }
    if ($from) {
        $points[] = $person['name'] . ' leaves ' . $from['company_name'] . ', which has no principal after this: SalesDesk runs it until you install someone.';
        $points   = array_merge($points, sdPrincipalExitPoints($from, $person, false, (int) $from['organization_id'] === (int) $d['organization_id']));
    }
    $points[] = 'The cars, team, leads, plan, invoices and commission stay with the dealership.';
    $state = sdDealerState($d);
    if ($state === 'suspended') {
        $points[] = $name . ' is offline because its principal is suspended. It stays offline after this: press Bring online when it’s ready.';
    } elseif ($state !== 'online') {
        $points[] = $name . ' is ' . $state . ' and stays ' . $state . '.';
    }

    return ['ok' => true, 'error' => '', 'dealer' => $d, 'out' => $out, 'in' => $person, 'from' => $from, 'invite' => $invite,
        'title'  => $person ? ($out ? 'Make ' . $person['name'] . ' the principal of ' . $name . ', in place of ' . $out['name'] . '?' : 'Make ' . $person['name'] . ' the principal of ' . $name . '?')
                            : 'Remove ' . $out['name'] . ' as principal of ' . $name . '?',
        'points' => $points,
        'button' => $person ? ($out ? 'Replace principal' : ($do === 'move' ? 'Move principal' : 'Install principal')) : 'Remove principal'];
}

/** What $who leaves behind at $d: open leads, deals waiting for them, SalesDesk access, business ownership ($sameOrg: they stay in the business). */
function sdPrincipalExitPoints(array $d, array $who, bool $replaced, bool $sameOrg = false): array
{
    $pdo = Database::getInstance();
    $out = [];
    $one = static function (string $sql, array $p) use ($pdo): int {
        $s = $pdo->prepare($sql);
        $s->execute($p);
        return (int) $s->fetchColumn();
    };
    $at = ' at ' . $d['company_name'];
    if (sdCrmReady() && ($n = $one("SELECT COUNT(*) FROM leads WHERE dealer_id = ? AND assigned_user_id = ? AND status IN ('new', 'contacted', 'test_drive', 'negotiation')", [(int) $d['id'], (int) $who['id']]))) {
        $out[] = $n . ' open lead' . ($n === 1 ? '' : 's') . ' assigned to them' . $at . ($n === 1 ? ' goes' : ' go') . ' back to ' . ($replaced ? 'Unassigned.' : 'the SalesDesk team.');
    }
    if (sdPhase3Ready() && ($n = $one("SELECT COUNT(*) FROM commissions WHERE dealer_id = ? AND status = 'pending' AND dealer_confirmation = 'pending'", [(int) $d['id']]))) {
        $out[] = $n . ' deal' . ($n === 1 ? '' : 's') . $at . ' still ' . ($n === 1 ? 'needs' : 'need') . ' the principal’s confirmation. '
            . ($replaced ? 'The new principal is asked for it.' : 'Its commission can’t be paid until there’s a new principal to confirm it.');
    }
    if (sdPhase3Ready() && sdActiveDelegation((int) $d['id'])) {
        $out[] = 'The access they gave SalesDesk staff' . $at . ' ends.';
    }
    if (!$sameOrg && sdBusinessReady() && $d['organization_id'] && sdOrgDealerCount((int) $d['organization_id']) > 1
        && $one('SELECT COUNT(*) FROM organizations WHERE id = ? AND owner_user_id = ?', [(int) $d['organization_id'], (int) $who['id']])) {
        $out[] = 'They own the business ' . $d['company_name'] . ' belongs to, so they lose its other dealerships too. '
            . ($replaced ? 'The new principal becomes the owner.' : 'Choose a new owner on the Business tab.');
    }
    return $out;
}

/**
 * Make the change sdPrincipalPlan() described. $expect: "out:in:from" from the review (sdPrincipalKey()); if anyone else
 * changed something since, nothing happens.
 *
 * @return array{0:bool, 1:string, 2:int}  ok, message, the dealership to show next
 */
function sdPrincipalApply(int $dealerId, array $in, string $expect, int $actorId): array
{
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can change a dealership’s principal.', $dealerId];
    }
    $plan = sdPrincipalPlan($dealerId, $in);
    if (!$plan['ok']) {
        return [false, $plan['error'], $dealerId];
    }
    if (!hash_equals(sdPrincipalKey($plan), $expect)) {
        return [false, 'Something changed meanwhile. Nothing was done: please check it again.', $dealerId];
    }
    $d      = $plan['dealer'];
    $id     = (int) $d['id'];
    $out    = $plan['out'];
    $person = $plan['in'];
    $from   = $plan['from'];
    $reason = mb_substr(trim((string) ($in['reason'] ?? '')), 0, 255);
    $pdo    = Database::getInstance();

    $pdo->beginTransaction();
    try {
        // Both dealerships, in id order, and still with the people the review named.
        $was  = [$id => $out ? (int) $out['id'] : null] + ($from ? [(int) $from['id'] => (int) $person['id']] : []);
        ksort($was);
        $lock = $pdo->prepare('SELECT user_id FROM dealers WHERE id = ? FOR UPDATE');
        foreach ($was as $did => $uid) {
            $lock->execute([$did]);
            $now = $lock->fetchColumn();
            if (($now === null || $now === false ? null : (int) $now) !== $uid) {
                $pdo->rollBack();
                return [false, 'Something changed meanwhile. Nothing was done: please check it again.', $dealerId];
            }
        }

        if ($out) {
            sdPrincipalVacate($id, (int) $out['id'], $actorId);
        }
        if ($from) {
            sdPrincipalVacate((int) $from['id'], (int) $person['id'], $actorId);
        }

        $uid = null;
        if ($person) {
            $uid = $person['id'] !== null ? (int) $person['id'] : sdPrincipalCreateAccount($person);
            $pdo->prepare('UPDATE dealers SET user_id = ?, updated_at = NOW() WHERE id = ?')->execute([$uid, $id]);
            // Someone still in the sign-up steps is done with them: those would write over this dealership's details.
            $pdo->prepare('UPDATE profiles SET onboarding_step = 99, onboarding_completed = 1, updated_at = NOW() WHERE user_id = ? AND onboarding_completed = 0')->execute([$uid]);
            if (sdWorkspaceSchemaReady()) {
                $pdo->prepare("UPDATE dealer_managers SET access = 'view' WHERE dealer_id = ?")->execute([$id]);
            }
        }

        $stamp = static fn (?array $p): ?array => $p ? ['user_id' => $p['id'], 'email' => $p['email']] : null;
        writeAuditLog($person ? ($out ? 'dealer.principal_replaced' : 'dealer.principal_installed') : 'dealer.principal_removed', 'dealer', $id,
            ['principal' => $stamp($out)],
            ['principal' => $person ? ['user_id' => $uid, 'email' => $person['email']] : null, 'invited' => $plan['invite'],
             'from_dealer_id' => $from ? (int) $from['id'] : null, 'reason' => $reason ?: null], $actorId);
        if ($from) {
            writeAuditLog('dealer.principal_removed', 'dealer', (int) $from['id'], ['principal' => $stamp($person)],
                ['principal' => null, 'moved_to_dealer_id' => $id], $actorId);
        }

        // 0020: the business account follows. One dealership: its principal owns it. Several: only if the owner left.
        sdSyncOrgFromDealer($id);
        sdPrincipalFixOwner($id, $uid, $actorId);
        if ($from) {
            sdSyncOrgFromDealer((int) $from['id']);
            sdPrincipalFixOwner((int) $from['id'], null, $actorId);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        error_log('[SalesDesk sdPrincipalApply] ' . $e->getMessage());
        return [false, 'Could not change the principal. Nothing was changed.', $dealerId];
    }

    // The leads they were working go back (each in its own step: the change itself is already saved).
    if ($out) {
        sdPrincipalReleaseLeads($id, (int) $out['id'], $out['name']);
    }
    if ($from) {
        sdPrincipalReleaseLeads((int) $from['id'], (int) $person['id'], $person['name']);
    }
    sdPrincipalTell($d, $out, $person ? ['id' => $uid] + $person : null, $from, $plan['invite'], $reason);

    $name = (string) $d['company_name'];
    $msg  = $person
        ? $person['name'] . ' is now the principal of ' . $name . ($plan['invite'] ? '. We emailed them to set a password.' : '.')
          . ($out ? ' ' . $out['name'] . ' can’t open it any more.' : '')
          . ($from ? ' ' . $from['company_name'] . ' has no principal now.' : '')
        : $out['name'] . ' is no longer the principal of ' . $name . '. SalesDesk runs it from now on.';
    $fresh = sdPrincipalDealer($id);
    if ($fresh && sdDealerState($fresh) !== 'online') {
        $msg .= ' It’s ' . sdDealerState($fresh) . '.';
    }
    return [true, $msg, $id];
}

/** Who the review was about, so a change made meanwhile is noticed. */
function sdPrincipalKey(array $plan): string
{
    return implode(':', [(int) $plan['dealer']['id'], (int) ($plan['out']['id'] ?? 0), (int) ($plan['in']['id'] ?? 0),
                         (int) ($plan['from']['id'] ?? 0), $plan['invite'] ? md5((string) $plan['in']['email']) : '-']);
}

/** Take $userId out of the principal's place at one dealership (inside the caller's transaction). */
function sdPrincipalVacate(int $dealerId, int $userId, int $actorId): void
{
    $pdo = Database::getInstance();
    $pdo->prepare('UPDATE dealers SET user_id = NULL' . (sdDealerOfflineReady() ? ', suspended_at = NULL' : '') . ', updated_at = NOW() WHERE id = ? AND user_id = ?')
        ->execute([$dealerId, $userId]);
    sdDealerCommissionsUnfreeze($dealerId);   // frozen only while that person was suspended
    if (sdPhase3Ready()) {
        $pdo->prepare('UPDATE dealer_delegations SET revoked_at = NOW(), revoked_by_user_id = ? WHERE dealer_id = ? AND revoked_at IS NULL AND expires_at > NOW()')
            ->execute([$actorId, $dealerId]);
    }
}

/** A business with several dealerships whose owner is no longer a principal in it: $newOwner owns it, or nobody. */
function sdPrincipalFixOwner(int $dealerId, ?int $newOwner, int $actorId): void
{
    if (!sdBusinessReady()) {
        return;
    }
    $orgId = (int) (sdDealerOrgId($dealerId) ?? 0);
    if (!$orgId || sdOrgDealerCount($orgId) < 2) {
        return;
    }
    $pdo = Database::getInstance();
    $s   = $pdo->prepare('SELECT o.owner_user_id FROM organizations o WHERE o.id = ? AND o.owner_user_id IS NOT NULL
                          AND NOT EXISTS (SELECT 1 FROM dealers d WHERE d.organization_id = o.id AND d.user_id = o.owner_user_id)');
    $s->execute([$orgId]);
    $old = (int) $s->fetchColumn();
    if (!$old) {
        return;
    }
    $pdo->prepare('UPDATE organizations SET owner_user_id = ?, updated_at = NOW() WHERE id = ?')->execute([$newOwner, $orgId]);
    writeAuditLog('org.owner_changed', 'organization', $orgId, ['owner_user_id' => $old], ['owner_user_id' => $newOwner], $actorId);
}

/** A dealer account for an invited principal (they set their own password). Returns the user id. */
function sdPrincipalCreateAccount(array $person): int
{
    $pdo = Database::getInstance();
    $pdo->prepare("INSERT INTO users (uuid, email, role, password_hash, status, email_verified, created_at, updated_at)
                   VALUES (?, ?, 'dealer', ?, 'active', 1, NOW(), NOW())")
        ->execute([generateUuidV4(), $person['email'], password_hash(bin2hex(random_bytes(32)), PASSWORD_ALGO)]);
    $uid = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO profiles (user_id, first_name, last_name, onboarding_step, onboarding_completed, created_at, updated_at)
                   VALUES (?, ?, ?, 99, 1, NOW(), NOW())')
        ->execute([$uid, $person['first_name'], $person['last_name'] !== '' ? $person['last_name'] : null]);
    return $uid;
}

/** The open leads they were working at that dealership go back to Unassigned, and the people there now hear once. */
function sdPrincipalReleaseLeads(int $dealerId, int $userId, string $name): int
{
    if (!sdCrmReady()) {
        return 0;
    }
    try {
        $s = Database::getInstance()->prepare("SELECT id, dealer_id, car_id, status, assigned_user_id, first_contact_at, buyer_name FROM leads
                                               WHERE dealer_id = ? AND assigned_user_id = ? AND status IN ('new', 'contacted', 'test_drive', 'negotiation')");
        $s->execute([$dealerId, $userId]);
        $leads = $s->fetchAll();
        foreach ($leads as $l) {
            sdCrmAssign($l, null);
        }
        if ($n = count($leads)) {
            foreach (sdCrmDealerContacts($dealerId, null, '/app/dealer/leads?view=unassigned') as $r) {
                sdNotify($r['user_id'], 'lead_unassigned', $n . ' lead' . ($n === 1 ? ' needs' : 's need') . ' a new owner',
                    $name . ' no longer works at the dealership, so their open leads are ' . sdCrmBackToNobody($dealerId) . '.',
                    ['dealer_id' => $dealerId, 'link' => $r['path']]);
            }
        }
        return count($leads);
    } catch (Throwable $e) {
        error_log('[SalesDesk sdPrincipalReleaseLeads] ' . $e->getMessage());
        return 0;
    }
}

/** Notification and email to whoever comes in and whoever goes out (best effort). */
function sdPrincipalTell(array $d, ?array $out, ?array $in, ?array $from, bool $invited, string $reason): void
{
    require_once __DIR__ . '/mailer.php';
    $id   = (int) $d['id'];
    $name = (string) $d['company_name'];
    try {
        if ($in) {
            $s = Database::getInstance()->prepare("
                SELECT (SELECT COUNT(*) FROM cars WHERE dealer_id = ? AND status = 'active') AS cars,
                       (SELECT COUNT(*) FROM leads WHERE dealer_id = ? AND status NOT IN ('closed', 'lost')) AS leads,
                       (SELECT COUNT(*) FROM sales_executives WHERE dealer_id = ? AND verification_status = 'verified') AS team");
            $s->execute([$id, $id, $id]);
            $n = $s->fetch();
            $k = static fn (int $c, string $one, string $many): string => $c . ' ' . ($c === 1 ? $one : $many);
            $summary = $k((int) $n['cars'], 'car on sale', 'cars on sale') . ', ' . $k((int) $n['leads'], 'open lead', 'open leads')
                . ' and ' . $k((int) $n['team'], 'sales exec', 'sales execs') . '.';
            sdNotify((int) $in['id'], 'dealer_handover', 'You’re the principal of ' . $name,
                'SalesDesk has put you in charge of ' . $name . ': ' . $summary . ($from ? ' You no longer run ' . $from['company_name'] . '.' : '')
                . ' SalesDesk staff can only view it. You can let them help from Settings → SalesDesk access.',
                ['dealer_id' => $id, 'link' => '/app/dealer/dashboard']);
            sendDealerHandover((string) $in['email'], (string) ($in['first_name'] ?? '') ?: 'there', $name, $summary, $invited, $from ? (string) $from['company_name'] : '');
        }
        if ($out) {
            sdNotify((int) $out['id'], 'dealer_principal_removed', 'You’re no longer the principal of ' . $name,
                'SalesDesk changed who runs ' . $name . ', so you can’t open it any more.' . ($reason !== '' ? ' Reason: “' . $reason . '”.' : '') . ' Contact SalesDesk if this isn’t right.',
                ['link' => '/app/messages']);
            if ($out['status'] === 'active') {
                sendDealerPrincipalRemovedEmail((string) $out['email'], (string) ($out['first_name'] ?? ''), $name, $reason);
            }
        }
    } catch (Throwable $e) {
        error_log('[SalesDesk sdPrincipalTell] ' . $e->getMessage());
    }
}
