<?php
/**
 * SalesDesk — the broker's "What's new" feed (UX phase 3, broker Today).
 *
 * Read-only. Merges, newest first, the last 30 days of:
 *   - new leads on the broker's desk,
 *   - stage changes the dealership made on those leads (CRM timeline, once migration 0027 has run),
 *   - commission moves: deal closed, approved, payout scheduled, paid, payout failed.
 * Buyers appear by first name only (sdBuyerFirstName), as everywhere else on the broker side.
 */

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/crm.php';

/** The feed needs leads and commissions (always there); stage changes need the CRM timeline. */
function sdBrokerTodayReady(): bool
{
    return sdCrmReady();
}

/**
 * Items: ['at', 'icon', 'tone' (blue|green|amber|red|grey), 'title', 'sub', 'href', 'state' (stage changes only)].
 */
function sdBrokerFeed(int $salesdeskId, int $brokerUserId, int $days = 30, int $limit = 8): array
{
    $pdo   = Database::getInstance();
    $since = date('Y-m-d H:i:s', time() - $days * 86400);
    $items = [];
    $car   = static fn(array $r): string => trim("{$r['year']} {$r['make']} {$r['model']}");
    $rand  = static fn($v): string => 'R ' . number_format((float) $v, 0, '.', ' ');

    // New leads.
    $st = $pdo->prepare("
        SELECT l.id, l.buyer_name, l.created_at, c.year, c.make, c.model
        FROM leads l JOIN cars c ON c.id = l.car_id
        WHERE l.salesdesk_id = ? AND l.created_at >= ?
        ORDER BY l.created_at DESC LIMIT ?
    ");
    $st->bindValue(1, $salesdeskId, PDO::PARAM_INT);
    $st->bindValue(2, $since);
    $st->bindValue(3, $limit, PDO::PARAM_INT);
    $st->execute();
    foreach ($st->fetchAll() as $r) {
        $items[] = [
            'at' => $r['created_at'], 'icon' => 'fa-solid fa-user-plus', 'tone' => 'blue',
            'title' => 'New lead: ' . sdBuyerFirstName($r['buyer_name']),
            'sub'   => $car($r), 'href' => '/app/broker/leads?id=' . (int) $r['id'],
        ];
    }

    // Stage changes made by the dealership.
    if (sdBrokerTodayReady()) {
        $st = $pdo->prepare("
            SELECT a.lead_id, a.meta, a.created_at, l.buyer_name, c.year, c.make, c.model
            FROM lead_activities a
            JOIN leads l ON l.id = a.lead_id
            JOIN cars c ON c.id = l.car_id
            WHERE l.salesdesk_id = ? AND a.type = 'status_change' AND a.created_at >= ?
            ORDER BY a.created_at DESC LIMIT ?
        ");
        $st->bindValue(1, $salesdeskId, PDO::PARAM_INT);
        $st->bindValue(2, $since);
        $st->bindValue(3, $limit, PDO::PARAM_INT);
        $st->execute();
        foreach ($st->fetchAll() as $r) {
            $m  = $r['meta'] ? (json_decode($r['meta'], true) ?: []) : [];
            $to = $m['to'] ?? null;
            if (!in_array($to, SD_LEAD_STATUSES, true) || $to === 'new') {
                continue;
            }
            $who   = sdBuyerFirstName($r['buyer_name']);
            $items[] = [
                'at'    => $r['created_at'],
                'icon'  => $to === 'closed' ? 'fa-solid fa-handshake' : ($to === 'lost' ? 'fa-solid fa-circle-xmark' : 'fa-solid fa-arrow-right'),
                'tone'  => $to === 'closed' ? 'green' : ($to === 'lost' ? 'grey' : 'blue'),
                'title' => $to === 'closed' ? "{$who} bought the car" : "{$who}’s lead moved",
                'sub'   => $car($r), 'href' => '/app/broker/leads?id=' . (int) $r['lead_id'],
                'state' => $to,   // shown as the stage pill
            ];
        }
    }

    // Commission moves.
    $st = $pdo->prepare("
        SELECT cm.id, cm.status, cm.net_amount, cm.created_at, cm.approved_at, cm.paid_at, cm.updated_at,
               l.buyer_name, c.year, c.make, c.model
        FROM commissions cm
        JOIN leads l ON l.id = cm.lead_id
        JOIN cars c ON c.id = l.car_id
        WHERE cm.broker_id = ? AND GREATEST(cm.created_at, COALESCE(cm.updated_at, cm.created_at)) >= ?
        ORDER BY cm.updated_at DESC LIMIT ?
    ");
    $st->bindValue(1, $brokerUserId, PDO::PARAM_INT);
    $st->bindValue(2, $since);
    $st->bindValue(3, $limit, PDO::PARAM_INT);
    $st->execute();
    foreach ($st->fetchAll() as $r) {
        $amt  = $rand($r['net_amount']);
        $sub  = $car($r) . ' · ' . sdBuyerFirstName($r['buyer_name']);
        $href = '/app/broker/earnings';
        if ($r['created_at'] >= $since) {
            $items[] = ['at' => $r['created_at'], 'icon' => 'fa-solid fa-handshake', 'tone' => 'green',
                        'title' => "Deal closed: {$amt} commission for you", 'sub' => $sub, 'href' => $href];
        }
        if ($r['approved_at'] && $r['approved_at'] >= $since) {
            $items[] = ['at' => $r['approved_at'], 'icon' => 'fa-solid fa-circle-check', 'tone' => 'green',
                        'title' => "{$amt} commission approved", 'sub' => $sub, 'href' => $href];
        }
        if ($r['status'] === 'paid' && $r['paid_at'] && $r['paid_at'] >= $since) {
            $items[] = ['at' => $r['paid_at'], 'icon' => 'fa-solid fa-sack-dollar', 'tone' => 'green',
                        'title' => "{$amt} paid to you", 'sub' => $sub, 'href' => $href];
        } elseif (in_array($r['status'], ['scheduled', 'processing'], true) && $r['updated_at'] >= $since) {
            $items[] = ['at' => $r['updated_at'], 'icon' => 'fa-solid fa-calendar-check', 'tone' => 'blue',
                        'title' => "{$amt} payout on its way", 'sub' => $sub, 'href' => $href];
        } elseif ($r['status'] === 'failed' && $r['updated_at'] >= $since) {
            $items[] = ['at' => $r['updated_at'], 'icon' => 'fa-solid fa-triangle-exclamation', 'tone' => 'red',
                        'title' => "Payout of {$amt} didn’t go through", 'sub' => 'Check your bank details', 'href' => '/app/broker/earnings#bank'];
        }
    }

    usort($items, static fn($a, $b) => strcmp((string) $b['at'], (string) $a['at']));
    return array_slice($items, 0, $limit);
}
