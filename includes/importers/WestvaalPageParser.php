<?php
/**
 * SalesDesk — reads Westvaal Motor Group's public stock pages (www.westvaal.co.za, NetDirector / Keyloop platform).
 *
 * Pure parsing: no network, no database. includes/westvaal.php fetches the pages and stores what this returns.
 * Built and checked against the live site on 29 Nov 2026 (see docs/decisions/brand-importers.md).
 *
 * TWO PAGE TYPES
 *   1. Stock-list pages: /used-cars/?page=N and /demo-cars/?page=N. The server sends the first 24 cars of each page
 *      as schema.org data (<script type="application/ld+json">, an OfferCatalog of Offers, each with a Car). That gives
 *      the stock id (start of the car's address), price, year, make, model, mileage, fuel, doors, colour, engine and
 *      the description. It does NOT say which branch the car is at. (The cars the browser shows after "Load more"
 *      come from a search service the site's own code calls with a key; we deliberately don't use it.)
 *   2. A car's own page: /used-cars/<stockId>-<slug>/ (or /demo-cars/…). This has the branch, as a NetDirector
 *      location id in the enquiry link (?location=<40 hex>) and as a name, plus the spec cells (div.cell.<name> >
 *      span.value), the features list (.generated-spec .item) and the full photo gallery. The gallery photos are
 *      served through images.netdirector.auto/<base64 JSON {"key": "...", "bucket": "..."}>; we decode that to the
 *      original-size photo in the public bucket (https://s3-eu-west-1.amazonaws.com/<bucket>/<key>), which loads
 *      without a referrer. The page also shows "You may also like" cars, so only photos whose file name starts with
 *      this car's own photo prefix are kept.
 */

declare(strict_types=1);

final class WestvaalPageParser
{
    public const SITE = 'https://www.westvaal.co.za';

    /** Stock lists we read: listing key => path. Used and demo only (decided by Sfiso, 29 Nov 2026). */
    public const LISTINGS = [
        'used' => '/used-cars/',
        'demo' => '/demo-cars/',
    ];

    /**
     * Cars on one stock-list page.
     * @return list<array<string, mixed>> rows keyed like the westvaal_stock columns
     */
    public static function parseListing(string $html, string $listing): array
    {
        $out = [];
        foreach (self::ldGraphNodes($html) as $node) {
            if (($node['@type'] ?? '') !== 'OfferCatalog' || !is_array($node['itemListElement'] ?? null)) {
                continue;
            }
            foreach ($node['itemListElement'] as $offer) {
                $row = self::rowFromOffer(is_array($offer) ? $offer : [], $listing);
                if ($row !== null) {
                    $out[$row['stock_id']] = $row;
                }
            }
        }
        return array_values($out);
    }

    /**
     * One car's own page.
     * @return array<string, mixed> branch_hash, branch_name and whatever details the page has (missing = null).
     *         'ok' is false when the page doesn't look like a Westvaal car page at all.
     */
    public static function parseDetail(string $html, string $url = ''): array
    {
        $r = [
            'ok' => false, 'stock_id' => self::stockIdFromUrl($url), 'branch_hash' => null, 'branch_name' => null,
            'branch_address' => null,
            'name' => null, 'make' => null, 'model' => null, 'variant' => null, 'year' => null, 'price' => null,
            'mileage' => null, 'colour' => null, 'fuel_type' => null, 'transmission' => null, 'body_type' => null,
            'engine_cc' => null, 'doors' => null, 'description' => null, 'features' => [], 'image_urls' => [],
        ];

        // schema.org first: it's the steadiest part of the page.
        $cover = null;
        foreach (self::ldGraphNodes($html) as $node) {
            $type = $node['@type'] ?? '';
            if ($type === 'Offer' && is_array($node['itemOffered'] ?? null)) {
                $r = array_merge($r, self::carFields($node['itemOffered']));
                $r['price'] = self::parseRand((string) ($node['price'] ?? '')) ?? $r['price'];
                $r['ok'] = true;
            } elseif ($type === 'ImageObject' && !empty($node['contentUrl']) && $cover === null) {
                $cover = (string) $node['contentUrl'];
            }
        }

        $prev = libxml_use_internal_errors(true);
        $doc  = new DOMDocument();
        $loaded = $html !== '' && $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$loaded) {
            return $r;
        }
        $xp = new DOMXPath($doc);

