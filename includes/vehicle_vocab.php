<?php
/**
 * SalesDesk — the vehicle vocabulary (buyer experience phase 1, 0033).
 *
 * Every make, model and body type that enters SalesDesk goes through here, from every importer
 * (NormalizesVehicleFields), List a car and Edit car (includes/car_listing.php), so a "VW Polo Vivo 1.4"
 * from a feed and a "Volkswagen" + "Polo Vivo" typed by a dealer end up as the same car for search,
 * filters, similar cars, price context and Compare.
 *
 *   The vocabulary:  includes/data/vehicle-vocabulary.php (ships with the code).
 *   Admin mappings:  vehicle_name_aliases (0033), added in Admin → Vehicle names (app/admin/vehicle-names.php).
 *
 * Rules:
 *   - Names are compared by a key: lower case, accents removed, only letters, digits, "+" and "#" kept. So
 *     "Mercedes-Benz", "MERCEDES BENZ" and "mercedesbenz" are one make, and "CX 5" is "CX-5".
 *   - A model is matched on the start of the model text, longest first: "Polo Vivo 1.4 Trendline" is model
 *     "Polo Vivo" and the rest moves to the front of the variant.
 *   - Nothing is ever rejected: a name the vocabulary doesn't know is kept as written (tidied) and listed in
 *     Admin → Vehicle names, where one mapping fixes every car with it, now and in future imports.
 *   - A car's web address (slug) never changes.
 */

require_once __DIR__ . '/database.php';

const SD_VOCAB_FILE = __DIR__ . '/data/vehicle-vocabulary.php';
const SD_VOCAB_MAKE_LEN    = 60;    // cars.make
const SD_VOCAB_MODEL_LEN   = 100;   // cars.model
const SD_VOCAB_VARIANT_LEN = 150;   // cars.variant

/** Comparison key for a name: lower case, no accents, only a–z, 0–9, "+" and "#". */
function sdVocabKey(?string $s): string
{
    $s = mb_strtolower(trim((string) $s), 'UTF-8');
    if ($s === '') {
        return '';
    }
    $s = strtr($s, [
        'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a', 'ç' => 'c', 'è' => 'e', 'é' => 'e',
        'ê' => 'e', 'ë' => 'e', 'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i', 'ñ' => 'n', 'ò' => 'o', 'ó' => 'o',
        'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u', 'š' => 's', 'ž' => 'z',
        '&' => 'and',
    ]);
    return preg_replace('/[^a-z0-9+#]/', '', $s) ?? '';
}

/** Trim and collapse runs of spaces. */
function sdVocabTidy(?string $s): string
{
    return trim(preg_replace('/\s+/u', ' ', (string) $s) ?? '');
}

/** True once 0033 has created vehicle_name_aliases. */
function sdVocabReady(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool) Database::getInstance()->query(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vehicle_name_aliases'"
            )->fetchColumn();
        } catch (Throwable) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * The vocabulary with its lookup indexes, built once per request (sdVocab(true) rebuilds it after an admin
 * mapping is added).
 */
