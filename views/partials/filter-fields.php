<?php
/**
 * SalesDesk — Car filter fields (Dec 2026)
 * views/partials/filter-fields.php
 *
 * ONE set of filter controls for every car search on the public site:
 *   • /cars-for-sale/ sidebar (cars-for-sale/index.php)
 *   • the desk storefront sidebar (broker/index.php)
 *   • the homepage hero search (views/partials/hero-search-widget.php)
 * Same markup, same labels, same option lists (includes/vehicle_taxonomy.php), same styles
 * (assets/css/public.css §19 "Filter fields"). Change a field here and it changes everywhere.
 *
 * Every function returns one filter section as HTML. Options ($o):
 *   static      bool   true: an always-open section (hero, keyword); false: a <details> that collapses
 *   open        bool   collapsible sections: start open
 *   autosubmit  bool   add data-autosubmit (the sidebars submit on change; the hero doesn't)
 *   id          string id for the control (lets the section label point at it)
 *   label       string override the section title
 *   bare        bool   static sections only: no visible title (the homepage hero, Sfiso 8 Dec 2026). Every control
 *                      still has its name for screen readers (aria-label).
 *   empty       string Make / Province: the first option's text (default "All makes" / "All provinces")
 *   empty_min, empty_max  string Price / Year: the first options' text (default "No min" / "No max", "From" / "To")
 */

declare(strict_types=1);

require_once __DIR__ . '/../../includes/vehicle_taxonomy.php';
require_once __DIR__ . '/body-type-icon.php';

