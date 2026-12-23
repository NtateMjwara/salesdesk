<?php
/**
 * SalesDesk — buyer search (buyer experience phase 2: Discover).
 *
 * Turns what a South African buyer types into the filters the browse pages already have:
 *
 *   "diesel bakkie under 300k"        → Bakkie, Diesel, up to R300 000
 *   "toyta hilix double cab 4x4 auto" → Toyota Hilux, double cab, 4x4, automatic (typos fixed)
 *   "polo vivo 2018 jhb"              → Volkswagen Polo Vivo, 2018, Gauteng
 *   "cheap suv in durban"             → SUV, KwaZulu-Natal, cheapest first
 *   "bmw 320i m sport"                → BMW 3 Series, and the words "320i" and "m sport" in the car's name
 *
 * Built on the vehicle vocabulary (includes/vehicle_vocab.php, 0033). Words it doesn't understand stay as
 * text, matched against the make, model and variant (every word must appear).
 *
 * How the pages use it:
 *   - Browse pages (/cars-for-sale/, a desk) send a typed search to sdSearchRedirectUrl(): the words it
 *     understood become ordinary filters in the address (so the sidebar, the chips and sharing all work),
 *     and only the leftover words stay in q.
 *   - The live count (api/cars/search.php) and the suggestions (api/cars/suggest.php) use sdSearchParse()
 *     and sdSearchWhere() directly.
 *
 * Search-only filters (besides the existing ones): model, gearbox (auto | manual: an automatic is any of
 * Automatic, DSG, CVT, Semi-Automatic), drive (4x4: four- or all-wheel drive, or "4x4" in the car's name,
 * since many feeds leave drivetrain empty) and cab (single | double | extended, bakkies).
 */

require_once __DIR__ . '/vehicle_vocab.php';
require_once __DIR__ . '/vehicle_taxonomy.php';   // body type phrases ("SUVs", "bakkies")

const SD_SEARCH_GEARBOX = ['auto' => ['Automatic', 'DSG', 'CVT', 'Semi-Automatic'], 'manual' => ['Manual']];
const SD_SEARCH_CABS    = ['single' => 'Single cab', 'double' => 'Double cab', 'extended' => 'Extended cab'];
const SD_SEARCH_CAB_LIKE = [
    'single'   => ['%single cab%', '%s/cab%', '%s/c %', '%singlecab%', '% sc %', '% sc'],
    'double'   => ['%double cab%', '%d/cab%', '%d/c %', '%doublecab%', '%dcab%', '% dc %', '% dc'],
    'extended' => ['%extended cab%', '%e/cab%', '%super cab%', '%supercab%', '%king cab%', '%club cab%', '%xtra cab%', '%ext cab%', '%x-cab%'],
];