function sdVocab(bool $refresh = false): array
{
    static $v = null;
    if ($v !== null && !$refresh) {
        return $v;
    }
    $data = require SD_VOCAB_FILE;
    $v = [
        'makes'     => [],   // canonical make => [canonical models]
        'make_idx'  => [],   // key => canonical make
        'make_alias'=> [],   // canonical make => [spellings, for SQL IN matching]
        'moves'     => [],   // key => ['make' => canonical, 'model_prefix' => string]
        'model_idx' => [],   // canonical make => [key => canonical model]
        'body'      => array_keys($data['body_types']),
        'body_idx'  => [],   // key => canonical body type
        'codes'     => $data['model_codes'] ?? [],   // canonical make => [[regex, model]]
    ];
    foreach ($data['makes'] as $make => $def) {
        $v['makes'][$make]      = array_map('strval', array_keys($def['models'] ?? []));   // "500", "208" stay text
        $v['make_alias'][$make] = array_merge([$make], $def['aliases'] ?? []);
        $v['make_idx'][sdVocabKey($make)] = $make;
        foreach ($def['aliases'] ?? [] as $a) {
            $v['make_idx'][sdVocabKey($a)] = $make;
        }
        $v['model_idx'][$make] = [];
        foreach ($def['models'] ?? [] as $model => $aliases) {
            $model = (string) $model;
            $v['model_idx'][$make][sdVocabKey($model)] = $model;
            foreach ($aliases as $a) {
                $v['model_idx'][$make][sdVocabKey($a)] ??= $model;
            }
        }
    }
    foreach ($data['make_moves'] ?? [] as $raw => $move) {
        $v['moves'][sdVocabKey($raw)] = $move;
        $v['make_alias'][$move['make']][] = $raw;
    }
    foreach ($data['body_types'] as $body => $aliases) {
        $v['body_idx'][sdVocabKey($body)] = $body;
        foreach ($aliases as $a) {
            $v['body_idx'][sdVocabKey($a)] ??= $body;
        }
    }

    // Mappings added in Admin → Vehicle names.
    if (sdVocabReady()) {
        try {
            $rows = Database::getInstance()->query("SELECT kind, make, raw_key, raw_label, canonical FROM vehicle_name_aliases ORDER BY id")->fetchAll();
        } catch (Throwable) {
            $rows = [];
        }
        foreach ($rows as $r) {
            if ($r['kind'] === 'make') {
                if (!isset($v['makes'][$r['canonical']])) {          // "add as a new make"
                    $v['makes'][$r['canonical']]     = [];
                    $v['model_idx'][$r['canonical']] = [];
                    $v['make_alias'][$r['canonical']] = [$r['canonical']];
                }
                $v['make_idx'][$r['raw_key']] = $r['canonical'];
                $v['make_alias'][$r['canonical']][] = $r['raw_label'];
            } elseif ($r['kind'] === 'model' && isset($v['makes'][$r['make']])) {
                if (!in_array($r['canonical'], $v['makes'][$r['make']], true)) {   // "add as a model"
                    $v['makes'][$r['make']][] = $r['canonical'];
                    $v['model_idx'][$r['make']][sdVocabKey($r['canonical'])] = $r['canonical'];
                }
                $v['model_idx'][$r['make']][$r['raw_key']] = $r['canonical'];
            } elseif ($r['kind'] === 'body_type') {
                $v['body_idx'][$r['raw_key']] = $r['canonical'];
            }
        }
    }
    ksort($v['makes'], SORT_NATURAL | SORT_FLAG_CASE);
    return $v;
}

/** Canonical makes, A–Z (the make dropdown, the brand pickers, the filters). */
function sdVocabMakes(): array
{
    return array_keys(sdVocab()['makes']);
}

/** Known models of a canonical make, A–Z. */
function sdVocabModels(string $make): array
{
    $m = sdVocab()['makes'][$make] ?? [];
    sort($m, SORT_NATURAL | SORT_FLAG_CASE);
    return $m;
}

/** Canonical body types (the 12 List a car offers). */
function sdVocabBodyTypes(): array
{
    return sdVocab()['body'];
}

/** Canonical make for a spelling, or null if the vocabulary doesn't know it. */
function sdVocabMatchMake(?string $raw): ?string
{
    $v = sdVocab();
    return $v['make_idx'][sdVocabKey($raw)] ?? ($v['moves'][sdVocabKey($raw)]['make'] ?? null);
}

/** A canonical make and the spellings it's known by (for matching cars saved before 0033 ran). */
function sdVocabMakeVariants(string $make): array
{
    $canon = sdVocabMatchMake($make) ?? $make;
    return array_values(array_unique(sdVocab()['make_alias'][$canon] ?? [$canon]));
}

/**
 * Normalise a car's make, model and variant.
 * Returns ['make', 'model', 'variant', 'make_known', 'model_known'].
 */
