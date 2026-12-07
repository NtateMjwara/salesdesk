<?php
/**
 * SalesDesk — how-it-works pages: shared components (Dec 2026, branch claude/dealer-hiw).
 *
 * Every how-it-works page built from Sfiso's mockups (brokers, dealerships; sales execs next) is assembled from
 * these helpers, so the pages share one structure and one stylesheet (assets/css/hw.css, .hw-*). Each helper
 * returns HTML. Text arguments are plain text and escaped here; "*word*" in a title becomes the orange highlight
 * and "\n" a line break. Arguments named $html / ending in Html are trusted HTML built by the page.
 *
 * Calculators: markup in the page, behaviour in assets/js/how-it-works.js ([data-hw-calc]).
 */

declare(strict_types=1);

function sdHwE(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

/** Escaped text: "*word*" → highlight, "\n" → <br>. */
function sdHwText(string $t): string
{
    return nl2br(preg_replace('/\*([^*]+)\*/', '<span class="hw-hl">$1</span>', sdHwE($t)), false);
}

/** An icon tile. $icon is a Font Awesome solid name without the prefix ("chart-line"); $tone '' or 'green'. */
function sdHwIcon(string $icon, string $tone = ''): string
{
    return '<span class="hw-icon' . ($tone !== '' ? ' hw-icon--' . sdHwE($tone) : '') . '"><i class="fa-solid fa-' . sdHwE($icon) . '" aria-hidden="true"></i></span>';
}

/** A site button. $kind 'accent' | 'ghost'; $arrow adds the → icon. */
function sdHwButton(string $label, string $href, string $kind = 'accent', bool $arrow = false, string $extra = ''): string
{
    return '<a class="pub-btn pub-btn-' . sdHwE($kind) . ($extra !== '' ? ' ' . sdHwE($extra) : '') . '" href="' . sdHwE($href) . '">' . sdHwE($label)
        . ($arrow ? ' <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>' : '') . '</a>';
}

/** Ticks in a row (hero), each a short phrase. */
function sdHwChecks(array $items, bool $center = false): string
{
    $out = '';
    foreach ($items as $t) {
        $out .= '<span><i class="fa-solid fa-check" aria-hidden="true"></i> ' . sdHwE($t) . '</span>';
    }
    return '<div class="hw-checks' . ($center ? ' hw-checks--center' : '') . '">' . $out . '</div>';
}

/**
 * The hero: eyebrow, title (use "\n" between lines and *…* for the highlighted line), sub, buttons, checks,
 * and a picture on the right.
 *
 * @param array{eyebrow:string,title:string,sub:string,actions:list<array{0:string,1:string,2?:string,3?:bool}>,checks?:list<string>,visualHtml?:string} $o
 */
function sdHwHero(array $o): string
{
    $btns = '';
    foreach ($o['actions'] as $a) {
        $btns .= sdHwButton($a[0], $a[1], $a[2] ?? 'accent', $a[3] ?? false);
    }
    return '<div class="hw-hero"><div class="hw-wrap hw-hero__grid"><div>'
        . '<div class="hw-eyebrow">' . sdHwE($o['eyebrow']) . '</div>'
        . '<h1>' . sdHwText($o['title']) . '</h1>'
        . '<p class="hw-hero__sub">' . sdHwE($o['sub']) . '</p>'
        . '<div class="hw-actions">' . $btns . '</div>'
        . (!empty($o['checks']) ? sdHwChecks($o['checks']) : '')
        . '</div><div class="hw-hero__visual">' . ($o['visualHtml'] ?? '') . '</div></div></div>';
}

/** The line of short points under the hero. @param list<array{0:string,1:string}> $items [icon, text] */
function sdHwStrip(array $items): string
{
    $out = '';
    foreach ($items as [$icon, $text]) {
        $out .= '<span><i class="fa-solid fa-' . sdHwE($icon) . '" aria-hidden="true"></i> ' . sdHwE($text) . '</span>';
    }
    return '<div class="hw-strip"><div class="hw-wrap">' . $out . '</div></div>';
}

/** A page section. $tone '' | 'soft' | 'dark'; $class adds e.g. 'hw-cta'. */
function sdHwSection(string $innerHtml, string $tone = '', string $id = '', string $class = ''): string
{
    $cls = 'hw-section' . ($tone !== '' ? ' hw-section--' . $tone : '') . ($class !== '' ? ' ' . $class : '');
    return '<section class="' . sdHwE($cls) . '"' . ($id !== '' ? ' id="' . sdHwE($id) . '"' : '') . '><div class="hw-wrap">' . $innerHtml . '</div></section>';
}

/** Centred section heading. */
function sdHwHead(string $eyebrow, string $title, string $sub = ''): string
{
    return '<div class="hw-head"><div class="hw-eyebrow">' . sdHwE($eyebrow) . '</div><h2>' . sdHwText($title) . '</h2>'
        . ($sub !== '' ? '<p>' . sdHwE($sub) . '</p>' : '') . '</div>';
}

/** Left-aligned heading with paragraphs, for the text side of a split section. @param list<string> $paras */
function sdHwIntro(string $eyebrow, string $title, array $paras = [], string $afterHtml = ''): string
{
    $p = '';
    foreach ($paras as $t) {
        $p .= '<p class="hw-lead">' . sdHwE($t) . '</p>';
    }
    return '<div class="hw-eyebrow">' . sdHwE($eyebrow) . '</div><h2>' . sdHwText($title) . '</h2>' . $p . $afterHtml;
}

/** Two columns that stack on tablets and phones. */
function sdHwSplit(string $leftHtml, string $rightHtml): string
{
    return '<div class="hw-split"><div>' . $leftHtml . '</div>' . $rightHtml . '</div>';
}

/** A grid of 2, 3 or 4 columns. @param list<string> $itemsHtml */
function sdHwGrid(array $itemsHtml, int $cols = 2): string
{
    return '<div class="hw-grid hw-grid--' . $cols . '">' . implode('', $itemsHtml) . '</div>';
}

/**
 * A card: optional tag (top right), icon, title, text, and up to a few ticks under a rule.
 *
 * @param array{tag?:string,tagTone?:string,icon?:string,tone?:string,title?:string,text?:string,ticks?:list<string>,compact?:bool,bodyHtml?:string,class?:string} $o
 */
function sdHwCard(array $o): string
{
    $cls = 'hw-card' . (!empty($o['compact']) ? ' hw-card--compact' : '') . (empty($o['icon']) ? ' hw-card--plain' : '')
         . (!empty($o['class']) ? ' ' . $o['class'] : '');
    $ticks = '';
    foreach ($o['ticks'] ?? [] as $t) {
        $ticks .= '<li>' . sdHwE($t) . '</li>';
    }
    return '<article class="' . sdHwE($cls) . '">'
        . (!empty($o['tag']) ? '<span class="hw-tag' . (!empty($o['tagTone']) ? ' hw-tag--' . sdHwE($o['tagTone']) : '') . '">' . sdHwE($o['tag']) . '</span>' : '')
        . (!empty($o['icon']) ? sdHwIcon($o['icon'], $o['tone'] ?? '') : '')
        . (!empty($o['title']) ? '<h3>' . sdHwText($o['title']) . '</h3>' : '')
        . (!empty($o['text']) ? '<p>' . sdHwE($o['text']) . '</p>' : '')
        . ($ticks !== '' ? '<ul class="hw-ticks">' . $ticks . '</ul>' : '')
        . ($o['bodyHtml'] ?? '')
        . '</article>';
}

/** Icon + title + one line, stacked. @param list<array{0:string,1:string,2:string,3?:string}> $items [icon, title, text, tone] */
function sdHwFeatures(array $items, bool $spaced = false): string
{
    $out = '';
    foreach ($items as $f) {
        $out .= '<div class="hw-feature">' . sdHwIcon($f[0], $f[3] ?? '') . '<div><strong>' . sdHwE($f[1]) . '</strong><p>' . sdHwE($f[2]) . '</p></div></div>';
    }
    return '<div class="hw-features' . ($spaced ? ' hw-features--spaced' : '') . '">' . $out . '</div>';
}

/** Four compact cards: icon, title, line (who it's for, distribution partners). @param list<array{0:string,1:string,2:string}> $items */
function sdHwProfiles(array $items): string
{
    $cards = [];
    foreach ($items as [$icon, $title, $text]) {
        $cards[] = sdHwCard(['icon' => $icon, 'title' => $title, 'text' => $text, 'compact' => true]);
    }
    return sdHwGrid($cards, 4);
}

/** A boxed step above (or below) the branches. */
function sdHwStepBox(string $title, string $text = '', bool $after = false): string
{
    return '<div class="hw-stepbox' . ($after ? ' hw-stepbox--after' : '') . '"><strong>' . sdHwE($title) . '</strong>'
        . ($text !== '' ? '<p>' . sdHwE($text) . '</p>' : '') . '</div>';
}

/** The bracket joining a step box to the two branches below it. */
function sdHwConnector(): string
{
    return '<div class="hw-connector" aria-hidden="true"></div>';
}

/** One branch of numbered steps. $tone '' (orange) or 'green'. @param list<array{0:string,1:string}> $steps */
function sdHwSteps(string $branch, array $steps, string $tone = ''): string
{
    $out = '<div class="hw-branch">' . sdHwE($branch) . '</div>';
    foreach ($steps as $i => [$t, $d]) {
        $out .= '<div class="hw-step"><span class="hw-num">' . ($i + 1) . '</span><div><strong>' . sdHwE($t) . '</strong><p>' . sdHwE($d) . '</p></div></div>';
    }
    return '<div class="hw-steps' . ($tone !== '' ? ' hw-steps--' . sdHwE($tone) : '') . '">' . $out . '</div>';
}

/**
 * One hub feeding a row of three nodes (e.g. a dealership's stock reaching three desks).
 *
 * @param array{0:string,1:string,2:string} $hub          [icon, title, line]
 * @param list<array{0:string,1:string,2:string}> $nodes   [icon, title, line]
 * @param list<string> $checks
 */
function sdHwNetwork(array $hub, array $nodes, array $checks = [], string $label = ''): string
{
    $card = static fn (array $n): string => '<div class="hw-card">' . sdHwIcon($n[0]) . '<strong>' . sdHwE($n[1]) . '</strong><p>' . sdHwE($n[2]) . '</p></div>';
    return '<div class="hw-network"' . ($label !== '' ? ' role="img" aria-label="' . sdHwE($label) . '"' : '') . '>' . $card($hub) . sdHwConnector()
        . '<div class="hw-network__nodes">' . implode('', array_map($card, $nodes)) . '</div>'
        . ($checks ? sdHwChecks($checks, true) : '') . '</div>';
}

/** A browser window for illustrations; $innerHtml goes in its padded body. */
function sdHwBrowser(string $url, string $innerHtml, string $label = ''): string
{
    return '<div class="hw-browser"' . ($label !== '' ? ' role="img" aria-label="' . sdHwE($label) . '"' : ' aria-hidden="true"') . '>'
        . '<div class="hw-browser__bar"><span class="hw-browser__dot"></span><span class="hw-browser__dot"></span><span class="hw-browser__dot"></span>'
        . '<span class="hw-browser__url">' . sdHwE($url) . '</span></div><div class="hw-mock">' . $innerHtml . '</div></div>';
}

/** A heading row inside a mock: title left, a note right. */
function sdHwMockHead(string $title, string $note = '', bool $large = false): string
{
    return '<div class="hw-mock__head' . ($large ? ' hw-mock__head--lg' : '') . '"><strong>' . sdHwE($title) . '</strong>' . ($note !== '' ? '<span>' . sdHwE($note) . '</span>' : '') . '</div>';
}

/** Figure tiles (two per row). @param list<array{0:string,1:string}> $items [label, value] */
function sdHwMetrics(array $items): string
{
    $out = '';
    foreach ($items as [$label, $value]) {
        $out .= '<div class="hw-metric"><small>' . sdHwE($label) . '</small><strong>' . sdHwE($value) . '</strong></div>';
    }
    return '<div class="hw-metrics">' . $out . '</div>';
}

/** A small bar chart: pairs of percentages (orange, green), rounded to the nearest 5. @param list<array{0:int,1:int}> $pairs */
function sdHwChart(array $pairs, string $label): string
{
    $bar = static fn (int $p): string => '<span class="hw-chart__bar hw-h-' . max(5, min(100, (int) (round($p / 5) * 5))) . '"></span>';
    $out = '';
    foreach ($pairs as [$a, $b]) {
        $out .= '<div class="hw-chart__group">' . $bar($a) . $bar($b) . '</div>';
    }
    return '<div class="hw-chart" role="img" aria-label="' . sdHwE($label) . '">' . $out . '</div>';
}

/**
 * A table. Cells are text; "*text*" in a cell is bold; a cell given as ['html' => …] is trusted HTML (e.g. a badge).
 *
 * @param list<string> $head
 * @param list<list<string|array{html:string}>> $rows
 */
function sdHwTable(array $head, array $rows, bool $compact = false): string
{
    $cell = static fn ($c): string => is_array($c) ? (string) $c['html'] : preg_replace('/\*([^*]+)\*/', '<strong>$1</strong>', sdHwE($c));
    $h = '';
    foreach ($head as $c) {
        $h .= '<th scope="col">' . sdHwE($c) . '</th>';
    }
    $b = '';
    foreach ($rows as $r) {
        $b .= '<tr>' . implode('', array_map(static fn ($c) => '<td>' . $cell($c) . '</td>', $r)) . '</tr>';
    }
    return '<div class="hw-table-wrap"><table class="hw-table' . ($compact ? ' hw-table--compact' : '') . '"><thead><tr>' . $h . '</tr></thead><tbody>' . $b . '</tbody></table></div>';
}

/** The floating note under a hero picture. $tone of the icon '' | 'green'; $value shows on the right in green. */
function sdHwToast(string $icon, string $tone, string $title, string $sub, string $value): string
{
    return '<div class="hw-toast">' . sdHwIcon($icon, $tone) . '<div><strong>' . sdHwE($title) . '</strong><p>' . sdHwE($sub) . '</p></div><b>' . sdHwE($value) . '</b></div>';
}

/** Small print. */
function sdHwNote(string $html, bool $center = false): string
{
    return '<p class="hw-note' . ($center ? ' hw-note--center' : '') . '">' . $html . '</p>';
}

/**
 * Membership cards from the live plan catalogue (includes/pricing.php): price, three lines, a button that follows
 * the visitor (sdPricingCta), "Most popular" on the featured plan and "Your plan" on the visitor's own.
 *
 * @param list<array> $plans   decorated plans (sdPricingCatalogue()['audiences'][…]['plans'])
 * @param callable(array):list<string> $lines   the three lines for a plan
 * @param array{role:string,cat:?array,myCode?:string,names?:array<string,string>,taglines?:array<string,string>} $o
 */
function sdHwPlans(array $plans, callable $lines, array $o): string
{
    if (!$plans) {
        return '';
    }
    $out = '';
    foreach ($plans as $p) {
        $name = $o['names'][$p['code']] ?? $p['name'];
        $cta  = sdPricingCta($p, $o['role'], $o['cat']);
        $label = ($o['role'] === '' && !$p['is_invoiced']) ? ($p['is_free'] ? 'Get started' : 'Get ' . $name)
               : ($name !== $p['name'] ? str_replace($p['name'], $name, $cta['label']) : $cta['label']);   // "Upgrade to Business Pro"
        $mine  = ($o['myCode'] ?? '') === $p['code'];
        $tag   = $mine ? '<span class="hw-tag hw-tag--mine">' . sdHwE($o['mineLabel'] ?? 'Your plan') . '</span>'
               : ($p['featured'] ? '<span class="hw-tag hw-tag--accent">Most popular</span>' : '');
        $ticks = '';
        foreach ($lines($p) as $l) {
            $ticks .= '<li>' . sdHwE($l) . '</li>';
        }
        $tagline = $o['taglines'][$p['code']] ?? '';
        $out .= '<article class="hw-card hw-plan' . ($p['featured'] ? ' hw-plan--featured' : '') . '">' . $tag
            . '<h3>' . sdHwE($name) . '</h3>'
            . '<div class="hw-plan__price"><strong>' . sdHwE($p['is_free'] && isset($o['freeLabel']) ? $o['freeLabel'] : $p['price_text']) . '</strong>' . ($p['is_free'] ? '' : sdHwE($p['is_invoiced'] ? $p['per_text'] . ' · invoiced' : $p['per_text'])) . '</div>'
            . ($tagline !== '' ? '<p>' . sdHwE($tagline) . '</p>' : '')
            . '<ul class="hw-ticks">' . $ticks . '</ul>'
            . sdHwButton($label, $cta['href'], $p['featured'] ? 'accent' : 'ghost', false, 'pub-btn-full')
            . '</article>';
    }
    return '<div class="hw-plans hw-plans--' . count($plans) . '">' . $out . '</div>';
}

/** The FAQ (views/partials/faq.php). Answers are trusted HTML written in the page. @param list<array{0:string,1:string}> $faqs */
function sdHwFaq(array $faqs): string
{
    $faqItems = $faqs;
    $faqAnswerHtml = true;
    ob_start();
    require __DIR__ . '/../views/partials/faq.php';
    return '<div class="hw-faq">' . ob_get_clean() . '</div>';
}

/** The closing ink band. */
function sdHwCta(string $title, string $sub, string $label, string $href): string
{
    return sdHwSection('<h2>' . sdHwText($title) . '</h2><p>' . sdHwE($sub) . '</p>' . sdHwButton($label, $href, 'accent pub-btn-lg', true), 'dark', '', 'hw-cta');
}

/** The page's <link> tag for the shared stylesheet. */
function sdHwCss(): string
{
    return '<link rel="stylesheet" href="' . htmlspecialchars(sdAsset('/assets/css/hw.css')) . '">';
}