/** Words and phrases the parser understands besides makes and models: phrase => [kind, value]. */
function sdSearchDictionary(): array
{
    static $d = null;
    if ($d !== null) {
        return $d;
    }
    $d = [];
    $put = static function (string $kind, $value, array $phrases) use (&$d): void {
        foreach ($phrases as $p) {
            $d[$p] = [$kind, $value];
        }
    };
    $put('condition', 'new', ['new', 'brand new']);
    $put('condition', 'demo', ['demo', 'demos', 'demonstrator']);
    $put('condition', 'used', ['used', 'pre owned', 'preowned', 'pre-owned', 'second hand', 'secondhand', 'second-hand', '2nd hand']);

    $put('fuel', 'Diesel', ['diesel', 'diesels']);
    $put('fuel', 'Petrol', ['petrol', 'gasoline']);
    $put('fuel', 'Electric', ['electric', 'ev', 'evs', 'battery electric', 'electric car', 'electric cars']);
    $put('fuel', 'Hybrid', ['hybrid', 'hybrids']);
    $put('fuel', 'Plug-in Hybrid (PHEV)', ['plug in hybrid', 'plug-in hybrid', 'phev', 'plugin hybrid']);

    $put('gearbox', 'auto', ['auto', 'autos', 'automatic', 'automatics', 'auto box', 'self shifter']);
    $put('gearbox', 'manual', ['manual', 'manuals', 'stick', 'stick shift', 'gear stick']);
    $put('transmission', 'DSG', ['dsg']);
    $put('transmission', 'CVT', ['cvt']);

    $put('drive', '4x4', ['4x4', '4x4s', '4wd', '4×4', 'four wheel drive', 'four-wheel drive', '4 wheel drive']);
    $put('drivetrain', 'AWD', ['awd', 'all wheel drive', 'all-wheel drive']);
    $put('drivetrain', 'RWD', ['rwd', 'rear wheel drive']);
    $put('drivetrain', 'FWD', ['fwd', 'front wheel drive']);

    $put('cab', 'double', ['double cab', 'double-cab', 'doublecab', 'd/cab', 'dcab', 'd/c', 'dc']);
    $put('cab', 'single', ['single cab', 'single-cab', 'singlecab', 's/cab', 's/c', 'sc']);
    $put('cab', 'extended', ['extended cab', 'super cab', 'supercab', 'king cab', 'club cab', 'xtra cab', 'e/cab', 'ext cab']);

    // Body types: the vocabulary's aliases, plus the plurals and slang buyers type.
    $data = require SD_VOCAB_FILE;
    foreach ($data['body_types'] as $body => $aliases) {
        foreach (array_merge([$body], $aliases) as $a) {
            $a = mb_strtolower($a, 'UTF-8');
            if (in_array($a, ['4x4', 'dc', 'sc', 'double cab', 'single cab', 'extended cab', 'super cab', 'king cab', 'club cab'], true)) {
                continue;   // handled as drive / cab above
            }
            $d[$a] ??= ['body', $body];
            $d[$a . 's'] ??= ['body', $body];
        }
    }
    $put('body', 'Bakkie', ['bakkies', 'bakky', 'bakkys', 'bakki', 'bakkie\'s', 'ldv', 'ldvs', 'pickups', 'pick ups', 'utes', 'van bakkie']);
    $put('body', 'SUV', ['suvs', 'sport utility vehicle', 'off-roader', 'offroader', 'off roader']);
    $put('body', 'Hatchback', ['hatches', 'hatchbacks', 'small car', 'small cars', 'city car', 'city cars']);
    $put('body', 'Minibus', ['kombi', 'kombis', 'taxis', 'minibuses', 'quantum taxi']);
    $put('body', 'MPV', ['7 seater', '7-seater', 'seven seater', 'family car', 'family cars', 'mpvs']);
    $put('body', 'Convertible', ['soft top', 'soft-top', 'drop top']);
    $put('body', 'Station Wagon', ['station wagons', 'wagons', 'estates']);
    $put('body', 'Van', ['panel vans', 'vans']);

    // Places: provinces, their short forms and the cities buyers name.
    $put('province', 'Gauteng', ['gauteng', 'gp', 'joburg', 'jozi', 'jhb', 'johannesburg', 'pretoria', 'pta', 'tshwane', 'sandton',
        'centurion', 'midrand', 'soweto', 'randburg', 'roodepoort', 'east rand', 'west rand', 'ekurhuleni', 'boksburg', 'benoni',
        'germiston', 'kempton park', 'alberton', 'vereeniging', 'vanderbijlpark', 'krugersdorp', 'fourways']);
    $put('province', 'Western Cape', ['western cape', 'wc', 'cape town', 'cpt', 'kaapstad', 'stellenbosch', 'paarl', 'bellville', 'george',
        'somerset west', 'durbanville', 'worcester', 'mossel bay', 'knysna']);
    $put('province', 'KwaZulu-Natal', ['kwazulu natal', 'kwazulu-natal', 'kzn', 'natal', 'durban', 'dbn', 'pietermaritzburg', 'pmb', 'umhlanga',
        'ballito', 'richards bay', 'newcastle', 'pinetown', 'westville']);
    $put('province', 'Eastern Cape', ['eastern cape', 'ec', 'port elizabeth', 'gqeberha', 'pe', 'east london', 'mthatha', 'umtata']);
    $put('province', 'Free State', ['free state', 'fs', 'bloemfontein', 'bloem', 'welkom']);
    $put('province', 'Limpopo', ['limpopo', 'polokwane', 'pietersburg', 'tzaneen', 'thohoyandou']);
    $put('province', 'Mpumalanga', ['mpumalanga', 'nelspruit', 'mbombela', 'witbank', 'emalahleni', 'secunda', 'middelburg']);
    $put('province', 'North West', ['north west', 'northwest', 'nw', 'rustenburg', 'potchefstroom', 'potch', 'mahikeng', 'mafikeng', 'klerksdorp', 'brits']);
    $put('province', 'Northern Cape', ['northern cape', 'nc', 'kimberley', 'upington']);

    $put('sort', 'price_asc', ['cheap', 'cheapest', 'cheapest first', 'affordable', 'budget', 'bargain', 'bargains', 'low price']);
    $put('sort', 'newest', ['newest', 'latest', 'just in', 'new arrivals']);
    $put('sort', 'mileage_asc', ['low mileage', 'low km', 'low kms', 'lowest mileage', 'lowest mileage first', 'low mileage cars']);

    foreach (['for', 'sale', 'for sale', 'a', 'an', 'the', 'in', 'near', 'around', 'with', 'and', 'or', 'of', 'to', 'at', 'cars', 'car',
              'vehicle', 'vehicles', 'i', 'want', 'need', 'looking', 'show', 'me', 'find', 'buy', 'any', 'some', 'please', 'model', 'models',
              'make', 'makes', 'south africa', 'sa', 'za'] as $w) {
        $d[$w] ??= ['stop', null];
    }
    return $d;
}

/** Lower-case, unify spellings of money and distance, and split into words. */
function sdSearchTidy(string $q): string
{
    $s = mb_strtolower(trim($q), 'UTF-8');
    $s = str_replace(['×', '–', '—', '’', '‘'], ['x', '-', '-', "'", "'"], $s);
    // "R300 000" / "300,000" / "R 300 000" → "r300000"
    for ($i = 0; $i < 3; $i++) {
        $s = preg_replace('/(\d)[\s,](\d{3})(?!\d)/', '$1$2', $s) ?? $s;
    }
    $s = preg_replace('/\br\s+(\d)/', 'r$1', $s) ?? $s;
    $s = preg_replace('/(\d)\s+(k|km|kms)\b/', '$1$2', $s) ?? $s;
    $s = preg_replace('/(\d)\s*(m|mil|million)\b/', '$1m', $s) ?? $s;
    return trim(preg_replace('/\s+/', ' ', $s) ?? $s);
}