function sdVocabNormalise(?string $make, ?string $model, ?string $variant = null): array
{
    $vocab   = sdVocab();
    $make    = sdVocabTidy($make);
    $model   = sdVocabTidy($model);
    $variant = sdVocabTidy($variant);

    // A "make" that is really another make's model line (e.g. Range Rover → Land Rover "Range Rover …").
    $move = $vocab['moves'][sdVocabKey($make)] ?? null;
    if ($move) {
        $make = $move['make'];
        if (sdVocabKey($model) === '' || !str_starts_with(sdVocabKey($model), sdVocabKey($move['model_prefix']))) {
            $model = sdVocabTidy($move['model_prefix'] . ' ' . $model);
        }
    }

    $canonMake = $vocab['make_idx'][sdVocabKey($make)] ?? null;
    $out = [
        'make'        => mb_substr($canonMake ?? $make, 0, SD_VOCAB_MAKE_LEN),
        'model'       => $model,
        'variant'     => $variant,
        'make_known'  => $canonMake !== null,
        'model_known' => false,
    ];
    if ($canonMake === null || $model === '') {
        $out['model']   = mb_substr($model, 0, SD_VOCAB_MODEL_LEN);
        $out['variant'] = mb_substr(sdVocabStripVariant($variant, [$make], $model !== '' ? [$model] : []), 0, SD_VOCAB_VARIANT_LEN);
        return $out;
    }

    // Longest known model at the start of the model text wins; the rest goes to the front of the variant.
    $words = explode(' ', $model);
    $idx   = $vocab['model_idx'][$canonMake] ?? [];
    for ($n = count($words); $n >= 1; $n--) {
        $key = sdVocabKey(implode(' ', array_slice($words, 0, $n)));
        if ($key !== '' && isset($idx[$key])) {
            $rest = implode(' ', array_slice($words, $n));
            $out['model']       = $idx[$key];
            $out['model_known'] = true;
            if ($rest !== '') {
                $restKey = sdVocabKey($rest);
                if ($variant === '') {
                    $variant = $rest;
                } elseif (!str_starts_with(sdVocabKey($variant), $restKey)) {
                    $variant = $rest . ' ' . $variant;
                }
            }
            break;
        }
    }
    // A model code instead of a model (BMW "320i", Mercedes "C200"): the model is its range, and the code
    // and everything after it go to the front of the variant.
    if (!$out['model_known']) {
        foreach ($vocab['codes'][$canonMake] ?? [] as [$re, $to]) {
            if (preg_match($re, $model, $m)) {
                $range = preg_replace_callback('/\$(\d)/', fn($x) => strtoupper($m[(int) $x[1]] ?? ''), $to);
                if (isset($idx[sdVocabKey($range)])) {
                    $out['model']       = $idx[sdVocabKey($range)];
                    $out['model_known'] = true;
                    if (!str_starts_with(sdVocabKey($variant), sdVocabKey($model))) {
                        $variant = sdVocabTidy($model . ' ' . $variant);
                    }
                    break;
                }
            }
        }
    }
    // The variant is the trim only: never the make or model again ("Polo Vivo 1.4 Trendline" → "1.4 Trendline").
    // A variant that finishes a longer model ("Polo" + "Vivo 1.4") makes that the model first.
    if ($out['model_known'] && $variant !== '') {
        $vw = explode(' ', $variant);
        for ($n = min(3, count($vw)); $n >= 1; $n--) {
            $longer = sdVocabKey($out['model'] . ' ' . implode(' ', array_slice($vw, 0, $n)));
            // ...but not a trim name that starts like one: "i20" + "N Line" is an i20, not an i20 N.
            if (strcasecmp($vw[$n] ?? '', 'line') === 0) continue;
            if (isset($idx[$longer]) && $idx[$longer] !== $out['model']) {
                $out['model'] = $idx[$longer];
                $variant      = implode(' ', array_slice($vw, $n));
                break;
            }
        }
    }
    $makeNames  = $vocab['make_alias'][$canonMake] ?? [$canonMake];
    $modelNames = [$out['model']];
    foreach ($idx as $key => $m) {
        if ($m === $out['model']) $modelNames[] = (string) $key;   // the model's aliases ("Evoque", "D Max")
    }
    $variant = sdVocabStripVariant($variant, array_merge($makeNames, [$make]), $modelNames);

    $out['model']   = mb_substr($out['model'], 0, SD_VOCAB_MODEL_LEN);
    $out['variant'] = mb_substr($variant, 0, SD_VOCAB_VARIANT_LEN);
    return $out;
}

/**
 * A variant without the make and model at its start: "VW Polo Vivo 1.4 Trendline (5DR)" with make Volkswagen
 * and model Polo Vivo is "1.4 Trendline (5DR)". Whole words only, compared by key, so "Polo-Vivo" and "POLO VIVO"
 * count too, and a model code that only starts like the model ("C200" for C-Class) stays.
 */