if (!function_exists('sdFfSection')) {

/** Escape for HTML. */
function sdFfE(string|int|null $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

/** data-autosubmit when the form submits on change. */
function sdFfAuto(array $o): string
{
    return !empty($o['autosubmit']) ? ' data-autosubmit' : '';
}

/**
 * The section around a control: a collapsible <details>, or a static block whose title is a <label>
 * (when it names one control) or a plain title (a group that labels itself with aria-label).
 */
function sdFfSection(string $title, string $body, array $o = [], int $count = 0): string
{
    $title = $o['label'] ?? $title;
    $badge = $count > 0 ? ' <span class="filter-section__count">' . $count . '</span>' : '';
    if (!empty($o['static'])) {
        if (!empty($o['bare'])) {
            return '<div class="filter-section filter-section--static filter-section--bare">' . $body . '</div>';
        }
        $head = !empty($o['for'])
            ? '<label class="filter-section-label" for="' . sdFfE($o['for']) . '">' . sdFfE($title) . $badge . '</label>'
            : '<span class="filter-section-label">' . sdFfE($title) . $badge . '</span>';
        return '<div class="filter-section filter-section--static">' . $head . $body . '</div>';
    }
    return '<details class="filter-section"' . (!empty($o['open']) ? ' open' : '') . '>'
         . '<summary class="filter-section-label">' . sdFfE($title) . $badge . '</summary>' . $body . '</details>';
}

/** A <select> with an empty first option. $options: value => label. */
function sdFfSelect(string $name, string $ariaLabel, string $emptyLabel, array $options, string|int|null $value, array $o = []): string
{
    $id   = !empty($o['id']) ? ' id="' . sdFfE($o['id']) . '"' : '';
    $html = '<select class="filter-select" name="' . sdFfE($name) . '"' . $id . ' aria-label="' . sdFfE($ariaLabel) . '"' . sdFfAuto($o) . '>'
          . '<option value="">' . sdFfE($emptyLabel) . '</option>';
    foreach ($options as $v => $label) {
        $sel   = $value !== null && $value !== '' && (string) $value === (string) $v ? ' selected' : '';
        $html .= '<option value="' . sdFfE($v) . '"' . $sel . '>' . sdFfE($label) . '</option>';
    }
    return $html . '</select>';
}

/** Two selects side by side with a dash (price, year, mileage). */
function sdFfMinMax(string $minHtml, string $maxHtml): string
{
    return '<div class="min-max-row">' . $minHtml . '<span class="min-max-sep" aria-hidden="true">–</span>' . $maxHtml . '</div>';
}

/** Keyword search with the shared typeahead. $o['typeahead_params']: JSON for data-typeahead-params. */
function sdFfKeyword(string $value, array $o = []): string
{
    $id  = $o['id'] ?? 'sidebarSearch';
    $box = $id . 'Box';
    $tp  = isset($o['typeahead_params']) ? " data-typeahead-params='" . sdFfE($o['typeahead_params']) . "'" : '';
    $body = '<div class="search-input-wrap">'
          . '<i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>'
          . '<input class="search-input-sidebar" type="search" name="q" id="' . sdFfE($id) . '"'
          . (!empty($o['bare']) ? ' aria-label="Keyword"' : '')
          . ' placeholder="e.g. Hilux 4x4 auto" value="' . sdFfE($value) . '"'
          . ' autocomplete="off" enterkeyhint="search" data-typeahead-box="' . sdFfE($box) . '"' . $tp . '>'
          . '<div id="' . sdFfE($box) . '" class="typeahead-box" role="listbox" aria-label="Search suggestions"></div>'
          . '</div>';
    return sdFfSection('Keyword', $body, ['static' => true, 'for' => $id] + $o);
}

/** Condition: Any · Used · New · Demo. */
function sdFfCondition(string $value, array $o = []): string
{
    $body = '<div class="pub-segment filter-segment" role="radiogroup" aria-label="Condition">';
    foreach (SD_TAX_CONDITIONS as $v => $label) {
        $body .= '<label class="pub-segment__opt"><input type="radio" name="condition" value="' . sdFfE($v) . '"'
               . sdFfAuto($o) . ($value === $v ? ' checked' : '') . '><span>' . sdFfE($label) . '</span></label>';
    }
    return sdFfSection('Condition', $body . '</div>', $o);
}

/** Sold by: All · Dealerships · Private sellers (0071, private sellers). URL value seller=dealer|private. */
function sdFfSoldBy(string $value, array $o = []): string
{
    $body = '<div class="pub-segment filter-segment" role="radiogroup" aria-label="Sold by">';
    foreach (['' => 'All', 'dealer' => 'Dealerships', 'private' => 'Private sellers'] as $v => $label) {
        $body .= '<label class="pub-segment__opt"><input type="radio" name="seller" value="' . sdFfE($v) . '"'
               . sdFfAuto($o) . ($value === $v ? ' checked' : '') . '><span>' . sdFfE($label) . '</span></label>';
    }
    return sdFfSection('Sold by', $body . '</div>', $o);
}

/** Price: No min – No max. */
function sdFfPrice(?int $min, ?int $max, array $o = []): string
{
    $steps = sdTaxStepsWith(SD_TAX_PRICE_STEPS, [$min, $max]);
    $opts  = array_combine($steps, array_map('sdTaxPriceLabel', $steps));
    return sdFfSection('Price', sdFfMinMax(
        sdFfSelect('price_min', 'Minimum price', $o['empty_min'] ?? 'No min', $opts, $min, $o),
        sdFfSelect('price_max', 'Maximum price', $o['empty_max'] ?? 'No max', $opts, $max, $o)
    ), $o);
}

/** Year: From – To. */
function sdFfYear(?int $min, ?int $max, int $floor, int $ceiling, array $o = []): string
{
    $years = [];
    for ($y = $ceiling; $y >= $floor; $y--) {
        $years[$y] = (string) $y;
    }
    return sdFfSection('Year', sdFfMinMax(
        sdFfSelect('year_min', 'Year from', $o['empty_min'] ?? 'From', $years, $min, $o),
        sdFfSelect('year_max', 'Year to', $o['empty_max'] ?? 'To', $years, $max, $o)
    ), $o);
}

/** Mileage: No min – No max. */
function sdFfMileage(?int $min, ?int $max, array $o = []): string
{
    $steps = sdTaxStepsWith(SD_TAX_MILEAGE_STEPS, [$min, $max]);
    $opts  = array_combine($steps, array_map('sdTaxKmLabel', $steps));
    return sdFfSection('Mileage', sdFfMinMax(
        sdFfSelect('mileage_min', 'Minimum mileage', 'No min', $opts, $min, $o),
        sdFfSelect('mileage_max', 'Maximum mileage', 'No max', $opts, $max, $o)
    ), $o);
}

/** Make, with live counts. $makes: make => count (or a list of makes). */
function sdFfMake(array $makes, string $value, array $o = []): string
{
    $opts = [];
    foreach ($makes as $k => $v) {
        is_int($k) ? $opts[(string) $v] = (string) $v : $opts[(string) $k] = $k . ' (' . (int) $v . ')';
    }
    return sdFfSection('Make', sdFfSelect('make', 'Make', $o['empty'] ?? 'All makes', $opts, $value, $o), ['for' => $o['id'] ?? null] + $o);
}

/** Body type tiles (icon + label), in the taxonomy's order. $values: body types as stored on cars. */
function sdFfBodyTypes(array $values, array $selected, array $o = []): string
{
    if (!$values) {
        return '';
    }
    $body = '<div class="body-tile-grid">';
    foreach (sdTaxSortBodyTypes($values) as $bt) {
        $on    = in_array($bt, $selected, true);
        $body .= '<label class="body-tile' . ($on ? ' active' : '') . '">'
               . '<input class="sr-only" type="checkbox" name="body_type[]" value="' . sdFfE($bt) . '"' . sdFfAuto($o) . ($on ? ' checked' : '') . '>'
               . sdBodyTypeIcon($bt, 'body-tile__icon')
               . '<span>' . sdFfE(sdTaxBodyLabel($bt)) . '</span></label>';
    }
    return sdFfSection('Body type', $body . '</div>', $o, count($selected));
}

/** Chips for a multi-choice list (fuel, transmission, drivetrain). */
function sdFfChips(string $title, string $name, array $options, array $selected, array $o = []): string
{
    $body = '<div class="chip-row" role="group" aria-label="' . sdFfE($title) . '">';
    foreach ($options as $opt) {
        $on    = in_array($opt, $selected, true);
        $body .= '<label class="filter-chip' . ($on ? ' active' : '') . '">'
               . '<input class="sr-only" type="checkbox" name="' . sdFfE($name) . '" value="' . sdFfE($opt) . '"' . sdFfAuto($o) . ($on ? ' checked' : '') . '>'
               . sdFfE($opt) . '</label>';
    }
    return sdFfSection($title, $body . '</div>', $o, count($selected));
}

function sdFfFuel(array $selected, array $o = []): string
{
    return sdFfChips('Fuel type', 'fuel_type[]', sdTaxFuelTypes(), $selected, $o);
}

function sdFfTransmission(array $selected, array $o = []): string
{
    return sdFfChips('Transmission', 'transmission[]', sdTaxTransmissions(), $selected, $o);
}

function sdFfDrivetrain(array $selected, array $o = []): string
{
    return sdFfChips('Drivetrain', 'drivetrain[]', sdTaxDrivetrains(), $selected, $o);
}

/** Province. $provinces: the provinces to offer (default: all nine), shown in the taxonomy's order. */
function sdFfProvince(?array $provinces, string $value, array $o = []): string
{
    $list = $provinces === null
        ? SD_TAX_PROVINCES
        : array_values(array_merge(array_intersect(SD_TAX_PROVINCES, $provinces), array_diff($provinces, SD_TAX_PROVINCES)));
    return sdFfSection('Province', sdFfSelect('province', 'Province', $o['empty'] ?? 'All provinces', array_combine($list, $list), $value, $o), ['for' => $o['id'] ?? null] + $o);
}

} // function_exists