/** A money amount ("300k", "r250000", "1.2m") in rand, or null if it isn't one. Bare numbers count from 10 000. */
function sdSearchMoney(string $t, bool $bareOk = true): ?int
{
    if (!preg_match('/^(r)?(\d+(?:[.,]\d+)?)(k|m)?$/', $t, $m)) {
        return null;
    }
    $n = (float) str_replace(',', '.', $m[2]);
    $mult = match ($m[3] ?? '') { 'k' => 1000, 'm' => 1000000, default => 1 };
    $v = (int) round($n * $mult);
    $marked = ($m[1] ?? '') === 'r' || ($m[3] ?? '') !== '';
    if (!$marked && (!$bareOk || $v < 10000)) {
        return null;
    }
    return ($v >= 1000 && $v <= 50000000) ? $v : null;
}

/** A year 1980 … next year, or null. */
function sdSearchYear(string $t): ?int
{
    if (!preg_match('/^(19[89]\d|20\d\d)$/', $t)) {
        return null;
    }
    $y = (int) $t;
    return $y <= (int) date('Y') + 1 ? $y : null;
}

/**
 * Parse a typed search.
 * Returns [
 *   'params' => filters in the browse pages' address format (make, model, condition, body_type[], fuel_type[],
 *               transmission[], drivetrain[], gearbox, drive, cab, province, price_min, price_max, year_min,
 *               year_max, mileage_max, sort),
 *   'text'   => the words it didn't understand (still searched, in the car's name),
 *   'fixes'  => [typed word => what it was read as] for typos,
 *   'label'  => a tidy restatement ("Diesel Toyota Hilux bakkies under R300 000"),
 * ]
 * $wordHasCars(word): bool, when given, keeps a word that finds cars as written ("gold" the colour) from being
 * read as a typo ("Golf"). Pass sdSearchWordHasCars() on pages; leave it out in tests.
 */
