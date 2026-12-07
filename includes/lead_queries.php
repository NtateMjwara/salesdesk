<?php
/**
 * SalesDesk — brokers and the dealership talk about a lead (decided by Sfiso, 7 Dec 2026;
 * docs/audits/2026-12-roles-alignment.md, E1 and E2).
 *
 *   - A broker asks about a lead on their desk from a fixed list of questions (SD_LEAD_QUESTIONS_TEXT); whoever works
 *     the lead (the exec it's assigned to, or the dealership) answers from a fixed list (SD_LEAD_ANSWERS_TEXT). No
 *     free text either way, so no contact details pass between them (POPIA; brokers never see the buyer's details).
 *     One open question per lead, and at most one a day. Needs 0057 (lead_queries) and the CRM (0027).
 *   - The broker sees the first name of the person working their lead and how quickly the dealership usually makes
 *     first contact (E2).
 *
 * Mutating functions return [bool $ok, string $message].
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/crm.php';
require_once __DIR__ . '/lead_outcomes.php';   // sdLeadOutcomesReady(), sdLeadLinkFor(), sdDealerContactLink()

/** True once 0057 (lead_queries) and the CRM are installed. */
function sdLeadQueriesReady(): bool
{
    return sdLeadOutcomesReady() && sdCrmReady();
}

/** The open (unanswered) question on a lead, or null. */
function sdLeadQueryOpen(int $leadId): ?array
{
    if (!sdLeadQueriesReady()) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT * FROM lead_queries WHERE lead_id = ? AND answered_at IS NULL ORDER BY id DESC LIMIT 1");
    $st->execute([$leadId]);
    return $st->fetch() ?: null;
}

/** Every question on a lead, newest first, for the broker's view. */
function sdLeadQueriesFor(int $leadId): array
{
    if (!sdLeadQueriesReady()) {
        return [];
    }
    $st = Database::getInstance()->prepare("SELECT * FROM lead_queries WHERE lead_id = ? ORDER BY id DESC LIMIT 20");
    $st->execute([$leadId]);
    return $st->fetchAll();
}

/** How many questions wait for an answer at a dealership (the dealer Leads "Broker questions" list). */
function sdLeadQueryOpenCount(int $dealerId): int
{
    if (!sdLeadQueriesReady()) {
        return 0;
    }
    $st = Database::getInstance()->prepare("SELECT COUNT(*) FROM lead_queries WHERE dealer_id = ? AND answered_at IS NULL");
    $st->execute([$dealerId]);
    return (int) $st->fetchColumn();
}

