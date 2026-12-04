<?php
/**
 * SalesDesk — the dealer and sales exec Cars screens' list (Dec 2026 speed audit, finding 10).
 *
 * app/dealer/inventory.php and app/exec/inventory.php used to print up to 100 cards at once (264 KB of HTML, 3 800
 * elements, a form per menu item: 201 forms), counting brokers and leads through a join of broker_inventory × leads,
 * which multiplies rows as both grow. Now:
 *   - SD_INVENTORY_PER_PAGE cars per page with page numbers (sdUiPager), filters kept;
 *   - each count is its own subquery, for the page's cars only;
 *   - the cards' menu items are buttons of ONE form per page (views/partials/cars/car-grid.php):
 *     name="car_action" value="pause:123"; sdInventoryPostAction() turns that back into action + car_id.
 */

declare(strict_types=1);

const SD_INVENTORY_PER_PAGE = 48;   // divides into rows of 2, 3 and 4 cards

/**
 * One page of a Cars list.
 *
 * @param string $whereClause SQL on `cars c` only (placeholders in $params)
 * @param string $extraCols   extra select columns (each ending with a comma), e.g. the hold reason or network flags
 * @param bool   $withExec    add exec_name (who listed the car) and deals_count
 * @return array{cars: list<array>, total: int, page: int, pages: int}
 */
function sdInventoryPage(PDO $pdo, string $whereClause, array $params, string $extraCols, bool $withExec, int $page): array
{
    $count = $pdo->prepare("SELECT COUNT(*) FROM cars c WHERE {$whereClause}");
    $count->execute($params);
    $total = (int) $count->fetchColumn();
    $pages = max(1, (int) ceil($total / SD_INVENTORY_PER_PAGE));
    $page  = min(max(1, $page), $pages);
    $offset = ($page - 1) * SD_INVENTORY_PER_PAGE;

    $execCols = $withExec
        ? "(SELECT COUNT(*) FROM leads l WHERE l.car_id = c.id AND l.status = 'closed') AS deals_count,
           CONCAT(p.first_name, ' ', p.last_name) AS exec_name,"
        : '';
    $execJoin = $withExec
        ? 'LEFT JOIN sales_executives se ON se.id = c.uploaded_by_exec_id LEFT JOIN profiles p ON p.user_id = se.user_id'
        : '';
    $stmt = $pdo->prepare("
        SELECT
            c.id, c.uuid, c.make, c.model, c.year, c.price, c.mileage,
            c.condition_type, c.body_type, c.colour, c.transmission, c.fuel_type,
            c.commission_type, c.commission_value,
            c.image_urls, c.status, c.created_at, c.sold_at, c.uploaded_by_exec_id,
            {$extraCols}
            {$execCols}
            (SELECT COUNT(*) FROM broker_inventory bi WHERE bi.car_id = c.id) AS broker_count,
            (SELECT COUNT(*) FROM leads l WHERE l.car_id = c.id) AS lead_count
        FROM cars c
        {$execJoin}
        WHERE {$whereClause}
        ORDER BY c.created_at DESC, c.id DESC
        LIMIT " . SD_INVENTORY_PER_PAGE . ' OFFSET ' . (int) $offset);
    $stmt->execute($params);

    return ['cars' => $stmt->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => $pages];
}

/** The card menu's shared form posts car_action = "pause:123"; give the page its usual action and car_id. */
function sdInventoryPostAction(): void
{
    if (isset($_POST['car_action']) && preg_match('/^(pause|resume|sold):(\d+)$/', (string) $_POST['car_action'], $m)) {
        $_POST['action'] = $m[1];
        $_POST['car_id'] = $m[2];
    }
}

/** A Cars list URL: the page's filters (empty ones dropped) plus the page number when above 1. */
function sdInventoryUrl(string $base, array $filters, int $page = 1): string
{
    $q = array_filter($filters, static fn ($v) => $v !== '' && $v !== null);
    if ($page > 1) {
        $q['page'] = $page;
    }
    return $base . ($q ? '?' . http_build_query($q) : '');
}
