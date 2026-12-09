<?php
/**
 * SalesDesk — Reach and reach badges (paid distribution step 2, 0039).
 * Spec: docs/decisions/paid-distribution.md §Brokers market their reach.
 *
 * A broker adds their social accounts (link + follower count). A superadmin checks each one (Admin → Reach checks) and
 * records the verified count. Every night (cron/reach-nightly.php) each broker's numbers are worked out:
 *
 *   reach = verified followers (YouTube, TikTok, X, Facebook, Instagram, LinkedIn, added together)
 *         + views of cars on their desk in the last 90 days
 *   leads = leads that came through their desk in the last 90 days
 *
 * A badge needs both numbers (SD_REACH_LEVELS). Only brokers whose plan can receive pushes (Pro, Elite) get one.
 * Rising takes effect the same night; falling below a level keeps the badge for SD_REACH_GRACE_DAYS first.
 * Verified accounts go back into the check queue after SD_REACH_RECHECK_DAYS; their last verified count keeps counting
 * until they're rechecked (the wait is on SalesDesk's side, not the broker's).
 *
 * New pricing, phase 9 (0056): a broker can instead sign in to YouTube, TikTok, X, Facebook or Instagram
 * (includes/social_signin.php) and the count is read from the platform, verified at once (verify_method 'signin').
 * At its 90-day check a signed-in account joins the queue like any other, and the broker is asked to sign in again.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';   // sdSchemaHas(): remembered readiness checks (Dec 2026 audit)

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/entitlements.php';

const SD_REACH_PLATFORMS = [
    'youtube'   => ['label' => 'YouTube',   'hosts' => ['youtube.com', 'youtu.be']],
    'tiktok'    => ['label' => 'TikTok',    'hosts' => ['tiktok.com']],
    'x'         => ['label' => 'X (Twitter)', 'hosts' => ['x.com', 'twitter.com']],
    'facebook'  => ['label' => 'Facebook',  'hosts' => ['facebook.com', 'fb.com']],
    'instagram' => ['label' => 'Instagram', 'hosts' => ['instagram.com']],
    'linkedin'  => ['label' => 'LinkedIn',  'hosts' => ['linkedin.com']],
];
/** Highest first: [reach, leads] both needed over SD_REACH_WINDOW_DAYS. Set by Claude at Sfiso's request (1 Dec 2026). */
const SD_REACH_LEVELS = [
    'platinum' => ['label' => 'Platinum', 'reach' => 100000, 'leads' => 25, 'tone' => 'blue'],
    'gold'     => ['label' => 'Gold',     'reach' => 25000,  'leads' => 10, 'tone' => 'amber'],
    'silver'   => ['label' => 'Silver',   'reach' => 5000,   'leads' => 3,  'tone' => 'grey'],
];
const SD_REACH_WINDOW_DAYS  = 90;
const SD_REACH_RECHECK_DAYS = 90;
const SD_REACH_GRACE_DAYS   = 30;
const SD_REACH_MAX_FOLLOWERS = 500000000;

function sdReachReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('broker_social_accounts', 'broker_reach');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** Has 0056 run (accounts remember how they were verified)? */
function sdReachSigninColumns(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdReachReady() && sdSchemaHas('broker_social_accounts', 'verify_method');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/** Badges come with plans that can receive pushes (Pro, Elite): max_pushed_cars isn't 0. */
function sdReachEligible(int $userId): bool
{
    return entitlement('broker', $userId, 'max_pushed_cars') !== 0;
}

/** The level two numbers earn: 'platinum' | 'gold' | 'silver' | 'none'. */
function sdReachLevelFor(int $reach, int $leads): string
{
    foreach (SD_REACH_LEVELS as $key => $l) {
        if ($reach >= $l['reach'] && $leads >= $l['leads']) {
            return $key;
        }
    }
    return 'none';
}

function sdReachLevelRank(string $level): int
{
    return ['none' => 0, 'silver' => 1, 'gold' => 2, 'platinum' => 3][$level] ?? 0;
}

/** The next level up from $level, or null at Platinum. */
function sdReachNextLevel(string $level): ?string
{
    $order = array_reverse(array_keys(SD_REACH_LEVELS));   // silver, gold, platinum
    $i = array_search($level, $order, true);
    $next = $i === false ? $order[0] : ($order[$i + 1] ?? null);
    return $next;
}

/** Badge pill (HTML) for a level; '' for none. Uses the design system's pill (no new badge style). */
function sdReachBadgeHtml(string $level): string
{
    if (!isset(SD_REACH_LEVELS[$level])) {
        return '';
    }
    require_once __DIR__ . '/ui.php';
    return sdUiPill('reach_' . $level, SD_REACH_LEVELS[$level]['label'] . ' reach', SD_REACH_LEVELS[$level]['tone']);
}

/** Is the new pricing live (tiers replace badges)? Loads includes/pricing_model.php only when asked. */
function sdNewPricingLiveQuiet(): bool
{
    require_once __DIR__ . '/pricing_model.php';
    return sdNewPricingLive();
}

/** A broker's accounts, keyed by platform. */
function sdReachAccounts(int $userId): array
{
    if (!sdReachReady()) {
        return [];
    }
    $st = Database::getInstance()->prepare("SELECT * FROM broker_social_accounts WHERE user_id = ? ORDER BY FIELD(platform, 'youtube','tiktok','x','facebook','instagram','linkedin')");
    $st->execute([$userId]);
    $out = [];
    foreach ($st->fetchAll() as $r) {
        $out[$r['platform']] = $r;
    }
    return $out;
}

/** Normalise and check a profile link for a platform. Returns [ok, url-or-message]. */
function sdReachCleanUrl(string $platform, string $url): array
{
    $url = trim($url);
    if ($url !== '' && !preg_match('#^https?://#i', $url)) {
        $url = 'https://' . $url;
    }
    $host = strtolower((string) parse_url($url, PHP_URL_HOST));
    $host = preg_replace('/^(www\.|m\.|mobile\.|web\.)/', '', $host);
    if ($url === '' || mb_strlen($url) > 255 || !filter_var($url, FILTER_VALIDATE_URL) || $host === '') {
        return [false, 'Enter the link to your ' . SD_REACH_PLATFORMS[$platform]['label'] . ' profile.'];
    }
    $ok = false;
    foreach (SD_REACH_PLATFORMS[$platform]['hosts'] as $h) {
        if ($host === $h || str_ends_with($host, '.' . $h)) {
            $ok = true;
        }
    }
    if (!$ok) {
        return [false, 'That link isn’t a ' . SD_REACH_PLATFORMS[$platform]['label'] . ' link. Copy it from your profile page.'];
    }
    return [true, preg_replace('#^http://#i', 'https://', $url)];
}

/**
 * Add or update an account. A new link or follower count goes into the check queue; the last verified count keeps
 * counting until it's checked (unless the link changed: a different account starts from nothing).
 */
function sdReachSaveAccount(int $userId, string $platform, string $url, string $followers): array
{
    if (!sdReachReady()) {
        return [false, 'Reach isn’t switched on yet. Please try again soon.'];
    }
    if (!isset(SD_REACH_PLATFORMS[$platform])) {
        return [false, 'Choose a platform.'];
    }
    [$ok, $clean] = sdReachCleanUrl($platform, $url);
    if (!$ok) {
        return [false, $clean];
    }
    $digits = preg_replace('/[\s,.]/', '', $followers);
    if ($digits === '' || !ctype_digit($digits) || (int) $digits > SD_REACH_MAX_FOLLOWERS) {
        return [false, 'Enter your follower count as a number, e.g. 12500.'];
    }
    $count = (int) $digits;
    $pdo   = Database::getInstance();
    $cur   = sdReachAccounts($userId)[$platform] ?? null;
    if ($cur && $cur['profile_url'] === $clean && (int) $cur['followers_claimed'] === $count && $cur['status'] !== 'rejected') {
        return [true, 'Nothing changed.'];
    }
    $label = SD_REACH_PLATFORMS[$platform]['label'];
    if ($cur) {
        $linkChanged = $cur['profile_url'] !== $clean;
        $pdo->prepare("
            UPDATE broker_social_accounts
            SET profile_url = ?, followers_claimed = ?, status = 'pending', review_note = NULL, submitted_at = NOW(),
                followers_verified = IF(?, NULL, followers_verified), verified_at = IF(?, NULL, verified_at)
            WHERE id = ?
        ")->execute([$clean, $count, $linkChanged ? 1 : 0, $linkChanged ? 1 : 0, (int) $cur['id']]);
        if (sdReachSigninColumns()) {
            // A typed-in count is checked by SalesDesk, not read from the platform. A different link is a different
            // account, so the signed-in account's id is let go (it can then count for whoever owns it).
            $pdo->prepare("
                UPDATE broker_social_accounts
                SET verify_method = 'admin', signed_in_at = NULL,
                    platform_user_id = IF(?, NULL, platform_user_id), platform_handle = IF(?, NULL, platform_handle)
                WHERE id = ?
            ")->execute([$linkChanged ? 1 : 0, $linkChanged ? 1 : 0, (int) $cur['id']]);
        }
        writeAuditLog('reach.account_updated', 'user', $userId,
            ['platform' => $platform, 'url' => $cur['profile_url'], 'followers' => (int) $cur['followers_claimed']],
            ['platform' => $platform, 'url' => $clean, 'followers' => $count], $userId);
    } else {
        $pdo->prepare("INSERT INTO broker_social_accounts (user_id, platform, profile_url, followers_claimed, status, submitted_at)
                       VALUES (?, ?, ?, ?, 'pending', NOW())")->execute([$userId, $platform, $clean, $count]);
        writeAuditLog('reach.account_added', 'user', $userId, null, ['platform' => $platform, 'url' => $clean, 'followers' => $count], $userId);
    }
    return [true, $label . ' saved. SalesDesk will check it, usually within two working days.'];
}

function sdReachRemoveAccount(int $userId, string $platform): array
{
    if (!sdReachReady() || !isset(SD_REACH_PLATFORMS[$platform])) {
        return [false, 'That account wasn’t found.'];
    }
    $cur = sdReachAccounts($userId)[$platform] ?? null;
    if (!$cur) {
        return [false, 'That account wasn’t found.'];
    }
    Database::getInstance()->prepare("DELETE FROM broker_social_accounts WHERE id = ?")->execute([(int) $cur['id']]);
    writeAuditLog('reach.account_removed', 'user', $userId,
        ['platform' => $platform, 'url' => $cur['profile_url'], 'followers_verified' => $cur['followers_verified']], null, $userId);
    return [true, SD_REACH_PLATFORMS[$platform]['label'] . ' removed. Your reach updates tonight.'];
}

/**
 * Live numbers for one broker (what tonight's run would see).
 *
 * @return array{verified_followers: int, car_views_90: int, leads_90: int, reach: int, level: string, eligible: bool}
 */
function sdReachNumbers(int $userId): array
{
    $out = ['verified_followers' => 0, 'car_views_90' => 0, 'leads_90' => 0, 'reach' => 0, 'level' => 'none', 'eligible' => false];
    if (!sdReachReady()) {
        return $out;
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT COALESCE(SUM(followers_verified), 0) FROM broker_social_accounts WHERE user_id = ? AND followers_verified IS NOT NULL");
    $st->execute([$userId]);
    $out['verified_followers'] = (int) $st->fetchColumn();
    // SPEED: one small query per count (car views and leads are both growing tables).
    $st = $pdo->prepare("
        SELECT
          (SELECT COUNT(*) FROM car_views v JOIN broker_inventory bi ON bi.id = v.broker_inventory_id
            WHERE bi.salesdesk_id = sd.id AND v.viewed_at >= NOW() - INTERVAL " . SD_REACH_WINDOW_DAYS . " DAY) AS views,
          (SELECT COUNT(*) FROM leads l WHERE l.salesdesk_id = sd.id AND l.created_at >= NOW() - INTERVAL " . SD_REACH_WINDOW_DAYS . " DAY) AS leads
        FROM salesdesks sd WHERE sd.user_id = ? LIMIT 1
    ");
    $st->execute([$userId]);
    if ($r = $st->fetch()) {
        $out['car_views_90'] = (int) $r['views'];
        $out['leads_90']     = (int) $r['leads'];
    }
    $out['reach']    = $out['verified_followers'] + $out['car_views_90'];
    $out['eligible'] = sdReachEligible($userId);
    $out['level']    = $out['eligible'] ? sdReachLevelFor($out['reach'], $out['leads_90']) : 'none';
    return $out;
}

/** The stored (nightly) row for a broker, or null before the first run. */
function sdReachStored(int $userId): ?array
{
    if (!sdReachReady()) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT * FROM broker_reach WHERE user_id = ?");
    $st->execute([$userId]);
    return $st->fetch() ?: null;
}

/** The badge a broker shows right now ('none' before the first nightly run). */
function sdReachLevel(int $userId): string
{
    return (string) (sdReachStored($userId)['level'] ?? 'none');
}

/** Accounts waiting for a check, oldest first (Admin → Reach checks). */
function sdReachPendingAccounts(int $limit = 100): array
{
    if (!sdReachReady()) {
        return [];
    }
    return Database::getInstance()->query("
        SELECT a.*, u.email, TRIM(CONCAT(COALESCE(p.first_name, ''), ' ', COALESCE(p.last_name, ''))) AS broker_name,
               sd.slug AS desk_slug, sd.display_name AS desk_name
        FROM broker_social_accounts a
        JOIN users u ON u.id = a.user_id
        LEFT JOIN profiles p ON p.user_id = a.user_id
        LEFT JOIN salesdesks sd ON sd.user_id = a.user_id
        WHERE a.status = 'pending'
        ORDER BY a.submitted_at ASC
        LIMIT " . max(1, $limit)
    )->fetchAll();
}

function sdReachPendingCount(): int
{
    if (!sdReachReady()) {
        return 0;
    }
    return (int) Database::getInstance()->query("SELECT COUNT(*) FROM broker_social_accounts WHERE status = 'pending'")->fetchColumn();
}

/** Insert a notification (same shape as sdNotify, kept here so this module stands alone). */
function sdReachNotify(int $userId, string $title, string $body): void
{
    try {
        Database::getInstance()->prepare("INSERT INTO notifications (user_id, type, title, body, meta, created_at) VALUES (?, 'reach', ?, ?, ?, NOW())")
            ->execute([$userId, $title, $body, json_encode(['link' => '/app/broker/reach'])]);
    } catch (Throwable $e) {
        error_log('[SalesDesk reach] notify: ' . $e->getMessage());
    }
}

/**
 * A superadmin's check of one account. 'verify' records the count they saw on the profile (defaults to the claimed
 * count); 'reject' needs a reason, and the account stops counting.
 */
function sdReachReview(int $accountId, string $decision, string $verifiedFollowers, string $note, int $actorId): array
{
    if (!sdReachReady()) {
        return [false, 'Reach isn’t switched on yet.'];
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT * FROM broker_social_accounts WHERE id = ?");
    $st->execute([$accountId]);
    $a = $st->fetch();
    if (!$a) {
        return [false, 'That account wasn’t found.'];
    }
    $label = SD_REACH_PLATFORMS[$a['platform']]['label'] ?? $a['platform'];
    $note  = mb_substr(trim($note), 0, 255);
    if ($decision === 'verify') {
        $digits = preg_replace('/[\s,.]/', '', $verifiedFollowers);
        $count  = $digits === '' ? (int) $a['followers_claimed'] : (ctype_digit($digits) ? (int) $digits : -1);
        if ($count < 0 || $count > SD_REACH_MAX_FOLLOWERS) {
            return [false, 'Enter the follower count you saw, as a number.'];
        }
        $pdo->prepare("UPDATE broker_social_accounts SET status = 'verified', followers_verified = ?, verified_at = NOW(), reviewed_by = ?, review_note = ? WHERE id = ?")
            ->execute([$count, $actorId, $note !== '' ? $note : null, $accountId]);
        if (sdReachSigninColumns()) {
            $pdo->prepare("UPDATE broker_social_accounts SET verify_method = 'admin' WHERE id = ?")->execute([$accountId]);   // this count is the admin's
        }
        writeAuditLog('reach.account_verified', 'user', (int) $a['user_id'],
            ['platform' => $a['platform'], 'claimed' => (int) $a['followers_claimed'], 'verified' => $a['followers_verified']],
            ['platform' => $a['platform'], 'verified' => $count], $actorId);
        sdReachNotify((int) $a['user_id'], $label . ' verified',
            number_format($count, 0, '.', ' ') . ' followers '
            . (sdNewPricingLiveQuiet() ? 'now show to dealerships and sales executives choosing desks for paid listings.'   // 9 Dec 2026: not a tier route
                                       : 'now count towards your reach. Your badge updates tonight.'));
        return [true, $label . ' verified at ' . number_format($count, 0, '.', ' ') . ' followers.'];
    }
    if ($decision === 'reject') {
        if ($note === '') {
            return [false, 'Say why, so the broker can fix it.'];
        }
        $pdo->prepare("UPDATE broker_social_accounts SET status = 'rejected', followers_verified = NULL, verified_at = NULL, reviewed_by = ?, review_note = ? WHERE id = ?")
            ->execute([$actorId, $note, $accountId]);
        writeAuditLog('reach.account_rejected', 'user', (int) $a['user_id'],
            ['platform' => $a['platform'], 'claimed' => (int) $a['followers_claimed'], 'verified' => $a['followers_verified']],
            ['platform' => $a['platform'], 'note' => $note], $actorId);
        sdReachNotify((int) $a['user_id'], $label . ' not accepted', $note . ' Update the account on your Reach page to have it checked again.');
        return [true, $label . ' not accepted. The broker has been told why.'];
    }
    return [false, 'Choose verify or not accepted.'];
}

/**
 * Nightly: send verified accounts due for their 90-day check back to the queue, then work out every broker's numbers
 * and badge (rise at once; fall after the grace month). Returns log lines.
 */
function sdReachRunNightly(): array
{
    if (!sdReachReady()) {
        return ['Reach: database update 0039 not run yet; nothing to do.'];
    }
    $pdo = Database::getInstance();
    // Signed-in accounts due for their check (0056): the broker is asked to sign in again, which refreshes the count
    // at once. Until then the account waits in the queue like any other and its last count keeps counting.
    $signinDue = [];
    if (sdReachSigninColumns()) {
        $signinDue = $pdo->query("
            SELECT user_id, platform FROM broker_social_accounts
            WHERE status = 'verified' AND verify_method = 'signin' AND verified_at < NOW() - INTERVAL " . SD_REACH_RECHECK_DAYS . " DAY
        ")->fetchAll();
    }
    $due = $pdo->exec("
        UPDATE broker_social_accounts
        SET status = 'pending', submitted_at = NOW(), review_note = 'Due for its " . SD_REACH_RECHECK_DAYS . "-day check'
        WHERE status = 'verified' AND verified_at < NOW() - INTERVAL " . SD_REACH_RECHECK_DAYS . " DAY
    ");
    foreach ($signinDue as $a) {
        $label = SD_REACH_PLATFORMS[$a['platform']]['label'] ?? $a['platform'];
        sdReachNotify((int) $a['user_id'], 'Sign in to ' . $label . ' again',
            'It’s been ' . SD_REACH_RECHECK_DAYS . ' days since SalesDesk read your ' . $label . ' followers. Sign in again on the ' . (sdNewPricingLiveQuiet() ? 'Your tier' : 'Your reach') . ' page to refresh the count; your last count keeps showing meanwhile.');
    }

    $users = $pdo->query("
        SELECT sd.user_id FROM salesdesks sd JOIN users u ON u.id = sd.user_id AND u.role = 'broker'
        UNION SELECT user_id FROM broker_social_accounts
        UNION SELECT user_id FROM broker_reach
    ")->fetchAll(PDO::FETCH_COLUMN);

    $save = $pdo->prepare("
        INSERT INTO broker_reach (user_id, verified_followers, car_views_90, leads_90, reach, level, level_since, grace_until, computed_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE verified_followers = VALUES(verified_followers), car_views_90 = VALUES(car_views_90),
            leads_90 = VALUES(leads_90), reach = VALUES(reach), level = VALUES(level), level_since = VALUES(level_since),
            grace_until = VALUES(grace_until), computed_at = NOW()
    ");
    $counts = ['platinum' => 0, 'gold' => 0, 'silver' => 0];
    $changed = 0;
    // New pricing (0053): once live the broker's tier (includes/tiers.php) replaces the reach badge. Accounts are still
    // checked and rechecked here; badges end quietly.
    require_once __DIR__ . '/pricing_model.php';
    $badgesOff = sdNewPricingLive();
    foreach ($users as $uid) {
        $uid  = (int) $uid;
        $n    = sdReachNumbers($uid);
        $old  = sdReachStored($uid);
        $was  = (string) ($old['level'] ?? 'none');
        $earn = $n['level'];
        $level = $earn;
        $since = $old['level_since'] ?? null;
        $grace = null;

        if ($badgesOff) {
            $level = 'none';                                   // tiers replace badges
        } elseif (!$n['eligible']) {
            $level = 'none';                                   // off Pro / Elite: no badge, no grace
        } elseif (sdReachLevelRank($earn) < sdReachLevelRank($was)) {
            $graceUntil = $old['grace_until'] ?? null;
            if ($graceUntil === null) {
                $graceUntil = date('Y-m-d H:i:s', strtotime('+' . SD_REACH_GRACE_DAYS . ' days'));
                sdReachNotify($uid, 'Your ' . SD_REACH_LEVELS[$was]['label'] . ' badge needs attention',
                    'Your numbers are below ' . SD_REACH_LEVELS[$was]['label'] . '. You keep the badge until '
                    . date('j M Y', strtotime($graceUntil)) . '; after that it shows the level your numbers support.');
            }
            if (strtotime((string) $graceUntil) > time()) {
                $level = $was;                                 // inside the grace month
                $grace = $graceUntil;
            }
        }
        if ($level !== $was) {
            $since = $level === 'none' ? null : date('Y-m-d H:i:s');
            $changed++;
            writeAuditLog('reach.level_changed', 'user', $uid, ['level' => $was], ['level' => $level, 'reach' => $n['reach'], 'leads' => $n['leads_90']], null);
            if ($badgesOff) {
                // no message: the broker hears about their tier instead
            } elseif (sdReachLevelRank($level) > sdReachLevelRank($was)) {
                sdReachNotify($uid, 'You’ve earned ' . SD_REACH_LEVELS[$level]['label'] . ' reach',
                    'Your desk now shows a ' . SD_REACH_LEVELS[$level]['label'] . ' reach badge.');
            } elseif ($level !== 'none' || $n['eligible']) {
                sdReachNotify($uid, $level === 'none' ? 'Your reach badge has ended' : 'Your badge is now ' . SD_REACH_LEVELS[$level]['label'],
                    'It follows your verified followers, desk views and leads over the last ' . SD_REACH_WINDOW_DAYS . ' days.');
            }
        }
        if (isset($counts[$level])) {
            $counts[$level]++;
        }
        $save->execute([$uid, $n['verified_followers'], $n['car_views_90'], $n['leads_90'], $n['reach'], $level, $since, $grace]);
    }
    return [
        'Reach: ' . count($users) . ' brokers worked out, ' . $changed . ' badge' . ($changed === 1 ? '' : 's') . ' changed.',
        "Reach: Platinum {$counts['platinum']}, Gold {$counts['gold']}, Silver {$counts['silver']}; {$due} account" . ($due === 1 ? '' : 's') . ' sent for their 90-day check'
            . ($signinDue ? ' (' . count($signinDue) . ' signed in: asked to sign in again)' : '') . '.',
    ];
}