        // Branch: the NetDirector location id. Every car page puts it in the <body> class ("location-<id>") and on
        // the phone widget (data-location-hash); used-car pages also have it in the enquiry link. Demo pages have
        // no enquiry link, so the body class comes first.
        foreach (['/<body[^>]*\bclass="[^"]*\blocation-([0-9a-f]{40})\b/i', '/\bdata-location-hash="([0-9a-f]{40})"/i',
                  '/[?&]location=([0-9a-f]{40})\b/i'] as $re) {
            if (preg_match($re, $html, $m)) {
                $r['branch_hash'] = strtolower($m[1]);
                break;
            }
        }
        $name = self::text($xp, "//div[contains(concat(' ', normalize-space(@class), ' '), ' location-address ')]//h3");
        if ($name === '') {
            $name = self::text($xp, "//div[contains(concat(' ', normalize-space(@class), ' '), ' location-name ')]");
        }
        $name = trim((string) preg_replace('/^\s*located at\s*[-:–]\s*/i', '', $name));
        $r['branch_name'] = $name !== '' ? mb_substr($name, 0, 150) : null;
        $r['branch_address'] = self::branchAddress($xp);

        // Title: <span class="year|make|model|variant">.
        foreach (['year', 'make', 'model', 'variant'] as $part) {
            $t = self::text($xp, "//div[contains(concat(' ', normalize-space(@class), ' '), ' vehicle-title ')]//span[contains(concat(' ', normalize-space(@class), ' '), ' {$part} ')]");
            if ($t === '') {
                continue;
            }
            if (strcasecmp($t, 'N/A') === 0) {
                continue;
            }
            if ($part === 'year') {
                $r['year'] = $r['year'] ?? self::parseYear($t);
            } elseif ($r[$part] === null || $part === 'variant') {
                $r[$part] = mb_substr($t, 0, $part === 'variant' ? 150 : 100);
            }
        }
        if ($r['price'] === null) {
            $p = self::text($xp, "//div[contains(concat(' ', normalize-space(@class), ' '), ' price-now ')]//span[contains(concat(' ', normalize-space(@class), ' '), ' value ')]");
            $r['price'] = self::parseRand($p);
        }

        // Spec cells: <div class="cell mileage"><span class="label">…</span><span class="value mileage">…</span></div>.
        $cells = [];
        foreach ($xp->query("//div[contains(concat(' ', normalize-space(@class), ' '), ' cell ')]") ?: [] as $cell) {
            /** @var DOMElement $cell */
            $classes = preg_split('/\s+/', trim($cell->getAttribute('class'))) ?: [];
            $key     = $classes[1] ?? '';
            $val     = self::text($xp, ".//span[contains(concat(' ', normalize-space(@class), ' '), ' value ')]", $cell);
            if ($key !== '' && $val !== '' && !isset($cells[$key]) && strcasecmp($val, 'N/A') !== 0) {
                $cells[$key] = $val;
            }
        }
        if (isset($cells['mileage'])) {
            $r['mileage'] = self::parseInt($cells['mileage']) ?? $r['mileage'];
        }
        if (isset($cells['transmission'])) {
            $r['transmission'] = $cells['transmission'];
        }
        if (isset($cells['fuel-type'])) {
            $r['fuel_type'] = $cells['fuel-type'];
        }
        $colour = $cells['colour'] ?? $cells['exterior-colour'] ?? null;
        if ($colour !== null && $r['colour'] === null) {
            $r['colour'] = mb_substr($colour, 0, 60);
        }
        if (isset($cells['bodystyle'])) {
            $r['body_type'] = mb_substr($cells['bodystyle'], 0, 60);
        }
        if (isset($cells['doors'])) {
            $r['doors'] = self::parseSmall($cells['doors']) ?? $r['doors'];
        }
        if (isset($cells['engine-size'])) {
            $r['engine_cc'] = self::parseEngineCc($cells['engine-size']) ?? $r['engine_cc'];
        }
        if ($r['year'] === null && isset($cells['reg-year'])) {
            $r['year'] = self::parseYear($cells['reg-year']);
        }

        // Features (the "Additional Features" list).
        $features = [];
        foreach ($xp->query("//div[contains(concat(' ', normalize-space(@class), ' '), ' generated-spec ')]//div[contains(concat(' ', normalize-space(@class), ' '), ' item ')]") ?: [] as $item) {
            $f = trim((string) preg_replace('/\s+/u', ' ', $item->textContent));
            if ($f !== '' && mb_strlen($f) <= 120) {
                $features[$f] = true;
            }
        }
        $r['features'] = array_keys($features);