function sdSearchParse(string $q, ?callable $wordHasCars = null): array
{
    $out = ['params' => [], 'text' => '', 'fixes' => [], 'label' => ''];
    $s = sdSearchTidy($q);
    if ($s === '') {
        return $out;
    }
    $p = &$out['params'];

    // ── Numbers with a meaning from the words around them ────────────────────────────────
    $money = '(r?\d+(?:[.,]\d+)?[km]?)';
    $rules = [
        // year ranges and bounds first, so "2015-2018" is never read as money
        ['/\b(19[89]\d|20\d\d)\s*(?:-|to|until|till)\s*(19[89]\d|20\d\d)\b/', static function ($m) use (&$p) {
            [$a, $b] = [min((int) $m[1], (int) $m[2]), max((int) $m[1], (int) $m[2])];
            $p['year_min'] = $a; $p['year_max'] = $b; return true; }],
        ['/\b(?:after|newer than|since|from)\s+(19[89]\d|20\d\d)\b/', static function ($m) use (&$p) {
            $p['year_min'] = (int) $m[1] + (str_starts_with($m[0], 'after') || str_starts_with($m[0], 'newer') ? 1 : 0); return true; }],
        ['/\b(19[89]\d|20\d\d)\s*(?:\+|or newer|and newer|onwards|upwards|and up)/', static function ($m) use (&$p) {
            $p['year_min'] = (int) $m[1]; return true; }],
        ['/\b(?:before|older than|up to|pre)\s+(19[89]\d|20\d\d)\b/', static function ($m) use (&$p) {
            $p['year_max'] = (int) $m[1] - (str_starts_with($m[0], 'up to') ? 0 : 1); return true; }],
        // distance
        ['/\b(?:under|below|less than|max|maximum|up to|upto|<)\s*(\d+k?)\s*(?:km|kms|kilometres|kilometers)\b/', static function ($m) use (&$p) {
            $v = (int) $m[1] * (str_ends_with($m[1], 'k') ? 1000 : 1); if ($v < 1000) return false; $p['mileage_max'] = $v; return true; }],
        ['/\b(\d+)(k)?(?:km|kms)\b/', static function ($m) use (&$p) {
            $v = (int) $m[1] * (($m[2] ?? '') === 'k' ? 1000 : 1); if ($v < 1000) return false; $p['mileage_max'] = $v; return true; }],
        // money
        ['/\b(?:between|from)?\s*' . $money . '\s*(?:-|to|and)\s*' . $money . '(?=\s|$)/', static function ($m) use (&$p) {
            $a = sdSearchMoney($m[1]); $b = sdSearchMoney($m[2]);
            if ($a === null || $b === null) return false;
            $p['price_min'] = min($a, $b); $p['price_max'] = max($a, $b); return true; }],
        ['/\b(?:under|below|less than|max|maximum|up to|upto|cheaper than|within|budget of|budget|no more than|<)\s*' . $money . '(?=\s|$)/', static function ($m) use (&$p) {
            $v = sdSearchMoney($m[1]); if ($v === null) return false; $p['price_max'] = $v; return true; }],
        ['/\b(?:over|above|more than|min|minimum|at least|from|>)\s*' . $money . '(?=\s|$)/', static function ($m) use (&$p) {
            $v = sdSearchMoney($m[1]); if ($v === null) return false; $p['price_min'] = $v; return true; }],
    ];
    foreach ($rules as [$re, $fn]) {
        $s = preg_replace_callback($re, static fn($m) => $fn($m) ? ' ' : $m[0], $s) ?? $s;
    }

    // ── Word by word ────────────────────────────────────────────────────────────────────
    $tokens = array_values(array_filter(preg_split('/[\s,;!?()]+/u', $s) ?: [], static fn($t) => $t !== '' && $t !== '-'));
    $tokens = array_map(static fn($t) => trim($t, ".'\"-"), $tokens);
    $tokens = array_values(array_filter($tokens, static fn($t) => $t !== ''));
    $used   = array_fill(0, count($tokens), false);
    $keepAsText = [];   // understood, but also worth matching in the car's name (BMW "320i")
    $vocab  = sdVocab();
    $dict   = sdSearchDictionary();

    $phrase = static fn(int $i, int $n): string => implode(' ', array_slice($tokens, $i, $n));
    $free   = static function (int $i, int $n) use (&$used): bool {
        for ($k = $i; $k < $i + $n; $k++) {
            if (!isset($used[$k]) || $used[$k]) return false;
        }
        return true;
    };
    $take = static function (int $i, int $n) use (&$used): void {
        for ($k = $i; $k < $i + $n; $k++) $used[$k] = true;
    };

    // 1. Make (longest first), then a model of that make anywhere in the search.
    $make = null;
    for ($i = 0; $i < count($tokens) && $make === null; $i++) {
        for ($n = min(3, count($tokens) - $i); $n >= 1; $n--) {
            if (!$free($i, $n)) continue;
            $key = sdVocabKey($phrase($i, $n));
            if ($key === '' || isset($dict[$phrase($i, $n)])) continue;
            if (isset($vocab['moves'][$key])) {                     // "Range Rover"
                $make = $vocab['moves'][$key]['make'];
                $p['model'] = $vocab['moves'][$key]['model_prefix'];
                $take($i, $n); break;
            }
            if (isset($vocab['make_idx'][$key])) {
                $make = $vocab['make_idx'][$key];
                $take($i, $n); break;
            }
        }
    }
    $findModel = static function (string $mk) use (&$tokens, &$p, $free, $take, $phrase, $vocab, &$keepAsText): bool {
        $idx = $vocab['model_idx'][$mk] ?? [];
        for ($n = 3; $n >= 1; $n--) {
            for ($i = 0; $i + $n <= count($tokens); $i++) {
                if (!$free($i, $n)) continue;
                $key = sdVocabKey($phrase($i, $n));
                if ($key !== '' && isset($idx[$key])) {
                    $p['model'] = $idx[$key];
                    $take($i, $n);
                    // A longer model starting with this one ("Range Rover" + "Sport")?
                    if ($i + $n < count($tokens) && $free($i + $n, 1)) {
                        $k2 = sdVocabKey($phrase($i, $n + 1));
                        if (isset($idx[$k2])) { $p['model'] = $idx[$k2]; $take($i + $n, 1); }
                    }
                    return true;
                }
            }
        }
        // Model codes (BMW 320i → 3 Series): the code stays as text too, to find that exact car.
        foreach ($tokens as $i => $t) {
            if (!$free($i, 1)) continue;
            $n = sdVocabNormalise($mk, $t, '');
            if ($n['model_known'] && sdVocabKey($n['model']) !== sdVocabKey($t)) {
                $p['model'] = $n['model'];
                $take($i, 1);
                $keepAsText[$i] = $t;
                return true;
            }
        }
        return false;
    };
    if ($make !== null) {
        $p['make'] = $make;
        if (empty($p['model'])) {
            $findModel($make);
        } else {
            // "Range Rover Sport": the rest of the model line
            $idx = $vocab['model_idx'][$make] ?? [];
            foreach ($tokens as $i => $t) {
                if ($free($i, 1) && isset($idx[sdVocabKey($p['model'] . ' ' . $t)])) {
                    $p['model'] = $idx[sdVocabKey($p['model'] . ' ' . $t)];
                    $take($i, 1);
                    break;
                }
            }
        }
    }

    // 2. Known words and phrases (longest first).
    $apply = static function (string $kind, $value) use (&$p): void {
        switch ($kind) {
            case 'condition':    $p['condition'] = $value; break;
            case 'fuel':         $p['fuel_type'][] = $value; break;
            case 'gearbox':      $p['gearbox'] = $value; break;
            case 'transmission': $p['transmission'][] = $value; break;
            case 'drive':        $p['drive'] = $value; break;
            case 'drivetrain':   $p['drivetrain'][] = $value; break;
            case 'cab':          $p['cab'] = $value; $p['body_type'][] = 'Bakkie'; break;
            case 'body':         $p['body_type'][] = $value; break;
            case 'province':     $p['province'] = $value; break;
            case 'sort':         $p['sort'] = $value; break;
        }
    };
    for ($n = 3; $n >= 1; $n--) {
        for ($i = 0; $i + $n <= count($tokens); $i++) {
            if (!$free($i, $n)) continue;
            $ph = $phrase($i, $n);
            if (isset($dict[$ph])) {
                [$kind, $value] = $dict[$ph];
                $apply($kind, $value);
                $take($i, $n);
            }
        }
    }

    // 3. A model on its own ("hilux", "polo vivo", "x3"): its make follows, when only one make has it.
    if ($make === null) {
        $global = sdSearchModelIndex();
        for ($n = 3; $n >= 1 && empty($p['model']); $n--) {
            for ($i = 0; $i + $n <= count($tokens); $i++) {
                if (!$free($i, $n)) continue;
                $key = sdVocabKey($phrase($i, $n));
                if (isset($global[$key]) && count($global[$key]) === 1) {
                    [$p['make'], $p['model']] = $global[$key][0];
                    $take($i, $n);
                    break;
                }
            }
        }
    }

    // 4. Bare numbers: a year, or a money amount (a budget).
    foreach ($tokens as $i => $t) {
        if (!$free($i, 1)) continue;
        if (($y = sdSearchYear($t)) !== null && !isset($p['year_min']) && !isset($p['year_max'])) {
            $p['year_min'] = $p['year_max'] = $y;
            $take($i, 1);
        } elseif (($v = sdSearchMoney($t)) !== null && !isset($p['price_max'])) {
            $p['price_max'] = $v;
            $take($i, 1);
        }
    }

    // 5. Typos: an unknown word close to one known word ("toyta", "hilix", "bakky", "deisel").
    foreach ($tokens as $i => $t) {
        if (!$free($i, 1) || mb_strlen($t) < 4 || !preg_match('/^[a-z]+$/', $t)) continue;
        $fix = sdSearchClosest($t, !empty($p['make']) ? $p['make'] : null);
        if ($fix === null || ($wordHasCars !== null && $wordHasCars($t))) continue;
        [$kind, $value, $shown] = $fix;
        if ($kind === 'make' && empty($p['make'])) {
            $p['make'] = $value;
            $take($i, 1);
            if (empty($p['model'])) $findModel($value);
        } elseif ($kind === 'model' && empty($p['model'])) {
            [$p['make'], $p['model']] = $value;
            $take($i, 1);
        } elseif ($kind === 'word') {
            [$k2, $v2] = $dict[$value];
            if ($k2 === 'stop') continue;
            $apply($k2, $v2);
            $take($i, 1);
        } else {
            continue;
        }
        $out['fixes'][$t] = $shown;
    }

    // Tidy the arrays; a cab means a bakkie.
    foreach (['fuel_type', 'transmission', 'drivetrain', 'body_type'] as $k) {
        if (isset($p[$k])) $p[$k] = array_values(array_unique($p[$k]));
    }
    // 'auto' plus a specific box (dsg) → the specific one wins.
    if (!empty($p['transmission'])) unset($p['gearbox']);

    $text = [];
    foreach ($tokens as $i => $t) {
        if (!$used[$i] || isset($keepAsText[$i])) {
            if (!isset($dict[$t]) || $dict[$t][0] !== 'stop' || isset($keepAsText[$i])) {
                $text[] = $t;
            }
        }
    }
    $out['text']  = implode(' ', $text);
    $out['label'] = sdSearchLabel($p, $out['text']);
    return $out;
}

