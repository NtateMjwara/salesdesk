<?php
/**
 * SalesDesk — Desk directory queries (/desks/, desks/index.php)
 *
 * Dec 2026 (Sfiso): the public organisation layer is retired. The directory lists broker desks only: no
 * organisation cards, no independent tile, no /desks/{org}/ hubs (they 301 to /desks/). Business networks
 * live on in the portal (docs/decisions/desk-org-seo.md).
 *
 * Ordering is deliberately neutral and merit-based — position passes internal-link weight, so it must be
 * something every desk can earn: live cars first, then views, then oldest desk id (stable). Signup date and
 * admin choice never decide it. Views order the list but are never shown.
 *
 * Presentation only — nothing here touches attribution.
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/car_thumbs.php';   // sdCarThumbUrl(): card-size copies of uploaded photos

/** Sort keys accepted by every directory page. */
function sdDeskSorts(): array
{
    return [
        'active'  => 'Most cars listed',
        'popular' => 'Most viewed',
        'newest'  => 'Newest desks',
        'name'    => 'Name (A–Z)',
    ];
}

/**
 * One page of desks for a directory.
 *
 * @param array{q?:string,province?:string,sort?:string,page?:int,per_page?:int} $o
 * @return array{desks:array,total:int,page:int,total_pages:int,previews:array}
 */
function sdDeskListing(array $o): array
{
    // Perf (Dec 2026 audit): the "most active" and "most cars" sorts count every desk's cars, which grows with
    // the whole marketplace. Browsing (no search) is cached for 2 minutes per page/sort/province; a search runs live.
    if (trim((string) ($o['q'] ?? '')) === '') {
        require_once __DIR__ . '/cache.php';
        $key = 'desk_listing_' . md5(json_encode([$o['province'] ?? '', $o['sort'] ?? '', (int) ($o['page'] ?? 1), (int) ($o['per_page'] ?? 12)]));
        return sdCache($key, 120, static fn() => sdDeskListingLive($o));
    }
    return sdDeskListingLive($o);
}

