<?php
/**
 * SalesDesk — POPIA buyer-data clean-up (CRM spec section 7).
 *
 * One routine, sdPopiaScrubLeads(), used by the weekly cron/popia-scrub.php (leads past
 * popia_retention_days) and by the superadmin "Erase buyer data" action (one lead, now).
 *
 * Cleared:   leads.buyer_name / buyer_phone / buyer_email / buyer_message / dealer_notes,
 *            CRM timeline notes (lead_activities.body), follow-up titles (lead_tasks.title),
 *            a typed-in lost reason, and the body of notifications about the lead (they name
 *            the buyer). Open follow-ups are cancelled.
 * Kept:      the lead row, attribution, stage, dates, consent record, commission, the type,
 *            outcome code (a fixed list such as "No answer") and date of every timeline entry.
 *            audit_logs is append-only and is never edited here. Since 0027 lead audit entries
 *            hold no free text; notes in older lead.status_changed entries are an open item.
 *
 * Mutators return [bool, string]; the erase is audited as lead.buyer_erased.
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/crm.php';
require_once __DIR__ . '/superadmin.php';   // isSuperadmin()

const SD_POPIA_REMOVED = '[removed]';
const SD_POPIA_NOTIFICATION_TEXT = 'Buyer details removed under POPIA.';
const SD_POPIA_BATCH = 500;
/** Set once the weekly job has re-checked every lead past retention for CRM data (first run of this version). */
const SD_POPIA_FULL_PASS_KEY = 'popia_crm_full_pass_done';