        // Description on the page (the schema.org one is the same text; keep whichever is longer).
        $desc = self::text($xp, "//div[contains(concat(' ', normalize-space(@class), ' '), ' description-text ')]", null, true);
        if ($desc !== '' && mb_strlen($desc) > mb_strlen((string) $r['description'])) {
            $r['description'] = $desc;
        }

        $r['image_urls'] = self::galleryImages($html, $cover);
        if ($r['image_urls'] === [] && $cover !== null) {
            $r['image_urls'] = [self::originalPhoto($cover)];
        }
        if ($r['branch_hash'] !== null || $r['make'] !== null) {
            $r['ok'] = true;
        }
        return $r;
    }

    /**
     * The car's own photos, original size, in page order. Photos of other cars on the page ("You may also like")
     * are dropped by matching this car's file-name prefix (e.g. "1411387_JKS993FS_").
     * @return list<string>
     */
    public static function galleryImages(string $html, ?string $coverUrl): array
    {
        $flat = str_replace('\\/', '/', $html);
        if (!preg_match_all('#images\.netdirector\.auto/([A-Za-z0-9_\-+/=]{40,})#', $flat, $m)) {
            return [];
        }
        $photos = [];   // key => url
        foreach ($m[1] as $token) {
            $json = base64_decode(strtr($token, '-_', '+/'), false);
            $obj  = $json !== false ? json_decode($json, true) : null;
            $key  = is_array($obj) ? (string) ($obj['key'] ?? '') : '';
            $bkt  = is_array($obj) ? (string) ($obj['bucket'] ?? '') : '';
            if ($key === '' || $bkt === '' || !str_starts_with($key, 'ndstock/images/stock/')
                || !preg_match('/^[a-z0-9.\-]{3,63}$/', $bkt) || !preg_match('#^[A-Za-z0-9_./\-]+\.(?:jpe?g|png|webp)$#i', $key)) {
                continue;
            }
            $photos[$key] ??= 'https://s3-eu-west-1.amazonaws.com/' . $bkt . '/' . $key;
        }
        if ($photos === []) {
            return [];
        }

        $prefix = self::photoPrefix($coverUrl !== null ? (string) parse_url($coverUrl, PHP_URL_PATH) : (string) array_key_first($photos));
        $own    = [];
        foreach ($photos as $key => $url) {
            if ($prefix === null || str_starts_with(basename($key), $prefix)) {
                $own[self::photoNumber($key)] = $url;
            }
        }
        ksort($own);
        return array_values($own);
    }

    /** Drop lines that send the buyer straight to the dealership (phone numbers, email, "ask for …"). */
    public static function cleanDescription(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }
        $text  = html_entity_decode(str_replace(["\r\n", "\r"], "\n", $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            $l = trim($line);
            if ($l !== '' && (
                preg_match('/(?:\+27|\b0)[\s\-]?\d{2}[\s\-]?\d{3}[\s\-]?\d{4}\b/', $l)
                || preg_match('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $l)
                || preg_match('/\bask for\b|\bcontact (?:us|me)\b|^call\b|\bwhats ?app\b/i', $l)
            )) {
                continue;
            }
            $lines[] = $l;
        }
        $clean = trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
        return $clean !== '' ? $clean : null;
    }

    public static function stockIdFromUrl(string $url): ?string
    {
        return preg_match('~/(?:used|demo)-cars/(\d{5,18})-[^/?#]+/?(?:[?#].*)?$~', $url, $m) ? $m[1] : null;
    }

    /** Is this one of the car-page addresses we read (on the Westvaal site, used or demo)? */
    public static function isCarUrl(string $url): bool
    {
        return str_starts_with($url, self::SITE . '/') && self::stockIdFromUrl($url) !== null;
    }

    /** "R 89 900,00" / "R 229 900" / "229900" → 89900.0. */
    public static function parseRand(string $raw): ?float
    {
        $s = preg_replace('/[^0-9,.]/', '', html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '';
        if ($s === '') {
            return null;
        }
        if (str_contains($s, ',')) {                       // SA format: comma is the decimal mark
            $s = str_replace('.', '', $s);
            $s = str_replace(',', '.', $s);
        }
        $v = (float) $s;
        return $v > 0 ? round($v, 2) : null;
    }

    // ── internals ──

    /** @return list<array> every node in every ld+json block (top level and @graph). */
    private static function ldGraphNodes(string $html): array
    {
        $nodes = [];
        if (!preg_match_all('#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $m)) {
            return [];
        }
        foreach ($m[1] as $json) {
            $data = json_decode(trim($json), true);
            if (!is_array($data)) {
                continue;
            }
            $list = isset($data['@graph']) && is_array($data['@graph']) ? $data['@graph'] : [$data];
            foreach ($list as $n) {
                if (is_array($n)) {
                    $nodes[] = $n;
                }
            }
        }
        return $nodes;
    }

    private static function rowFromOffer(array $offer, string $listing): ?array
    {
        $url = (string) ($offer['url'] ?? '');
        $id  = self::stockIdFromUrl($url);
        if ($id === null || !self::isCarUrl($url) || !is_array($offer['itemOffered'] ?? null)) {
            return null;
        }
        return ['stock_id' => $id, 'listing' => $listing, 'url' => mb_substr($url, 0, 500),
                'price' => self::parseRand((string) ($offer['price'] ?? ''))] + self::carFields($offer['itemOffered']);
    }

    /** Fields from a schema.org Car node. */
    private static function carFields(array $car): array
    {
        $na    = static fn(string $v): string => strcasecmp($v, 'N/A') === 0 ? '' : $v;
        $name  = trim((string) ($car['name'] ?? ''));
        $make  = $na(trim((string) ($car['brand'] ?? '')));
        $model = trim((string) ($car['model'] ?? ''));
        // The name is "<make> <model> <variant>"; the variant is what's left.
        $variant = $name;
        foreach ([$make, $model] as $lead) {
            if ($lead !== '' && stripos($variant, $lead) === 0) {
                $variant = ltrim(substr($variant, strlen($lead)));
            }
        }
        // Some cars have no model on the site ("MG N/A MG3 1.5 COMFORT"): use the variant's first word ("MG3").
        $model = $na($model);
        if ($model === '' && $variant !== '' && $variant !== $name) {
            $model = (string) strtok($variant, ' ');
        }
        $trans = trim((string) ($car['vehicleTransmission'] ?? ''));
        $fuel  = trim((string) ($car['fuelType'] ?? ''));
        return [
            'name'         => $name !== '' ? mb_substr($name, 0, 255) : null,
            'make'         => $make !== '' ? mb_substr($make, 0, 80) : null,
            'model'        => $model !== '' ? mb_substr($model, 0, 100) : null,
            'variant'      => $variant !== '' && $variant !== $name ? mb_substr($variant, 0, 150) : null,
            'year'         => self::parseYear((string) ($car['productionDate'] ?? '')),
            'mileage'      => self::parseInt((string) ($car['mileageFromOdometer'] ?? '')),
            'colour'       => trim((string) ($car['color'] ?? '')) !== '' ? mb_substr(trim((string) $car['color']), 0, 60) : null,
            'fuel_type'    => $fuel !== '' && strcasecmp($fuel, 'N/A') !== 0 ? $fuel : null,
            'transmission' => $trans !== '' && strcasecmp($trans, 'N/A') !== 0 ? $trans : null,
            'doors'        => self::parseSmall((string) ($car['numberOfDoors'] ?? '')),
            'engine_cc'    => self::parseEngineCc((string) ($car['vehicleEngine'] ?? '')),
            'description'  => trim((string) ($car['vehicleConfiguration'] ?? '')) !== ''
                ? html_entity_decode(trim((string) $car['vehicleConfiguration']), ENT_QUOTES | ENT_HTML5, 'UTF-8') : null,
        ];
    }

    /** South Africa's provinces, as SalesDesk stores them (SD_PROVINCES). */
    private const PROVINCES = ['Eastern Cape', 'Free State', 'Gauteng', 'KwaZulu-Natal', 'Limpopo', 'Mpumalanga',
        'North West', 'Northern Cape', 'Western Cape'];

    /**
     * The branch address block on used-car pages: <div class="location-address"> … <span class="address-line1|line2|
     * city|county|postcode">. Demo pages don't have it. The site's fields drift (a town in "county", a postcode in
     * "line2"), so a province is only kept when it is one, and a 4-digit line is taken as the postcode.
     * @return array{street_line1:?string, suburb:?string, city:?string, province:?string, postal_code:?string}|null
     */
    public static function branchAddress(DOMXPath $xp): ?array
    {
        $block = $xp->query("//div[contains(concat(' ', normalize-space(@class), ' '), ' location-address ')]//*[contains(concat(' ', normalize-space(@class), ' '), ' address ')]");
        if (!$block || $block->length === 0) {
            return null;
        }
        $get = static function (string $part) use ($xp, $block): ?string {
            $t = self::text($xp, ".//span[contains(concat(' ', normalize-space(@class), ' '), ' address-{$part} ')]", $block->item(0));
            $t = trim((string) preg_replace('/[\s,]+$/u', '', $t));
            return $t !== '' ? mb_substr($t, 0, 120) : null;
        };
        $a = ['street_line1' => $get('line1'), 'suburb' => $get('line2'), 'city' => $get('city'), 'province' => null,
              'postal_code' => $get('postcode')];
        $county = $get('county');
        foreach ([$county, $a['city']] as $p) {
            foreach (self::PROVINCES as $prov) {
                if ($p !== null && strcasecmp($p, $prov) === 0) {
                    $a['province'] = $prov;
                }
            }
        }
        if ($a['city'] !== null && $a['province'] !== null && strcasecmp($a['city'], $a['province']) === 0) {
            $a['city'] = $a['suburb'];          // "45 High Street, Worcester, Western Cape": town sat in line2
            $a['suburb'] = null;
        }
        if ($a['postal_code'] === null && $a['suburb'] !== null && preg_match('/^\d{4}$/', $a['suburb'])) {
            $a['postal_code'] = $a['suburb'];
            $a['suburb'] = null;
        }
        if ($a['postal_code'] !== null && !preg_match('/^\d{4}$/', $a['postal_code'])) {
            $a['postal_code'] = null;
        }
        return ($a['street_line1'] !== null || $a['city'] !== null) ? $a : null;
    }

    private static function text(DOMXPath $xp, string $query, ?DOMNode $ctx = null, bool $keepLines = false): string
    {
        $n = $xp->query($query, $ctx);
        if (!$n || $n->length === 0) {
            return '';
        }
        $t = str_replace("\xC2\xA0", ' ', $n->item(0)->textContent);
        return $keepLines
            ? trim((string) preg_replace('/[ \t]+/u', ' ', $t))
            : trim((string) preg_replace('/\s+/u', ' ', $t));
    }

    private static function parseYear(string $raw): ?int
    {
        if (!preg_match('/\b(19[89]\d|20\d\d)\b/', $raw, $m)) {
            return null;
        }
        $y = (int) $m[1];
        return $y <= (int) date('Y') + 1 ? $y : null;
    }

    private static function parseInt(string $raw): ?int
    {
        $d = preg_replace('/\D/', '', $raw) ?? '';
        return $d !== '' && strlen($d) <= 9 ? (int) $d : null;
    }

    private static function parseSmall(string $raw): ?int
    {
        $v = preg_match('/\d+/', $raw, $m) ? (int) $m[0] : null;
        return $v !== null && $v > 0 && $v < 20 ? $v : null;
    }

    /** "2,4l" / "1,2 l" / "1 l" / "1998cc" → cc. */
    private static function parseEngineCc(string $raw): ?int
    {
        $s = strtolower(str_replace(',', '.', trim($raw)));
        if (preg_match('/^(\d{3,4})\s*cc/', $s, $m)) {
            return (int) $m[1];
        }
        if (preg_match('/^(\d{1,2}(?:\.\d{1,2})?)\s*l/', $s, $m)) {
            $cc = (int) round((float) $m[1] * 1000);
            return $cc >= 500 && $cc <= 9000 ? $cc : null;
        }
        return null;
    }

    /** The listing's cover photo address → the plain original (no ?last_modified). */
    private static function originalPhoto(string $url): string
    {
        $url = (string) preg_replace('/\?.*$/', '', $url);
        return str_starts_with($url, '//') ? 'https:' . $url : $url;
    }

    /** "…/1411387_JKS993FS_1.jpg" → "1411387_JKS993FS_". */
    private static function photoPrefix(string $path): ?string
    {
        return preg_match('/^(.+_)\d+\.(?:jpe?g|png|webp)$/i', basename($path), $m) ? $m[1] : null;
    }

    private static function photoNumber(string $key): int
    {
        return preg_match('/_(\d+)\.(?:jpe?g|png|webp)$/i', $key, $m) ? (int) $m[1] : PHP_INT_MAX;
    }
}