/** True when a word, as written, appears in the name or colour of a car on sale (so it isn't a typo). */
function sdSearchWordHasCars(string $word): bool
{
    static $memo = [];
    if (isset($memo[$word])) {
        return $memo[$word];
    }
    try {
        $st = Database::getInstance()->prepare("
            SELECT 1 FROM cars c
            WHERE c.status = 'active' AND CONCAT_WS(' ', c.make, c.model, c.variant, c.colour) LIKE ? LIMIT 1
        ");
        $st->execute(['%' . addcslashes($word, '%_\\') . '%']);
        return $memo[$word] = (bool) $st->fetchColumn();
    } catch (Throwable) {
        return $memo[$word] = false;
    }
}

/** Every model of every make by comparison key: key => [[make, model], …] (for a model typed on its own). */
function sdSearchModelIndex(): array
{
    static $idx = null;
    if ($idx !== null) {
        return $idx;
    }
    $idx  = [];
    $dict = sdSearchDictionary();
    foreach (sdVocab()['model_idx'] as $make => $models) {
        foreach ($models as $key => $model) {
            // Not bare numbers ("3", "500"), not two-letter codes without a digit ("IS", "ES"), not everyday words.
            if (ctype_digit((string) $key) || (strlen((string) $key) < 3 && !preg_match('/\d/', (string) $key)) || isset($dict[(string) $key])) {
                continue;
            }
            $idx[$key][$make] = [$make, $model];
        }
    }
    foreach ($idx as $k => $v) {
        $idx[$k] = array_values($v);
    }
    return $idx;
}

/**
 * The known word closest to a typed one, if there's exactly one close enough (one letter off for short words,
 * two for long ones). Returns [kind, value, shown] or null: kind 'make' (value = make), 'model' (value =
 * [make, model]) or 'word' (value = dictionary phrase).
 */
function sdSearchClosest(string $t, ?string $make): ?array
{
    static $cands = null;
    if ($cands === null) {
        $cands = [];
        foreach (sdVocab()['make_idx'] as $key => $mk) {
            if (strlen((string) $key) >= 4) $cands[(string) $key][] = ['make', $mk, $mk];
        }
        foreach (sdSearchModelIndex() as $key => $list) {
            if (strlen((string) $key) >= 4 && count($list) === 1 && preg_match('/^[a-z]+$/', (string) $key)) {
                $cands[(string) $key][] = ['model', $list[0], $list[0][0] . ' ' . $list[0][1]];
            }
        }
        foreach (sdSearchDictionary() as $ph => [$kind]) {
            if ($kind !== 'stop' && strlen($ph) >= 4 && preg_match('/^[a-z]+$/', $ph)) {
                $cands[$ph][] = ['word', $ph, $ph];
            }
        }
    }
    $max  = mb_strlen($t) >= 7 ? 2 : 1;
    $best = null;
    $bestD = PHP_INT_MAX;
    $tie  = false;
    foreach ($cands as $key => $list) {
        if (abs(strlen((string) $key) - strlen($t)) > $max) continue;
        $d = sdSearchDistance($t, (string) $key);
        if ($d > $max) continue;
        // The same first letter is a strong hint (people rarely mistype it).
        if ($d === $max && ($key[0] ?? '') !== $t[0]) continue;
        if ($d < $bestD) { $best = $list; $bestD = $d; $tie = count($list) > 1; }
        elseif ($d === $bestD) { $tie = true; }
    }
    if ($best === null || $tie) {
        // Within the chosen make, a model one letter off ("hilix" with Toyota) is still a safe guess.
        if ($make !== null) {
            foreach (sdVocab()['model_idx'][$make] ?? [] as $key => $model) {
                if (strlen((string) $key) >= 4 && sdSearchDistance($t, (string) $key) <= $max) {
                    return ['model', [$make, $model], $model];
                }
            }
        }
        return null;
    }
    return $best[0];
}

/** Edit distance where swapping two neighbouring letters ("deisel") counts as one slip, not two. */
function sdSearchDistance(string $a, string $b): int
{
    $la = strlen($a);
    $lb = strlen($b);
    $d = [];
    for ($i = 0; $i <= $la; $i++) $d[$i][0] = $i;
    for ($j = 0; $j <= $lb; $j++) $d[0][$j] = $j;
    for ($i = 1; $i <= $la; $i++) {
        for ($j = 1; $j <= $lb; $j++) {
            $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
            $d[$i][$j] = min($d[$i - 1][$j] + 1, $d[$i][$j - 1] + 1, $d[$i - 1][$j - 1] + $cost);
            if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                $d[$i][$j] = min($d[$i][$j], $d[$i - 2][$j - 2] + 1);
            }
        }
    }
    return $d[$la][$lb];
}

