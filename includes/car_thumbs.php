<?php
/**
 * SalesDesk — small photos for car cards (Dec 2026 front-end audit, finding 2).
 *
 * Decided by Sfiso, 2 Dec 2026: thumbnails only for photos uploaded by hand (dealers and sales execs, through
 * sdCarSaveUploads() in includes/car_listing.php). Imported photos (CSV and website imports) and photos linked
 * from Motus / Westvaal stay as they are.
 *
 *   /uploads/cars/<uuid>.jpg   the photo as uploaded (the car page gallery uses it)
 *   /uploads/cars/thumbs/<uuid>.webp   640 px wide WebP for cards and lists (desk directory, browse, home,
 *                                      desks, Marketplace, dealer and exec Inventory)
 *
 * sdCarThumbUrl() gives the thumbnail when it exists and the photo otherwise, so a card never breaks.
 * Photos uploaded before thumbnails existed get them from the "Photo thumbnails" scheduled job (Admin →
 * Scheduled jobs → Run now; it also runs nightly and picks up any upload whose thumbnail failed).
 */

declare(strict_types=1);

const SD_THUMB_WIDTH   = 640;   // cards are ~300 CSS px wide; 640 stays sharp on phone screens
const SD_THUMB_QUALITY = 72;
const SD_THUMB_URL_DIR = '/uploads/cars/';

/** Where uploaded car photos live on disk. */
function sdCarUploadsDir(): string
{
    return (defined('UPLOADS_PATH') ? UPLOADS_PATH : dirname(__DIR__) . '/uploads') . '/cars/';
}

/** The thumbnail's path on disk for an uploaded photo's URL, or null for any other photo. */
function sdCarThumbPath(string $url): ?string
{
    if (!str_starts_with($url, SD_THUMB_URL_DIR)) {
        return null;
    }
    // Hand uploads sit straight in /uploads/cars/; photos the importers re-host sit in /uploads/cars/<car uuid>/ and
    // keep their full size (Sfiso, 2 Dec 2026: thumbnails only for uploads).
    $name = substr($url, strlen(SD_THUMB_URL_DIR));
    if (!preg_match('/^[A-Za-z0-9_-]+\.(jpe?g|png|webp)$/i', $name)) {
        return null;
    }
    return sdCarUploadsDir() . 'thumbs/' . pathinfo($name, PATHINFO_FILENAME) . '.webp';
}

/** The photo to show on a card: the thumbnail of an uploaded photo when it exists, else the photo itself. */
function sdCarThumbUrl(?string $url): ?string
{
    if ($url === null || $url === '') {
        return $url;
    }
    $path = sdCarThumbPath($url);
    if ($path !== null && is_file($path)) {
        return SD_THUMB_URL_DIR . 'thumbs/' . basename($path);
    }
    return $url;
}

/**
 * Make the thumbnail for a photo on disk. Returns true when one exists afterwards. Never throws: a photo without a
 * thumbnail still shows (full size).
 */
function sdMakeCarThumb(string $srcPath): bool
{
    try {
        if (!function_exists('imagewebp') || !is_file($srcPath)) {
            return false;
        }
        $dest = sdCarUploadsDir() . 'thumbs/' . pathinfo($srcPath, PATHINFO_FILENAME) . '.webp';
        if (is_file($dest)) {
            return true;
        }
        $info = @getimagesize($srcPath);
        if (!$info || $info[0] < 1 || $info[1] < 1) {
            return false;
        }
        if ($info[0] * $info[1] > 40_000_000) {   // > 40 MP would need too much memory on shared hosting
            return false;
        }
        $img = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($srcPath),
            IMAGETYPE_PNG  => @imagecreatefrompng($srcPath),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($srcPath) : false,
            default        => false,
        };
        if (!$img) {
            return false;
        }
        if ($info[2] === IMAGETYPE_JPEG) {
            $img = sdThumbApplyExifOrientation($img, $srcPath);   // phones store "rotate me" instead of rotating
        }
        $w = imagesx($img);
        $h = imagesy($img);
        if ($w > SD_THUMB_WIDTH) {
            $scaled = imagescale($img, SD_THUMB_WIDTH, max(1, (int) round($h * SD_THUMB_WIDTH / $w)), IMG_BICUBIC);
            imagedestroy($img);
            if (!$scaled) {
                return false;
            }
            $img = $scaled;
        }
        if (!is_dir(dirname($dest))) {
            @mkdir(dirname($dest), 0755, true);
        }
        $tmp = $dest . '.tmp';
        $ok  = imagewebp($img, $tmp, SD_THUMB_QUALITY) && @rename($tmp, $dest);
        imagedestroy($img);
        if (!$ok) {
            @unlink($tmp);
        }
        return $ok;
    } catch (Throwable $e) {
        error_log('[SalesDesk car thumbs] ' . basename($srcPath) . ': ' . $e->getMessage());
        return false;
    }
}

/** Turn a JPEG the way its EXIF orientation says (browsers do this for the full photo). */
function sdThumbApplyExifOrientation(GdImage $img, string $path): GdImage
{
    if (!function_exists('exif_read_data')) {
        return $img;
    }
    $exif = @exif_read_data($path);
    $o    = (int) ($exif['Orientation'] ?? 1);
    $out  = match ($o) {
        3       => imagerotate($img, 180, 0),
        6       => imagerotate($img, -90, 0),
        8       => imagerotate($img, 90, 0),
        default => $img,
    };
    if ($out && $out !== $img) {
        imagedestroy($img);
        return $out;
    }
    return $img;
}

/**
 * Scheduled job "Photo thumbnails": makes the missing thumbnails for uploaded photos, oldest first, for up to
 * $seconds so it fits a shared host's limits. Run again until it reports none left.
 *
 * @return list<string> log lines
 */
function sdCarThumbsBackfill(float $seconds = 50.0): array
{
    $dir = sdCarUploadsDir();
    if (!is_dir($dir)) {
        return ['No uploaded photos yet.'];
    }
    if (!function_exists('imagewebp')) {
        return ['This server’s PHP can’t write WebP images (GD without WebP), so no thumbnails were made.'];
    }
    // Hand uploads only: files straight in /uploads/cars/ (importers re-host into /uploads/cars/<car uuid>/).
    $files = array_values(array_filter(glob($dir . '*') ?: [], static fn (string $f): bool
        => is_file($f) && preg_match('/\.(jpe?g|png|webp)$/i', $f) === 1));
    $todo  = array_values(array_filter($files, static fn (string $f): bool
        => !is_file($dir . 'thumbs/' . pathinfo($f, PATHINFO_FILENAME) . '.webp')));
    usort($todo, static fn (string $a, string $b): int => filemtime($a) <=> filemtime($b));
    $start = microtime(true);
    $made  = 0;
    $failed = 0;
    foreach ($todo as $f) {
        if (microtime(true) - $start > $seconds) {
            break;
        }
        sdMakeCarThumb($f) ? $made++ : $failed++;
    }
    $left = count($todo) - $made - $failed;
    return [
        count($files) . ' uploaded photos; ' . (count($files) - count($todo)) . ' already had thumbnails.',
        "Made {$made} thumbnails" . ($failed ? ", {$failed} couldn’t be made (they keep showing full size)" : '') . '.',
        $left > 0 ? "{$left} still to do: run the job again." : 'Every uploaded photo has a thumbnail.',
    ];
}
