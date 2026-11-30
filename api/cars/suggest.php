<?php
/**
 * SalesDesk — Search Suggestions API
 * GET /api/cars/suggest.php?q={query}&salesdesk_id={optional}
 * T4 owns this file.
 *
 * Powers the sidebar search typeahead on /cars-for-sale/ and broker
 * storefronts (assets/js/search-typeahead.js). Suggestions are pulled
 * live from the cars table so they can never drift from what's actually
 * in inventory — unlike a hardcoded JS array (see hero-search-widget.php's
 * MAKES/BODY_TYPES/FUEL_TYPES, which needed a bugfix once already for
 * exactly this reason).
 *
 * salesdesk_id, when present, scopes every suggestion to that desk's own
 * inventory (broker storefront use case) — same discipline broker/index.php
 * already applies to its own filter option queries.
 *
 * Response JSON:
 *   { suggestions: [ { label: string, type: 'search'|'make'|'model'|'body_type', count: int }, ... ] }  (phase 2)
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/response.php';
require_once '../../includes/database.php';
require_once __DIR__ . '/../../includes/vip_network.php';   // 4a: network-only cars stay off platform listings
require_once '../../includes/functions.php';

applyCachePolicy('api');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

// ── Rate limit ─────────────────────────────────────────────────
$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
if (!checkApiRateLimit($ip, 'cars_suggest', 90)) {
    http_response_code(429);
    echo json_encode(['error' => 'Too many requests.']);
    exit;
}

// ── Method guard ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    header('Allow: GET');
    echo json_encode(['error' => 'Method not allowed.']);
    exit;
}

$q = trim($_GET['q'] ?? '');
if (mb_strlen($q) < 2) {
    echo json_encode(['suggestions' => []]);
    exit;
}

// Strip characters that have no business in a make/model search —
// same conservative allowlist api/dealers/search.php already uses.
$q = preg_replace('/[^\p{L}\p{N}\s\-\.&\']/u', '', $q);
if ($q === '') {
    echo json_encode(['suggestions' => []]);
    exit;
}

// Optional: scope suggestions to one broker's desk inventory only.
$deskId = (int) ($_GET['salesdesk_id'] ?? 0);

/*
 * Buyer search (phase 2): suggestions come from the vehicle vocabulary (includes/vehicle_vocab.php) and the
 * search parser (includes/buyer_search.php), with the number of cars on sale for each, so a buyer jumps
 * straight to a make, a model or a body type, sees typos fixed ("toyta" → Toyota) and sees how a longer
 * search was understood ("diesel bakkie under 300k" → Diesel bakkies under R300 000 · 3 cars).
 * Picking one puts its label in the search box and submits it; the browse page reads it back into filters.
 * Only suggestions with cars are shown.
 *
 * Response JSON:
 *   { suggestions: [ { label, type: 'search'|'make'|'model'|'body_type', count }, ... ] }
 */
require_once __DIR__ . '/../../includes/buyer_search.php';