/** A tidy restatement of what was understood, that reads well and parses back to the same search. */
function sdSearchLabel(array $p, string $text = ''): string
{
    $bodyPlural = 'sdTaxBodyPhrase';   // includes/vehicle_taxonomy.php
    $r = static fn(int $n): string => 'R' . number_format($n, 0, '.', ' ');
    $parts = [];
    if (!empty($p['condition'])) $parts[] = ucfirst($p['condition']);
    foreach ($p['fuel_type'] ?? [] as $f) $parts[] = $f === 'Plug-in Hybrid (PHEV)' ? 'plug-in hybrid' : strtolower($f);
    if (!empty($p['gearbox'])) $parts[] = $p['gearbox'] === 'auto' ? 'automatic' : 'manual';
    foreach ($p['transmission'] ?? [] as $t) $parts[] = $t;
    if (!empty($p['make'])) $parts[] = $p['make'] . (!empty($p['model']) ? ' ' . $p['model'] : '');
    if ($text !== '') $parts[] = $text;
    if (!empty($p['cab'])) $parts[] = strtolower(SD_SEARCH_CABS[$p['cab']] ?? '');
    $bodies = array_values(array_diff($p['body_type'] ?? [], !empty($p['cab']) ? ['Bakkie'] : []));
    if (!empty($p['cab']) && !$bodies && empty($p['model'])) $parts[] = 'bakkies';
    foreach ($bodies as $b) $parts[] = $bodyPlural($b);
    if (!empty($p['drive'])) $parts[] = '4x4';
    foreach ($p['drivetrain'] ?? [] as $d) $parts[] = $d;
    if (isset($p['year_min'], $p['year_max'])) $parts[] = $p['year_min'] === $p['year_max'] ? (string) $p['year_min'] : $p['year_min'] . '-' . $p['year_max'];
    elseif (isset($p['year_min'])) $parts[] = $p['year_min'] . ' or newer';
    elseif (isset($p['year_max'])) $parts[] = 'before ' . ($p['year_max'] + 1);
    if (isset($p['price_min'], $p['price_max'])) $parts[] = $r($p['price_min']) . ' to ' . $r($p['price_max']);
    elseif (isset($p['price_max'])) $parts[] = 'under ' . $r($p['price_max']);
    elseif (isset($p['price_min'])) $parts[] = 'over ' . $r($p['price_min']);
    if (isset($p['mileage_max'])) $parts[] = 'under ' . number_format($p['mileage_max'], 0, '.', ' ') . ' km';
    if (!empty($p['province'])) $parts[] = 'in ' . $p['province'];
    $label = trim(implode(' ', array_filter($parts)));
    $sort = ['price_asc' => 'cheapest first', 'mileage_asc' => 'lowest mileage first'][$p['sort'] ?? ''] ?? '';
    if ($sort !== '') $label .= ($label !== '' ? ', ' : '') . $sort;
    return $label !== '' ? mb_strtoupper(mb_substr($label, 0, 1)) . mb_substr($label, 1) : '';
}