function sdVocabStripVariant(string $variant, array $makeNames, array $modelNames): string
{
    $variant = sdVocabTidy($variant);
    if ($variant === '') {
        return '';
    }
    $makeKeys  = array_filter(array_map('sdVocabKey', $makeNames));
    $modelKeys = array_filter(array_map('sdVocabKey', $modelNames));
    $strip = static function (string $v, array $keys): string {
        if (!$keys) return $v;
        $w = explode(' ', $v);
        for ($n = min(4, count($w)); $n >= 1; $n--) {
            if (in_array(sdVocabKey(implode(' ', array_slice($w, 0, $n))), $keys, true)) {
                return trim(implode(' ', array_slice($w, $n)));
            }
        }
        return $v;
    };
    $variant = $strip($variant, $makeKeys);
    $variant = $strip($variant, $modelKeys);
    return ltrim($variant, ' -–,/');
}

/**
 * Canonical body type for a spelling: an exact match first, then the words a feed puts in a longer body
 * description ("Double Cab Bakkie 4x4" → Bakkie). Returns [value, known]; an unknown one is kept tidied.
 */
function sdVocabBodyType(?string $raw): array
{
    $raw = sdVocabTidy($raw);
    if ($raw === '') {
        return ['', true];
    }
    $idx = sdVocab()['body_idx'];
    if (isset($idx[sdVocabKey($raw)])) {
        return [$idx[sdVocabKey($raw)], true];
    }
    $v = mb_strtolower($raw, 'UTF-8');
    $hit = match (true) {
        str_contains($v, 'crossover')                                                        => 'Crossover',
        str_contains($v, 'bakkie') || str_contains($v, 'pickup') || str_contains($v, 'pick-up')
            || str_contains($v, 'pick up') || preg_match('/\b(double|single|extended|super|king|club)\s*cab\b/', $v) === 1 => 'Bakkie',
        str_contains($v, 'suv') || str_contains($v, '4x4')                                    => 'SUV',
        str_contains($v, 'hatch')                                                            => 'Hatchback',
        str_contains($v, 'sedan') || str_contains($v, 'saloon')                              => 'Sedan',
        str_contains($v, 'coupe') || str_contains($v, 'coupé')                               => 'Coupe',
        str_contains($v, 'convertible') || str_contains($v, 'cabrio') || str_contains($v, 'roadster') => 'Convertible',
        str_contains($v, 'wagon') || str_contains($v, 'estate')                              => 'Station Wagon',
        str_contains($v, 'minibus') || str_contains($v, 'taxi')                              => 'Minibus',
        str_contains($v, 'van')                                                              => 'Van',
        str_contains($v, 'truck')                                                            => 'Truck',
        str_contains($v, 'mpv')                                                              => 'MPV',
        default                                                                              => null,
    };
    return $hit ? [$hit, true] : [mb_substr(mb_convert_case($raw, MB_CASE_TITLE, 'UTF-8'), 0, 40), false];
}

/* ── Applying the vocabulary to cars ──────────────────────────────────────────────────────── */

/**
 * Rewrite cars to the vocabulary (make, model, variant, body type). Leaves updated_at as it was.
 * $where/$params narrow it (e.g. one spelling after an admin mapping); empty = every car.
 * Returns ['checked' => n, 'changed' => n, 'makes' => n, 'models' => n, 'bodies' => n].
 */