try {
    $pdo = Database::getInstance();

    $deskJoin  = $deskId ? 'JOIN broker_inventory bi ON bi.car_id = c.id AND bi.salesdesk_id = ?' : '';
    $deskParam = $deskId ? [$deskId] : [];
    $base = "FROM cars c JOIN dealers d ON d.id = c.dealer_id LEFT JOIN addresses a ON a.id = d.address_id {$deskJoin}
             WHERE c.status = 'active' AND d.is_active = 1 AND " . sdPublicCarSql('c');

    // Every make / model / body type on sale with its count (a few hundred rows at most).
    $st = $pdo->prepare("SELECT c.make, c.model, c.body_type, COUNT(*) AS n {$base} GROUP BY c.make, c.model, c.body_type");
    $st->execute($deskParam);
    $rows = $st->fetchAll();

    $makeCount  = [];
    $bodyCount  = [];
    foreach ($rows as $r) {
        $mk = sdVocabMatchMake($r['make']) ?? $r['make'];
        $makeCount[$mk] = ($makeCount[$mk] ?? 0) + (int) $r['n'];
        if ($r['body_type']) $bodyCount[$r['body_type']] = ($bodyCount[$r['body_type']] ?? 0) + (int) $r['n'];
    }
    // Cars of a model: the model itself and longer names starting with it (Polo → Polo, Polo Vivo), as the filter does.
    $modelCount = static function (string $make, string $model) use ($rows): int {
        $n = 0;
        foreach ($rows as $r) {
            if ((sdVocabMatchMake($r['make']) ?? $r['make']) !== $make) continue;
            if (strcasecmp((string) $r['model'], $model) === 0 || stripos((string) $r['model'], $model . ' ') === 0) $n += (int) $r['n'];
        }
        return $n;
    };

    $parsed = sdSearchParse($q, 'sdSearchWordHasCars');
    $p      = $parsed['params'];
    $key    = sdVocabKey($q);
    $words  = preg_split('/\s+/', sdSearchTidy($q)) ?: [];
    $last   = sdVocabKey((string) end($words));

    $out = [];
    $add = static function (string $label, string $type, int $count) use (&$out): void {
        if ($count < 1 || isset($out[mb_strtolower($label)])) return;
        $out[mb_strtolower($label)] = ['label' => $label, 'type' => $type, 'count' => $count];
    };

    // 1. How a longer search (or one with a typo) was understood: only once every word is understood, so a
    //    half-typed last word ("toyota hi") doesn't produce a strange suggestion.
    $concepts = count($p) - (isset($p['model']) ? 1 : 0);
    if ($p && $parsed['text'] === '' && ($concepts > 1 || $parsed['fixes'] || !isset($p['make']))) {
        [$w, $v] = sdSearchWhere($parsed, 'c', 'a.province');
        $c = $pdo->prepare("SELECT COUNT(*) {$base}" . ($w ? ' AND ' . implode(' AND ', $w) : ''));
        $c->execute(array_merge($deskParam, $v));
        $add($parsed['label'], 'search', (int) $c->fetchColumn());
    }

    // 2. Models: of the make typed so far ("toyota hi" → Hilux, HiAce), or any model starting with the text.
    $models = [];
    if (!empty($p['make'])) {
        // A model typed: it and its longer versions (Polo → Polo Vivo, Polo GTI). A make only: its models,
        // narrowed by a half-typed last word.
        $prefix = !empty($p['model']) ? sdVocabKey($p['model']) : ($parsed['text'] !== '' ? $last : '');
        foreach (sdVocabModels($p['make']) as $m) {
            if ($prefix === '' || str_starts_with(sdVocabKey($m), $prefix)) $models[] = [$p['make'], $m];
        }
    } elseif (mb_strlen($key) >= 2) {
        foreach (sdVocab()['model_idx'] as $mk => $idx) {
            foreach ($idx as $k => $m) {
                if (str_starts_with((string) $k, $key) || str_starts_with(sdVocabKey($mk) . $k, $key)) $models[] = [$mk, $m];
            }
        }
    }
    $modelHits = [];
    foreach ($models as [$mk, $m]) {
        $n = $modelCount($mk, $m);
        if ($n > 0) $modelHits[$mk . ' ' . $m] = $n;
    }
    arsort($modelHits);
    foreach (array_slice($modelHits, 0, 6, true) as $label => $n) $add($label, 'model', $n);

    // 3. Makes starting with the text, or the make it was read as.
    $makeHits = [];
    foreach (!empty($p['make']) ? [] : $makeCount as $mk => $n) {
        $variants = array_map('sdVocabKey', sdVocabMakeVariants($mk));
        foreach ($variants as $vk) {
            if ($key !== '' && str_starts_with($vk, $key)) { $makeHits[$mk] = $n; break; }
        }
    }
    if (!empty($p['make']) && isset($makeCount[$p['make']])) $makeHits[$p['make']] = $makeCount[$p['make']];
    arsort($makeHits);
    foreach (array_slice($makeHits, 0, 4, true) as $mk => $n) $add($mk, 'make', $n);

    // 4. Body types starting with the text ("bak" → Bakkie), or the one it was read as.
    foreach (sdSearchDictionary() as $phrase => [$kind, $value]) {
        if ($kind === 'body' && $key !== '' && str_starts_with(sdVocabKey($phrase), $key)) $add($value, 'body_type', $bodyCount[$value] ?? 0);
    }
    foreach ($p['body_type'] ?? [] as $b) $add($b, 'body_type', $bodyCount[$b] ?? 0);

    echo json_encode(['suggestions' => array_slice(array_values($out), 0, 8)], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

} catch (Throwable $e) {
    error_log('[SalesDesk cars/suggest] ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['suggestions' => []]);
}