/* ── Filters the browse pages don't have on their own ─────────────────────────────────────── */

/**
 * The search-only filters from a request (model, gearbox, drive, cab, dealer, group), checked. A model only counts
 * with its own make, so changing the make in the sidebar drops it. dealer is a listed dealership's slug and group a
 * dealer group's (the dealerships directory's "See all cars" and "Browse {group} cars" links).
 */
function sdSearchExtraParams(array $get, string $make): array
{
    $x = [];
    $model = mb_substr(trim((string) ($get['model'] ?? '')), 0, 100);
    if ($model !== '' && $make !== '') {
        $mk = sdVocabMatchMake($make) ?? $make;
        $known = array_map('sdVocabKey', sdVocabModels($mk));
        if (!$known || in_array(sdVocabKey($model), $known, true)) {
            $x['model'] = $model;
        }
    }
    if (isset(SD_SEARCH_GEARBOX[$get['gearbox'] ?? ''])) $x['gearbox'] = (string) $get['gearbox'];
    if (($get['drive'] ?? '') === '4x4') $x['drive'] = '4x4';
    if (isset(SD_SEARCH_CABS[$get['cab'] ?? ''])) $x['cab'] = (string) $get['cab'];
    // One dealership's or one dealer group's cars, from the dealerships directory (includes/dealer_directory.php).
    if (is_string($get['dealer'] ?? null) && preg_match('/^[a-z0-9][a-z0-9\-]{1,79}$/', $get['dealer'])) {
        require_once __DIR__ . '/dealer_directory.php';
        if (sdDirFind($get['dealer'])) $x['dealer'] = $get['dealer'];
    }
    if (is_string($get['group'] ?? null) && $get['group'] !== '') {
        require_once __DIR__ . '/dealer_directory.php';
        if (sdDirGroupFromSlug($get['group']) !== null) $x['group'] = $get['group'];
    }
    return $x;
}

/** SQL for the search-only filters and the leftover words. Returns [where[], params[]]. */
function sdSearchExtraWhere(array $x, string $text, string $c = 'c'): array
{
    $w = [];
    $v = [];
    if (!empty($x['model'])) {
        $w[] = "({$c}.model = ? OR {$c}.model LIKE ?)";
        array_push($v, $x['model'], $x['model'] . ' %');
    }
    if (!empty($x['gearbox'])) {
        $list = SD_SEARCH_GEARBOX[$x['gearbox']];
        $w[] = "{$c}.transmission IN (" . implode(',', array_fill(0, count($list), '?')) . ')';
        array_push($v, ...$list);
    }
    if (!empty($x['drive'])) {
        $w[] = "({$c}.drivetrain IN ('4WD','AWD') OR {$c}.variant LIKE ? OR {$c}.variant LIKE ? OR {$c}.model LIKE ?)";
        array_push($v, '%4x4%', '%4wd%', '%4x4%');
    }
    if (!empty($x['cab'])) {
        $likes = SD_SEARCH_CAB_LIKE[$x['cab']];
        $w[] = '(' . implode(' OR ', array_fill(0, count($likes), "CONCAT(' ', {$c}.model, ' ', COALESCE({$c}.variant, ''), ' ') LIKE ?")) . ')';
        array_push($v, ...$likes);
    }
    if (!empty($x['dealer'])) {
        require_once __DIR__ . '/dealer_directory.php';
        $w[] = "{$c}.dealer_id = ?";
        $v[] = (int) (sdDirFind($x['dealer'])['id'] ?? 0);
    }
    if (!empty($x['group']) && (require_once __DIR__ . '/dealer_directory.php') && sdSchemaHasTables('dealer_importers')) {
        $g = sdDirGroupFromSlug($x['group']);
        $keys = $g === SD_DIR_INDEPENDENT ? array_keys(SD_DIR_GROUPS) : [(string) $g];
        if ($g === SD_DIR_INDEPENDENT) {   // 0071: independent dealerships, not private sellers
            require_once __DIR__ . '/private_sellers.php';
            $w[] = sdNotPrivateCarSql($c);
        }
        $w[] = "{$c}.dealer_id " . ($g === SD_DIR_INDEPENDENT ? 'NOT IN' : 'IN')
             . " (SELECT di_dir.dealer_id FROM dealer_importers di_dir WHERE di_dir.importer_key IN (" . implode(',', array_fill(0, count($keys), '?')) . '))';
        array_push($v, ...$keys);
    }
    foreach (array_slice(array_filter(explode(' ', $text)), 0, 8) as $word) {
        $like = '%' . addcslashes($word, '%_\\') . '%';
        $w[] = "(CONCAT_WS(' ', {$c}.year, {$c}.make, {$c}.model, {$c}.variant, {$c}.colour) LIKE ?)";
        $v[] = $like;
    }
    return [$w, $v];
}

