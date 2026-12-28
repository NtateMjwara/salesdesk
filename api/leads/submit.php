<?php
/**
 * SalesDesk — Lead Submission API  (v2)
 * POST /api/leads/submit.php
 * T4 owns this file.
 *
 * Attribution model v2:
 *   The desk slug is now embedded in every car detail URL, so every
 *   submitted lead has a known desk even without a ?ref= tracking code.
 *
 *   Resolution order:
 *     1. tracking_code present + valid for this car → use it (honours
 *        external share links; the sharing broker may differ from the
 *        URL-path desk)
 *     2. tracking_code absent/invalid + desk_slug posted → look up the
 *        desk's own broker_inventory row for this car and use that
 *        tracking code (desk-in-URL attribution)
 *     3. Neither resolves → reject with not_found
 *
 * Request: application/x-www-form-urlencoded or application/json
 *   tracking_code   string   required (may be empty if desk_slug provided)
 *   desk_slug       string   required — always posted by the detail page form
 *   car_slug        string   required — used for fallback resolution
 *   buyer_name      string   required
 *   buyer_phone     string   required
 *   buyer_email     string   optional
 *   buyer_intent    string   required  within_30d|one_to_3mo|browsing
 *   buyer_message   string   optional
 *   consent_given   1        required
 *   sent_by         string   optional — "Did {desk} send you here?": the desk's id, or 'no' (0081)
 *
 * Response JSON:
 *   { success: true, lead_id: int, whatsapp_url?: string }
 *   { duplicate: true, dealer_name: string, whatsapp_url?: string }
 *
 * channel = 'whatsapp' (phase 3, 0035): the lead is saved exactly like a form enquiry, then the response carries
 * the WhatsApp link to the sales exec working the lead, or the dealer (includes/enquiry.php). Never the broker.
 *   { not_found: true }
 *   { stale: true, car_status: string }
 *   { error: string, field?: string }
 *
 * EMAIL NOTIFICATIONS  (D-03 follow-up):
 *   Previously, only the buyer received an email (sendBuyerConfirmation);
 *   the broker and dealer principal got in-app notifications.php rows only,
 *   and the sales exec (when the car was exec-uploaded) got nothing at all.
 *   The $track query below now also resolves dealer/broker/exec contact
 *   details so STEP 7 can email all three supply-side parties via the new
 *   sendNewLeadEmail() helper in mailer.php. Each recipient gets their own
 *   email (not a literal CC) — see mailer.php for rationale.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/csrf.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/mailer.php';
require_once '../../includes/response.php';
require_once '../../includes/business.php';   // 0020: sdLeadOrgSubquery()
require_once '../../includes/vip_network.php'; // 4a: network-only cars, network bonus
require_once '../../includes/crm.php';         // 0027: default owner for the lead
require_once '../../includes/car_listing.php'; // 0032: commission locked on the lead
require_once '../../includes/enquiry.php';     // 0035: WhatsApp enquiries (phase 3)
require_once '../../includes/pushes.php';      // 0041: no commission on a pushed placement
require_once '../../includes/lead_confirm.php'; // 0054: verified leads (the buyer confirms their email)
require_once '../../includes/client_locks.php'; // 0067: a buyer stays with the broker who brought them
require_once '../../includes/broker_memory.php'; // 0081: ... from the first link or desk they arrived through
require_once '../../includes/buyer_accounts.php'; // 0070: a signed-in buyer's enquiry is confirmed at once

applyCachePolicy('api');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

// ── Rate limit ─────────────────────────────────────────────────
$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
if (!checkApiRateLimit($ip, 'leads_submit', 30)) {
    http_response_code(429);
    echo json_encode(['error' => 'Too many submissions. Please wait before trying again.']);
    exit;
}

// ── Method guard ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

// ── CSRF validation ────────────────────────────────────────────
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$submittedToken = $_POST[CSRF_TOKEN_NAME]
    ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
$storedToken    = $_SESSION[CSRF_TOKEN_NAME] ?? '';

if ($storedToken !== '' && ($submittedToken === '' || !hash_equals($storedToken, $submittedToken))) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid request. Please reload the page and try again.']);
    exit;
}

// ── Parse input ────────────────────────────────────────────────
$contentType = $_SERVER['CONTENT_TYPE'] ?? '';
if (str_contains($contentType, 'application/json')) {
    $body = json_decode(file_get_contents('php://input'), true) ?? [];
    $post = $body;
} else {
    $post = $_POST;
}

$trackingCode = trim($post['tracking_code'] ?? '');
$deskSlug     = trim($post['desk_slug']     ?? '');
$carSlugPost  = trim($post['car_slug']      ?? '');
$buyerName    = trim($post['buyer_name']    ?? '');
$buyerPhone   = trim($post['buyer_phone']   ?? '');
$buyerEmail   = trim($post['buyer_email']   ?? '');
$buyerIntent  = $post['buyer_intent'] ?? 'browsing';
$buyerMessage = trim($post['buyer_message'] ?? '');
$consentGiven = !empty($post['consent_given']) ? 1 : 0;
$channel      = ($post['channel'] ?? '') === 'whatsapp' ? 'whatsapp' : 'form';

// Sanitise slug inputs
$deskSlug    = preg_replace('/[^a-z0-9\-]/', '', strtolower($deskSlug));
$carSlugPost = preg_replace('/[^a-z0-9\-]/', '', strtolower($carSlugPost));

// Validate tracking code format if provided
if ($trackingCode && !preg_match('/^[a-f0-9]{32}$/i', $trackingCode)) {
    $trackingCode = '';
}

// ── Validation ─────────────────────────────────────────────────
$errors = [];

// MIGRATION 0012: a bare car_slug (no desk_slug) is now valid — it's
// how the platform-attributed detail page (/cars-for-sale/car/{slug}/)
// posts. Must have EITHER a tracking code, OR a car_slug (desk_slug
// optional alongside it).
if (!$trackingCode && !$carSlugPost) {
    $errors[] = ['error' => 'Invalid listing reference. Please reload the page.'];
}
if (!$buyerName) {
    $errors[] = ['error' => 'Please enter your name.', 'field' => 'buyer_name'];
}
if (!$buyerPhone || !preg_match('/^[\d\s\+\-\(\)]{7,20}$/', $buyerPhone)) {
    $errors[] = ['error' => 'Please enter a valid phone number.', 'field' => 'buyer_phone'];
}
if ($buyerEmail && !filter_var($buyerEmail, FILTER_VALIDATE_EMAIL)) {
    $errors[] = ['error' => 'Please enter a valid email address.', 'field' => 'buyer_email'];
}
if (!in_array($buyerIntent, ['within_30d', 'one_to_3mo', 'browsing'], true)) {
    $buyerIntent = 'browsing';
}
if (!$consentGiven) {
    $errors[] = ['error' => 'You must consent to your details being shared with the dealer.', 'field' => 'consent'];
}

if (!empty($errors)) {
    http_response_code(422);
    echo json_encode($errors[0]);
    exit;
}

try {
    $pdo = Database::getInstance();
    $visitor = sdMemReady() ? initVisitorSession() : ['id' => 0];
    sdMemAnswer($visitor, $post['sent_by'] ?? '');   // 0081: "Did … send you here?"
    $pdo->beginTransaction();

    // ── STEP 1: Resolve attribution ────────────────────────────
    // Try tracking_code first (ref= attribution — sharing broker gets credit).
    // Fall back to desk_slug + car_slug path attribution.
    //
    // Both queries below also resolve dealer principal, broker, and
    // (where applicable) sales exec contact details in one pass, so
    // STEP 7 can email all supply-side parties without extra round trips.

    $track = null;

    if ($trackingCode) {
        $trackStmt = $pdo->prepare("
            SELECT
                bi.id                  AS broker_inventory_id,
                bi.salesdesk_id,
                bi.car_id,
                bi.tracking_code,
                sd.user_id             AS broker_id,
                sd.display_name        AS desk_name,
                c.dealer_id,
                c.status               AS car_status,
                c.make, c.model, c.year,
                c.uploaded_by_exec_id,
                d.company_name         AS dealer_name,
                du.id                  AS dealer_user_id,
                du.email               AS dealer_email,
                dp.first_name          AS dealer_first,
                bu.email                AS broker_email,
                bp.first_name           AS broker_first,
                bp.last_name            AS broker_last,
                se.user_id              AS exec_user_id,
                se.verification_status  AS exec_verification,
                se.dealer_id            AS exec_dealer_id,
                eu.email                AS exec_email,
                ep.first_name           AS exec_first,
                " . sdLeadOrgSubquery('sd', 'd') . " AS organization_id   -- 0020: the dealership network, only if the broker is a verified member
            FROM broker_inventory bi
            JOIN salesdesks sd        ON sd.id  = bi.salesdesk_id
            JOIN cars c               ON c.id   = bi.car_id
            JOIN dealers d            ON d.id   = c.dealer_id
            LEFT JOIN users du        ON du.id  = d.user_id
            LEFT JOIN profiles dp     ON dp.user_id = du.id
            JOIN users bu             ON bu.id  = sd.user_id
            LEFT JOIN profiles bp     ON bp.user_id = bu.id
            LEFT JOIN sales_executives se ON se.id = c.uploaded_by_exec_id
            LEFT JOIN users eu        ON eu.id  = se.user_id
            LEFT JOIN profiles ep     ON ep.user_id = se.user_id
            WHERE bi.tracking_code = ?
              AND sd.is_active = 1
            LIMIT 1
            FOR UPDATE
        ");
        $trackStmt->execute([$trackingCode]);
        $track = $trackStmt->fetch() ?: null;
        if (!$track && !$carSlugPost) {   // 0076: the desk went offline: the enquiry on its car still counts, as SalesDesk's
            $offStmt = $pdo->prepare('SELECT c.slug FROM broker_inventory bi JOIN cars c ON c.id = bi.car_id WHERE bi.tracking_code = ? LIMIT 1');
            $offStmt->execute([$trackingCode]);
            $carSlugPost = (string) $offStmt->fetchColumn();
        }
    }

    // Fallback: resolve via desk_slug + car_slug (v2 path attribution)
    if (!$track && $deskSlug && $carSlugPost) {
        $fallbackStmt = $pdo->prepare("
            SELECT
                bi.id                  AS broker_inventory_id,
                bi.salesdesk_id,
                bi.car_id,
                bi.tracking_code,
                sd.user_id             AS broker_id,
                sd.display_name        AS desk_name,
                c.dealer_id,
                c.status               AS car_status,
                c.make, c.model, c.year,
                c.uploaded_by_exec_id,
                d.company_name         AS dealer_name,
                du.id                  AS dealer_user_id,
                du.email               AS dealer_email,
                dp.first_name          AS dealer_first,
                bu.email                AS broker_email,
                bp.first_name           AS broker_first,
                bp.last_name            AS broker_last,
                se.user_id              AS exec_user_id,
                se.verification_status  AS exec_verification,
                se.dealer_id            AS exec_dealer_id,
                eu.email                AS exec_email,
                ep.first_name           AS exec_first,
                " . sdLeadOrgSubquery('sd', 'd') . " AS organization_id   -- 0020: the dealership network, only if the broker is a verified member
            FROM salesdesks sd
            JOIN broker_inventory bi  ON bi.salesdesk_id = sd.id
            JOIN cars c               ON c.id   = bi.car_id
            JOIN dealers d            ON d.id   = c.dealer_id
            LEFT JOIN users du        ON du.id  = d.user_id
            LEFT JOIN profiles dp     ON dp.user_id = du.id
            JOIN users bu             ON bu.id  = sd.user_id
            LEFT JOIN profiles bp     ON bp.user_id = bu.id
            LEFT JOIN sales_executives se ON se.id = c.uploaded_by_exec_id
            LEFT JOIN users eu        ON eu.id  = se.user_id
            LEFT JOIN profiles ep     ON ep.user_id = se.user_id
            WHERE sd.slug  = ?
              AND c.slug   = ?
              AND sd.is_active = 1
            LIMIT 1
            FOR UPDATE
        ");
        $fallbackStmt->execute([$deskSlug, $carSlugPost]);
        $track = $fallbackStmt->fetch() ?: null;
    }

    // ── MIGRATION 0012: platform attribution branch ────────────
    // No tracking_code, no (resolved) desk_slug — car_slug alone
    // against dealer inventory directly. broker_id / salesdesk_id /
    // tracking_code are real NULL here (migration 0012 made all
    // three columns nullable) — there is no broker on this lead, not
    // a stand-in one. Shaped to return the same column set as the
    // two branches above so STEP 2 onward needs no further branching;
    // the broker/org fields are simply NULL.
    $isPlatformAttribution = false;
    if (!$track && $carSlugPost) {
        $platformStmt = $pdo->prepare("
            SELECT
                NULL                    AS broker_inventory_id,
                NULL                    AS salesdesk_id,
                c.id                    AS car_id,
                NULL                    AS tracking_code,
                NULL                    AS broker_id,
                NULL                    AS desk_name,
                c.dealer_id,
                c.status                AS car_status,
                c.make, c.model, c.year,
                c.uploaded_by_exec_id,
                d.company_name          AS dealer_name,
                du.id                   AS dealer_user_id,
                du.email                AS dealer_email,
                dp.first_name           AS dealer_first,
                NULL                    AS broker_email,
                NULL                    AS broker_first,
                NULL                    AS broker_last,
                se.user_id              AS exec_user_id,
                se.verification_status  AS exec_verification,
                se.dealer_id            AS exec_dealer_id,
                eu.email                AS exec_email,
                ep.first_name           AS exec_first,
                NULL                    AS organization_id
            FROM cars c
            JOIN dealers d             ON d.id  = c.dealer_id
            LEFT JOIN users du         ON du.id = d.user_id
            LEFT JOIN profiles dp      ON dp.user_id = du.id
            LEFT JOIN sales_executives se ON se.id = c.uploaded_by_exec_id
            LEFT JOIN users eu         ON eu.id  = se.user_id
            LEFT JOIN profiles ep      ON ep.user_id = se.user_id
            WHERE c.slug = ?
              AND d.is_active = 1
            LIMIT 1
            FOR UPDATE
        ");
        $platformStmt->execute([$carSlugPost]);
        $track = $platformStmt->fetch() ?: null;

        if ($track) {
            $isPlatformAttribution = true;
            // 4a: a network-only car is never a platform listing — buyers
            // reach it through a network broker's desk.
            if (sdVipReady()) {
                $ex = $pdo->prepare("SELECT network_exclusive FROM cars WHERE id = ?");
                $ex->execute([(int) $track['car_id']]);
                if ((int) $ex->fetchColumn()) {
                    $track = null;
                }
            }
        }
    }

    // 0071: a private seller's car is never a lead (no commission, no broker): its page posts to /api/private/enquire.
    if ($track) {
        $pv = $pdo->prepare("SELECT source_platform FROM cars WHERE id = ?");
        $pv->execute([(int) $track['car_id']]);
        if ($pv->fetchColumn() === 'private') {
            $track = null;
        }
    }

    if (!$track) {
        $pdo->rollBack();
        echo json_encode(['not_found' => true]);
        exit;
    }

    // ── STEP 2: Car status check ───────────────────────────────
    if ($track['car_status'] !== 'active') {
        $pdo->rollBack();
        echo json_encode([
            'stale'      => true,
            'car_status' => $track['car_status'],
            'dealer_name'=> $track['dealer_name'],
        ]);
        exit;
    }

    // ── STEP 3: Duplicate detection ────────────────────────────
    $dedupDays = getPlatformConfigInt('lead_duplicate_window_days', 30);
    $dedupStmt = $pdo->prepare("
        SELECT id, assigned_user_id FROM leads
        WHERE buyer_phone = ?
          AND car_id      = ?
          AND created_at  > DATE_SUB(NOW(), INTERVAL ? DAY)
        LIMIT 1
    ");
    $dedupStmt->execute([
        preg_replace('/\D/', '', $buyerPhone),
        $track['car_id'],
        $dedupDays,
    ]);
    if ($dup = $dedupStmt->fetch()) {
        $pdo->rollBack();
        // Already enquired: a WhatsApp tap still opens the chat (the lead exists, attribution unchanged).
        $waUrl = $channel === 'whatsapp'
            ? sdLeadWhatsAppUrl((int) $track['car_id'], $dup['assigned_user_id'] !== null ? (int) $dup['assigned_user_id'] : null, $buyerName, $deskSlug, $track)
            : null;
        echo json_encode(array_filter([
            'duplicate'    => true,
            'dealer_name'  => $track['dealer_name'],
            'whatsapp_url' => $waUrl,
        ], static fn($v) => $v !== null));
        exit;
    }

    // ── STEP 3b: Client lock (0067) ────────────────────────────
    // A buyer who confirmed an enquiry through a broker is that broker's client for 6 months: a commission enquiry
    // through another desk, or straight on SalesDesk, is credited to their broker instead. Another broker's paid
    // listing stays with that broker. The desk the buyer used is kept only in the audit entry below.
    $cameThrough = $isPlatformAttribution ? 'salesdesk' : ['salesdesk_id' => $track['salesdesk_id'], 'broker_id' => $track['broker_id']];
    $usedDeskId  = $isPlatformAttribution ? null : (int) $track['salesdesk_id'];
    [$track, $clientLockId, $lockHow] = sdClientLockRoute($pdo, $track, $isPlatformAttribution, $buyerPhone, $buyerEmail);
    if ($clientLockId !== null) {
        $isPlatformAttribution = false;
    }

    // ── STEP 3c: The broker who brought them (0081) ────────────
    // Not a client yet: the first broker whose link or desk brought this buyer to SalesDesk gets the enquiry, on any
    // car and any page (30 days against another broker, 90 days against SalesDesk; includes/broker_memory.php).
    $broughtBy = null;
    $brought   = false;   // true: the lead moved from the page the buyer used to the broker who brought them
    $keptPaid  = $lockHow === 'paid';
    if ($lockHow === null) {
        [$track, $broughtBy, $brought, $keptPaid] = sdMemRoute($pdo, $track, $isPlatformAttribution, $visitor);
        if ($brought) {
            $isPlatformAttribution = false;
        }
    }
    $creditBasis = match (true) {
        $lockHow === 'moved' || $lockHow === 'own' => 'client',
        $broughtBy !== null                        => $broughtBy['entry'] === 'asked' ? 'asked' : 'memory',
        $isPlatformAttribution                     => 'none',
        $keptPaid || sdDeskPaidListing($pdo, (int) $track['salesdesk_id'], (int) $track['car_id']) => 'paid',
        default                                    => 'page',
    };

    // ── STEP 4: Atomic INSERT — all attribution fields at once ─
    $uuid = generateUuidV4();
    $pdo->prepare("
        INSERT INTO leads (
            uuid,
            broker_id,
            salesdesk_id,
            organization_id,
            car_id,
            dealer_id,
            source_tracking_code,
            attribution_type,
            attribution_locked,
            attributed_at,
            buyer_name,
            buyer_phone,
            buyer_email,
            buyer_intent,
            buyer_message,
            consent_given,
            consent_at,
            status,
            status_updated_at,
            created_at,
            updated_at
        ) VALUES (
            ?, ?, ?, ?, ?, ?, ?, ?, 1, NOW(),
            ?, ?, ?, ?, ?,
            ?, NOW(),
            'new', NOW(), NOW(), NOW()
        )
    ")->execute([
        $uuid,
        $track['broker_id'],           // NULL on platform branch — column now nullable
        $track['salesdesk_id'],        // NULL on platform branch
        $track['organization_id'] ?? null,
        $track['car_id'],
        $track['dealer_id'],
        $track['tracking_code'],       // NULL on platform branch — column now nullable
        $isPlatformAttribution ? 'platform' : 'broker',
        $buyerName,
        preg_replace('/\D/', '', $buyerPhone),
        $buyerEmail ?: null,
        $buyerIntent,
        $buyerMessage ?: null,
        $consentGiven,
    ]);

    $leadId = (int) $pdo->lastInsertId();

    if ($clientLockId !== null) {   // 0067
        $pdo->prepare("UPDATE leads SET client_lock_id = ? WHERE id = ?")->execute([$clientLockId, $leadId]);
    }

    sdMemLeadCredit($leadId, $creditBasis, $track, $usedDeskId, $broughtBy, $visitor);   // 0081: how it was credited, and the proof

    // 0054: a desk lead linked to the broker who gets it (their session, browser, phone or email) never counts
    // towards their tier. It's still a normal lead for the dealer.
    if (!$isPlatformAttribution && sdLeadConfirmReady()
        && ($own = sdLeadOwnLink((int) $track['broker_id'], $buyerPhone, $buyerEmail)) !== null) {
        $pdo->prepare("UPDATE leads SET broker_own = ? WHERE id = ?")->execute([$own, $leadId]);
    }

    // 4a: a network broker's lead locks in the business's network bonus
    // as it is now (paid on close with the commission).
    if (!empty($track['organization_id']) && sdVipReady()
        && ($bonus = sdOrgBonus((int) $track['organization_id']))) {
        $pdo->prepare("UPDATE leads SET network_bonus_type = ?, network_bonus_value = ? WHERE id = ?")
            ->execute([$bonus['type'], $bonus['value'], $leadId]);
    }

    // 0032: the broker earns the commission showing now, whatever the car is edited to later.
    sdLockLeadCommission($leadId);
    sdPushLockLead($leadId);   // 0041: a pushed placement earns that broker no commission (the dealer paid the push fee)

    // 0027: the exec who uploaded the car works the lead; otherwise it's Unassigned.
    $assigneeId = sdCrmOnNewLead($leadId);

    // ── STEP 5: Increment broker_inventory view counter ────────
    // Platform-attributed leads have no broker_inventory row.
    if (!$isPlatformAttribution && $track['broker_inventory_id']) {
        $pdo->prepare("
            UPDATE broker_inventory SET views = views + 1
            WHERE id = ?
        ")->execute([$track['broker_inventory_id']]);
    }

    // ── STEP 6: Audit log ──────────────────────────────────────
    $pdo->prepare("
        INSERT INTO audit_logs
            (actor_id, action, entity_type, entity_id, after_data, ip_address, created_at)
        VALUES (NULL, 'lead.created', 'lead', ?, ?, ?, NOW())
    ")->execute([
        $leadId,
        json_encode([
            'broker_id'      => $track['broker_id'],
            'salesdesk_id'   => $track['salesdesk_id'],
            'car_id'         => $track['car_id'],
            'dealer_id'      => $track['dealer_id'],
            'tracking_code'  => $track['tracking_code'],
            'desk_slug'      => $deskSlug,
            'ref_used'       => !empty($trackingCode),  // was ?ref= tracking used?
            'attribution_type' => $isPlatformAttribution ? 'platform' : 'broker',
            'intent'         => $buyerIntent,
            'has_email'      => !empty($buyerEmail),
            'assigned_user_id' => $assigneeId,
            'client_lock_id' => $clientLockId,                              // 0067: credited to the buyer's broker
            'came_through'   => $clientLockId !== null || $brought ? $cameThrough : null, // …and the desk (or SalesDesk) they used
            'credit_basis'   => $creditBasis,                               // 0081
        ]),
        $ip,
    ]);

    $pdo->commit();

    // ── STEP 7: Post-commit notifications (fire-and-forget) ────

    // Notify broker (in-app) — skipped for platform leads, there is
    // no user_id to attach the notification to.
    if (!$isPlatformAttribution) {
        $pdo->prepare("
            INSERT INTO notifications (user_id, type, title, body, meta, created_at)
            VALUES (?, 'new_lead', ?, ?, ?, NOW())
        ")->execute([
            $track['broker_id'],
            'New lead: ' . $track['year'] . ' ' . $track['make'] . ' ' . $track['model'],
            $clientLockId !== null   // 0067
                ? sdBuyerFirstName($buyerName) . ', your client, enquired again. The lead is yours: they’re your client until ' . date('j M Y', strtotime('+' . SD_CLIENT_LOCK_MONTHS . ' months')) . '. The dealership will contact them.'
                : ($brought   // 0081
                ? sdBuyerFirstName($buyerName) . ($creditBasis === 'asked' ? ' told us your desk sent them' : ', who you brought to SalesDesk on ' . date('j M Y', strtotime((string) $broughtBy['first_at'])) . ', has enquired') . '. The lead is yours. The dealership will contact them.'
                : sdBuyerFirstName($buyerName) . ' is interested via your SalesDesk. The dealership will contact them.'),   // 0027: status only
            json_encode(['lead_id' => $leadId, 'car_id' => $track['car_id'], 'link' => '/app/broker/leads?id=' . $leadId]),   // 0057 audit (D1)
        ]);
    }

    // Notify dealer (in-app).
    // 0012: getDealerContacts() returns the principal, or — for an
    // admin-managed dealership with no principal — its managing admins.
    // 0057 audit (D4): getLeadContacts() adds the superadmins when nobody operates that dealership.
    $dealerContacts = getLeadContacts((int) $track['dealer_id']);
    require_once __DIR__ . '/../../includes/dealer_context.php';
    // 0057 audit (D1): straight to the lead; a managing admin opens the dealership's workspace first.
    $dealerLeadLink = static fn(array $ct): string => !empty($ct['is_admin'])
        ? sdWorkspaceLink((int) $track['dealer_id'], '/app/dealer/leads?id=' . $leadId)
        : '/app/dealer/leads?id=' . $leadId;
    $dealerNotify   = $pdo->prepare("
        INSERT INTO notifications (user_id, type, title, body, meta, created_at)
        VALUES (?, 'new_lead', ?, ?, ?, NOW())
    ");
    foreach ($dealerContacts as $contact) {
        $dealerNotify->execute([
            $contact['user_id'],
            'New lead on ' . $track['year'] . ' ' . $track['make'] . ' ' . $track['model']
                . ($contact['is_admin'] ? ' (' . $track['dealer_name'] . ')' : ''),
            $buyerName . ' submitted an enquiry.',
            json_encode(['lead_id' => $leadId, 'car_id' => $track['car_id'], 'dealer_id' => (int) $track['dealer_id'], 'link' => $dealerLeadLink($contact)]),
        ]);
    }

    // 0027: tell the exec it's theirs to work (they also get the new-lead email below).
    if ($assigneeId !== null) {
        $carTitle = $track['year'] . ' ' . $track['make'] . ' ' . $track['model'];
        sdNotify($assigneeId, 'lead_assigned', 'New lead for you — ' . $carTitle,
            (strtok(trim($buyerName), ' ') ?: 'A buyer') . " enquired about the {$carTitle}. It's yours to follow up.",
            ['lead_id' => $leadId, 'link' => '/app/exec/leads?id=' . $leadId]);
    }

    // ── Email notifications — supply side (D-03 follow-up) ─────
    // Each recipient gets their own email via sendNewLeadEmail();
    // this is intentionally not a single CC'd email — see mailer.php.
    $leadEmailContext = [
        'buyer_name'   => $buyerName,
        'buyer_phone'  => preg_replace('/\D/', '', $buyerPhone),
        'buyer_intent' => $buyerIntent,
        'car_make'     => $track['make'],
        'car_model'    => $track['model'],
        'car_year'     => $track['year'],
        'desk_name'    => $track['desk_name'],
    ];

    // Broker — was in-app only until now. Skipped entirely for
    // platform leads (no broker exists); SalesDesk's own sales inbox
    // is emailed instead, in addition to the dealer.
    if (!$isPlatformAttribution) {
        sendNewLeadEmail(
            $track['broker_email'] ?? '',
            trim(($track['broker_first'] ?? '') . ' ' . ($track['broker_last'] ?? '')),
            'broker',
            ['buyer_phone' => null, 'link' => '/app/broker/leads?id=' . $leadId] + $leadEmailContext   // 0027: brokers never get the buyer's number
        );
    } else {
        sendNewLeadEmail(
            'sales@salesdesk.co.za',
            'SalesDesk Team',
            'platform',
            $leadEmailContext
        );
    }

    // Dealer principal — or, for an admin-managed dealership (0012),
    // each managing admin.
    foreach ($dealerContacts as $contact) {
        sendNewLeadEmail(
            $contact['email'],
            $contact['first_name'] ?? '',
            'dealer',
            ['link' => $dealerLeadLink($contact)] + $leadEmailContext
        );
    }

    // Sales exec: whoever works the lead (0057 audit, B5). With the CRM that's the assignee sdCrmOnNewLead() chose
    // (a verified exec of this dealership); before it, the verified exec who listed the car, if they're still at this
    // dealership. An exec who moved on never gets their old dealership's buyers.
    $execMail = null;
    if ($assigneeId !== null) {
        $em = $pdo->prepare("SELECT u.email, p.first_name FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ? AND u.role = 'sales_exec'");
        $em->execute([$assigneeId]);
        $execMail = $em->fetch() ?: null;
    } elseif (!sdCrmReady()
        && !empty($track['uploaded_by_exec_id'])
        && ($track['exec_verification'] ?? null) === 'verified'
        && (int) ($track['exec_dealer_id'] ?? 0) === (int) $track['dealer_id']
        && !empty($track['exec_email'])) {
        $execMail = ['email' => $track['exec_email'], 'first_name' => $track['exec_first'] ?? ''];
    }
    if ($execMail) {
        sendNewLeadEmail(
            (string) $execMail['email'],
            (string) ($execMail['first_name'] ?? ''),
            'sales_exec',
            ['link' => '/app/exec/leads?id=' . $leadId] + $leadEmailContext
        );
    }

    // Buyer confirmation email
    $leadForMailer = [
        'buyer_name'  => $buyerName,
        'buyer_email' => $buyerEmail,
        'dealer_name' => $track['dealer_name'],
        'car_make'    => $track['make'],
        'car_model'   => $track['model'],
        'car_year'    => $track['year'],
    ];
    // 0054: the same email, with a code and a button to confirm it's really the buyer's address.
    // 0070: a buyer signed in to their account, enquiring with its email address, already proved it: confirmed now,
    // and the enquiry shows in their My SalesDesk.
    $confirming = false;
    $buyerAcct  = sdBuyerCurrent();
    try {
        if ($buyerAcct && $buyerEmail !== '' && sdLeadConfirmReady()
            && sdBuyerEmailKey($buyerEmail) === sdBuyerEmailKey((string) $buyerAcct['email'])) {
            $pdo->prepare("UPDATE leads SET buyer_account_id = ? WHERE id = ?")->execute([(int) $buyerAcct['id'], $leadId]);
            sdLeadConfirmMark($leadId, 'account');
        } else {
            $confirming = sdLeadConfirmStart($leadId);
        }
    } catch (Throwable $e) {
        error_log('[SalesDesk leads/submit confirm] ' . $e->getMessage());
    }
    if (!$confirming) {
        sendBuyerConfirmation($leadForMailer, 'email');
    }

    // 0035: how the buyer enquired; a WhatsApp enquiry gets its chat link now that the lead is saved.
    if (sdEnquiryChannelReady()) {
        $pdo->prepare("UPDATE leads SET enquiry_channel = ? WHERE id = ?")->execute([$channel, $leadId]);
    }
    $waUrl = $channel === 'whatsapp' ? sdLeadWhatsAppUrl((int) $track['car_id'], $assigneeId ?? null, $buyerName, $deskSlug, $track) : null;

    // 0073: "Got a car to trade in?" The buyer can put their own car up for offers, this dealership first for 48 hours.
    $tradeUrl = null;
    try {
        require_once __DIR__ . '/../../includes/private_tools.php';
        if (sdPrivatePhase3Ready()) {
            sdPrivateTradeRemember((int) $leadId);
            $tradeUrl = sdPrivateTradeLink((int) $leadId);
        }
    } catch (Throwable $e) {
        error_log('[SalesDesk leads/submit trade-in] ' . $e->getMessage());
    }

    echo json_encode(array_filter([
        'success'      => true,
        'lead_id'      => $leadId,
        'whatsapp_url' => $waUrl,
        'trade_in'     => $tradeUrl,
        'confirm'      => $confirming ? ['email' => sdLeadMaskEmail($buyerEmail)] : null,   // 0054: show the code box
    ], static fn($v) => $v !== null), JSON_THROW_ON_ERROR);

} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('[SalesDesk leads/submit v2] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'Something went wrong. Please try again.']);
}

/** The WhatsApp link for a saved enquiry: to the exec working it or the dealer (includes/enquiry.php), or null. */
function sdLeadWhatsAppUrl(int $carId, ?int $assigneeId, string $buyerName, string $deskSlug, array $track): ?string
{
    try {
        $contact = sdEnquiryWhatsAppContact($carId, $assigneeId);
        if ($contact === null) {
            return null;
        }
        $st = Database::getInstance()->prepare("SELECT slug, price FROM cars WHERE id = ?");
        $st->execute([$carId]);
        $car  = $st->fetch() ?: ['slug' => '', 'price' => 0];
        $base = defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : 'https://salesdesk.co.za';
        $url  = $base . ($deskSlug !== '' && !empty($track['salesdesk_id'])
            ? '/cars-for-sale/' . rawurlencode($deskSlug) . '/' . rawurlencode((string) $car['slug']) . '/'
            : '/cars-for-sale/car/' . rawurlencode((string) $car['slug']) . '/');
        $title = trim(($track['year'] ?? '') . ' ' . ($track['make'] ?? '') . ' ' . ($track['model'] ?? ''));
        return sdEnquiryWhatsAppUrl($contact, $buyerName, $title, 'R ' . number_format((float) $car['price'], 0, '.', ' '), $url);
    } catch (Throwable $e) {
        error_log('[SalesDesk leads/submit whatsapp] ' . $e->getMessage());
        return null;
    }
}
