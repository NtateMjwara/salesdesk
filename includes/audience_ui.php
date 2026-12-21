<?php
/**
 * SalesDesk — building blocks of the Brokers and Dealerships homepages (/brokers, /dealers), Dec 2026.
 *
 * Sfiso, 21 Dec 2026 (docs/decisions/audience-homepages.md): the audience strip on top of the header (Buyers ·
 * Brokers · Dealerships) has a homepage for each. These two replace the how-it-works pages (which now redirect) and
 * follow Sfiso's approved mockup. Styles: assets/css/audience.css · Behaviour: assets/js/audience.js.
 *
 * Rule for both pages (Sfiso, 21 Dec 2026): no prices, fees, plan cards, calculators or commission figures. Brokers
 * earning commission is said in words only. Plans and prices are shown in the portal after sign-up.
 */

declare(strict_types=1);

/** Escape for HTML. */
function sdAuE(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

/** A Font Awesome icon in the page's orange square (names written out in full, see CLAUDE.md). */
function sdAuIcon(string $faClass): string
{
    return '<span class="au-icon" aria-hidden="true"><i class="' . sdAuE($faClass) . '"></i></span>';
}

/** Ticks under a hero or in a card. @param list<string> $items */
function sdAuList(array $items, string $class = 'au-list'): string
{
    $out = '';
    foreach ($items as $item) {
        $out .= '<li><i class="fa-solid fa-check" aria-hidden="true"></i>' . sdAuE($item) . '</li>';
    }
    return '<ul class="' . sdAuE($class) . '">' . $out . '</ul>';
}

/** A section heading: eyebrow, title, optional line under it. */
function sdAuHead(string $eyebrow, string $title, string $sub = ''): string
{
    return '<div class="au-head"><p class="au-eyebrow">' . sdAuE($eyebrow) . '</p><h2>' . sdAuE($title) . '</h2>'
        . ($sub !== '' ? '<p>' . sdAuE($sub) . '</p>' : '') . '</div>';
}

/** Features: icon, title, line. @param list<array{0:string,1:string,2:string}> $items  [fa class, title, text] */
function sdAuFeatures(array $items, bool $flush = false): string
{
    $out = '';
    foreach ($items as [$icon, $title, $text]) {
        $out .= '<div class="au-feat">' . sdAuIcon($icon) . '<span><strong>' . sdAuE($title) . '</strong>' . sdAuE($text) . '</span></div>';
    }
    return '<div class="au-feats' . ($flush ? ' au-feats--flush' : '') . '">' . $out . '</div>';
}

/**
 * The section bar under the header: links to the page's sections and the sign-up button (hidden where the
 * phone sign-up bar takes over). @param list<array{0:string,1:string}> $links  [section id, label]
 */
function sdAuJump(array $links, string $ctaLabel, string $ctaHref): string
{
    $out = '';
    foreach ($links as [$id, $label]) {
        $out .= '<a class="au-jump__link" href="#' . sdAuE($id) . '" data-au-jump>' . sdAuE($label) . '</a>';
    }
    return '<div class="au-jump" data-au-jumpbar><div class="au-jump__inner sd-container">'
        . '<nav class="au-jump__links" aria-label="On this page">' . $out . '</nav>'
        . '<a class="pub-btn pub-btn-accent pub-btn-sm" href="' . sdAuE($ctaHref) . '">' . sdAuE($ctaLabel) . '</a>'
        . '</div></div>';
}

/**
 * How it works: the two ways, each a row of steps. The first step is the shared start (orange), the last the
 * end (ink). With JavaScript a switch shows one way at a time; without it both rows show under their names.
 * @param list<array{0:string,1:list<array{0:string,1:string}>}> $ways  [name, [[title, text], ...]]
 */
function sdAuSteps(string $id, string $label, array $ways): string
{
    $buttons = '';
    $rows    = '';
    foreach ($ways as $i => [$name, $steps]) {
        $buttons .= '<button type="button" aria-pressed="' . ($i === 0 ? 'true' : 'false') . '" data-au-way="' . $i . '">' . sdAuE($name) . '</button>';
        $items = '';
        $last  = count($steps) - 1;
        foreach ($steps as $n => [$title, $text]) {
            $kind = $n === 0 ? ' au-step--start' : ($n === $last ? ' au-step--end' : '');
            $items .= '<li class="au-step' . $kind . '"><span class="au-step__num">' . ($n + 1) . '</span>'
                . '<span><strong>' . sdAuE($title) . '</strong><span class="au-step__text">' . sdAuE($text) . '</span></span></li>';
        }
        $rows .= '<p class="au-steps-way" data-au-way-name>' . sdAuE($name) . '</p>'
            . '<ol class="au-steps" data-au-way-steps="' . $i . '">' . $items . '</ol>';
    }
    return '<div data-au-ways id="' . sdAuE($id) . '-ways">'
        . '<div class="au-path" role="group" aria-label="' . sdAuE($label) . '" hidden data-au-switch>' . $buttons . '</div>'
        . $rows . '</div>';
}

/** One car of the desk mock (art is the SVG's inner shapes, written in the page). */
function sdAuCar(string $svg, string $meta, string $name, int $price): string
{
    return '<div class="au-car"><div class="au-car__art"><svg viewBox="0 0 210 100" aria-hidden="true">' . $svg . '</svg></div>'
        . '<div class="au-car__detail">' . sdAuE($meta) . '<strong>' . sdAuE($name) . '</strong><b>' . sdAuE(sdRand($price)) . '</b></div></div>';
}

/** A browser-window frame around a mock. */
function sdAuWindow(string $address, string $innerHtml, string $label): string
{
    return '<figure class="au-win" aria-label="' . sdAuE($label) . '"><div class="au-win__bar" aria-hidden="true"><i></i><i></i><i></i><span>'
        . sdAuE($address) . '</span></div><div class="au-win__body">' . $innerHtml . '</div></figure>';
}

/** Figures in a mock. @param list<array{0:string,1:string}> $items  [label, value] */
function sdAuMetrics(array $items): string
{
    $out = '';
    foreach ($items as [$label, $value]) {
        $out .= '<div class="au-metric"><small>' . sdAuE($label) . '</small><strong>' . sdAuE($value) . '</strong></div>';
    }
    return '<div class="au-metrics">' . $out . '</div>';
}

/**
 * A table. Cells are text, or ['pill' => text, 'tone' => ''|'orange'|'green']. $stack lays rows out as label: value
 * on phones. @param list<string> $head @param list<list<string|array>> $rows
 */
function sdAuTable(array $head, array $rows, bool $stack = false, string $extraClass = ''): string
{
    $th = '';
    foreach ($head as $h) {
        $th .= '<th scope="col">' . sdAuE($h) . '</th>';
    }
    $body = '';
    foreach ($rows as $row) {
        $body .= '<tr>';
        foreach ($row as $i => $cell) {
            $html = is_array($cell)
                ? '<span class="au-pill' . (!empty($cell['tone']) ? ' au-pill--' . sdAuE($cell['tone']) : '') . '">' . sdAuE($cell['pill']) . '</span>'
                : sdAuE($cell);
            $body .= '<td data-label="' . sdAuE($head[$i] ?? '') . '">' . $html . '</td>';
        }
        $body .= '</tr>';
    }
    return '<table class="au-table' . ($stack ? ' au-table--stack' : '') . ($extraClass !== '' ? ' ' . sdAuE($extraClass) : '') . '">'
        . '<thead><tr>' . $th . '</tr></thead><tbody>' . $body . '</tbody></table>';
}

/** The FAQ (views/partials/faq.php). Answers are plain text. @param list<array{0:string,1:string}> $faqs */
function sdAuFaq(array $faqs): string
{
    $faqItems = $faqs;
    $faqAnswerHtml = false;
    ob_start();
    require __DIR__ . '/../views/partials/faq.php';
    return '<div class="au-faq">' . ob_get_clean() . '</div>';
}

/** The sign-up bar that stays at the bottom of the screen on phones. */
function sdAuPhoneBar(string $howId, string $ctaLabel, string $ctaHref): string
{
    return '<div class="au-mcta"><a class="pub-btn pub-btn-ghost" href="#' . sdAuE($howId) . '" data-au-jump>How it works</a>'
        . '<a class="pub-btn pub-btn-accent" href="' . sdAuE($ctaHref) . '">' . sdAuE($ctaLabel) . '</a></div>';
}
