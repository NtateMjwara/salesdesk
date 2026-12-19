<?php
/**
 * SalesDesk — Sitemap: dealerships directory (19 Dec 2026, docs/decisions/dealerships-directory.md)
 * Route: /sitemap-dealerships.xml
 *
 * /dealerships/, each province with listed dealerships (/dealerships/{province}/), each dealer group
 * (/dealerships/group/{group}/) and each listed dealership (/dealerships/{slug}/). A dealership is listed when it's
 * active and has cars for sale (includes/dealer_directory.php); offline dealerships never appear.
 */

declare(strict_types=1);

require_once '../includes/security.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/dealer_directory.php';
require_once 'includes/sitemap-functions.php';

applyCachePolicy('public');

$xml = smCached('sitemap-dealerships', SITEMAP_CACHE_TTL, function (): string {
    $base = smBaseUrl();
    $out  = smUrlsetOpen();
    try {
        $all = sdDirAll();
        if ($all) {
            $date = static fn(int $ts): string => smW3cDate(date('Y-m-d H:i:s', $ts ?: time()));
            $dir  = smPolicy('directory');
            $out .= smEmitUrl($base . '/dealerships/', $date(max(array_column($all, 'newest'))), $dir['changefreq'], $dir['priority']);

            $byProv = [];
            foreach ($all as $d) {
                if ($d['province'] !== '') {
                    $byProv[$d['province']] = max($byProv[$d['province']] ?? 0, $d['newest']);
                }
            }
            foreach ($byProv as $p => $ts) {
                $out .= smEmitUrl($base . '/dealerships/' . sdDirProvinceSlug($p) . '/', $date($ts), $dir['changefreq'], $dir['priority']);
            }
            foreach (sdDirGroups($all) as $g) {
                $ts = max(array_map(static fn($d) => $d['newest'], array_filter($all, static fn($d) => $d['group'] === $g['key'])));
                $out .= smEmitUrl($base . '/dealerships/group/' . $g['slug'] . '/', $date($ts), $dir['changefreq'], $dir['priority']);
            }
            $one = smPolicy('desk_active');
            foreach ($all as $d) {
                $out .= smEmitUrl($base . '/dealerships/' . rawurlencode($d['slug']) . '/', $date($d['newest']), $one['changefreq'], $one['priority']);
            }
        }
    } catch (Throwable) {
        // Fail soft: an empty urlset is still a valid sitemap.
    }
    $out .= smUrlsetClose();
    return $out;
});

smOutput($xml);
