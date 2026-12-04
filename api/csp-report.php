<?php
/**
 * SalesDesk — Content Security Policy reports (Dec 2026 speed audit, P3).
 *
 * The CSP (includes/security.php) allows no inline scripts or styles. When a browser blocks something on one of our
 * pages it POSTs a report here; we write one short line to the PHP error log so a page that still has inline code
 * shows up ("[SalesDesk CSP] /app/dealer/x blocked script-src-elem inline at line 12"). Nothing is stored and
 * nothing is sent back. At most 20 lines a minute per server, so a flood of reports can't fill the log.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/cache.php';

http_response_code(204);
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    exit;
}

$raw    = (string) file_get_contents('php://input', false, null, 0, 8192);
$report = json_decode($raw, true);
$r      = is_array($report) ? ($report['csp-report'] ?? $report) : null;
if (!is_array($r)) {
    exit;
}

// Rate limit: 20 lines a minute (sdCache counter; best effort).
$bucket = 'csp_reports_' . date('YmdHi');
$count  = (int) sdCache($bucket, 120, static fn (): int => 0);
if ($count >= 20) {
    exit;
}
sdCacheForget($bucket);
sdCache($bucket, 120, static fn (): int => $count + 1);

$clip = static fn ($v, int $n = 120): string => mb_substr(preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) $v), 0, $n);
$page = parse_url((string) ($r['document-uri'] ?? ''), PHP_URL_PATH) ?: '?';
error_log(sprintf(
    '[SalesDesk CSP] %s blocked %s %s%s%s',
    $clip($page),
    $clip($r['effective-directive'] ?? $r['violated-directive'] ?? '?', 40),
    $clip($r['blocked-uri'] ?? '?', 80),
    isset($r['line-number']) ? ' at line ' . (int) $r['line-number'] : '',
    isset($r['script-sample']) && $r['script-sample'] !== '' ? ' "' . $clip($r['script-sample'], 60) . '"' : ''
));