/** E1: a broker asks about a lead on their desk. */
function sdLeadQueryAsk(int $leadId, int $brokerUserId, string $question): array
{
    if (!sdLeadQueriesReady()) {
        return [false, 'This needs the latest database update.'];
    }
    if (!isset(SD_LEAD_QUESTIONS_TEXT[$question])) {
        return [false, 'Choose a question.'];
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT l.id, l.dealer_id, l.car_id, l.status, l.assigned_user_id, l.first_contact_at, l.buyer_name,
                                 c.year, c.make, c.model
                          FROM leads l JOIN cars c ON c.id = l.car_id
                          WHERE l.id = ? AND l.broker_id = ?");
    $st->execute([$leadId, $brokerUserId]);
    $lead = $st->fetch();
    if (!$lead) {
        return [false, 'That lead isn’t on your desk.'];
    }
    if (!in_array($lead['status'], SD_LEAD_OPEN_STATUSES, true)) {
        return [false, 'This lead has an outcome already, so there’s nothing to ask.'];
    }
    if (sdLeadQueryOpen($leadId)) {
        return [false, 'You’ve asked about this lead already. The dealership will answer.'];
    }
    $recent = $pdo->prepare("SELECT 1 FROM lead_queries WHERE lead_id = ? AND asked_at > NOW() - INTERVAL 1 DAY LIMIT 1");
    $recent->execute([$leadId]);
    if ($recent->fetchColumn()) {
        return [false, 'You can ask about a lead once a day. Try again tomorrow.'];
    }

    $pdo->prepare("INSERT INTO lead_queries (lead_id, dealer_id, broker_user_id, question, asked_at) VALUES (?, ?, ?, ?, NOW())")
        ->execute([$leadId, (int) $lead['dealer_id'], $brokerUserId, $question]);
    $queryId = (int) $pdo->lastInsertId();
    sdCrmInsertActivity($lead, 'system', null, 'broker_query', ['question' => $question, 'query_id' => $queryId]);
    writeAuditLog('lead.broker_query', 'lead', $leadId, null, ['question' => $question, 'query_id' => $queryId], $brokerUserId);

    $car   = trim("{$lead['year']} {$lead['make']} {$lead['model']}");
    $title = 'A broker asked about a lead: ' . $car;
    $body  = '“' . SD_LEAD_QUESTIONS_TEXT[$question] . '” Answer on the lead; it takes one tap.';
    $dealerId = (int) $lead['dealer_id'];
    if ($lead['assigned_user_id']) {
        $uid = (int) $lead['assigned_user_id'];
        sdNotify($uid, 'lead_broker_query', $title, $body, ['lead_id' => $leadId, 'dealer_id' => $dealerId, 'link' => sdLeadLinkFor($uid, $leadId, $dealerId)]);
    } else {
        foreach (getLeadContacts($dealerId) as $ct) {   // D4: the SalesDesk team on a dealership SalesDesk runs
            sdNotify((int) $ct['user_id'], 'lead_broker_query', $title, $body,
                ['lead_id' => $leadId, 'dealer_id' => $dealerId, 'link' => sdDealerContactLink($ct, $dealerId, '/app/dealer/leads?id=' . $leadId)]);
        }
    }
    return [true, 'Asked. You’ll be told when the dealership answers.'];
}

/**
 * E1: the dealership answers. $execUserId: an exec answering (only on a lead assigned to them); null for the
 * dealership (principal, or an admin in its workspace).
 */
function sdLeadQueryAnswer(int $queryId, int $dealerId, string $answer, ?int $execUserId = null): array
{
    if (!sdLeadQueriesReady()) {
        return [false, 'This needs the latest database update.'];
    }
    if (!isset(SD_LEAD_ANSWERS_TEXT[$answer])) {
        return [false, 'Choose an answer.'];
    }
    $pdo = Database::getInstance();
    $st  = $pdo->prepare("SELECT q.*, c.year, c.make, c.model FROM lead_queries q
                          JOIN leads l ON l.id = q.lead_id JOIN cars c ON c.id = l.car_id
                          WHERE q.id = ? AND q.dealer_id = ? AND l.dealer_id = ? AND q.answered_at IS NULL");
    $st->execute([$queryId, $dealerId, $dealerId]);
    $q = $st->fetch();
    if (!$q) {
        return [false, 'That question has been answered already.'];
    }
    $lead = sdCrmLeadInScope((int) $q['lead_id'], $dealerId, $execUserId);
    if (!$lead) {
        return [false, 'That lead isn’t assigned to you any more.'];
    }
    $actorId = (int) ($_SESSION['user_id'] ?? 0);
    $up = $pdo->prepare("UPDATE lead_queries SET answer = ?, answered_at = NOW(), answered_by_user_id = ? WHERE id = ? AND answered_at IS NULL");
    $up->execute([$answer, $actorId ?: null, $queryId]);
    if ($up->rowCount() !== 1) {
        return [false, 'That question has been answered already.'];
    }
    sdCrmInsertActivity($lead, 'system', null, 'broker_answer', ['answer' => $answer, 'query_id' => $queryId]);
    writeAuditLog('lead.broker_answer', 'lead', (int) $q['lead_id'], null, ['answer' => $answer, 'query_id' => $queryId]);

    $car = trim("{$q['year']} {$q['make']} {$q['model']}");
    sdNotify((int) $q['broker_user_id'], 'lead_broker_answer', 'The dealership answered about the ' . $car,
        '“' . SD_LEAD_ANSWERS_TEXT[$answer] . '”',
        ['lead_id' => (int) $q['lead_id'], 'link' => '/app/broker/leads?id=' . (int) $q['lead_id']]);
    return [true, 'Answer sent to the broker.'];
}

/** E2: the first name of whoever works the lead, for the broker ("the dealership" when nobody does yet). */
function sdLeadWorkerFirstName(?int $assignedUserId): ?string
{
    if (!$assignedUserId) {
        return null;
    }
    $st = Database::getInstance()->prepare("SELECT u.role, p.first_name FROM users u LEFT JOIN profiles p ON p.user_id = u.id WHERE u.id = ?");
    $st->execute([$assignedUserId]);
    $r = $st->fetch();
    if (!$r || $r['role'] === 'admin') {   // SalesDesk staff working a dealership's leads are "the dealership" to a broker
        return null;
    }
    $first = trim((string) ($r['first_name'] ?? ''));
    return $first !== '' ? $first : null;
}

/**
 * E2: how quickly the dealership usually makes first contact (the average over its last 90 days of leads,
 * shown only with at least 5 contacted leads). Minutes, or null. Not personal: cached 2 minutes.
 */
function sdDealerFirstResponseMinutes(int $dealerId): ?int
{
    if (!sdCrmReady()) {
        return null;
    }
    require_once __DIR__ . '/cache.php';
    return sdCache('dealer_first_response_' . $dealerId, 120, static function () use ($dealerId): ?int {
        $st = Database::getInstance()->prepare("
            SELECT COUNT(*) AS n, AVG(TIMESTAMPDIFF(MINUTE, created_at, first_contact_at)) AS mins
            FROM leads
            WHERE dealer_id = ? AND first_contact_at IS NOT NULL AND created_at >= NOW() - INTERVAL 90 DAY
        ");
        $st->execute([$dealerId]);
        $r = $st->fetch();
        return $r && (int) $r['n'] >= 5 ? max(1, (int) round((float) $r['mins'])) : null;
    });
}

/** "about 2 hours", "about 3 days" */
function sdHumanMinutes(int $mins): string
{
    if ($mins < 60) {
        return $mins . ' minute' . ($mins === 1 ? '' : 's');
    }
    if ($mins < 48 * 60) {
        $h = (int) round($mins / 60);
        return 'about ' . $h . ' hour' . ($h === 1 ? '' : 's');
    }
    $d = (int) round($mins / 1440);
    return 'about ' . $d . ' days';
}