/** sdDeskListing() without the cache. */
function sdDeskListingLive(array $o): array
{
    $pdo      = Database::getInstance();
    $q        = trim((string) ($o['q'] ?? ''));
    $province = trim((string) ($o['province'] ?? ''));
    $sort     = array_key_exists($o['sort'] ?? '', sdDeskSorts()) ? $o['sort'] : 'active';
    $perPage  = max(1, (int) ($o['per_page'] ?? 12));
    $page     = max(1, (int) ($o['page'] ?? 1));

    $where  = ['sd.is_active = 1', "u.status = 'active'"];
    $params = [];

    if ($q !== '') {
        $where[] = '(sd.display_name LIKE ? OR p.first_name LIKE ? OR p.last_name LIKE ?)';
        $like    = '%' . $q . '%';
        array_push($params, $like, $like, $like);
    }
    if ($province !== '') {
        $where[]  = 'a.province = ?';
        $params[] = $province;
    }
    $whereSql = implode(' AND ', $where);

    $countStmt = $pdo->prepare("
        SELECT COUNT(*)
        FROM salesdesks sd
        JOIN users u          ON u.id = sd.user_id
        LEFT JOIN profiles p  ON p.user_id = u.id
        LEFT JOIN addresses a ON a.id = p.address_id
        WHERE {$whereSql}
    ");
    $countStmt->execute($params);
    $total      = (int) $countStmt->fetchColumn();
    $totalPages = max(1, (int) ceil($total / $perPage));
    $page       = min($page, $totalPages);
    $offset     = ($page - 1) * $perPage;

    $orderBy = match ($sort) {
        'popular' => 'total_views DESC, cars_count DESC, sd.id ASC',
        'newest'  => 'sd.created_at DESC, sd.id DESC',
        'name'    => 'sd.display_name ASC, sd.id ASC',
        default   => 'cars_count DESC, total_views DESC, sd.id ASC',
    };

    // Counts are correlated subqueries so they can't multiply each other. Views only order the list.
    $stmt = $pdo->prepare("
        SELECT
            sd.id, sd.uuid, sd.slug, sd.display_name, sd.tagline,
            sd.logo_url, sd.primary_colour, sd.created_at,
            p.first_name, p.last_name, p.avatar_url,
            a.city, a.province, a.suburb,
            (SELECT COUNT(*) FROM broker_inventory bi
               JOIN cars c ON c.id = bi.car_id AND c.status = 'active'
              WHERE bi.salesdesk_id = sd.id)                          AS cars_count,
            (SELECT COALESCE(SUM(bi.views), 0) FROM broker_inventory bi
              WHERE bi.salesdesk_id = sd.id)                          AS total_views
        FROM salesdesks sd
        JOIN users u          ON u.id = sd.user_id
        LEFT JOIN profiles p  ON p.user_id = u.id
        LEFT JOIN addresses a ON a.id = p.address_id
        WHERE {$whereSql}
        ORDER BY {$orderBy}
        LIMIT {$perPage} OFFSET {$offset}
    ");
    $stmt->execute($params);
    $desks = $stmt->fetchAll();

    return [
        'desks'       => $desks,
        'total'       => $total,
        'page'        => $page,
        'total_pages' => $totalPages,
        'previews'    => sdDeskPreviews(array_map(static fn($d) => (int) $d['id'], $desks)),
    ];
}

/**
 * Newest 3 car photos per desk — ONE query for the whole page.
 * @return array<int, list<array{src:string,alt:string}>>
 */
function sdDeskPreviews(array $deskIds): array
{
    if (!$deskIds) {
        return [];
    }
    sort($deskIds);
    require_once __DIR__ . '/cache.php';   // SPEED: public photos, cached for 2 minutes
    return sdCache('desk_previews_' . md5(implode(',', $deskIds)), 120, static fn() => sdDeskPreviewsLive($deskIds));
}

/** sdDeskPreviews() straight from the database. */
function sdDeskPreviewsLive(array $deskIds): array
{
    if (!$deskIds) {
        return [];
    }
    $ph  = implode(',', array_fill(0, count($deskIds), '?'));
    $out = [];
    try {
        $stmt = Database::getInstance()->prepare("
            SELECT salesdesk_id, image_urls, make, model
            FROM (
                SELECT bi.salesdesk_id, c.image_urls, c.make, c.model,
                       ROW_NUMBER() OVER (PARTITION BY bi.salesdesk_id ORDER BY bi.added_at DESC) AS rn
                FROM broker_inventory bi
                JOIN cars c ON c.id = bi.car_id AND c.status = 'active'
                WHERE bi.salesdesk_id IN ({$ph})
            ) ranked
            WHERE rn <= 3
        ");
        $stmt->execute($deskIds);
        foreach ($stmt->fetchAll() as $row) {
            $imgs = json_decode($row['image_urls'] ?? '[]', true) ?: [];
            if (!empty($imgs[0])) {
                $out[(int) $row['salesdesk_id']][] = [
                    'src' => sdCarThumbUrl($imgs[0]),
                    'alt' => trim(($row['make'] ?? '') . ' ' . ($row['model'] ?? '')),
                ];
            }
        }
    } catch (Throwable) {
        return [];   // window functions unavailable — cards render without previews
    }
    return $out;
}

/**
 * Provinces that have live desks, with desk counts — drives the province chips / select on /desks/.
 * @return array<string,int>
 */
function sdDeskProvinceCounts(): array
{
    require_once __DIR__ . '/cache.php';
    return sdCache('desk_province_counts', 300, static fn() => sdDeskProvinceCountsLive());
}

/** sdDeskProvinceCounts() without the cache. */
function sdDeskProvinceCountsLive(): array
{
    $stmt = Database::getInstance()->prepare("
        SELECT a.province, COUNT(DISTINCT sd.id) AS desk_count
        FROM salesdesks sd
        JOIN users u     ON u.id = sd.user_id AND u.status = 'active'
        JOIN profiles p  ON p.user_id = u.id
        JOIN addresses a ON a.id = p.address_id
        WHERE sd.is_active = 1 AND a.province IS NOT NULL AND a.province != ''
        GROUP BY a.province
        ORDER BY a.province ASC
    ");
    $stmt->execute();
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
}

/** Fallback province list when the DB has none yet. */
function sdAllProvinces(): array
{
    return [
        'Eastern Cape', 'Free State', 'Gauteng', 'KwaZulu-Natal', 'Limpopo',
        'Mpumalanga', 'North West', 'Northern Cape', 'Western Cape',
    ];
}

/** Compact number for stat rows: 1 200 → 1.2k */
function sdCompactNumber(int $n): string
{
    return $n >= 1000 ? rtrim(rtrim(number_format($n / 1000, 1), '0'), '.') . 'k' : (string) $n;
}
