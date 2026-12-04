<?php
/**
 * SalesDesk — Asset URLs  (includes/assets.php)
 * T1 owns this file.
 *
 *   <link rel="stylesheet" href="<?= sdAsset('/assets/css/home.css') ?>">
 *   → /assets/css/home.css?v=3f9a1c2e
 *
 * WHY: .htaccess serves CSS/JS with "Cache-Control: max-age=31536000,
 * immutable", so a file's URL MUST change whenever its contents change.
 * The old cache-buster was ?v=date('Ymd'). Any file deployed twice on the
 * same day kept the same URL, and browsers, LiteSpeed Cache or Cloudflare
 * went on serving the old copy for up to a year. That is exactly what broke
 * the homepage (new markup, old home.css).
 *
 * The version is derived from the file's modification time + size, so it
 * changes automatically on every upload. No manual bumping, ever.
 * Result is memoised per request; cost is one stat() per asset.
 */

declare(strict_types=1);

// The latin fonts the public layout preloads (assets/fonts/site/, declared in assets/css/fonts.css). Change these with
// the file names when a font is replaced.
if (!defined('SD_FONT_DM_SANS')) {
    define('SD_FONT_DM_SANS', 'dm-sans-latin-opsz-normal.6c1e9610.woff2');
    define('SD_FONT_SORA',    'sora-latin-wght-normal.0d0e5e4d.woff2');
}

if (!function_exists('sdAsset')) {

    function sdAsset(string $path): string
    {
        static $memo = [];
        if (isset($memo[$path])) {
            return $memo[$path];
        }

        $clean = '/' . ltrim(strtok($path, '?') ?: $path, '/');
        $file  = dirname(__DIR__) . $clean;

        if (is_file($file)) {
            $stat    = @stat($file);
            $version = $stat ? substr(md5($stat['mtime'] . '-' . $stat['size']), 0, 8) : date('YmdHi');
        } else {
            // Missing file: still emit a URL (so the 404 is visible in DevTools)
            // but never a stable one that could get cached.
            $version = 'missing-' . date('YmdHi');
        }

        return $memo[$path] = htmlspecialchars($clean . '?v=' . $version, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('sdCssBundle')) {

    /**
     * One stylesheet instead of many (Dec 2026 speed audit, finding 6). Each layout used to block the first paint on
     * 6–8 separate CSS files; this joins a layout's shared files, in order, into one file and returns its <link>.
     *
     *   <?= sdCssBundle('public', ['/assets/css/fonts.css', '/assets/css/global.css', …]) ?>
     *   → <link rel="stylesheet" href="/assets/css/_bundle-public-3f9a1c2e.css?v=3f9a1c2e">
     *
     * The joined file is written next to the sources (assets/css/, so their url(...) paths still work) the first time
     * a page asks for it after any source changes: its name carries a hash of every source's path, time and size, so
     * an upload makes a new bundle and no browser keeps the old one. Writing a new bundle deletes the same name's
     * bundles that are over a day old. Bundles are build output: never edit or upload them (.gitignore has _bundle-*).
     *
     * If the folder can't be written (or a source isn't a plain file in assets/css/), it returns the separate
     * <link>s as before, so a page never loses its styles. Page-specific stylesheets stay separate.
     *
     * @param list<string> $paths site-root paths of files in /assets/css/, in cascade order
     */
    function sdCssBundle(string $name, array $paths): string
    {
        $root  = dirname(__DIR__);
        $dir   = $root . '/assets/css/';
        $links = static fn (): string => implode("\n  ", array_map(
            static fn (string $p): string => '<link rel="stylesheet" href="' . sdAsset($p) . '">', $paths));

        $sig = $name;
        foreach ($paths as $p) {
            $file = $root . $p;
            if (!preg_match('#^/assets/css/[A-Za-z0-9_.-]+\.css$#', $p) || !is_file($file)) {
                return $links();
            }
            $st   = @stat($file);
            $sig .= '|' . $p . ':' . ($st ? $st['mtime'] . '-' . $st['size'] : '?');
        }
        $hash   = substr(md5($sig), 0, 8);
        $slug   = preg_replace('/[^a-z0-9-]/', '', strtolower($name)) ?: 'site';
        $bundle = "_bundle-{$slug}-{$hash}.css";

        if (!is_file($dir . $bundle)) {
            if (!is_writable($dir)) {
                return $links();
            }
            $css = '/* SalesDesk CSS bundle "' . $slug . '" — build output of sdCssBundle() (includes/assets.php). Do not edit. */' . "\n";
            foreach ($paths as $p) {
                $src = (string) @file_get_contents($root . $p);
                $src = preg_replace('/^\xEF\xBB\xBF|@charset\s+"[^"]*";/i', '', $src);   // BOMs and @charset only lead a file
                $css .= "\n/* ── {$p} ── */\n" . trim((string) $src) . "\n";
            }
            $tmp = $dir . $bundle . '.' . getmypid() . '.tmp';
            if (@file_put_contents($tmp, $css) === false || !@rename($tmp, $dir . $bundle)) {
                @unlink($tmp);
                return $links();
            }
            foreach (glob($dir . "_bundle-{$slug}-*.css") ?: [] as $old) {   // this name's bundles only, over a day old
                if (basename($old) !== $bundle && preg_match('/^_bundle-' . $slug . '-[0-9a-f]{8}\.css$/', basename($old))
                    && @filemtime($old) < time() - 86400) {
                    @unlink($old);
                }
            }
        }
        return '<link rel="stylesheet" href="/assets/css/' . $bundle . '?v=' . $hash . '">';
    }
}
