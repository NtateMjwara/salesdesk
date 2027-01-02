<?php
/**
 * SalesDesk — cars the importers mark sold, and cars that come back  (0086, 2 Jan 2027;
 * docs/decisions/brand-importers.md, "Cars that come back")
 *
 * An importer marks a car sold when it has left the dealer group's site. Some come back: the group took the car off for a
 * while, or its stock list left it out. Until 0086 such a car stayed sold on SalesDesk for good, so stock only ever shrank.
 *
 * Now cars.import_sold_at is set with sold_at, to the same time. A car that's on the site again goes back on sale, except:
 *   - a person marked it sold: that sets sold_at alone, so the two times differ (or import_sold_at is empty);
 *   - one of its leads was closed as sold, or a sales exec has asked the dealership to close one as sold;
 *   - it's on a SalesDesk hold, or the exec who listed it doesn't work at the dealership any more.
 *
 * Commission isn't touched. Broker desks that had the car get it back (the desk row was never removed); paid listings that
 * ended stay ended.
 */

declare(strict_types=1);

require_once __DIR__ . '/schema.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

/** True once 0086 has run. */
function sdImportSoldReady(): bool
{
    return sdSchemaHas('cars', 'import_sold_at');
}

/** An importer marks these cars sold (they left the dealer group's site). The importer writes its own audit entry. */
function sdImportMarkSold(array $carIds): void
{
    $pdo  = Database::getInstance();
    $mark = sdImportSoldReady() ? ', import_sold_at = NOW()' : '';
    foreach (array_chunk(array_map('intval', $carIds), 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $pdo->prepare("UPDATE cars SET status = 'sold', sold_at = NOW(){$mark}, updated_at = NOW() WHERE id IN ({$ph})")->execute($chunk);
    }
}

/**
 * Of these cars (the ones the import just found on the dealer group's site), put the ones an importer had marked sold back
 * on sale, by the rule above. Returns how many.
 */
function sdImportRelist(int $dealerId, array $carIds, string $source): int
{
    if (!$carIds || !sdImportSoldReady()) {
        return 0;
    }
    $pdo   = Database::getInstance();
    $asked = sdSchemaHas('leads', 'close_request')
        ? " OR (l.close_request = 'sold' AND l.status IN ('new', 'contacted', 'test_drive', 'negotiation'))" : '';
    $rule  = "c.dealer_id = ? AND c.status = 'sold' AND c.import_sold_at IS NOT NULL AND c.import_sold_at = c.sold_at
              AND NOT EXISTS (SELECT 1 FROM leads l WHERE l.car_id = c.id AND (l.status = 'closed'{$asked}))
              AND (c.uploaded_by_exec_id IS NULL OR EXISTS (SELECT 1 FROM sales_executives se
                   WHERE se.id = c.uploaded_by_exec_id AND se.dealer_id = c.dealer_id AND se.verification_status = 'verified'))"
        . (sdSchemaHas('cars', 'hold_reason') ? ' AND c.hold_reason IS NULL' : '');
    $back = [];
    foreach (array_chunk(array_values(array_unique(array_map('intval', $carIds))), 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $s  = $pdo->prepare("SELECT c.id FROM cars c WHERE c.id IN ({$ph}) AND {$rule}");
        $s->execute([...$chunk, $dealerId]);
        array_push($back, ...array_map('intval', $s->fetchAll(PDO::FETCH_COLUMN)));
    }
    foreach (array_chunk($back, 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        $pdo->prepare("UPDATE cars SET status = 'active', sold_at = NULL, import_sold_at = NULL, updated_at = NOW()
                       WHERE id IN ({$ph}) AND status = 'sold'")->execute($chunk);
        writeAuditLog('vehicle_import.relisted', 'dealer', $dealerId, null,
            ['source' => $source, 'count' => count($chunk), 'car_ids' => $chunk], null);
    }
    return count($back);
}

/**
 * Runs once after 0086's SQL (safe to repeat): marks the cars importers had marked sold before, from the audit log. Only
 * where that is still the car's latest sale. Nothing goes back on sale here: the next stock run does that, and only for
 * cars still on the dealer group's site. @return list<string> notes
 */
function sdImportSoldBackfill(int $adminId): array
{
    $pdo  = Database::getInstance();
    $logs = $pdo->query("SELECT entity_id, after_data, created_at FROM audit_logs
                         WHERE action = 'vehicle_import.marked_sold' AND entity_type = 'dealer' ORDER BY id")->fetchAll();
    $n = 0;
    // The audit entry is written right after the cars are marked (a large dealership's in batches, seconds apart).
    $when = "status = 'sold' AND import_sold_at IS NULL AND sold_at BETWEEN ? - INTERVAL 5 MINUTE AND ? + INTERVAL 1 MINUTE";
    foreach ($logs as $log) {
        $d   = json_decode((string) $log['after_data'], true) ?: [];
        $ids = array_map('intval', (array) ($d['car_ids'] ?? []));
        foreach (array_chunk($ids, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            $u  = $pdo->prepare("UPDATE cars SET import_sold_at = sold_at, updated_at = updated_at WHERE id IN ({$ph}) AND dealer_id = ? AND {$when}");
            $u->execute([...$chunk, (int) $log['entity_id'], $log['created_at'], $log['created_at']]);
            $n += $u->rowCount();
        }
        // An entry names at most 500 cars. For a bigger one, the rest are that dealership's imported cars marked at the same
        // moment, leaving out any a person marked sold (those have an entry of their own).
        if ((int) ($d['count'] ?? 0) > count($ids)) {
            $platform = ($d['source'] ?? '') === 'motus_select' ? 'motus' : (string) ($d['source'] ?? '');
            $u = $pdo->prepare("UPDATE cars SET import_sold_at = sold_at, updated_at = updated_at
                                WHERE dealer_id = ? AND source_platform = ? AND {$when}
                                  AND NOT EXISTS (SELECT 1 FROM audit_logs a WHERE a.entity_type = 'car' AND a.entity_id = cars.id
                                                  AND a.action = 'car.status_changed' AND a.created_at >= cars.sold_at - INTERVAL 1 MINUTE)");
            $u->execute([(int) $log['entity_id'], $platform, $log['created_at'], $log['created_at']]);
            $n += $u->rowCount();
        }
    }
    return ["Found {$n} car(s) that stock imports marked sold. Any that are still on the dealer group’s site go back on sale at the next stock run (Admin → Scheduled jobs → Run stock jobs)."];
}
