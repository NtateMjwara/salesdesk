<?php
/**
 * SalesDesk — CRM in the portal (migration 0027). Spec: docs/crm/spec.md.
 * Never writes attribution, network bonus or commission data.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/principal_controls.php';   // sdNotify()
require_once __DIR__ . '/mailer.php';

const SD_LEAD_STATUSES = ['new', 'contacted', 'test_drive', 'negotiation', 'closed', 'lost'];
const SD_LEAD_OPEN_STATUSES = ['new', 'contacted', 'test_drive', 'negotiation'];

/** What a person can log on the timeline. Every type but 'note' is a contact with the buyer. */
const SD_CRM_LOG_TYPES = [
    'note'       => 'Note',
    'call'       => 'Call',
    'whatsapp'   => 'WhatsApp',
    'email'      => 'Email',
    'test_drive' => 'Test drive done',
];
const SD_CRM_CALL_OUTCOMES = [
    'reached'      => 'Reached',
    'no_answer'    => 'No answer',
    'voicemail'    => 'Left voicemail',
    'wrong_number' => 'Wrong number',
];
/** Reasons a dealer can give for a lost lead. A fixed list, so brokers can be shown the reason safely. */
const SD_LEAD_LOST_REASONS = [
    'Bought elsewhere'     => 'Bought a car elsewhere',
    'Budget issues'        => 'Budget issues / no finance',
    'No longer interested' => 'No longer in the market',
    'Price too high'       => 'Price was too high',
    'Non-responsive'       => 'Buyer stopped responding',
    'Car sold to another buyer' => 'The car was sold to another buyer',   // 0057: given automatically when the car sells
    'Other'                => 'Other',
];
/** Questions a broker can ask about a lead, and the dealership's answers (0057, includes/lead_queries.php). Fixed
 *  lists, so no contact details pass between broker and dealership. */
const SD_LEAD_QUESTIONS_TEXT = [
    'update'    => 'Any news on this buyer?',
    'available' => 'Is the car still available?',
    'bought'    => 'I think this buyer bought the car. Can you check?',
];
const SD_LEAD_ANSWERS_TEXT = [
    'working'      => 'We’re still working with this buyer.',
    'test_drive'   => 'A test drive is booked.',
    'no_response'  => 'The buyer hasn’t responded to us yet.',
    'available'    => 'The car is still available.',
    'sold_theirs'  => 'Yes, this buyer bought it. We’re recording the sale.',
    'sold_other'   => 'The car sold to another buyer.',
    'not_buying'   => 'This buyer isn’t buying.',
];
const SD_CRM_TASK_TYPES = [
    'call'       => 'Call',
    'whatsapp'   => 'WhatsApp',
    'email'      => 'Email',
    'test_drive' => 'Test drive',
    'other'      => 'Other',
];
const SD_CRM_BODY_MAX = 2000;
const SD_CRM_OUTCOME_WINDOW_MINUTES = 120;
const SD_CRM_TZ = 'Africa/Johannesburg';

function sdCrmReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = sdSchemaHasTables('lead_activities', 'lead_tasks', 'lead_alerts') && sdSchemaHas('leads', 'last_activity_at');
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * 0027 post-step: give every existing lead a timeline and an owner.
 * Safe to re-run: imported rows carry a unique source_ref, and leads that
 * already have a value are left alone.
 *
 * @return string[] notes for the migration log
 */