/**
 * SQL for a whole parsed search (the live count and suggestion counts). $provinceExpr is the column holding
 * the dealer's province in the caller's query (e.g. a.province). Returns [where[], params[]].
 */
function sdSearchWhere(array $parsed, string $c = 'c', string $provinceExpr = 'a.province'): array
{
    $p = $parsed['params'];
    $w = [];
    $v = [];
    if (!empty($p['make']))      { $vars = sdVocabMakeVariants($p['make']); $w[] = "{$c}.make IN (" . implode(',', array_fill(0, count($vars), '?')) . ')'; array_push($v, ...$vars); }
    if (!empty($p['condition'])) { $w[] = "{$c}.condition_type = ?"; $v[] = $p['condition']; }
    if (!empty($p['province']))  { $w[] = "{$provinceExpr} = ?"; $v[] = $p['province']; }
    foreach (['body_type' => 'body_type', 'fuel_type' => 'fuel_type', 'transmission' => 'transmission', 'drivetrain' => 'drivetrain'] as $k => $col) {
        if (!empty($p[$k])) { $w[] = "{$c}.{$col} IN (" . implode(',', array_fill(0, count($p[$k]), '?')) . ')'; array_push($v, ...$p[$k]); }
    }
    foreach (['price_min' => 'price >=', 'price_max' => 'price <=', 'year_min' => 'year >=', 'year_max' => 'year <=', 'mileage_max' => 'mileage <='] as $k => $op) {
        if (isset($p[$k])) { $w[] = "{$c}.{$op} ?"; $v[] = $p[$k]; }
    }
    [$xw, $xv] = sdSearchExtraWhere(array_intersect_key($p, array_flip(['model', 'gearbox', 'drive', 'cab'])), $parsed['text'], $c);
    return [array_merge($w, $xw), array_merge($v, $xv)];
}

/**
 * Browse pages: when a typed search (q) contains words the parser understands, the address to show instead:
 * the current filters with the understood ones added, and only the leftover words in q. Null when there's
 * nothing to change (no q, or nothing understood). A corrected typo is passed on in "typed" so the page can
 * say what it searched for.
 */
function sdSearchRedirectUrl(array $get, string $base): ?string
{
    $q = trim((string) ($get['q'] ?? ''));
    if ($q === '' || mb_strlen($q) > 200) {
        return null;
    }
    $parsed = sdSearchParse($q, 'sdSearchWordHasCars');
    if (!$parsed['params'] && $parsed['text'] === sdSearchTidy($q)) {
        return null;
    }
    if (!$parsed['params'] && $parsed['text'] === mb_strtolower($q, 'UTF-8')) {
        return null;
    }
    $next = array_filter($get, static fn($v) => $v !== '' && $v !== []);   // empty fields from a form stay out
    unset($next['q'], $next['page'], $next['typed']);
    foreach ($parsed['params'] as $k => $val) {
        if (is_array($val)) {
            $next[$k] = array_values(array_unique(array_merge((array) ($next[$k] ?? []), $val)));
        } else {
            $next[$k] = $val;
        }
    }
    if (!empty($parsed['params']['make']) && empty($parsed['params']['model'])) {
        unset($next['model']);   // a new make starts without the old model
    }
    if ($parsed['text'] !== '') {
        $next['q'] = $parsed['text'];
    }
    if ($parsed['fixes']) {
        $next['typed'] = mb_substr($q, 0, 120);
    }
    $qs = preg_replace('/%5B\d+%5D=/', '%5B%5D=', http_build_query($next)) ?? '';   // body_type[]=…, not body_type[0]=…
    return $base . ($qs !== '' ? '?' . $qs : '');
}

/** Chips for the search-only filters: [[label, key], …] (the page builds the removal link from the key). */
function sdSearchExtraChips(array $x): array
{
    $chips = [];
    if (!empty($x['model']))   $chips[] = [$x['model'], 'model'];
    if (!empty($x['cab']))     $chips[] = [SD_SEARCH_CABS[$x['cab']], 'cab'];
    if (!empty($x['drive']))   $chips[] = ['4x4', 'drive'];
    if (!empty($x['gearbox'])) $chips[] = [$x['gearbox'] === 'auto' ? 'Automatic' : 'Manual', 'gearbox'];
    if (!empty($x['dealer']) || !empty($x['group'])) {
        require_once __DIR__ . '/dealer_directory.php';
        if (!empty($x['dealer'])) $chips[] = [(string) (sdDirFind($x['dealer'])['name'] ?? $x['dealer']), 'dealer'];
        if (!empty($x['group']))  $chips[] = [sdDirGroupName((string) sdDirGroupFromSlug($x['group'])) . ($x['group'] === SD_DIR_INDEPENDENT ? ' dealerships' : ' dealer group'), 'group'];
    }
    return $chips;
}