function sdVocabApplyToCars(string $where = '', array $params = []): array
{
    $pdo   = Database::getInstance();
    $stats = ['checked' => 0, 'changed' => 0, 'makes' => 0, 'models' => 0, 'bodies' => 0];
    $upd   = $pdo->prepare("UPDATE cars SET make = ?, model = ?, variant = ?, body_type = ?, updated_at = updated_at WHERE id = ?");
    $lastId = 0;
    do {
        $s = $pdo->prepare("SELECT id, make, model, variant, body_type FROM cars WHERE id > ?" . ($where !== '' ? " AND ({$where})" : '') . " ORDER BY id LIMIT 500");
        $s->execute(array_merge([$lastId], $params));
        $rows = $s->fetchAll();
        foreach ($rows as $r) {
            $lastId = (int) $r['id'];
            $stats['checked']++;
            $n = sdVocabNormalise($r['make'], $r['model'], $r['variant']);
            [$body] = sdVocabBodyType($r['body_type']);
            $body    = $body === '' ? null : $body;
            $variant = $n['variant'] === '' ? null : $n['variant'];
            $mk = $n['make'] !== (string) $r['make'];
            $md = $n['model'] !== (string) $r['model'] || (string) $variant !== (string) $r['variant'];
            $bd = (string) $body !== (string) $r['body_type'];
            if ($mk || $md || $bd) {
                $upd->execute([$n['make'], $n['model'], $variant, $body, $r['id']]);
                $stats['changed']++;
                $stats['makes']  += $mk ? 1 : 0;
                $stats['models'] += $md ? 1 : 0;
                $stats['bodies'] += $bd ? 1 : 0;
            }
        }
    } while (count($rows) === 500);
    return $stats;
}

/** 0033's follow-up step: clean every existing car. Returns notes for the Database updates log. */
function sdVocabBackfillMigration(int $adminId): array
{
    sdVocab(true);
    $st = sdVocabApplyToCars();
    if (function_exists('writeAuditLog')) {
        writeAuditLog('vehicle.names_cleaned', 'car', 0, null, $st, $adminId);
    }
    $orgs = sdVocabCleanOrgBrands();
    $u = sdVocabUnrecognisedCounts();
    return [
        "Vehicle names: {$st['checked']} cars checked, {$st['changed']} tidied ({$st['makes']} makes, {$st['models']} models or variants, {$st['bodies']} body types).",
        "Business brands: {$orgs} organisation" . ($orgs === 1 ? '' : 's') . ' had a brand renamed (e.g. Range Rover → Land Rover).',
        "Still unrecognised: {$u['makes']} make spellings, {$u['models']} models, {$u['bodies']} body types. Map them in Admin → Vehicle names.",
    ];
}

/** Organisations' brand lists (0013) in the vocabulary's spelling. Returns how many changed. */
function sdVocabCleanOrgBrands(): int
{
    $pdo = Database::getInstance();
    try {
        $has = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'organizations' AND COLUMN_NAME = 'brands'")->fetchColumn();
    } catch (Throwable) {
        $has = 0;
    }
    if (!$has) {
        return 0;
    }
    $changed = 0;
    $upd = $pdo->prepare("UPDATE organizations SET brands = ?, updated_at = updated_at WHERE id = ?");
    foreach ($pdo->query("SELECT id, brands FROM organizations WHERE brands IS NOT NULL AND brands <> ''")->fetchAll() as $r) {
        $old = json_decode((string) $r['brands'], true);
        if (!is_array($old)) {
            continue;
        }
        $new = array_values(array_unique(array_map(fn($b) => sdVocabMatchMake((string) $b) ?? (string) $b, $old)));
        if ($new !== $old) {
            $upd->execute([json_encode($new, JSON_UNESCAPED_UNICODE), $r['id']]);
            $changed++;
        }
    }
    return $changed;
}

/* ── Unrecognised names (Admin → Vehicle names)───────────────────────────────────────────── */

/**
 * Spellings on live cars (not sold) the vocabulary doesn't know, most-used first:
 * ['makes' => [[raw, cars]], 'models' => [[make, raw, cars]], 'bodies' => [[raw, cars]]].
 */
function sdVocabUnrecognised(): array
{
    $pdo   = Database::getInstance();
    $vocab = sdVocab();
    $out   = ['makes' => [], 'models' => [], 'bodies' => []];

    foreach ($pdo->query("SELECT make AS raw, COUNT(*) AS cars FROM cars WHERE status <> 'sold' GROUP BY make ORDER BY cars DESC") as $r) {
        if (!isset($vocab['make_idx'][sdVocabKey($r['raw'])]) && !isset($vocab['moves'][sdVocabKey($r['raw'])])) {
            $out['makes'][] = ['raw' => $r['raw'], 'cars' => (int) $r['cars']];
        }
    }
    foreach ($pdo->query("SELECT make, model AS raw, COUNT(*) AS cars FROM cars WHERE status <> 'sold' GROUP BY make, model ORDER BY cars DESC, make, model") as $r) {
        if (isset($vocab['makes'][$r['make']])) {
            $n = sdVocabNormalise($r['make'], $r['raw'], '');
            if (!$n['model_known']) {
                $out['models'][] = ['make' => $r['make'], 'raw' => $r['raw'], 'cars' => (int) $r['cars']];
            }
        }
    }
    foreach ($pdo->query("SELECT body_type AS raw, COUNT(*) AS cars FROM cars WHERE status <> 'sold' AND body_type IS NOT NULL AND body_type <> '' GROUP BY body_type ORDER BY cars DESC") as $r) {
        if (!in_array($r['raw'], $vocab['body'], true)) {
            [, $known] = sdVocabBodyType($r['raw']);
            if (!$known) {
                $out['bodies'][] = ['raw' => $r['raw'], 'cars' => (int) $r['cars']];
            }
        }
    }
    return $out;
}

