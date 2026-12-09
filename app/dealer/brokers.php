<?php
/**
 * SalesDesk — Dealer Brokers (0057 audit, E1; decided by Sfiso, 7 Dec 2026).
 * Which brokers carry the dealership's cars on their desks: how many of its live cars each desk carries, and the
 * leads and sales each desk brought in the last 90 days. Read-only; the open marketplace means any broker may list
 * any car. Brokers' contact details are not shown here (the dealership talks to a broker about a lead through the
 * lead's questions).
 *
 * Verified social followers (Sfiso, 9 Dec 2026): shown when a broker has connected accounts, as extra information for
 * the dealership. Optional for brokers, never shown to buyers, and they don't change a broker's tier.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/csrf.php';
require_once '../../includes/dealer_context.php';
require_once '../../includes/ui.php';
require_once '../../includes/tiers.php';   // sdTierFollowerCounts(): verified followers per broker

applyCachePolicy('auth');
$ws       = requireDealerWorkspace();
$dealerId = (int) $ws['dealer_id'];
$pdo      = Database::getInstance();

// Desks carrying the dealership's live cars (one row per desk). Leads per desk come from a second query:
// no counting across cars × leads (CLAUDE.md, speed).
$desks = $pdo->prepare("
    SELECT sd.id, sd.user_id, sd.display_name, sd.slug, p.first_name, p.last_name, COUNT(*) AS cars, MIN(bi.added_at) AS since
    FROM broker_inventory bi
    JOIN cars c       ON c.id = bi.car_id AND c.dealer_id = ? AND c.status = 'active'
    JOIN salesdesks sd ON sd.id = bi.salesdesk_id AND sd.is_active = 1
    LEFT JOIN profiles p ON p.user_id = sd.user_id
    GROUP BY sd.id, sd.user_id, sd.display_name, sd.slug, p.first_name, p.last_name
    ORDER BY cars DESC, sd.display_name
    LIMIT 300
");
$desks->execute([$dealerId]);
$desks = $desks->fetchAll();

$leadStats = [];
$ls = $pdo->prepare("
    SELECT salesdesk_id, COUNT(*) AS leads, SUM(status = 'closed') AS sold
    FROM leads
    WHERE dealer_id = ? AND salesdesk_id IS NOT NULL AND created_at >= NOW() - INTERVAL 90 DAY
    GROUP BY salesdesk_id
");
$ls->execute([$dealerId]);
foreach ($ls->fetchAll() as $r) {
    $leadStats[(int) $r['salesdesk_id']] = ['leads' => (int) $r['leads'], 'sold' => (int) $r['sold']];
}
$followers = [];
try {
    $followers = $desks ? sdTierFollowerCounts(array_map(static fn(array $d): int => (int) $d['user_id'], $desks)) : [];
} catch (Throwable $e) {
    error_log('[SalesDesk dealer brokers] followers: ' . $e->getMessage());
}
usort($desks, static fn(array $a, array $b): int =>
    [($leadStats[(int) $b['id']]['leads'] ?? 0), (int) $b['cars']] <=> [($leadStats[(int) $a['id']]['leads'] ?? 0), (int) $a['cars']]);

$liveCars = $pdo->prepare("SELECT COUNT(*) FROM cars WHERE dealer_id = ? AND status = 'active'");
$liveCars->execute([$dealerId]);
$liveCars = (int) $liveCars->fetchColumn();

$pageTitle = 'Brokers';
ob_start();
?>
<?= sdUiPageHeader('Brokers *carrying your cars*',
    count($desks) . ' desk' . (count($desks) === 1 ? '' : 's') . ' · leads and sales from the last 90 days') ?>

<?php if (!$desks): ?>
<?= sdUiEmpty('No brokers carry your cars yet',
    $liveCars ? 'Brokers add cars to their desks from the marketplace. Cars with good photos and a clear commission get picked first.'
              : 'List a car first: brokers can only carry cars that are live on SalesDesk.',
    [$liveCars ? ['See your cars', '/app/dealer/inventory'] : ['List a car', '/app/dealer/car-upload']], 'fa-solid fa-handshake') ?>
<?php else: ?>
<div class="ui-list">
  <?php foreach ($desks as $d):
    $st   = $leadStats[(int) $d['id']] ?? ['leads' => 0, 'sold' => 0];
    $name = trim(($d['first_name'] ?? '') . ' ' . ($d['last_name'] ?? ''));
    echo sdUiRow([
        'initials' => strtoupper(mb_substr((string) $d['display_name'], 0, 1)),
        'title'    => (string) $d['display_name'],
        'sub'      => ($name !== '' ? $name . ' · ' : '') . (int) $d['cars'] . ' of your ' . $liveCars . ' live car' . ($liveCars === 1 ? '' : 's'),
        'meta'     => array_filter([
            $st['leads'] . ' lead' . ($st['leads'] === 1 ? '' : 's'),
            $st['sold'] ? $st['sold'] . ' sold' : null,
            !empty($followers[(int) $d['user_id']]) ? number_format($followers[(int) $d['user_id']], 0, '.', ' ') . ' verified social followers' : null,
            'Carrying since ' . date('j M Y', strtotime((string) $d['since'])),
        ]),
        'href'     => '/' . rawurlencode((string) $d['slug']) . '/',
    ]);
  endforeach; ?>
</div>
<p class="ui-field__help">Each row opens the broker’s public desk. To ask about a lead, use the lead itself.</p>
<?php endif; ?>
<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-app.php';