/** The popia_audit table (0002) is there. */
function sdPopiaReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) Database::getInstance()->query("
                SELECT COUNT(*) FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'popia_audit'
            ")->fetchColumn();
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * Clear buyer personal data on the given leads. Runs in one transaction.
 * Returns counts: leads, activities, tasks, notifications.
 */
function sdPopiaScrubLeads(array $leadIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $leadIds), static fn(int $i): bool => $i > 0)));
    $counts = ['leads' => 0, 'activities' => 0, 'tasks' => 0, 'notifications' => 0];
    if (!$ids) {
        return $counts;
    }
    $pdo = Database::getInstance();
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $run = static function (string $sql, array $params) use ($pdo): int {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    };

    $pdo->beginTransaction();
    try {
        $counts['leads'] = $run("
            UPDATE leads
            SET buyer_name = NULL, buyer_phone = NULL, buyer_email = NULL, buyer_message = NULL,
                dealer_notes = NULL, updated_at = NOW()
            WHERE id IN ($in)
              AND (buyer_name IS NOT NULL OR buyer_phone IS NOT NULL OR buyer_email IS NOT NULL
                   OR buyer_message IS NOT NULL OR dealer_notes IS NOT NULL)
        ", $ids);

        if (sdCrmReady()) {
            $counts['activities'] = $run("
                UPDATE lead_activities SET body = ?
                WHERE lead_id IN ($in) AND body IS NOT NULL AND body <> ?
            ", array_merge([SD_POPIA_REMOVED], $ids, [SD_POPIA_REMOVED]));

            // A lost reason is normally picked from a fixed list; anything else was typed in.
            $reasons = array_keys(SD_LEAD_LOST_REASONS);
            $rIn     = implode(',', array_fill(0, count($reasons), '?'));
            $counts['activities'] += $run("
                UPDATE lead_activities SET meta = JSON_SET(meta, '$.lost_reason', ?)
                WHERE lead_id IN ($in) AND type = 'status_change'
                  AND JSON_EXTRACT(meta, '$.lost_reason') IS NOT NULL
                  AND JSON_UNQUOTE(JSON_EXTRACT(meta, '$.lost_reason')) NOT IN ($rIn, ?)
            ", array_merge([SD_POPIA_REMOVED], $ids, $reasons, [SD_POPIA_REMOVED]));

            // Open follow-ups can't be acted on without the buyer's details, so they're cancelled too.
            $counts['tasks'] = $run("
                UPDATE lead_tasks
                SET title = ?, cancelled_at = IF(done_at IS NULL AND cancelled_at IS NULL, NOW(), cancelled_at)
                WHERE lead_id IN ($in) AND (title <> ? OR (done_at IS NULL AND cancelled_at IS NULL))
            ", array_merge([SD_POPIA_REMOVED], $ids, [SD_POPIA_REMOVED]));
        }

        // Bodies name the buyer; follow-up notifications also carry the follow-up's text in the title.
        $counts['notifications'] = $run("
            UPDATE notifications
            SET body  = ?,
                title = CASE type WHEN 'lead_task' THEN 'New follow-up' WHEN 'lead_task_due' THEN 'Follow-up due' ELSE title END
            WHERE JSON_VALID(meta) AND CAST(JSON_UNQUOTE(JSON_EXTRACT(meta, '$.lead_id')) AS UNSIGNED) IN ($in)
              AND (COALESCE(body, '') <> ?
                   OR (type = 'lead_task' AND title <> 'New follow-up')
                   OR (type = 'lead_task_due' AND title <> 'Follow-up due'))
        ", array_merge([SD_POPIA_NOTIFICATION_TEXT], $ids, [SD_POPIA_NOTIFICATION_TEXT]));

        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
    return $counts;
}

/**
 * The weekly retention run. Clears leads created more than $retentionDays ago that still hold
 * buyer data. The first run of this version re-checks every old lead once (leads scrubbed by the
 * older job can still have dealer notes, timeline notes and notifications), then only leads with data left.
 * Returns ['leads_checked' => n, 'leads_changed' => n, 'counts' => [...], 'batches' => n].
 */
function sdPopiaRetentionRun(int $retentionDays, ?callable $log = null): array
{
    $pdo      = Database::getInstance();
    $fullPass = getPlatformConfig(SD_POPIA_FULL_PASS_KEY, '') === '';
    $crm      = sdCrmReady();
    $hasData  = "l.buyer_name IS NOT NULL OR l.buyer_phone IS NOT NULL OR l.buyer_email IS NOT NULL
                 OR l.buyer_message IS NOT NULL OR l.dealer_notes IS NOT NULL"
              . ($crm ? "
                 OR EXISTS (SELECT 1 FROM lead_activities a WHERE a.lead_id = l.id AND a.body IS NOT NULL AND a.body <> '" . SD_POPIA_REMOVED . "')
                 OR EXISTS (SELECT 1 FROM lead_tasks t WHERE t.lead_id = l.id AND t.title <> '" . SD_POPIA_REMOVED . "')" : '');
    $select = $pdo->prepare("
        SELECT l.id FROM leads l
        WHERE l.id > ? AND l.created_at < DATE_SUB(NOW(), INTERVAL ? DAY)
          " . ($fullPass ? '' : "AND ($hasData)") . "
        ORDER BY l.id LIMIT " . SD_POPIA_BATCH);

    $total   = ['leads' => 0, 'activities' => 0, 'tasks' => 0, 'notifications' => 0];
    $checked = 0;
    $changed = 0;
    $batches = 0;
    $cursor  = 0;
    do {
        $select->execute([$cursor, $retentionDays]);
        $ids = array_map('intval', $select->fetchAll(PDO::FETCH_COLUMN));
        if (!$ids) {
            break;
        }
        $cursor = max($ids);
        $c = sdPopiaScrubLeads($ids);
        foreach ($c as $k => $v) {
            $total[$k] += $v;
        }
        $checked += count($ids);
        $changed += $c['leads'];
        $batches++;
        if ($log) {
            $log("Batch {$batches}: checked " . count($ids) . " lead(s), " . sdPopiaCountsText($c) . '.');
        }
        if (count($ids) === SD_POPIA_BATCH) {
            usleep(100_000);   // ease off the database between batches
        }
    } while (count($ids) === SD_POPIA_BATCH);

    if ($fullPass) {
        $pdo->prepare("
            INSERT INTO platform_config (config_key, config_value) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE config_value = VALUES(config_value)
        ")->execute([SD_POPIA_FULL_PASS_KEY, date('Y-m-d H:i:s')]);
    }
    return ['leads_checked' => $checked, 'leads_changed' => $changed, 'counts' => $total,
            'batches' => $batches, 'full_pass' => $fullPass];
}

/** "2 leads, 5 timeline notes, 1 follow-up, 3 notifications cleared" (zeros left out). */
function sdPopiaCountsText(array $c): string
{
    $parts = [];
    foreach (['leads' => ['lead', 'leads'], 'activities' => ['timeline note', 'timeline notes'],
              'tasks' => ['follow-up', 'follow-ups'], 'notifications' => ['notification', 'notifications']] as $k => [$one, $many]) {
        if (!empty($c[$k])) {
            $parts[] = $c[$k] . ' ' . ($c[$k] === 1 ? $one : $many);
        }
    }
    return $parts ? implode(', ', $parts) . ' cleared' : 'nothing left to clear';
}

/** Record a run (weekly or an erase) in popia_audit. Never throws. */
function sdPopiaRecordRun(int $records, string $operator, string $notes): void
{
    try {
        Database::getInstance()->prepare("
            INSERT INTO popia_audit (run_at, records_scrubbed, operator, notes) VALUES (NOW(), ?, ?, ?)
        ")->execute([$records, mb_substr($operator, 0, 120), $notes]);
    } catch (Throwable $e) {
        error_log('[SalesDesk popia] could not record run: ' . $e->getMessage());
    }
}

// ── Superadmin: buyer data requests ─────────────────────────────────────────

/**
 * Find leads for an access or deletion request: by phone (last 9 digits, so 083… and +2783…
 * both match), email, lead ref (first 8 characters of the uuid) or lead number. Max 50.
 */
function sdPopiaFindLeads(string $query): array
{
    $q = trim($query);
    if ($q === '') {
        return [];
    }
    $where = [];
    $params = [];
    if (filter_var($q, FILTER_VALIDATE_EMAIL)) {
        $where[] = 'LOWER(l.buyer_email) = LOWER(?)';
        $params[] = $q;
    }
    $digits = preg_replace('/\D/', '', $q);
    if (strlen($digits) >= 9 && preg_match('/^[\d\s+()\-]+$/', $q)) {
        $where[] = "RIGHT(REGEXP_REPLACE(l.buyer_phone, '[^0-9]', ''), 9) = ?";
        $params[] = substr($digits, -9);
    }
    if (preg_match('/^[0-9a-f]{8}$/i', $q)) {
        $where[] = 'l.uuid LIKE ?';
        $params[] = strtolower($q) . '%';
    }
    if (preg_match('/^#?(\d{1,8})$/', $q, $m)) {
        $where[] = 'l.id = ?';
        $params[] = (int) $m[1];
    }
    if (!$where) {
        return [];
    }
    $stmt = Database::getInstance()->prepare("
        SELECT l.id, l.uuid, l.buyer_name, l.buyer_phone, l.buyer_email, l.status, l.created_at,
               l.consent_given, l.consent_at, c.year, c.make, c.model, d.company_name AS dealer_name
        FROM leads l
        JOIN cars c    ON c.id = l.car_id
        JOIN dealers d ON d.id = l.dealer_id
        WHERE " . implode(' OR ', $where) . "
        ORDER BY l.created_at DESC LIMIT 50
    ");
    $stmt->execute($params);
    return $stmt->fetchAll();
}

/** Everything held about the buyer on one lead, for an access request or a check before erasing. */
function sdPopiaLeadData(int $leadId): ?array
{
    $pdo  = Database::getInstance();
    $stmt = $pdo->prepare("
        SELECT l.id, l.uuid, l.buyer_name, l.buyer_phone, l.buyer_email, l.buyer_message, l.buyer_intent,
               l.dealer_notes, l.status, l.created_at, l.consent_given, l.consent_at,
               c.year, c.make, c.model, d.company_name AS dealer_name
        FROM leads l JOIN cars c ON c.id = l.car_id JOIN dealers d ON d.id = l.dealer_id
        WHERE l.id = ?
    ");
    $stmt->execute([$leadId]);
    $lead = $stmt->fetch();
    if (!$lead) {
        return null;
    }
    $lead['notes'] = [];
    $lead['tasks'] = [];
    if (sdCrmReady()) {
        $a = $pdo->prepare("
            SELECT type, outcome, body, created_at FROM lead_activities
            WHERE lead_id = ? AND body IS NOT NULL AND body <> '' ORDER BY created_at, id
        ");
        $a->execute([$leadId]);
        $lead['notes'] = $a->fetchAll();
        $t = $pdo->prepare("SELECT title, due_at, done_at, cancelled_at FROM lead_tasks WHERE lead_id = ? ORDER BY due_at, id");
        $t->execute([$leadId]);
        $lead['tasks'] = $t->fetchAll();
    }
    return $lead;
}

/** Has this lead's buyer data already been cleared? (Nothing personal left on the lead row or the timeline.) */
function sdPopiaIsErased(array $lead): bool
{
    foreach (['buyer_name', 'buyer_phone', 'buyer_email', 'buyer_message', 'dealer_notes'] as $f) {
        if (array_key_exists($f, $lead) && $lead[$f] !== null) {
            return false;
        }
    }
    foreach ($lead['notes'] ?? [] as $n) {
        if ($n['body'] !== SD_POPIA_REMOVED) {
            return false;
        }
    }
    foreach ($lead['tasks'] ?? [] as $t) {
        if ($t['title'] !== SD_POPIA_REMOVED) {
            return false;
        }
    }
    return true;
}

/**
 * Superadmin "Erase buyer data" on one lead, for an access or deletion request.
 * The caller checks requireSuperadmin() and a fresh step-up. The reason is audited;
 * it must not repeat the buyer's details.
 */
function sdPopiaEraseLead(int $leadId, string $reason, int $actorId): array
{
    $reason = trim(preg_replace('/\s+/', ' ', $reason));
    if (mb_strlen($reason) < 5) {
        return [false, 'Give a short reason, such as "Deletion request received by email on 3 Dec". Nothing was changed.'];
    }
    $reason = mb_substr($reason, 0, 200);
    if (!isSuperadmin($actorId)) {
        return [false, 'Only a superadmin can erase buyer data.'];
    }
    $exists = Database::getInstance()->prepare("SELECT id FROM leads WHERE id = ?");
    $exists->execute([$leadId]);
    if (!$exists->fetchColumn()) {
        return [false, 'That lead no longer exists.'];
    }
    try {
        $counts = sdPopiaScrubLeads([$leadId]);
    } catch (Throwable $e) {
        error_log('[SalesDesk sdPopiaEraseLead] ' . $e->getMessage());
        return [false, 'Could not erase the buyer data. Nothing was changed.'];
    }
    writeAuditLog('lead.buyer_erased', 'lead', $leadId, null, ['reason' => $reason, 'cleared' => $counts], $actorId);
    sdPopiaRecordRun($counts['leads'], 'superadmin:' . $actorId, "Erase buyer data, lead #{$leadId}. " . sdPopiaCountsText($counts) . '.');
    return [true, 'Buyer data erased on lead #' . $leadId . ': ' . sdPopiaCountsText($counts) . '.'];
}