/** Counts of the above. */
function sdVocabUnrecognisedCounts(): array
{
    $u = sdVocabUnrecognised();
    return ['makes' => count($u['makes']), 'models' => count($u['models']), 'bodies' => count($u['bodies'])];
}

/**
 * Map a spelling (superadmin, Admin → Vehicle names). $canonical = an existing make / model / body type, or
 * the spelling itself to add it as a new one. Then every car with that spelling is rewritten.
 * Returns [ok, message].
 */
function sdVocabAddMapping(string $kind, string $make, string $raw, string $canonical, int $actorId): array
{
    if (!sdVocabReady()) {
        return [false, 'Run database update 0033 first (Admin → Database updates).'];
    }
    if (!in_array($kind, ['make', 'model', 'body_type'], true)) {
        return [false, 'Unknown kind of name.'];
    }
    $raw       = sdVocabTidy($raw);
    $canonical = sdVocabTidy($canonical);
    $make      = $kind === 'model' ? sdVocabTidy($make) : '';
    $key       = sdVocabKey($raw);
    if ($key === '' || $canonical === '') {
        return [false, 'Choose what this name should become.'];
    }
    $vocab = sdVocab();
    if ($kind === 'model' && !isset($vocab['makes'][$make])) {
        return [false, 'Map the make first: models can only be added to a known make.'];
    }
    if ($kind === 'body_type' && !in_array($canonical, $vocab['body'], true)) {
        return [false, 'Body types map to one of the ' . count($vocab['body']) . ' types List a car offers.'];
    }
    $limit = $kind === 'make' ? SD_VOCAB_MAKE_LEN : ($kind === 'model' ? SD_VOCAB_MODEL_LEN : 40);
    $canonical = mb_substr($canonical, 0, $limit);

    $pdo = Database::getInstance();
    $pdo->prepare("
        INSERT INTO vehicle_name_aliases (kind, make, raw_key, raw_label, canonical, created_by, created_at)
        VALUES (?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE canonical = VALUES(canonical), raw_label = VALUES(raw_label), created_by = VALUES(created_by)
    ")->execute([$kind, $make, $key, mb_substr($raw, 0, 150), $canonical, $actorId]);

    sdVocab(true);
    [$where, $params] = match ($kind) {
        'make'      => ['make = ?', [$raw]],
        'model'     => ['make = ? AND model = ?', [$make, $raw]],
        'body_type' => ['body_type = ?', [$raw]],
    };
    $st = sdVocabApplyToCars($where, $params);
    writeAuditLog('vehicle.name_mapped', 'car', 0, null,
        ['kind' => $kind, 'make' => $make, 'from' => $raw, 'to' => $canonical, 'cars_changed' => $st['changed']], $actorId);

    $label = ['make' => 'make', 'model' => 'model', 'body_type' => 'body type'][$kind];
    $cars  = static fn(int $n): string => $n . ' car' . ($n === 1 ? '' : 's');
    if (sdVocabKey($raw) === sdVocabKey($canonical)) {
        $c = $pdo->prepare("SELECT COUNT(*) FROM cars WHERE {$where}");
        $c->execute($params);
        return [true, "“{$canonical}” added as a {$label} ({$cars((int) $c->fetchColumn())} on SalesDesk). Future imports and listings use it too."];
    }
    return [true, "“{$raw}” now reads “{$canonical}”: {$cars($st['changed'])} updated. Future imports and listings use it too."];
}