function sdCrmBackfill(int $adminId): array
{
    $pdo = Database::getInstance();
    @set_time_limit(600);

    // Only history from before the CRM went live: after that, the timeline is
    // written as things happen, and re-running 0027 mustn't add it twice.
    $liveSince = (string) ($pdo->query("SELECT config_value FROM platform_config WHERE config_key = 'crm_live_since'")->fetchColumn()
        ?: date('Y-m-d H:i:s'));

    // 1. Stage history (and the notes typed with each change) from the audit log.
    $insert = $pdo->prepare("
        INSERT IGNORE INTO lead_activities
            (lead_id, dealer_id, type, body, meta, actor_user_id, actor_mode, source_ref, created_at)
        VALUES (?, ?, 'status_change', ?, ?, ?, ?, ?, ?)
    ");
    $batch = $pdo->prepare("
        SELECT a.id, a.entity_id, a.actor_id, a.before_data, a.after_data, a.created_at, l.dealer_id
        FROM audit_logs a
        JOIN leads l ON l.id = a.entity_id
        WHERE a.action = 'lead.status_changed' AND a.entity_type = 'lead' AND a.id > ? AND a.created_at < ?
        ORDER BY a.id
        LIMIT 500
    ");
    $history = 0;
    $lastId  = 0;
    do {
        $batch->execute([$lastId, $liveSince]);
        $rows = $batch->fetchAll();
        foreach ($rows as $r) {
            $lastId = (int) $r['id'];
            $before = json_decode((string) $r['before_data'], true) ?: [];
            $after  = json_decode((string) $r['after_data'], true) ?: [];
            $from   = in_array($before['status'] ?? null, SD_LEAD_STATUSES, true) ? $before['status'] : null;
            $to     = in_array($after['status'] ?? null, SD_LEAD_STATUSES, true) ? $after['status'] : null;
            if ($to === null) {
                continue;
            }
            $note = trim((string) ($after['notes'] ?? ''));
            $insert->execute([
                (int) $r['entity_id'],
                (int) $r['dealer_id'],
                $note !== '' ? $note : null,
                json_encode(['from' => $from, 'to' => $to]),
                $r['actor_id'] !== null ? (int) $r['actor_id'] : null,
                $after['_workspace']['mode'] ?? null,
                'audit:' . $r['id'],
                $r['created_at'],
            ]);
            $history += $insert->rowCount();
        }
    } while (count($rows) === 500);

    // 2. The old notes box, unless that exact text already came in with the history.
    $leadsWithNotes = $pdo->query("
        SELECT id, dealer_id, dealer_notes, status_updated_at
        FROM leads
        WHERE dealer_notes IS NOT NULL AND TRIM(dealer_notes) <> ''
    ")->fetchAll();
    $alreadyThere = $pdo->prepare("SELECT 1 FROM lead_activities WHERE lead_id = ? AND body = ? LIMIT 1");
    $carry = $pdo->prepare("
        INSERT IGNORE INTO lead_activities (lead_id, dealer_id, type, outcome, body, source_ref, created_at)
        VALUES (?, ?, 'system', 'notes_carried_over', ?, ?, ?)
    ");
    $carried = 0;
    foreach ($leadsWithNotes as $l) {
        $text = trim((string) $l['dealer_notes']);
        $alreadyThere->execute([(int) $l['id'], $text]);
        if ($alreadyThere->fetchColumn()) {
            continue;
        }
        $carry->execute([(int) $l['id'], (int) $l['dealer_id'], $text, 'notes:' . $l['id'], $l['status_updated_at']]);
        $carried += $carry->rowCount();
    }

    // 3. Default owner: the verified, active exec who uploaded the car. Leads that
    //    were ever assigned (or unassigned) by hand are left alone.
    $candidates = $pdo->query("
        SELECT l.id, l.dealer_id, l.created_at, se.user_id
        FROM leads l
        JOIN cars c              ON c.id = l.car_id
        JOIN sales_executives se ON se.id = c.uploaded_by_exec_id
                                AND se.dealer_id = l.dealer_id
                                AND se.verification_status = 'verified'
        JOIN users u             ON u.id = se.user_id AND u.status = 'active'
        WHERE l.assigned_user_id IS NULL
          AND NOT EXISTS (SELECT 1 FROM lead_activities a WHERE a.lead_id = l.id AND a.type = 'assignment')
    ")->fetchAll();
    $assignLog = $pdo->prepare("
        INSERT IGNORE INTO lead_activities (lead_id, dealer_id, type, outcome, meta, source_ref, created_at)
        VALUES (?, ?, 'assignment', 'auto', ?, ?, ?)
    ");
    $assign = $pdo->prepare("
        UPDATE leads
        SET assigned_user_id = ?, assigned_at = created_at, assigned_by_user_id = NULL, updated_at = updated_at
        WHERE id = ? AND assigned_user_id IS NULL
    ");
    $assigned = 0;
    foreach ($candidates as $c) {
        $pdo->beginTransaction();
        try {
            $assign->execute([(int) $c['user_id'], (int) $c['id']]);
            if ($assign->rowCount()) {
                $assignLog->execute([
                    (int) $c['id'], (int) $c['dealer_id'],
                    json_encode(['to_user_id' => (int) $c['user_id']]),
                    'assign:' . $c['id'], $c['created_at'],
                ]);
                $assigned++;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    // 4. Speed-to-lead and staleness clocks. updated_at = updated_at keeps the
    //    lead's own "last updated" date untouched.
    $fc = $pdo->prepare("
        UPDATE leads l
        SET l.first_contact_at = COALESCE(
                (SELECT MIN(a.created_at) FROM lead_activities a WHERE a.lead_id = l.id AND a.type = 'status_change'),
                l.status_updated_at),
            l.updated_at = l.updated_at
        WHERE l.first_contact_at IS NULL AND l.status <> 'new' AND l.created_at < ?
    ");
    $fc->execute([$liveSince]);
    $firstContact = $fc->rowCount();
    $lastActivity = $pdo->exec("
        UPDATE leads l
        SET l.last_activity_at = GREATEST(
                COALESCE((SELECT MAX(a.created_at) FROM lead_activities a WHERE a.lead_id = l.id), l.created_at),
                l.status_updated_at,
                l.created_at),
            l.updated_at = l.updated_at
        WHERE l.last_activity_at IS NULL
    ");

    return [
        "Timeline: {$history} stage change(s) imported from the audit log.",
        "Old notes box: {$carried} note(s) carried over (the rest were already in the history).",
        "Assigned automatically to the exec who uploaded the car: {$assigned} lead(s).",
        "Clocks set: first contact on {$firstContact} lead(s), last activity on {$lastActivity} lead(s).",
    ];
}

// ============================================================
// Who is acting, and on which leads
// ============================================================

/** @return array{id:int, mode:?string} the person writing, and their workspace mode (or 'exec') */
function sdCrmActor(): array
{
    $mode = function_exists('sdCurrentWorkspace') ? (sdCurrentWorkspace()['mode'] ?? null) : null;
    if ($mode === null && ($_SESSION['user_role'] ?? '') === 'sales_exec') {
        $mode = 'exec';
    }
    return ['id' => (int) ($_SESSION['user_id'] ?? 0), 'mode' => $mode];
}

/**
 * The lead a write is about, or null when it's outside the caller's scope.
 * Dealer pages pass the workspace dealership; exec pages also pass the exec's
 * user id, so an exec can only touch leads assigned to them.
 */
function sdCrmLeadInScope(int $leadId, int $dealerId, ?int $assigneeUserId = null): ?array
{
    $sql = "SELECT id, dealer_id, car_id, status, assigned_user_id, first_contact_at, buyer_name
            FROM leads WHERE id = ? AND dealer_id = ?";
    $params = [$leadId, $dealerId];
    if ($assigneeUserId !== null) {
        $sql .= " AND assigned_user_id = ?";
        $params[] = $assigneeUserId;
    }
    $stmt = Database::getInstance()->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetch() ?: null;
}

/**
 * 0057 audit, D4 (Sfiso, 7 Dec 2026): leads that don't belong to a broker belong to the Platform. On a dealership
 * SalesDesk runs (no principal), a lead nobody owns is the SalesDesk team's, not any one admin's: every admin who
 * can run the dealership works it (its operators and the superadmins, sdResolveDealerAccess()). Leads are never
 * assigned to an admin; an unowned lead there reads "SalesDesk team" instead of "Unassigned".
 * $dealerId 0: the dealership of the current workspace.
 */
function sdCrmPlatformRun(int $dealerId = 0): bool
{
    static $cache = [];
    if ($dealerId <= 0 && function_exists('sdCurrentWorkspace')) {
        $dealerId = (int) (sdCurrentWorkspace()['dealer_id'] ?? 0);
    }
    if ($dealerId <= 0) {
        return false;
    }
    if (!array_key_exists($dealerId, $cache)) {
        $st = Database::getInstance()->prepare("SELECT user_id FROM dealers WHERE id = ?");
        $st->execute([$dealerId]);
        $row = $st->fetch();
        $cache[$dealerId] = $row !== false && $row['user_id'] === null;
    }
    return $cache[$dealerId];
}

/** D4: what an unowned lead is called: "SalesDesk team" on a dealership SalesDesk runs, else "Unassigned". */
function sdCrmNobodyLabel(int $dealerId = 0): string
{
    return sdCrmPlatformRun($dealerId) ? 'SalesDesk team' : 'Unassigned';
}

/** D4: where a released lead goes, for messages ("… are back in Unassigned"). */
function sdCrmBackToNobody(int $dealerId = 0): string
{
    return sdCrmPlatformRun($dealerId) ? 'back with the SalesDesk team' : 'back in Unassigned';
}

/**
 * People a lead can be assigned to: the dealership's verified execs with an
 * active account, and its principal.
 *
 * @return array<int, array{user_id:int, name:string, role:string}> keyed by user id
 */
function sdCrmAssignees(int $dealerId): array
{
    $stmt = Database::getInstance()->prepare("
        SELECT u.id AS user_id, u.email, p.first_name, p.last_name, 'exec' AS role
        FROM sales_executives se
        JOIN users u ON u.id = se.user_id AND u.status = 'active'
        LEFT JOIN profiles p ON p.user_id = u.id
        WHERE se.dealer_id = ? AND se.verification_status = 'verified'
        UNION
        SELECT u.id, u.email, p.first_name, p.last_name, 'principal'
        FROM dealers d
        JOIN users u ON u.id = d.user_id AND u.status = 'active'
        LEFT JOIN profiles p ON p.user_id = u.id
        WHERE d.id = ?
    ");
    $stmt->execute([$dealerId, $dealerId]);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $name = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')) ?: (string) $r['email'];
        $out[(int) $r['user_id']] = ['user_id' => (int) $r['user_id'], 'name' => $name, 'role' => $r['role']];
    }
    uasort($out, fn($a, $b) => [$a['role'] === 'principal', $a['name']] <=> [$b['role'] === 'principal', $b['name']]);
    return $out;
}

/** @return array<int, string> user id → display name */
function sdCrmUserNames(array $userIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $userIds))));
    if (!$ids) {
        return [];
    }
    $stmt = Database::getInstance()->prepare("
        SELECT u.id, u.email, u.role, p.first_name, p.last_name
        FROM users u LEFT JOIN profiles p ON p.user_id = u.id
        WHERE u.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")
    ");
    $stmt->execute($ids);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $name = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? '')) ?: (string) $r['email'];
        $out[(int) $r['id']] = $r['role'] === 'admin' ? $name . ' (SalesDesk)' : $name;
    }
    return $out;
}

// ============================================================
// Timeline
// ============================================================

/** Raw insert plus the lead's clocks. Callers check scope and audit. */
function sdCrmInsertActivity(array $lead, string $type, ?string $body, ?string $outcome = null, ?array $meta = null): int
{
    $pdo   = Database::getInstance();
    $actor = sdCrmActor();
    $pdo->prepare("
        INSERT INTO lead_activities (lead_id, dealer_id, type, outcome, body, meta, actor_user_id, actor_mode, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ")->execute([
        (int) $lead['id'], (int) $lead['dealer_id'], $type, $outcome,
        $body !== null && $body !== '' ? $body : null,
        $meta !== null ? json_encode($meta) : null,
        $actor['id'] ?: null, $actor['mode'],
    ]);
    $id = (int) $pdo->lastInsertId();

    $isContact = in_array($type, ['call', 'whatsapp', 'email', 'test_drive'], true);
    $pdo->prepare("
        UPDATE leads
        SET last_activity_at = NOW(),
            first_contact_at = IF(? AND first_contact_at IS NULL, NOW(), first_contact_at)
        WHERE id = ?
    ")->execute([$isContact ? 1 : 0, (int) $lead['id']]);
    return $id;
}

/**
 * A person logs a note or a contact with the buyer.
 * @return array{0:bool, 1:string, 2:int} ok, message, activity id
 */
function sdCrmLog(array $lead, string $type, string $body, ?string $outcome = null): array
{
    if (!isset(SD_CRM_LOG_TYPES[$type])) {
        return [false, 'Choose what you are logging.', 0];
    }
    $body = trim($body);
    if ($type === 'note' && $body === '') {
        return [false, 'Write the note first.', 0];
    }
    if (mb_strlen($body) > SD_CRM_BODY_MAX) {
        return [false, 'Keep it under ' . number_format(SD_CRM_BODY_MAX) . ' characters.', 0];
    }
    $outcome = $type === 'call' && isset(SD_CRM_CALL_OUTCOMES[$outcome ?? '']) ? $outcome : null;

    $id = sdCrmInsertActivity($lead, $type, $body, $outcome);
    writeAuditLog($type === 'note' ? 'lead.activity_added' : 'lead.contact_logged', 'lead', (int) $lead['id'], null,
        ['activity_id' => $id, 'type' => $type, 'outcome' => $outcome]);

    $wasNew = $type !== 'note' && $lead['first_contact_at'] === null;
    return [true, $type === 'note' ? 'Note added.' : SD_CRM_LOG_TYPES[$type] . ' logged.' . ($wasNew ? ' First contact recorded.' : ''), $id];
}

/**
 * Fill in how a contact went, on an entry the same person logged in the last
 * two hours (the WhatsApp / call / email buttons log first and ask after).
 */
function sdCrmAddOutcome(array $lead, int $activityId, ?string $outcome, string $body): array
{
    $actor = sdCrmActor();
    $body  = trim($body);
    if (mb_strlen($body) > SD_CRM_BODY_MAX) {
        return [false, 'Keep it under ' . number_format(SD_CRM_BODY_MAX) . ' characters.'];
    }
    $pdo  = Database::getInstance();
    $stmt = $pdo->prepare("
        SELECT id, type FROM lead_activities
        WHERE id = ? AND lead_id = ? AND actor_user_id = ? AND type IN ('call', 'whatsapp', 'email')
          AND outcome IS NULL AND body IS NULL
          AND created_at >= NOW() - INTERVAL " . SD_CRM_OUTCOME_WINDOW_MINUTES . " MINUTE
    ");
    $stmt->execute([$activityId, (int) $lead['id'], $actor['id']]);
    $row = $stmt->fetch();
    if (!$row) {
        return [false, 'That entry can no longer be changed. Add a new note instead.'];
    }
    $outcome = $row['type'] === 'call' && isset(SD_CRM_CALL_OUTCOMES[$outcome ?? '']) ? $outcome : null;
    if ($outcome === null && $body === '') {
        return [true, 'Logged.'];
    }
    $pdo->prepare("UPDATE lead_activities SET outcome = ?, body = ? WHERE id = ?")
        ->execute([$outcome, $body !== '' ? $body : null, $activityId]);
    writeAuditLog('lead.contact_logged', 'lead', (int) $lead['id'], null,
        ['activity_id' => $activityId, 'type' => $row['type'], 'outcome' => $outcome, 'completed' => true]);
    return [true, 'Saved.'];
}

/** Called by the existing status update, after the lead row has changed. */
function sdCrmRecordStatusChange(array $lead, string $from, string $to, ?string $note = null, ?string $lostReason = null): void
{
    $meta = ['from' => $from, 'to' => $to] + ($lostReason ? ['lost_reason' => $lostReason] : []);
    sdCrmInsertActivity($lead, 'status_change', $note, null, $meta);
    if ($from === 'new' && $to !== 'lost') {
        Database::getInstance()->prepare("UPDATE leads SET first_contact_at = COALESCE(first_contact_at, NOW()) WHERE id = ?")
            ->execute([(int) $lead['id']]);
    }
}

/**
 * Newest first, with names resolved for the actor and any assignment target.
 * @return array<int, array>
 */
function sdCrmTimeline(int $leadId): array
{
    $stmt = Database::getInstance()->prepare("
        SELECT id, dealer_id, type, outcome, body, meta, actor_user_id, actor_mode, created_at
        FROM lead_activities WHERE lead_id = ? ORDER BY created_at DESC, id DESC
    ");
    $stmt->execute([$leadId]);
    $rows = $stmt->fetchAll();
    $ids  = [];
    foreach ($rows as &$r) {
        $r['meta'] = $r['meta'] ? (json_decode($r['meta'], true) ?: []) : [];
        $ids[] = $r['actor_user_id'];
        $ids[] = $r['meta']['to_user_id'] ?? null;
        $ids[] = $r['meta']['from_user_id'] ?? null;
    }
    unset($r);
    $names = sdCrmUserNames($ids);
    foreach ($rows as &$r) {
        $r['actor_name'] = $r['actor_user_id'] ? ($names[(int) $r['actor_user_id']] ?? 'Former user') : 'SalesDesk';
        $r['to_name']    = isset($r['meta']['to_user_id']) ? ($names[(int) $r['meta']['to_user_id']] ?? 'a former user') : null;
        $r['from_name']  = isset($r['meta']['from_user_id']) ? ($names[(int) $r['meta']['from_user_id']] ?? 'a former user') : null;
    }
    unset($r);
    return $rows;
}

/**
 * A lead's stage changes for the broker view: dates and stages only. Never selects the note, the outcome
 * or who made the change. The lost reason is kept only when it is one of SD_LEAD_LOST_REASONS.
 * Oldest first.
 */
function sdCrmStageHistory(int $leadId): array
{
    $stmt = Database::getInstance()->prepare("
        SELECT meta, created_at FROM lead_activities
        WHERE lead_id = ? AND type = 'status_change' ORDER BY created_at, id
    ");
    $stmt->execute([$leadId]);
    $out = [];
    foreach ($stmt->fetchAll() as $r) {
        $m = $r['meta'] ? (json_decode($r['meta'], true) ?: []) : [];
        $to = $m['to'] ?? null;
        if (!in_array($to, SD_LEAD_STATUSES, true)) {
            continue;
        }
        $reason = $m['lost_reason'] ?? null;
        $out[] = [
            'at'          => $r['created_at'],
            'from'        => in_array($m['from'] ?? null, SD_LEAD_STATUSES, true) ? $m['from'] : null,
            'to'          => $to,
            'lost_reason' => $to === 'lost' && isset(SD_LEAD_LOST_REASONS[$reason]) ? SD_LEAD_LOST_REASONS[$reason] : null,
        ];
    }
    return $out;
}

/** One line describing a timeline entry (the body is shown separately). */
function sdCrmActivityTitle(array $a): string
{
    $stage = static fn(?string $s): string => $s ? ucfirst(str_replace('_', ' ', $s)) : '?';
    return match ($a['type']) {
        'note'          => 'Note',
        'call'          => 'Call' . ($a['outcome'] ? ' · ' . (SD_CRM_CALL_OUTCOMES[$a['outcome']] ?? $a['outcome']) : ''),
        'whatsapp'      => 'WhatsApp',
        'email'         => 'Email',
        'test_drive'    => 'Test drive done',
        'status_change' => $stage($a['meta']['from'] ?? null) . ' → ' . $stage($a['meta']['to'] ?? null)
                           . (!empty($a['meta']['lost_reason']) ? ' · ' . $a['meta']['lost_reason'] : ''),
        'assignment'    => match ($a['outcome']) {
            'unassigned' => sdCrmNobodyLabel((int) ($a['dealer_id'] ?? 0)) . ($a['from_name'] ? ' (was ' . $a['from_name'] . ')' : ''),
            'auto'       => 'Assigned to ' . ($a['to_name'] ?? '?') . ' automatically',
            default      => 'Assigned to ' . ($a['to_name'] ?? '?'),
        },
        'task'          => match ($a['outcome']) {
            'done'        => 'Follow-up done',
            'cancelled'   => 'Follow-up cancelled',
            'rescheduled' => 'Follow-up moved to ' . date('D j M, H:i', strtotime((string) ($a['meta']['due_at'] ?? 'now'))),
            default       => 'Follow-up added for ' . date('D j M, H:i', strtotime((string) ($a['meta']['due_at'] ?? 'now'))),
        },
        'system'        => match ($a['outcome']) {
            'notes_carried_over' => 'Note carried over from the old notes box',
            'deal_confirmed'     => 'Sale confirmed by the principal',
            'deal_disputed'      => 'Sale disputed by the principal',
            'buyer_erased'       => 'Buyer personal data erased',
            'close_requested_sold'    => 'Asked the dealership to close this as sold',   // 0057 (D2)
            'close_requested_lost'    => 'Asked the dealership to mark this lost',
            'close_request_withdrawn' => 'Withdrew the request to close',
            'car_sold_notice'         => 'The car sold (taken off SalesDesk): this lead needs an outcome',
            'broker_query'            => 'The broker asked: ' . (SD_LEAD_QUESTIONS_TEXT[$a['meta']['question'] ?? ''] ?? 'a question'),
            'broker_answer'           => 'Answered the broker: ' . (SD_LEAD_ANSWERS_TEXT[$a['meta']['answer'] ?? ''] ?? 'an answer'),
            default              => 'Update',
        },
        default         => ucfirst($a['type']),
    };
}

// ============================================================
// Assignment
// ============================================================

/** Assign (or, with null, unassign) a lead. Open follow-ups move with it. */
function sdCrmAssign(array $lead, ?int $toUserId): array
{
    $from = $lead['assigned_user_id'] !== null ? (int) $lead['assigned_user_id'] : null;
    if ($toUserId === $from) {
        return [true, 'No change.'];
    }
    $assignees = sdCrmAssignees((int) $lead['dealer_id']);
    if ($toUserId !== null && !isset($assignees[$toUserId])) {
        return [false, 'You can assign leads to this dealership’s verified sales execs or its principal.'];
    }
    $actor = sdCrmActor();
    $pdo   = Database::getInstance();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("
            UPDATE leads SET assigned_user_id = ?, assigned_at = IF(? IS NULL, NULL, NOW()), assigned_by_user_id = ?
            WHERE id = ?
        ")->execute([$toUserId, $toUserId, $actor['id'] ?: null, (int) $lead['id']]);
        $moved = 0;
        if ($from !== null) {
            $mv = $pdo->prepare("
                UPDATE lead_tasks SET assignee_user_id = ?
                WHERE lead_id = ? AND assignee_user_id = ? AND done_at IS NULL AND cancelled_at IS NULL
            ");
            $mv->execute([$toUserId, (int) $lead['id'], $from]);
            $moved = $mv->rowCount();
        }
        sdCrmInsertActivity($lead, 'assignment', null, $toUserId === null ? 'unassigned' : 'manual',
            ['from_user_id' => $from, 'to_user_id' => $toUserId]);
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    writeAuditLog($toUserId === null ? 'lead.unassigned' : 'lead.assigned', 'lead', (int) $lead['id'],
        ['assigned_user_id' => $from], ['assigned_user_id' => $toUserId, 'tasks_moved' => $moved]);

    if ($toUserId !== null && $toUserId !== $actor['id']) {
        sdCrmNotifyAssigned((int) $lead['id'], $toUserId, $assignees[$toUserId]['role']);
    }
    return [true, $toUserId === null ? 'Lead moved to Unassigned.' : 'Assigned to ' . $assignees[$toUserId]['name'] . '.'];
}

/**
 * A buyer's enquiry was just saved (inside the submission transaction): start
 * its staleness clock and give it to the verified, active exec who uploaded
 * the car. Logged as SalesDesk, never as whoever happens to be signed in.
 *
 * @return int|null the assignee's user id
 */
function sdCrmOnNewLead(int $leadId): ?int
{
    if (!sdCrmReady()) {
        return null;
    }
    $pdo  = Database::getInstance();
    // 0057 audit (E3): a lead on a paid listing goes to the sales exec who paid for it, if they still work there.
    $pushed = sdSchemaHas('leads', 'push_id') && sdSchemaHasTables('car_pushes');
    $stmt = $pdo->prepare("
        SELECT l.dealer_id, u.id AS user_id" . ($pushed ? ', pu.id AS pusher_id' : ', NULL AS pusher_id') . "
        FROM leads l
        LEFT JOIN cars c              ON c.id = l.car_id
        LEFT JOIN sales_executives se ON se.id = c.uploaded_by_exec_id
                                     AND se.dealer_id = l.dealer_id
                                     AND se.verification_status = 'verified'
        LEFT JOIN users u             ON u.id = se.user_id AND u.status = 'active'
        " . ($pushed ? "
        LEFT JOIN car_pushes cp        ON cp.id = l.push_id
        LEFT JOIN sales_executives pse ON pse.user_id = cp.pushed_by
                                      AND pse.dealer_id = l.dealer_id
                                      AND pse.verification_status = 'verified'
        LEFT JOIN users pu             ON pu.id = pse.user_id AND pu.status = 'active' AND pu.role = 'sales_exec'" : '') . "
        WHERE l.id = ?
    ");
    $stmt->execute([$leadId]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    $assignee = $row['pusher_id'] !== null ? (int) $row['pusher_id'] : ($row['user_id'] !== null ? (int) $row['user_id'] : null);

    $pdo->prepare("
        UPDATE leads
        SET last_activity_at = created_at,
            assigned_user_id = ?, assigned_at = IF(? IS NULL, NULL, NOW()), assigned_by_user_id = NULL
        WHERE id = ?
    ")->execute([$assignee, $assignee, $leadId]);
    if ($assignee !== null) {
        $pdo->prepare("
            INSERT INTO lead_activities (lead_id, dealer_id, type, outcome, meta, created_at)
            VALUES (?, ?, 'assignment', 'auto', ?, NOW())
        ")->execute([$leadId, (int) $row['dealer_id'], json_encode(['to_user_id' => $assignee])]);
    }
    return $assignee;
}

/**
 * An exec was suspended or declined: their open leads at that dealership go
 * back to Unassigned and the principal is told. Returns how many.
 */
function sdCrmReleaseExecLeads(int $execUserId): int
{
    if (!sdCrmReady()) {
        return 0;
    }
    $pdo  = Database::getInstance();
    $stmt = $pdo->prepare("
        SELECT l.id, l.dealer_id, l.car_id, l.status, l.assigned_user_id, l.first_contact_at, l.buyer_name, d.user_id AS principal_id
        FROM sales_executives se
        JOIN leads l   ON l.dealer_id = se.dealer_id AND l.assigned_user_id = se.user_id
        JOIN dealers d ON d.id = se.dealer_id
        WHERE se.user_id = ? AND l.status IN ('new', 'contacted', 'test_drive', 'negotiation')
    ");
    $stmt->execute([$execUserId]);
    $leads = $stmt->fetchAll();
    foreach ($leads as $lead) {
        sdCrmAssign($lead, null);
    }
    if ($leads) {
        // 0057 audit (D3): everyone who runs the dealership hears, managing admins included (through the workspace).
        $dealerId = (int) $leads[0]['dealer_id'];
        $name = sdCrmUserNames([$execUserId])[$execUserId] ?? 'A sales exec';
        $n    = count($leads);
        $platform = sdCrmPlatformRun($dealerId);   // D4: on a dealership SalesDesk runs they're the SalesDesk team's
        foreach (sdCrmDealerContacts($dealerId, null, '/app/dealer/leads?view=unassigned') as $r) {
            sdNotify($r['user_id'], 'lead_unassigned',
                $platform ? "{$n} lead" . ($n === 1 ? ' is' : 's are') . ' back with the SalesDesk team' : "{$n} lead" . ($n === 1 ? '' : 's') . ' need a new owner',
                "{$name} is no longer working leads at the dealership, so their open leads are " . sdCrmBackToNobody($dealerId) . '.',
                ['dealer_id' => $dealerId, 'link' => $r['path']]);
        }
    }
    return count($leads);
}

function sdCrmNotifyAssigned(int $leadId, int $userId, string $role): void
{
    $pdo  = Database::getInstance();
    $stmt = $pdo->prepare("
        SELECT l.buyer_name, c.year, c.make, c.model, u.email, p.first_name
        FROM leads l JOIN cars c ON c.id = l.car_id
        JOIN users u ON u.id = ? LEFT JOIN profiles p ON p.user_id = u.id
        WHERE l.id = ?
    ");
    $stmt->execute([$userId, $leadId]);
    $r = $stmt->fetch();
    if (!$r) {
        return;
    }
    $car   = trim("{$r['year']} {$r['make']} {$r['model']}");
    $buyer = strtok(trim((string) $r['buyer_name']), ' ') ?: 'A buyer';
    $path  = ($role === 'exec' ? '/app/exec/leads' : '/app/dealer/leads') . '?id=' . $leadId;
    sdNotify($userId, 'lead_assigned', 'New lead for you — ' . $car,
        "{$buyer} enquired about the {$car}. It's yours to follow up.", ['lead_id' => $leadId, 'link' => $path]);
    sendLeadAssignedEmail((string) $r['email'], (string) ($r['first_name'] ?? ''), $car, $buyer, SITE_URL . $path);
}

// ============================================================
// Follow-up tasks
// ============================================================

/** Parse a datetime-local value ("2026-12-02T09:30") into a DB datetime. */
function sdCrmParseDue(string $value): ?string
{
    $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', trim($value))
       ?: DateTimeImmutable::createFromFormat('Y-m-d H:i', trim($value));
    if (!$dt || $dt < new DateTimeImmutable('-1 day') || $dt > new DateTimeImmutable('+2 years')) {
        return null;
    }
    return $dt->format('Y-m-d H:i:00');
}

function sdCrmCreateTask(array $lead, string $title, string $type, string $due, ?int $assigneeId): array
{
    $title = trim(preg_replace('/\s+/', ' ', $title));
    if ($title === '' || mb_strlen($title) > 150) {
        return [false, 'Give the follow-up a short title (up to 150 characters).'];
    }
    if (!isset(SD_CRM_TASK_TYPES[$type])) {
        $type = 'other';
    }
    $dueAt = sdCrmParseDue($due);
    if ($dueAt === null) {
        return [false, 'Pick a due date and time (from today up to two years ahead).'];
    }
    $actor     = sdCrmActor();
    $assignees = sdCrmAssignees((int) $lead['dealer_id']);
    $assigneeId ??= $lead['assigned_user_id'] !== null ? (int) $lead['assigned_user_id'] : $actor['id'];
    if (!isset($assignees[$assigneeId]) && $assigneeId !== $actor['id']) {
        return [false, 'That person can’t be given follow-ups at this dealership.'];
    }

    $pdo = Database::getInstance();
    $pdo->prepare("
        INSERT INTO lead_tasks (lead_id, dealer_id, title, type, due_at, assignee_user_id, created_by_user_id)
        VALUES (?, ?, ?, ?, ?, ?, ?)
    ")->execute([(int) $lead['id'], (int) $lead['dealer_id'], $title, $type, $dueAt, $assigneeId, $actor['id'] ?: null]);
    $taskId = (int) $pdo->lastInsertId();
    sdCrmInsertActivity($lead, 'task', $title, 'created', ['task_id' => $taskId, 'due_at' => $dueAt]);
    writeAuditLog('lead.task_created', 'lead', (int) $lead['id'], null,
        ['task_id' => $taskId, 'type' => $type, 'due_at' => $dueAt, 'assignee_user_id' => $assigneeId]);

    if ($assigneeId !== $actor['id']) {
        $path = (($assignees[$assigneeId]['role'] ?? '') === 'exec' ? '/app/exec/leads' : '/app/dealer/leads') . '?id=' . (int) $lead['id'];
        sdNotify($assigneeId, 'lead_task', 'New follow-up: ' . $title, 'Due ' . date('D j M, H:i', strtotime($dueAt)) . '.',
            ['lead_id' => (int) $lead['id'], 'task_id' => $taskId, 'link' => $path]);
    }
    return [true, 'Follow-up added for ' . date('D j M, H:i', strtotime($dueAt)) . '.'];
}

/** @param string $action done | cancel | reschedule */
function sdCrmUpdateTask(array $lead, int $taskId, string $action, string $due = ''): array
{
    $pdo  = Database::getInstance();
    $stmt = $pdo->prepare("SELECT id, title FROM lead_tasks WHERE id = ? AND lead_id = ? AND done_at IS NULL AND cancelled_at IS NULL");
    $stmt->execute([$taskId, (int) $lead['id']]);
    $task = $stmt->fetch();
    if (!$task) {
        return [false, 'That follow-up is already done or cancelled.'];
    }
    $actor = sdCrmActor();
    switch ($action) {
        case 'done':
            $pdo->prepare("UPDATE lead_tasks SET done_at = NOW(), done_by_user_id = ? WHERE id = ?")->execute([$actor['id'] ?: null, $taskId]);
            sdCrmInsertActivity($lead, 'task', $task['title'], 'done', ['task_id' => $taskId]);
            writeAuditLog('lead.task_completed', 'lead', (int) $lead['id'], null, ['task_id' => $taskId]);
            return [true, 'Follow-up done.'];
        case 'cancel':
            $pdo->prepare("UPDATE lead_tasks SET cancelled_at = NOW() WHERE id = ?")->execute([$taskId]);
            sdCrmInsertActivity($lead, 'task', $task['title'], 'cancelled', ['task_id' => $taskId]);
            writeAuditLog('lead.task_cancelled', 'lead', (int) $lead['id'], null, ['task_id' => $taskId]);
            return [true, 'Follow-up cancelled.'];
        case 'reschedule':
            $dueAt = sdCrmParseDue($due);
            if ($dueAt === null) {
                return [false, 'Pick a new date and time (from today up to two years ahead).'];
            }
            $pdo->prepare("UPDATE lead_tasks SET due_at = ?, reminded_at = NULL WHERE id = ?")->execute([$dueAt, $taskId]);
            sdCrmInsertActivity($lead, 'task', $task['title'], 'rescheduled', ['task_id' => $taskId, 'due_at' => $dueAt]);
            writeAuditLog('lead.task_rescheduled', 'lead', (int) $lead['id'], null, ['task_id' => $taskId, 'due_at' => $dueAt]);
            return [true, 'Follow-up moved to ' . date('D j M, H:i', strtotime($dueAt)) . '.'];
    }
    return [false, 'Unknown action.'];
}

/** Closing or losing a lead: cancel what's still open. Returns how many. */
function sdCrmCancelOpenTasks(array $lead): int
{
    $pdo  = Database::getInstance();
    $stmt = $pdo->prepare("SELECT id, title FROM lead_tasks WHERE lead_id = ? AND done_at IS NULL AND cancelled_at IS NULL");
    $stmt->execute([(int) $lead['id']]);
    $open = $stmt->fetchAll();
    foreach ($open as $t) {
        $pdo->prepare("UPDATE lead_tasks SET cancelled_at = NOW() WHERE id = ?")->execute([(int) $t['id']]);
        sdCrmInsertActivity($lead, 'task', $t['title'], 'cancelled', ['task_id' => (int) $t['id']]);
        writeAuditLog('lead.task_cancelled', 'lead', (int) $lead['id'], null, ['task_id' => (int) $t['id'], 'reason' => 'lead_ended']);
    }
    return count($open);
}

/** Open follow-ups first (soonest due), then the finished ones. */
function sdCrmTasks(int $leadId): array
{
    $stmt = Database::getInstance()->prepare("
        SELECT id, title, type, due_at, assignee_user_id, done_at, cancelled_at
        FROM lead_tasks WHERE lead_id = ?
        ORDER BY (done_at IS NULL AND cancelled_at IS NULL) DESC, due_at
    ");
    $stmt->execute([$leadId]);
    $rows  = $stmt->fetchAll();
    $names = sdCrmUserNames(array_column($rows, 'assignee_user_id'));
    $now   = time();
    foreach ($rows as &$t) {
        $t['open']          = $t['done_at'] === null && $t['cancelled_at'] === null;
        $t['overdue']       = $t['open'] && strtotime($t['due_at']) < $now;
        $t['assignee_name'] = $t['assignee_user_id'] ? ($names[(int) $t['assignee_user_id']] ?? 'Former user') : 'Nobody';
    }
    unset($t);
    return $rows;
}

/** The CRM actions a leads page forwards from its POST handler. */
const SD_CRM_ACTIONS = ['crm_log', 'crm_outcome', 'crm_assign', 'crm_task_add', 'crm_task'];

/**
 * Run one CRM form action on a lead already checked to be in the caller's scope.
 * @return array{0:bool, 1:string, 2:int} ok, message, activity id (crm_log only)
 */
function sdCrmHandlePost(array $lead, string $action, bool $canAssign): array
{
    $p = $_POST;
    switch ($action) {
        case 'crm_log':
            return sdCrmLog($lead, (string) ($p['type'] ?? ''), (string) ($p['body'] ?? ''), $p['outcome'] ?? null);
        case 'crm_outcome':
            return [...sdCrmAddOutcome($lead, (int) ($p['activity_id'] ?? 0), $p['outcome'] ?? null, (string) ($p['body'] ?? '')), 0];
        case 'crm_assign':
            if (!$canAssign) {
                return [false, 'Only the principal (or SalesDesk running the dealership) assigns leads.', 0];
            }
            $to = (int) ($p['assignee'] ?? 0);
            return [...sdCrmAssign($lead, $to > 0 ? $to : null), 0];
        case 'crm_task_add':
            $assignee = $canAssign && (int) ($p['assignee'] ?? 0) > 0 ? (int) $p['assignee'] : null;
            return [...sdCrmCreateTask($lead, (string) ($p['title'] ?? ''), (string) ($p['type'] ?? ''), (string) ($p['due'] ?? ''), $assignee), 0];
        case 'crm_task':
            return [...sdCrmUpdateTask($lead, (int) ($p['task_id'] ?? 0), (string) ($p['task_action'] ?? ''), (string) ($p['due'] ?? '')), 0];
    }
    return [false, 'Unknown action.', 0];
}

// ============================================================
// Untouched / stale / overdue
// ============================================================

function sdCrmConfigInt(string $key, int $default): int
{
    return function_exists('getPlatformConfigInt') ? getPlatformConfigInt($key, $default) : $default;
}

/** @return array<int, array{0:int, 1:int}> ISO weekday (1 = Mon) → [start minute, end minute] */
function sdCrmBusinessHours(): array
{
    static $hours = null;
    if ($hours !== null) {
        return $hours;
    }
    $raw = 'mon-fri 08:00-17:00; sat 08:00-13:00';
    try {
        $v = Database::getInstance()->query("SELECT config_value FROM platform_config WHERE config_key = 'crm_business_hours'")->fetchColumn();
        if (is_string($v) && trim($v) !== '') {
            $raw = $v;
        }
    } catch (Throwable) {
    }
    $days  = ['mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6, 'sun' => 7];
    $hours = [];
    foreach (explode(';', strtolower($raw)) as $part) {
        if (!preg_match('/^\s*([a-z]{3})(?:-([a-z]{3}))?\s+(\d{1,2}):(\d{2})-(\d{1,2}):(\d{2})\s*$/', $part, $m)
            || !isset($days[$m[1]]) || ($m[2] !== '' && !isset($days[$m[2]]))) {
            continue;
        }
        $from = $days[$m[1]];
        $to   = $m[2] !== '' ? $days[$m[2]] : $from;
        for ($d = $from; $d <= $to; $d++) {
            $hours[$d] = [(int) $m[3] * 60 + (int) $m[4], (int) $m[5] * 60 + (int) $m[6]];
        }
    }
    return $hours;
}

/** South African public holidays (Public Holidays Act, incl. Sunday → Monday), plus crm_extra_holidays. */
function sdCrmHolidays(int $year): array
{
    static $cache = [];
    if (isset($cache[$year])) {
        return $cache[$year];
    }
    $fixed = ['01-01', '03-21', '04-27', '05-01', '06-16', '08-09', '09-24', '12-16', '12-25', '12-26'];
    $out   = [];
    foreach ($fixed as $md) {
        $d = new DateTimeImmutable("{$year}-{$md}");
        $out[$d->format('Y-m-d')] = true;
        if ($d->format('N') === '7') {
            $out[$d->modify('+1 day')->format('Y-m-d')] = true;
        }
    }
    // Easter Sunday (anonymous Gregorian algorithm): Good Friday and Family Day.
    $a = $year % 19; $b = intdiv($year, 100); $c = $year % 100;
    $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
    $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
    $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $easter = new DateTimeImmutable(sprintf('%d-%02d-%02d', $year, intdiv($h + $l - 7 * $m + 114, 31), (($h + $l - 7 * $m + 114) % 31) + 1));
    $out[$easter->modify('-2 days')->format('Y-m-d')] = true;
    $out[$easter->modify('+1 day')->format('Y-m-d')]  = true;

    try {
        $extra = (string) Database::getInstance()->query("SELECT config_value FROM platform_config WHERE config_key = 'crm_extra_holidays'")->fetchColumn();
        foreach (preg_split('/[\s,]+/', $extra, -1, PREG_SPLIT_NO_EMPTY) as $d) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
                $out[$d] = true;
            }
        }
    } catch (Throwable) {
    }
    return $cache[$year] = $out;
}

/** Business minutes between two DB datetimes (server time), counted in South African time. */
function sdCrmBusinessMinutes(string $from, string $to): int
{
    $tz    = new DateTimeZone(SD_CRM_TZ);
    $start = (new DateTimeImmutable($from))->setTimezone($tz);
    $end   = (new DateTimeImmutable($to))->setTimezone($tz);
    $hours = sdCrmBusinessHours();
    $total = 0;
    for ($day = $start->setTime(0, 0), $n = 0; $day <= $end && $n < 120; $day = $day->modify('+1 day'), $n++) {
        $dow = (int) $day->format('N');
        if (!isset($hours[$dow]) || isset(sdCrmHolidays((int) $day->format('Y'))[$day->format('Y-m-d')])) {
            continue;
        }
        $open  = $day->setTime(intdiv($hours[$dow][0], 60), $hours[$dow][0] % 60);
        $close = $day->setTime(intdiv($hours[$dow][1], 60), $hours[$dow][1] % 60);
        $a = max($open->getTimestamp(), $start->getTimestamp());
        $b = min($close->getTimestamp(), $end->getTimestamp());
        if ($b > $a) {
            $total += intdiv($b - $a, 60);
        }
    }
    return $total;
}

/** Default due time for a new follow-up: 09:00 (or opening time) on the next business day, as datetime-local. */
function sdCrmNextBusinessMorning(): string
{
    $hours = sdCrmBusinessHours();
    $day   = new DateTimeImmutable('tomorrow');
    for ($i = 0; $i < 14; $i++, $day = $day->modify('+1 day')) {
        $dow = (int) $day->format('N');
        if (isset($hours[$dow]) && !isset(sdCrmHolidays((int) $day->format('Y'))[$day->format('Y-m-d')])) {
            $min = max(9 * 60, $hours[$dow][0]);
            return $day->setTime(intdiv($min, 60), $min % 60)->format('Y-m-d\TH:i');
        }
    }
    return (new DateTimeImmutable('tomorrow 09:00'))->format('Y-m-d\TH:i');
}

/** True for a new lead nobody has contacted within the business-hours threshold. */
function sdCrmIsUntouched(array $lead, ?int $hours = null): bool
{
    if (($lead['status'] ?? '') !== 'new' || !empty($lead['first_contact_at'])) {
        return false;
    }
    $hours ??= sdCrmConfigInt('crm_untouched_business_hours', 2);
    return sdCrmBusinessMinutes((string) $lead['created_at'], date('Y-m-d H:i:s')) >= $hours * 60;
}

function sdCrmStaleDays(): int
{
    return max(1, sdCrmConfigInt('crm_stale_days', 5));
}

function sdCrmIsStale(array $lead): bool
{
    return in_array($lead['status'] ?? '', SD_LEAD_OPEN_STATUSES, true)
        && !empty($lead['last_activity_at'])
        && strtotime((string) $lead['last_activity_at']) < time() - sdCrmStaleDays() * 86400;
}

/**
 * SQL for the CRM columns and filters of a leads list (alias l).
 * @return array{select:string, overdue:string, stale:string, untouched_pre:string}
 */
function sdCrmListSql(): array
{
    $open = "t.lead_id = l.id AND t.done_at IS NULL AND t.cancelled_at IS NULL";
    return [
        'select'        => "l.assigned_user_id, l.first_contact_at, l.last_activity_at,
                            (SELECT MIN(t.due_at) FROM lead_tasks t WHERE {$open}) AS next_task_at,
                            EXISTS (SELECT 1 FROM lead_tasks t WHERE {$open} AND t.due_at < NOW()) AS has_overdue",
        'overdue'       => "EXISTS (SELECT 1 FROM lead_tasks t WHERE {$open} AND t.due_at < NOW())",
        'stale'         => "l.status IN ('new','contacted','test_drive','negotiation') AND l.last_activity_at < NOW() - INTERVAL " . sdCrmStaleDays() . " DAY",
        'untouched_pre' => "l.status = 'new' AND l.first_contact_at IS NULL",
    ];
}

/**
 * "My day" on the dashboards (spec 3.2): overdue follow-ups, follow-ups due later today,
 * untouched leads and stale leads. $assigneeId null = the whole dealership (principal or an
 * admin in the workspace); otherwise one person's work (a sales exec: only leads assigned to them).
 * Uses the same rules as the leads page tabs, so the counts match.
 *
 * @return array{overdue: array, today: array, untouched: array, stale: array} each ['count' => int, 'items' => list]
 *         Item: lead_id, buyer, car, detail, assignee (name, or null when unassigned).
 */
function sdCrmMyDay(int $dealerId, ?int $assigneeId, int $limit = 5): array
{
    $pdo = Database::getInstance();
    $sql = sdCrmListSql();
    $car = static fn(array $r): string => trim("{$r['year']} {$r['make']} {$r['model']}");
    $buyer = static fn(array $r): string => $r['buyer_name'] !== null && trim((string) $r['buyer_name']) !== ''
        ? (string) $r['buyer_name'] : 'Buyer details removed';
    $mine   = $assigneeId !== null ? ' AND l.assigned_user_id = ?' : '';
    $params = static fn(array $p): array => $assigneeId !== null ? array_merge($p, [$assigneeId]) : $p;

    // Follow-ups. An exec sees the open follow-ups on their own leads; the dealership sees all of them.
    $endOfToday = (new DateTimeImmutable('tomorrow', new DateTimeZone(SD_CRM_TZ)))
        ->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
    $tasks = $pdo->prepare("
        SELECT t.lead_id, t.title, t.due_at, t.assignee_user_id, t.due_at < NOW() AS is_overdue,
               l.buyer_name, c.year, c.make, c.model
        FROM lead_tasks t
        JOIN leads l ON l.id = t.lead_id
        JOIN cars c  ON c.id = l.car_id
        WHERE t.dealer_id = ? AND l.dealer_id = ? AND t.done_at IS NULL AND t.cancelled_at IS NULL
          AND t.due_at < ?{$mine}
        ORDER BY t.due_at, t.id
    ");
    $tasks->execute($params([$dealerId, $dealerId, $endOfToday]));
    $taskRows = $tasks->fetchAll();

    // Untouched: the business-hours check runs in PHP, as on the leads page.
    $ut = $pdo->prepare("
        SELECT l.id, l.status, l.first_contact_at, l.created_at, l.assigned_user_id, l.buyer_name, c.year, c.make, c.model
        FROM leads l JOIN cars c ON c.id = l.car_id
        WHERE l.dealer_id = ? AND {$sql['untouched_pre']}{$mine}
        ORDER BY l.created_at, l.id
    ");
    $ut->execute($params([$dealerId]));
    $hours     = sdCrmConfigInt('crm_untouched_business_hours', 2);
    $untouched = array_values(array_filter($ut->fetchAll(), static fn(array $r): bool => sdCrmIsUntouched($r, $hours)));

    $st = $pdo->prepare("
        SELECT l.id, l.last_activity_at, l.assigned_user_id, l.buyer_name, c.year, c.make, c.model
        FROM leads l JOIN cars c ON c.id = l.car_id
        WHERE l.dealer_id = ? AND {$sql['stale']}{$mine}
        ORDER BY l.last_activity_at, l.id
    ");
    $st->execute($params([$dealerId]));
    $stale = $st->fetchAll();

    $names = sdCrmUserNames(array_merge(
        array_column($taskRows, 'assignee_user_id'),
        array_column($untouched, 'assigned_user_id'),
        array_column($stale, 'assigned_user_id')
    ));
    $who  = static fn($id): ?string => $id !== null ? ($names[(int) $id] ?? 'Former user') : null;
    $days = static fn(string $at): int => max(1, intdiv(time() - strtotime($at), 86400));

    $overdue = array_values(array_filter($taskRows, static fn(array $r): bool => (bool) $r['is_overdue']));
    $today   = array_values(array_filter($taskRows, static fn(array $r): bool => !$r['is_overdue']));
    $section = static fn(array $rows, callable $map): array
        => ['count' => count($rows), 'items' => array_map($map, array_slice($rows, 0, $limit))];

    return [
        'overdue' => $section($overdue, static fn(array $r): array => [
            'lead_id' => (int) $r['lead_id'], 'buyer' => $buyer($r), 'car' => $car($r), 'assignee' => $who($r['assignee_user_id']),
            'detail' => $r['title'] . ' · due ' . date('D j M, H:i', strtotime($r['due_at'])),
        ]),
        'today' => $section($today, static fn(array $r): array => [
            'lead_id' => (int) $r['lead_id'], 'buyer' => $buyer($r), 'car' => $car($r), 'assignee' => $who($r['assignee_user_id']),
            'detail' => $r['title'] . ' · ' . date('H:i', strtotime($r['due_at'])),
        ]),
        'untouched' => $section($untouched, static fn(array $r): array => [
            'lead_id' => (int) $r['id'], 'buyer' => $buyer($r), 'car' => $car($r), 'assignee' => $who($r['assigned_user_id']),
            'detail' => 'Enquired ' . sdLeadAge((string) $r['created_at']) . ', not contacted yet',
        ]),
        'stale' => $section($stale, static fn(array $r): array => [
            'lead_id' => (int) $r['id'], 'buyer' => $buyer($r), 'car' => $car($r), 'assignee' => $who($r['assigned_user_id']),
            'detail' => 'Nothing logged in ' . $days((string) $r['last_activity_at']) . ' days',
        ]),
    ];
}

// ============================================================
// Display helpers shared by the dealer and exec leads pages
// ============================================================

function sdLeadStatusPill(string $status): string
{
    $labels = ['new' => 'New', 'contacted' => 'Contacted', 'test_drive' => 'Test Drive',
               'negotiation' => 'Negotiation', 'closed' => 'Closed', 'lost' => 'Lost'];
    $mod = isset($labels[$status]) ? ' d-status-pill--' . str_replace('_', '-', $status) : '';
    return '<span class="d-status-pill' . $mod . '">' . htmlspecialchars($labels[$status] ?? $status) . '</span>';
}

function sdLeadIntentBadge(string $intent): string
{
    return match ($intent) {
        'within_30d' => '<span class="badge crm-intent--hot"><i class="fa-solid fa-fire" aria-hidden="true"></i> Hot</span>',
        'one_to_3mo' => '<span class="badge crm-intent--warm">Warm</span>',
        default      => '<span class="badge badge-suspended">Browsing</span>',
    };
}

function sdLeadAge(string $datetime): string
{
    $mins = max(0, (int) ((time() - strtotime($datetime)) / 60));
    return match (true) {
        $mins < 60    => $mins . 'm ago',
        $mins < 1440  => intdiv($mins, 60) . 'h ago',
        default       => intdiv($mins, 1440) . 'd ago',
    };
}

/** Untouched / stale / overdue / next follow-up chips for a list row (CRM columns selected). */
function sdCrmRowFlags(array $lead, int $untouchedHours): string
{
    $out = '';
    if (sdCrmIsUntouched($lead, $untouchedHours)) {
        $out .= '<span class="crm-flag crm-flag--untouched"><i class="fa-solid fa-bell" aria-hidden="true"></i> Untouched</span>';
    }
    if (!empty($lead['has_overdue'])) {
        $out .= '<span class="crm-flag crm-flag--overdue"><i class="fa-solid fa-clock" aria-hidden="true"></i> Overdue follow-up</span>';
    } elseif (!empty($lead['next_task_at'])) {
        $out .= '<span class="crm-flag crm-flag--task"><i class="fa-regular fa-clock" aria-hidden="true"></i> '
              . htmlspecialchars(date('D j M, H:i', strtotime($lead['next_task_at']))) . '</span>';
    }
    if (sdCrmIsStale($lead)) {
        $out .= '<span class="crm-flag crm-flag--stale"><i class="fa-solid fa-hourglass-half" aria-hidden="true"></i> Gone quiet</span>';
    }
    return $out !== '' ? '<span class="crm-flags">' . $out . '</span>' : '';
}

/** WhatsApp wants 27…; SA numbers are usually typed 0…. */
function sdCrmWhatsappNumber(string $phone): string
{
    $d = preg_replace('/\D/', '', $phone);
    if (str_starts_with($d, '00')) {
        $d = substr($d, 2);
    }
    if (strlen($d) === 10 && $d[0] === '0') {
        $d = '27' . substr($d, 1);
    }
    return $d;
}

// ============================================================
// Alerts job (cron/crm-alerts.php, every 15 minutes)
// ============================================================

/**
 * Who hears about a lead: whoever works it, or the dealership's contacts
 * (principal, or managing admins) while it's unassigned.
 * @return array<int, array{user_id:int, email:string, first_name:string, path:string}>
 */
function sdCrmLeadRecipients(int $leadId, int $dealerId, ?int $assigneeId): array
{
    if ($assigneeId) {
        $stmt = Database::getInstance()->prepare("
            SELECT u.id, u.email, u.role, p.first_name FROM users u LEFT JOIN profiles p ON p.user_id = u.id
            WHERE u.id = ? AND u.status = 'active'
        ");
        $stmt->execute([$assigneeId]);
        if ($u = $stmt->fetch()) {
            return [[
                'user_id' => (int) $u['id'], 'email' => (string) $u['email'], 'first_name' => (string) ($u['first_name'] ?? ''),
                'path' => ($u['role'] === 'sales_exec' ? '/app/exec/leads' : '/app/dealer/leads') . '?id=' . $leadId,
            ]];
        }
    }
    return sdCrmDealerContacts($dealerId, $leadId);
}

function sdCrmDealerContacts(int $dealerId, ?int $leadId = null, ?string $path = null): array
{
    require_once __DIR__ . '/dealer_context.php';   // sdWorkspaceLink()
    $path ??= '/app/dealer/leads' . ($leadId ? '?id=' . $leadId : '');
    // 0057 audit: admins open the dealership's workspace first (D1); getLeadContacts() adds the SalesDesk team (D4).
    return array_map(static fn(array $c): array => [
        'user_id' => (int) $c['user_id'], 'email' => (string) $c['email'],
        'first_name' => (string) ($c['first_name'] ?? ''), 'is_admin' => !empty($c['is_admin']),
        'path' => !empty($c['is_admin']) ? sdWorkspaceLink($dealerId, $path) : $path,
    ], getLeadContacts($dealerId));
}

/** Record an alert once per quiet period. True when this run is the first to send it. */
function sdCrmClaimAlert(int $leadId, string $type, string $anchorAt): bool
{
    $stmt = Database::getInstance()->prepare("INSERT IGNORE INTO lead_alerts (lead_id, alert_type, anchor_at) VALUES (?, ?, ?)");
    $stmt->execute([$leadId, $type, $anchorAt]);
    return $stmt->rowCount() === 1;
}

/**
 * Untouched leads, stale leads and follow-ups that fell due. Leads that went
 * quiet before the CRM existed (crm_live_since) only show badges and count in
 * the digest; they don't each send an alert.
 *
 * @return string[] log lines
 */
function sdCrmAlertsRun(): array
{
    require_once __DIR__ . '/dealer_status.php';   // 0084: a deactivated dealership's people can't act on a reminder
    if (!sdCrmReady()) {
        return ['CRM tables not installed yet (run 0027): nothing to do.'];
    }
    $pdo       = Database::getInstance();
    $now       = date('Y-m-d H:i:s');
    $liveSince = (string) ($pdo->query("SELECT config_value FROM platform_config WHERE config_key = 'crm_live_since'")->fetchColumn() ?: $now);
    $hours     = sdCrmConfigInt('crm_untouched_business_hours', 2);
    $escalate  = max($hours, sdCrmConfigInt('crm_untouched_escalate_hours', 4));
    $openNow   = sdCrmBusinessMinutes(date('Y-m-d H:i:s', time() - 60), $now) > 0;
    $sent      = ['untouched' => 0, 'escalated' => 0, 'stale' => 0, 'tasks' => 0];

    // 1. Untouched: new and never contacted, counted in business hours.
    $stmt = $pdo->prepare("
        SELECT l.id, l.dealer_id, l.created_at, l.assigned_user_id, l.buyer_name,
               c.year, c.make, c.model, d.user_id AS principal_id
        FROM leads l
        JOIN cars c    ON c.id = l.car_id
        JOIN dealers d ON d.id = l.dealer_id AND d.is_active = 1
        WHERE l.status = 'new' AND l.first_contact_at IS NULL AND l.created_at >= ?
    ");
    $stmt->execute([$liveSince]);
    foreach ($stmt->fetchAll() as $l) {
        $mins = sdCrmBusinessMinutes((string) $l['created_at'], $now);
        if ($mins < $hours * 60) {
            continue;
        }
        $car   = trim("{$l['year']} {$l['make']} {$l['model']}");
        $buyer = strtok(trim((string) $l['buyer_name']), ' ') ?: 'A buyer';
        $owner = $l['assigned_user_id'] ? (int) $l['assigned_user_id'] : null;
        $recipients = sdCrmLeadRecipients((int) $l['id'], (int) $l['dealer_id'], $owner);

        if (sdCrmClaimAlert((int) $l['id'], 'untouched', (string) $l['created_at'])) {
            $msg = "{$buyer} enquired about the {$car} more than {$hours} business hours ago and hasn't been contacted yet."
                 . ($owner ? '' : (sdCrmPlatformRun((int) $l['dealer_id']) ? ' It’s with the SalesDesk team: anyone on the team can pick it up.' : ' It isn’t assigned to anyone yet.'));
            foreach ($recipients as $r) {
                sdNotify($r['user_id'], 'lead_untouched', 'Untouched lead — ' . $car, $msg, ['lead_id' => (int) $l['id'], 'link' => $r['path']]);
                sendCrmAlertEmail($r['email'], $r['first_name'], 'Untouched lead — ' . $car, 'This buyer is still waiting',
                    $msg . ' Buyers who hear back quickly are far more likely to buy.', SITE_URL . $r['path'], 'Contact the buyer');
            }
            $sent['untouched']++;
        }

        // Still untouched later on: the principal hears about it too.
        if ($mins >= $escalate * 60 && sdCrmClaimAlert((int) $l['id'], 'untouched_escalated', (string) $l['created_at'])) {
            $already = array_column($recipients, 'user_id');
            $ownerName = $owner ? (sdCrmUserNames([$owner])[$owner] ?? 'a sales exec') : null;
            $msg = "{$buyer}'s enquiry about the {$car} is still untouched after {$escalate} business hours"
                 . ($ownerName ? " (assigned to {$ownerName})." : (sdCrmPlatformRun((int) $l['dealer_id']) ? ' and it’s with the SalesDesk team.' : ' and nobody is assigned to it.'));
            foreach (sdCrmDealerContacts((int) $l['dealer_id'], (int) $l['id']) as $r) {
                if (in_array($r['user_id'], $already, true)) {
                    continue;
                }
                sdNotify($r['user_id'], 'lead_untouched', 'Still untouched — ' . $car, $msg, ['lead_id' => (int) $l['id'], 'link' => $r['path']]);
                sendCrmAlertEmail($r['email'], $r['first_name'], 'Still untouched — ' . $car, 'A lead needs someone on it', $msg,
                    SITE_URL . $r['path'], 'Open the lead');
            }
            $sent['escalated']++;
        }
    }

    // 2. Stale: open, nothing logged for crm_stale_days. Sent during business hours only.
    if ($openNow) {
        $days = sdCrmStaleDays();
        $stmt = $pdo->prepare("
            SELECT l.id, l.dealer_id, l.last_activity_at, l.assigned_user_id, l.buyer_name, c.year, c.make, c.model
            FROM leads l
            JOIN cars c    ON c.id = l.car_id
            JOIN dealers d ON d.id = l.dealer_id AND d.is_active = 1
            WHERE l.status IN ('new', 'contacted', 'test_drive', 'negotiation')
              AND l.last_activity_at < NOW() - INTERVAL {$days} DAY
              AND l.last_activity_at >= ?
        ");
        $stmt->execute([$liveSince]);
        foreach ($stmt->fetchAll() as $l) {
            if (!sdCrmClaimAlert((int) $l['id'], 'stale', (string) $l['last_activity_at'])) {
                continue;
            }
            $car   = trim("{$l['year']} {$l['make']} {$l['model']}");
            $buyer = strtok(trim((string) $l['buyer_name']), ' ') ?: 'A buyer';
            foreach (sdCrmLeadRecipients((int) $l['id'], (int) $l['dealer_id'], $l['assigned_user_id'] ? (int) $l['assigned_user_id'] : null) as $r) {
                sdNotify($r['user_id'], 'lead_stale', 'Gone quiet — ' . $car,
                    "Nothing has been logged on {$buyer}'s lead in over {$days} days. A quick follow-up keeps it alive.",
                    ['lead_id' => (int) $l['id'], 'link' => $r['path']]);
            }
            $sent['stale']++;
        }
    }

    // 3. Follow-ups that fell due.
    $stmt = $pdo->query("
        SELECT t.id, t.title, t.due_at, t.assignee_user_id, t.lead_id, l.dealer_id, l.buyer_name, c.year, c.make, c.model
        FROM lead_tasks t
        JOIN leads l ON l.id = t.lead_id
        JOIN dealers d ON d.id = l.dealer_id" . sdDealerNotDeactivatedSql('d') . "
        JOIN cars c  ON c.id = l.car_id
        WHERE t.done_at IS NULL AND t.cancelled_at IS NULL AND t.reminded_at IS NULL
          AND t.due_at <= NOW() AND t.assignee_user_id IS NOT NULL
    ");
    $claim = $pdo->prepare("UPDATE lead_tasks SET reminded_at = NOW() WHERE id = ? AND reminded_at IS NULL");
    foreach ($stmt->fetchAll() as $t) {
        $claim->execute([(int) $t['id']]);
        if ($claim->rowCount() !== 1) {
            continue;
        }
        $car   = trim("{$t['year']} {$t['make']} {$t['model']}");
        $buyer = strtok(trim((string) $t['buyer_name']), ' ') ?: 'the buyer';
        $msg   = "{$car} · {$buyer}. Due " . date('D j M, H:i', strtotime((string) $t['due_at'])) . '.';
        foreach (sdCrmLeadRecipients((int) $t['lead_id'], (int) $t['dealer_id'], (int) $t['assignee_user_id']) as $r) {
            sdNotify($r['user_id'], 'lead_task_due', 'Follow-up due: ' . $t['title'], $msg,
                ['lead_id' => (int) $t['lead_id'], 'task_id' => (int) $t['id'], 'link' => $r['path']]);
            sendCrmAlertEmail($r['email'], $r['first_name'], 'Follow-up due: ' . $t['title'], 'Time to follow up',
                '“' . $t['title'] . '” — ' . $msg, SITE_URL . $r['path'], 'Open the lead');
        }
        $sent['tasks']++;
    }

    return [
        "Untouched alerts: {$sent['untouched']} (escalated to the principal: {$sent['escalated']}).",
        'Stale alerts: ' . ($openNow ? $sent['stale'] : 'skipped, outside business hours') . '.',
        "Follow-up reminders: {$sent['tasks']}.",
    ];
}

/**
 * The morning summary for each dealership: once a day, from 08:00 on business
 * days (South African time), to the principal or managing admins. Dealerships
 * with nothing to report get nothing.
 *
 * @return string[] log lines
 */
function sdCrmDigestRun(): array
{
    if (!sdCrmReady()) {
        return [];
    }
    $pdo   = Database::getInstance();
    $local = new DateTimeImmutable('now', new DateTimeZone(SD_CRM_TZ));
    $today = $local->format('Y-m-d');
    $open  = isset(sdCrmBusinessHours()[(int) $local->format('N')]) && !isset(sdCrmHolidays((int) $local->format('Y'))[$today]);
    if (!$open || (int) $local->format('G') < 8) {
        return [];
    }
    $last = (string) ($pdo->query("SELECT config_value FROM platform_config WHERE config_key = 'crm_digest_sent_on'")->fetchColumn() ?: '');
    if ($last === $today) {
        return [];
    }
    // Claim the day first: a crash part-way through means a missed digest, never a doubled one.
    $pdo->prepare("
        INSERT INTO platform_config (config_key, config_value) VALUES ('crm_digest_sent_on', ?)
        ON DUPLICATE KEY UPDATE config_value = VALUES(config_value)
    ")->execute([$today]);

    $sql    = sdCrmListSql();
    $hours  = sdCrmConfigInt('crm_untouched_business_hours', 2);
    $counts = $pdo->query("
        SELECT d.id, d.company_name,
               SUM(l.status IN ('new','contacted','test_drive','negotiation') AND l.assigned_user_id IS NULL) AS unassigned,
               SUM({$sql['stale']})   AS stale,
               SUM({$sql['overdue']}) AS overdue
        FROM dealers d JOIN leads l ON l.dealer_id = d.id
        WHERE d.is_active = 1
        GROUP BY d.id, d.company_name
    ")->fetchAll();
    $untouched = [];
    foreach ($pdo->query("SELECT l.dealer_id, l.status, l.first_contact_at, l.created_at FROM leads l WHERE {$sql['untouched_pre']}") as $l) {
        if (sdCrmIsUntouched($l, $hours)) {
            $untouched[(int) $l['dealer_id']] = ($untouched[(int) $l['dealer_id']] ?? 0) + 1;
        }
    }

    $sentTo = 0;
    foreach ($counts as $d) {
        $n = [
            'untouched'  => $untouched[(int) $d['id']] ?? 0,
            'overdue'    => (int) $d['overdue'],
            'stale'      => (int) $d['stale'],
            'unassigned' => (int) $d['unassigned'],
        ];
        if (array_sum($n) === 0) {
            continue;
        }
        $platform = sdCrmPlatformRun((int) $d['id']);   // D4
        $line = sdCrmDigestLine($n, $platform);
        foreach (sdCrmDealerContacts((int) $d['id']) as $r) {
            sdNotify($r['user_id'], 'lead_digest', $platform ? 'Leads at ' . $d['company_name'] . ' this morning' : 'Your leads this morning', $line, ['link' => $r['path']]);
            sendCrmDigestEmail($r['email'], $r['first_name'], (string) $d['company_name'], $n, SITE_URL . $r['path'], $platform ? 'With the SalesDesk team' : 'Unassigned');
            $sentTo++;
        }
    }
    return ["Morning summary sent to {$sentTo} person(s)."];
}

/** "2 untouched, 1 overdue follow-up, 3 stale" — only the non-zero ones. */
function sdCrmDigestLine(array $n, bool $platformRun = false): string
{
    $labels = ['untouched' => ['untouched', 'untouched'], 'overdue' => ['overdue follow-up', 'overdue follow-ups'],
               'stale' => ['stale lead', 'stale leads'],
               'unassigned' => $platformRun ? ['lead with the SalesDesk team', 'leads with the SalesDesk team'] : ['unassigned lead', 'unassigned leads']];
    $parts = [];
    foreach ($labels as $k => [$one, $many]) {
        if (($n[$k] ?? 0) > 0) {
            $parts[] = $n[$k] . ' ' . ($n[$k] === 1 ? $one : $many);
        }
    }
    return ucfirst(implode(', ', $parts)) . '.';
}
