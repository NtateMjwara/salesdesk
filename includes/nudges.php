<?php
/**
 * SalesDesk — lead nudges (daily job, cron/nudge-check.php or Admin → Scheduled jobs).
 * Moved from cron/nudge-check.php so it can also be run from the admin page; the logic is unchanged.
 *
 * Scans open leads (not closed/lost) with no progress for:
 *   48 hours → email + in-app notification to the dealer   (skipped once the CRM (0027) is live)
 *   5 days   → email + in-app notification to the dealer   (skipped once the CRM is live)
 *   10 days  → admin flag only (no dealer email, per spec)
 * Once 0027 is installed, cron/crm-alerts.php tells dealers about untouched and stale leads instead.
 *
 * Idempotency (D-06): nudges has UNIQUE KEY (lead_id, nudge_type) and every insert is INSERT IGNORE.
 * Thresholds come from platform_config so they can change without a deploy.
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/crm.php';

/** Run the nudge check. Returns log lines. Throws on a database error. */
function sdNudgeCheckRun(): array
{
    require_once __DIR__ . '/dealer_status.php';
    $notes = [];
    $pdo   = Database::getInstance();

    $h48  = getPlatformConfigInt('nudge_threshold_48h_hours', 48);
    $h5d  = getPlatformConfigInt('nudge_threshold_5d_hours',  120);
    $h10d = getPlatformConfigInt('nudge_threshold_flag_hours', 240);

    // Every open lead that could need a nudge, with the nudges already sent.
    $stmt = $pdo->prepare("
        SELECT
            l.id             AS lead_id,
            l.dealer_id,
            l.car_id,
            l.status_updated_at,
            l.buyer_name,
            c.make,
            c.model,
            c.year,
            COALESCE(u.email, (
                SELECT mu.email FROM dealer_managers dm
                JOIN users mu ON mu.id = dm.admin_user_id AND mu.status = 'active'
                WHERE dm.dealer_id = d.id ORDER BY dm.id LIMIT 1
            ))               AS dealer_email,
            p.first_name     AS dealer_first,
            d.company_name   AS dealer_company,
            TIMESTAMPDIFF(HOUR, l.status_updated_at, NOW()) AS hours_stale,
            MAX(CASE WHEN n.nudge_type = '48h'      THEN 1 ELSE 0 END) AS sent_48h,
            MAX(CASE WHEN n.nudge_type = '5d'       THEN 1 ELSE 0 END) AS sent_5d,
            MAX(CASE WHEN n.nudge_type = '10d_flag' THEN 1 ELSE 0 END) AS sent_10d
        FROM leads l
        JOIN dealers d  ON d.id = l.dealer_id" . sdDealerNotDeactivatedSql('d') . "   -- 0084
        LEFT JOIN users u ON u.id = d.user_id   -- 0012: NULL = admin-managed
        JOIN cars    c  ON c.id = l.car_id
        LEFT JOIN profiles p ON p.user_id = d.user_id
        LEFT JOIN nudges n   ON n.lead_id = l.id
        WHERE l.status NOT IN ('closed', 'lost')
          AND TIMESTAMPDIFF(HOUR, l.status_updated_at, NOW()) >= ?
        GROUP BY l.id
    ");
    $stmt->execute([$h48]);
    $leads = $stmt->fetchAll();
    $notes[] = 'Found ' . count($leads) . ' potentially stale lead(s).';

    $crmLive = sdCrmReady();
    if ($crmLive) {
        $notes[] = 'CRM is live: 48h / 5-day dealer nudges are handled by the CRM alerts job.';
    }

    $nudgeSent = 0;
    $flagged   = 0;
    foreach ($leads as $lead) {
        $leadId      = (int) $lead['lead_id'];
        $dealerId    = (int) $lead['dealer_id'];
        $hours       = (int) $lead['hours_stale'];
        $dealerEmail = (string) $lead['dealer_email'];
        $dealerName  = trim(($lead['dealer_first'] ?? '') . ' — ' . $lead['dealer_company']);
        $carLabel    = $lead['year'] . ' ' . $lead['make'] . ' ' . $lead['model'];
        $buyerName   = $lead['buyer_name'] ?? 'A buyer';

        // 10-day flag (admin flag, no dealer email).
        if ($hours >= $h10d && !$lead['sent_10d']) {
            $pdo->prepare("
                INSERT IGNORE INTO nudges (lead_id, dealer_id, nudge_type, sent_at)
                VALUES (?, ?, '10d_flag', NOW())
            ")->execute([$leadId, $dealerId]);
            $pdo->prepare("
                INSERT INTO notifications (user_id, type, title, body, created_at)
                SELECT u.id, 'lead_stale_flag', 'Lead stale — 10+ days', ?, NOW()
                FROM users u WHERE u.role = 'admin' AND u.status = 'active'
                LIMIT 5
            ")->execute(["Lead #{$leadId} for {$carLabel} at {$lead['dealer_company']} has been untouched for 10+ days."]);
            $notes[] = "10d FLAG: lead #{$leadId} ({$carLabel})";
            $flagged++;
        }

        // 5-day nudge.
        if (!$crmLive && $hours >= $h5d && !$lead['sent_5d']) {
            $pdo->prepare("
                INSERT IGNORE INTO nudges (lead_id, dealer_id, nudge_type, sent_at)
                VALUES (?, ?, '5d', NOW())
            ")->execute([$leadId, $dealerId]);
            $check = $pdo->prepare("SELECT id FROM nudges WHERE lead_id = ? AND nudge_type = '5d'");
            $check->execute([$leadId]);
            if ($check->fetch()) {
                sdSendNudgeEmail($dealerEmail, $dealerName, $carLabel, $buyerName, '5d');
                sdInsertNudgeNotification($pdo, $dealerId, $leadId, $carLabel, $buyerName, '5d');
                $notes[] = "5d nudge: lead #{$leadId} ({$carLabel}) → {$dealerEmail}";
                $nudgeSent++;
            }
        }

        // 48-hour nudge.
        if (!$crmLive && $hours >= $h48 && !$lead['sent_48h']) {
            $pdo->prepare("
                INSERT IGNORE INTO nudges (lead_id, dealer_id, nudge_type, sent_at)
                VALUES (?, ?, '48h', NOW())
            ")->execute([$leadId, $dealerId]);
            $check = $pdo->prepare("SELECT id FROM nudges WHERE lead_id = ? AND nudge_type = '48h'");
            $check->execute([$leadId]);
            if ($check->fetch()) {
                sdSendNudgeEmail($dealerEmail, $dealerName, $carLabel, $buyerName, '48h');
                sdInsertNudgeNotification($pdo, $dealerId, $leadId, $carLabel, $buyerName, '48h');
                $notes[] = "48h nudge: lead #{$leadId} ({$carLabel}) → {$dealerEmail}";
                $nudgeSent++;
            }
        }
    }

    $notes[] = "Nudges sent: {$nudgeSent}. Admin flags: {$flagged}.";
    return $notes;
}

/** In-app nudge for the dealer (or, 0012, the managing admins of an admin-run dealership). */
function sdInsertNudgeNotification(PDO $pdo, int $dealerId, int $leadId, string $carLabel, string $buyerName, string $nudgeType): void
{
    $titles = [
        '48h' => 'Reminder: lead needs attention (48h)',
        '5d'  => 'Reminder: lead stale for 5 days',
    ];
    $title = $titles[$nudgeType] ?? 'Lead reminder';
    $body  = "{$buyerName} is waiting for a response on the {$carLabel}.";
    $meta  = json_encode(['lead_id' => $leadId]);

    $pdo->prepare("
        INSERT IGNORE INTO notifications (user_id, type, title, body, meta, created_at)
        SELECT d.user_id, 'lead_nudge', ?, ?, ?, NOW()
        FROM dealers d WHERE d.id = ? AND d.user_id IS NOT NULL
        UNION ALL
        SELECT dm.admin_user_id, 'lead_nudge', ?, ?, ?, NOW()
        FROM dealers d
        JOIN dealer_managers dm ON dm.dealer_id = d.id
        WHERE d.id = ? AND d.user_id IS NULL
    ")->execute([$title, $body, $meta, $dealerId, $title, $body, $meta, $dealerId]);
}

/** Nudge reminder email to the dealer. */
function sdSendNudgeEmail(string $to, string $dealerName, string $carLabel, string $buyerName, string $nudgeType): void
{
    $leadsUrl = SITE_URL . '/app/dealer/leads.php';
    $name     = htmlspecialchars($dealerName);
    $car      = htmlspecialchars($carLabel);
    $buyer    = htmlspecialchars($buyerName);

    $urgency = $nudgeType === '5d'
        ? 'This lead is now <strong>5 days old</strong> without a status update.'
        : 'This lead has been waiting <strong>48 hours</strong> without a response.';

    $subject = $nudgeType === '5d'
        ? "Reminder: {$buyerName} is still waiting — {$carLabel}"
        : "Heads up: new lead needs your attention — {$carLabel}";

    $body = <<<HTML
<h2 style="font-size:20px;font-weight:700;color:#0f4c9e;margin:0 0 8px;">
  Lead follow-up reminder
</h2>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 12px;">
  Hi {$name},
</p>
<p style="font-size:15px;color:#475569;line-height:1.65;margin:0 0 20px;">
  {$urgency}
</p>
<div style="background:#fffbeb;border:1px solid #fde68a;border-radius:10px;
            padding:16px 20px;margin:0 0 24px;">
  <p style="font-size:13px;color:#92400e;margin:0 0 4px;font-weight:600;">
    Lead details
  </p>
  <p style="font-size:14px;color:#1e293b;margin:0;">
    <strong>Buyer:</strong> {$buyer}<br>
    <strong>Car:</strong> {$car}
  </p>
</div>
<a href="{$leadsUrl}"
   style="display:inline-block;background:#0f4c9e;color:#ffffff;font-size:15px;
          font-weight:600;padding:13px 28px;border-radius:8px;text-decoration:none;">
  View lead →
</a>
HTML;

    sendEmail($to, $subject, $body);
}
