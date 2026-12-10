<?php
/**
 * SalesDesk — /pricing (retired 9 Dec 2026)
 *
 * Sfiso, 9 Dec 2026: the public site keeps only the Brokers and Dealers pages. The pricing page is gone; its address
 * stays reserved (.htaccess §7, SD_RESERVED_DESK_SLUGS) and sends visitors on:
 *   - brokers (signed in as a broker, ?for=brokers, or coming from the Brokers page) → /how-it-works/brokers
 *   - everyone else (dealer plans were the page's main content) → /how-it-works/dealers
 * A 302, not a 301: the destination depends on the visitor, so no browser may remember it.
 */

declare(strict_types=1);

require_once 'includes/session.php';

$sdPricingFor = (string) ($_GET['for'] ?? '');
$sdPricingRef = (string) (parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_PATH) ?: '');
$sdPricingBroker = $sdPricingFor === 'brokers'
    || (!empty($_SESSION['user_id']) && ($_SESSION['user_role'] ?? '') === 'broker' && $sdPricingFor !== 'dealerships')
    || str_starts_with($sdPricingRef, '/how-it-works/brokers');

header('Cache-Control: no-store');
header('Location: ' . ($sdPricingBroker ? '/how-it-works/brokers' : '/how-it-works/dealers'), true, 302);
exit;
