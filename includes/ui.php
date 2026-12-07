<?php
/**
 * SalesDesk — shared UI components for logged-in pages (UX campaign phase 1, docs/ux/brief.md §3).
 *
 * Every function returns escaped HTML. Styles: assets/css/ui.css. Behaviour: assets/js/app.js
 * (all components work without JavaScript; the script only makes them smoother).
 * See them all live at /app/admin/ui-kit (superadmin).
 *
 * Rules: one primary action per screen; one way to show a status (sdUiPill); one tab style
 * (sdUiSegmented); one filter pattern (sdUiFilterBar); every empty list says what to do next (sdUiEmpty).
 */

declare(strict_types=1);

function sdUiE(mixed $v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

/** "Lead *pipeline*" → Lead <em>pipeline</em> (the serif italic accent of page titles). */
function sdUiTitleText(string $title): string
{
    return preg_replace('/\*([^*]+)\*/', '<em>$1</em>', sdUiE($title));
}

/**
 * Page header: title (serif, with an optional *italic* word), one line of context, actions on
 * the right. $actionsHtml is trusted HTML (usually sdUiButton() output).
 */
function sdUiPageHeader(string $title, string $sub = '', string $actionsHtml = '', ?string $backHref = null, string $backLabel = 'Back'): string
{
    $back = $backHref ? '<a class="ui-back" href="' . sdUiE($backHref) . '"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i> ' . sdUiE($backLabel) . '</a>' : '';
    return '<header class="ui-page-head">' . $back
        . '<div class="ui-page-head__row"><div class="ui-page-head__text">'
        . '<h1 class="ui-title">' . sdUiTitleText($title) . '</h1>'
        . ($sub !== '' ? '<p class="ui-page-head__sub">' . sdUiE($sub) . '</p>' : '')
        . '</div>' . ($actionsHtml !== '' ? '<div class="ui-page-head__actions">' . $actionsHtml . '</div>' : '')
        . '</div></header>';
}

/** A button or button-styled link. $variant: primary | secondary | ghost | danger. */
function sdUiButton(string $label, ?string $href = null, string $variant = 'secondary', string $icon = '', array $attrs = []): string
{
    $cls = 'ui-btn ui-btn--' . $variant . (isset($attrs['class']) ? ' ' . $attrs['class'] : '');
    unset($attrs['class']);
    $extra = '';
    foreach ($attrs as $k => $v) {
        $extra .= ' ' . sdUiE($k) . ($v === true ? '' : '="' . sdUiE($v) . '"');
    }
    $inner = ($icon ? '<i class="' . sdUiE($icon) . '" aria-hidden="true"></i>' : '') . '<span>' . sdUiE($label) . '</span>';
    return $href !== null
        ? '<a class="' . $cls . '" href="' . sdUiE($href) . '"' . $extra . '>' . $inner . '</a>'
        : '<button class="' . $cls . '"' . (isset($attrs['type']) ? '' : ' type="button"') . $extra . '>' . $inner . '</button>';
}

/** Every state any list shows, with its one label and colour. */
const SD_UI_STATES = [
    // Leads
    'new'         => ['New', 'blue'],
    'contacted'   => ['Contacted', 'amber'],
    'test_drive'  => ['Test drive', 'teal'],
    'negotiation' => ['Negotiating', 'purple'],
    'closed'      => ['Closed', 'green'],
    'lost'        => ['Lost', 'grey'],
    // Cars
    'active'      => ['Active', 'green'],
    'paused'      => ['Paused', 'amber'],
    'sold'        => ['Sold', 'blue'],
    'draft'       => ['Draft', 'grey'],
    // Money and accounts
    'pending'     => ['Pending', 'amber'],
    'approved'    => ['Approved', 'blue'],
    'paid'        => ['Paid', 'green'],
    'overdue'     => ['Overdue', 'red'],
    'failed'      => ['Failed', 'red'],
    'verified'    => ['Verified', 'green'],
    'unverified'  => ['Unverified', 'grey'],
    'suspended'   => ['Suspended', 'red'],
    'rejected'    => ['Rejected', 'red'],
    'left'        => ['Left', 'grey'],   // 0057 audit: a sales exec who left a dealership, or was removed
];

/**
 * The one status pill. $state is a key of SD_UI_STATES (or any word, shown neutral); $label
 * overrides the text; $tone forces a colour (blue | green | amber | red | teal | purple | grey).
 */
function sdUiPill(string $state, ?string $label = null, ?string $tone = null): string
{
    [$defLabel, $defTone] = SD_UI_STATES[$state] ?? [ucfirst(str_replace('_', ' ', $state)), 'grey'];
    return '<span class="ui-pill ui-pill--' . sdUiE($tone ?? $defTone) . '">' . sdUiE($label ?? $defLabel) . '</span>';
}

/**
 * The one tab style: views of the same list. $items: key => ['label' => …, 'href' => …, 'count' => int|null,
 * 'alert' => bool]. Scrolls sideways on phones, with the active one brought into view.
 */
function sdUiSegmented(array $items, string $active, string $ariaLabel): string
{
    $html = '<nav class="ui-seg" aria-label="' . sdUiE($ariaLabel) . '"><div class="ui-seg__track">';
    foreach ($items as $key => $it) {
        $on = (string) $key === $active;
        $html .= '<a class="ui-seg__item' . ($on ? ' is-active' : '') . (!empty($it['alert']) ? ' is-alert' : '') . '" href="' . sdUiE($it['href']) . '"'
            . ($on ? ' aria-current="page"' : '') . '>' . sdUiE($it['label'])
            . (isset($it['count']) ? ' <span class="ui-seg__count">' . (int) $it['count'] . '</span>' : '') . '</a>';
    }
    return $html . '</div></nav>';
}

/**
 * The one filter pattern (brief §4): a search box, a "Filters" panel (a dropdown on desktop, a
 * bottom sheet on phones), removable chips for what's applied, and the result count. Applies as
 * you change it (assets/js/app.js); without JavaScript, Enter and the panel's Apply button submit.
 *
 * $o = [
 *   'action'   => '/app/dealer/leads',           // where the GET form goes
 *   'params'   => $_GET,                          // current query (filters are read from it)
 *   'search'   => ['name' => 'q', 'placeholder' => 'Search leads…'],   // or null
 *   'fields'   => [['name' => 'status', 'label' => 'Stage', 'options' => ['' => 'Any', 'new' => 'New', …]], …],
 *   'keep'     => ['view'],                       // params carried through untouched (e.g. the segmented view)
 *   'count'    => 12, 'noun' => ['lead', 'leads'],
 * ]
 */
function sdUiFilterBar(array $o): string
{
    $action = (string) ($o['action'] ?? '');
    $params = $o['params'] ?? [];
    $search = $o['search'] ?? null;
    $fields = $o['fields'] ?? [];
    $keep   = $o['keep'] ?? [];
    $url    = static function (array $p) use ($action): string {
        $p = array_filter($p, static fn($v): bool => $v !== '' && $v !== null);
        return $action . ($p ? '?' . http_build_query($p) : '');
    };
    $known = array_merge($search ? [$search['name']] : [], array_column($fields, 'name'), $keep);
    $current = array_intersect_key($params, array_flip($known));

    // Chips for every applied filter (and the search term), each removing just itself.
    $chips = [];
    if ($search && trim((string) ($params[$search['name']] ?? '')) !== '') {
        $p = $current; unset($p[$search['name']]);
        $chips[] = ['“' . trim((string) $params[$search['name']]) . '”', $url($p)];
    }
    $applied = 0;
    foreach ($fields as $f) {
        $v = (string) ($params[$f['name']] ?? '');
        if ($v !== '' && isset($f['options'][$v])) {
            $applied++;
            $p = $current; unset($p[$f['name']]);
            $chips[] = [$f['label'] . ': ' . $f['options'][$v], $url($p)];
        }
    }

    $html = '<form class="ui-filter" method="get" action="' . sdUiE($action) . '" role="search" data-ui-filter>';
    foreach ($keep as $k) {
        if (isset($params[$k]) && $params[$k] !== '') {
            $html .= '<input type="hidden" name="' . sdUiE($k) . '" value="' . sdUiE($params[$k]) . '">';
        }
    }
    $html .= '<div class="ui-filter__bar">';
    if ($search) {
        $id = 'uiq-' . sdUiE($search['name']);
        $html .= '<label class="ui-filter__search" for="' . $id . '"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>'
            . '<span class="sr-only">' . sdUiE($search['placeholder'] ?? 'Search') . '</span>'
            . '<input id="' . $id . '" type="search" name="' . sdUiE($search['name']) . '" value="' . sdUiE($params[$search['name']] ?? '') . '"'
            . ' placeholder="' . sdUiE($search['placeholder'] ?? 'Search') . '" autocomplete="off" enterkeyhint="search" data-ui-search></label>';
    }
    if ($fields) {
        $html .= '<details class="ui-filter__panel" data-ui-sheet><summary class="ui-btn ui-btn--secondary">'
            . '<i class="fa-solid fa-sliders" aria-hidden="true"></i><span>Filters</span>'
            . ($applied ? '<span class="ui-filter__n">' . $applied . '</span>' : '') . '</summary>'
            . '<div class="ui-sheet" role="group" aria-label="Filters"><div class="ui-sheet__grip" aria-hidden="true"></div>'
            . '<div class="ui-sheet__head"><strong>Filters</strong></div><div class="ui-sheet__body">';
        foreach ($fields as $f) {
            $fid = 'uif-' . sdUiE($f['name']);
            $html .= '<div class="ui-field"><label class="ui-field__label" for="' . $fid . '">' . sdUiE($f['label']) . '</label>'
                . '<select class="ui-input" id="' . $fid . '" name="' . sdUiE($f['name']) . '" data-ui-autosubmit>';
            foreach ($f['options'] as $val => $lab) {
                $html .= '<option value="' . sdUiE($val) . '"' . ((string) ($params[$f['name']] ?? '') === (string) $val ? ' selected' : '') . '>' . sdUiE($lab) . '</option>';
            }
            $html .= '</select></div>';
        }
        $html .= '</div><div class="ui-sheet__foot">'
            . '<a class="ui-btn ui-btn--ghost" href="' . sdUiE($url(array_intersect_key($current, array_flip($keep)))) . '">Clear all</a>'
            . '<button class="ui-btn ui-btn--primary" type="submit">Show results</button></div></div></details>';
    }
    $html .= '</div>';

    if ($chips || isset($o['count'])) {
        $html .= '<div class="ui-filter__applied">';
        foreach ($chips as [$label, $href]) {
            $html .= '<a class="ui-chip" href="' . sdUiE($href) . '" aria-label="Remove filter ' . sdUiE($label) . '">' . sdUiE($label)
                . ' <i class="fa-solid fa-xmark" aria-hidden="true"></i></a>';
        }
        if (count($chips) > 1) {
            $html .= '<a class="ui-filter__clear" href="' . sdUiE($url(array_intersect_key($current, array_flip($keep)))) . '">Clear all</a>';
        }
        if (isset($o['count'])) {
            [$one, $many] = $o['noun'] ?? ['result', 'results'];
            $n = (int) $o['count'];
            $html .= '<span class="ui-filter__count" aria-live="polite">' . $n . ' ' . sdUiE($n === 1 ? $one : $many) . '</span>';
        }
        $html .= '</div>';
    }
    return $html . '<noscript><button class="ui-btn ui-btn--secondary ui-filter__go" type="submit">Search</button></noscript></form>';
}

/**
 * Empty state: why it's empty and the next step. $actions: list of [label, href, variant?].
 * $kind: first-use (default) | no-results | done.
 */
function sdUiEmpty(string $title, string $text = '', array $actions = [], string $icon = 'fa-regular fa-folder-open', string $kind = 'first-use'): string
{
    $btns = '';
    foreach ($actions as $i => $a) {
        $btns .= sdUiButton($a[0], $a[1], $a[2] ?? ($i === 0 ? 'primary' : 'secondary'));
    }
    return '<div class="ui-empty ui-empty--' . sdUiE($kind) . '"><span class="ui-empty__icon"><i class="' . sdUiE($icon) . '" aria-hidden="true"></i></span>'
        . '<p class="ui-empty__title">' . sdUiE($title) . '</p>'
        . ($text !== '' ? '<p class="ui-empty__text">' . sdUiE($text) . '</p>' : '')
        . ($btns !== '' ? '<div class="ui-empty__actions">' . $btns . '</div>' : '') . '</div>';
}

/** Stat card: a number, its label, an optional sub-line; tappable when it leads somewhere. */
function sdUiStat(string $value, string $label, string $sub = '', ?string $href = null, string $tone = ''): string
{
    $tag   = $href ? 'a' : 'div';
    $attrs = $href ? ' href="' . sdUiE($href) . '"' : '';
    return '<' . $tag . ' class="ui-stat' . ($tone ? ' ui-stat--' . sdUiE($tone) : '') . '"' . $attrs . '>'
        . '<span class="ui-stat__value">' . sdUiE($value) . '</span><span class="ui-stat__label">' . sdUiE($label) . '</span>'
        . ($sub !== '' ? '<span class="ui-stat__sub">' . sdUiE($sub) . '</span>' : '')
        . ($href ? '<i class="fa-solid fa-chevron-right ui-stat__go" aria-hidden="true"></i>' : '') . '</' . $tag . '>';
}

/**
 * List row: the one row for leads, cars, users, invoices. $o: title, sub, meta (list of strings),
 * pill (HTML from sdUiPill), value (right-hand text), href, initials or icon (the round lead),
 * extra (trusted HTML under the meta line, e.g. flags), active (bool: the row that's open),
 * muted (bool: title shown quieter, e.g. "Buyer details removed").
 */
function sdUiRow(array $o): string
{
    $tag  = !empty($o['href']) ? 'a' : 'div';
    $lead = '';
    if (!empty($o['icon'])) {
        $lead = '<span class="ui-row__lead' . (!empty($o['tone']) ? ' ui-row__lead--' . sdUiE($o['tone']) : '') . '"><i class="' . sdUiE($o['icon']) . '" aria-hidden="true"></i></span>';
    } elseif (!empty($o['initials'])) {
        $lead = '<span class="ui-row__lead">' . sdUiE($o['initials']) . '</span>';
    }
    $meta = '';
    foreach ($o['meta'] ?? [] as $m) {
        $meta .= '<span>' . sdUiE($m) . '</span>';
    }
    $active = !empty($o['active']);
    return '<' . $tag . ' class="ui-row' . ($active ? ' is-active' : '') . '"' . ($tag === 'a' ? ' href="' . sdUiE($o['href']) . '"' : '')
        . ($active ? ' aria-current="true"' : '') . '>' . $lead
        . '<span class="ui-row__main"><span class="ui-row__title' . (!empty($o['muted']) ? ' is-muted' : '') . '">' . sdUiE($o['title'] ?? '') . '</span>'
        . (!empty($o['sub']) ? '<span class="ui-row__sub">' . sdUiE($o['sub']) . '</span>' : '')
        . ($meta !== '' ? '<span class="ui-row__meta">' . $meta . '</span>' : '')
        . (!empty($o['extra']) ? '<span class="ui-row__extra">' . $o['extra'] . '</span>' : '') . '</span>'
        . '<span class="ui-row__side">' . ($o['pill'] ?? '')
        . (isset($o['value']) ? '<span class="ui-row__value">' . sdUiE($o['value']) . '</span>' : '') . '</span>'
        . ($tag === 'a' ? '<i class="fa-solid fa-chevron-right ui-row__go" aria-hidden="true"></i>' : '') . '</' . $tag . '>';
}

/**
 * Action bar: the screen's primary action (and at most one secondary). Fixed above the tab bar
 * on phones, so it's in thumb reach; an ordinary right-aligned row on desktop.
 */
function sdUiActionBar(string $innerHtml): string
{
    return '<div class="ui-actionbar"><div class="ui-actionbar__inner">' . $innerHtml . '</div></div>';
}

/** Form field: label above, control, help or error below. $controlHtml is trusted HTML. */
function sdUiField(string $label, string $controlHtml, string $forId, string $help = '', string $error = ''): string
{
    return '<div class="ui-field' . ($error !== '' ? ' has-error' : '') . '"><label class="ui-field__label" for="' . sdUiE($forId) . '">' . sdUiE($label) . '</label>'
        . $controlHtml
        . ($error !== '' ? '<p class="ui-field__error">' . sdUiE($error) . '</p>' : ($help !== '' ? '<p class="ui-field__help">' . sdUiE($help) . '</p>' : ''))
        . '</div>';
}

/**
 * Attributes for a form that needs a confirm step (mark lost, suspend, erase): a bottom sheet on
 * phones, a dialog on desktop. Usage: <form method="post" <?= sdUiConfirmAttrs('Mark this lead as lost?', 'It leaves the pipeline. You can reopen it later.', 'Mark lost') ?>>
 */
function sdUiConfirmAttrs(string $question, string $detail = '', string $okLabel = 'Confirm', bool $danger = true): string
{
    return 'data-ui-confirm="' . sdUiE($question) . '" data-ui-confirm-detail="' . sdUiE($detail) . '" data-ui-confirm-ok="' . sdUiE($okLabel) . '"'
        . ($danger ? ' data-ui-confirm-danger' : '');
}

/**
 * Floating action button: the screen's "add" action in thumb reach on phones (e.g. List a car).
 * Hidden on desktop, where the page header's primary button does the job; on phones the header's
 * primary button is hidden instead, so there's only ever one.
 */
function sdUiFab(string $label, string $href, string $icon = 'fa-solid fa-plus'): string
{
    return '<a class="ui-fab" href="' . sdUiE($href) . '"><i class="' . sdUiE($icon) . '" aria-hidden="true"></i><span>' . sdUiE($label) . '</span></a>';
}

/**
 * Settings screen, iPhone-style: a list of sections and the open section. On phones the list is the
 * first screen and a section opens on its own with a Back link (?section= in the address); on desktop
 * the list sits on the left beside the section. $items: key => ['label', 'icon', 'href', 'sub' => ?,
 * 'pill' => ? (trusted HTML)]. $explicit: whether the address named a section (phones then show it).
 */
function sdUiSettings(array $items, string $active, bool $explicit, string $contentHtml, string $backHref): string
{
    $rows = '';
    foreach ($items as $key => $it) {
        $rows .= sdUiRow([
            'title'  => $it['label'],
            'sub'    => $it['sub'] ?? '',
            'icon'   => $it['icon'],
            'pill'   => $it['pill'] ?? '',
            'href'   => $it['href'],
            'active' => (string) $key === $active,
        ]);
    }
    return '<div class="ui-settings' . ($explicit ? ' has-section' : '') . '">'
        . '<nav class="ui-settings__nav ui-list" aria-label="Settings sections">' . $rows . '</nav>'
        . '<div class="ui-settings__content"><a class="ui-back ui-settings__back" href="' . sdUiE($backHref) . '">'
        . '<i class="fa-solid fa-chevron-left" aria-hidden="true"></i> All settings</a>' . $contentHtml . '</div></div>';
}

/** Card: a titled group of related fields or facts. $bodyHtml is trusted HTML. */
function sdUiCard(string $title, string $bodyHtml, string $sub = '', string $class = ''): string
{
    return '<section class="ui-card' . ($class !== '' ? ' ' . sdUiE($class) : '') . '"><h2 class="ui-card__title">' . sdUiTitleText($title) . '</h2>'
        . ($sub !== '' ? '<p class="ui-card__sub">' . sdUiE($sub) . '</p>' : '') . $bodyHtml . '</section>';
}

/** A value people can see but not change here, with who to ask. */
function sdUiReadonly(string $label, string $value, string $help = ''): string
{
    return '<div class="ui-field"><span class="ui-field__label">' . sdUiE($label) . '</span>'
        . '<span class="ui-readonly">' . sdUiE($value) . '</span>'
        . ($help !== '' ? '<p class="ui-field__help">' . sdUiE($help) . '</p>' : '') . '</div>';
}

/**
 * Photo picker: the current picture (or initials / an icon) and a "Choose photo" button that opens the
 * file picker; assets/js/app.js previews the new picture before saving. Works without JavaScript.
 */
function sdUiPhotoField(string $name, string $label, ?string $currentUrl, string $fallbackHtml, string $help, bool $square = false): string
{
    $id = 'photo_' . preg_replace('/\W/', '', $name);
    return '<div class="ui-photo' . ($square ? ' ui-photo--square' : '') . '">'
        . '<span class="ui-photo__preview" data-photo-preview="' . $id . '">'
        . ($currentUrl ? '<img src="' . sdUiE($currentUrl) . '" alt="">' : $fallbackHtml) . '</span>'
        . '<span class="ui-photo__text"><label class="ui-btn ui-btn--secondary" for="' . $id . '"><i class="fa-solid fa-camera" aria-hidden="true"></i><span>' . sdUiE($label) . '</span></label>'
        . '<input class="sr-only" type="file" id="' . $id . '" name="' . sdUiE($name) . '" accept="image/jpeg,image/png,image/webp" data-photo-input="' . $id . '">'
        . '<span class="ui-field__help">' . sdUiE($help) . '</span></span></div>';
}

/**
 * "Copy" button for a link or code. Hidden until assets/js/app.js shows it (copying needs JavaScript),
 * so without JavaScript nobody sees a button that does nothing.
 */
function sdUiCopyButton(string $text, string $label = 'Copy link'): string
{
    return '<button class="ui-btn ui-btn--secondary" type="button" data-ui-copy="' . sdUiE($text) . '" hidden>'
        . '<i class="fa-regular fa-copy" aria-hidden="true"></i><span>' . sdUiE($label) . '</span></button>';
}

/**
 * Page numbers: Previous · 1 … 4 5 6 … 12 · Next. $href(int $page): string builds each link.
 */
function sdUiPager(int $page, int $pages, callable $href): string
{
    if ($pages <= 1) {
        return '';
    }
    $show = array_unique(array_filter([1, $page - 1, $page, $page + 1, $pages], static fn($p) => $p >= 1 && $p <= $pages));
    sort($show);
    $html = '<nav class="ui-pager" aria-label="Pages">';
    if ($page > 1) {
        $html .= '<a href="' . sdUiE($href($page - 1)) . '" rel="prev"><i class="fa-solid fa-chevron-left" aria-hidden="true"></i><span class="sr-only">Previous page</span></a>';
    }
    $last = 0;
    foreach ($show as $p) {
        if ($p > $last + 1) {
            $html .= '<span class="is-gap" aria-hidden="true">…</span>';
        }
        $html .= $p === $page
            ? '<span class="is-current" aria-current="page">' . $p . '</span>'
            : '<a href="' . sdUiE($href($p)) . '">' . $p . '</a>';
        $last = $p;
    }
    if ($page < $pages) {
        $html .= '<a href="' . sdUiE($href($page + 1)) . '" rel="next"><i class="fa-solid fa-chevron-right" aria-hidden="true"></i><span class="sr-only">Next page</span></a>';
    }
    return $html . '</nav>';
}

/**
 * Reason sheet (phase 4): a destructive action that asks for a reason first (reject, decline, suspend).
 * A bottom sheet on phones, a dropdown panel on desktop; works without JavaScript.
 * $hidden: name => value for the form's hidden inputs (csrf_token included by the caller).
 * $o: title (the sheet's question), detail (what will happen), field (textarea name), help,
 *     placeholder, required (bool), icon, variant (summary button variant, default secondary).
 */
function sdUiReasonSheet(string $label, array $hidden, array $o = []): string
{
    static $n = 0;
    $n++;
    $field = (string) ($o['field'] ?? 'reason');
    $id    = 'uirs-' . $n;
    $req   = !empty($o['required']);
    $html  = '<details class="ui-filter__panel ui-reason" data-ui-sheet>'
        . '<summary class="ui-btn ui-btn--' . sdUiE($o['variant'] ?? 'secondary') . '">'
        . (!empty($o['icon']) ? '<i class="' . sdUiE($o['icon']) . '" aria-hidden="true"></i>' : '') . '<span>' . sdUiE($label) . '</span></summary>'
        . '<div class="ui-sheet" role="group" aria-label="' . sdUiE($o['title'] ?? $label) . '"><div class="ui-sheet__grip" aria-hidden="true"></div>'
        . '<div class="ui-sheet__head"><strong>' . sdUiE($o['title'] ?? $label . '?') . '</strong></div>'
        . '<form method="post"' . (isset($o['action']) ? ' action="' . sdUiE($o['action']) . '"' : '') . '>';
    foreach ($hidden as $k => $v) {
        $html .= '<input type="hidden" name="' . sdUiE($k) . '" value="' . sdUiE($v) . '">';
    }
    $html .= '<div class="ui-sheet__body">'
        . (!empty($o['detail']) ? '<p class="ui-reason__detail">' . sdUiE($o['detail']) . '</p>' : '')
        . '<div class="ui-field"><label class="ui-field__label" for="' . $id . '">Reason' . ($req ? '' : ' <span class="ui-reason__opt">(optional)</span>') . '</label>'
        . '<textarea class="ui-input" id="' . $id . '" name="' . sdUiE($field) . '" maxlength="500" rows="3"' . ($req ? ' required' : '')
        . ' placeholder="' . sdUiE($o['placeholder'] ?? '') . '"></textarea>'
        . (!empty($o['help']) ? '<p class="ui-field__help">' . sdUiE($o['help']) . '</p>' : '') . '</div></div>'
        . '<div class="ui-sheet__foot"><button class="ui-btn ui-btn--danger-solid" type="submit">' . sdUiE($o['ok'] ?? $label) . '</button></div>'
        . '</form></div></details>';
    return $html;
}

/** A one-button POST form (approve, activate, reactivate). $confirm: sdUiConfirmAttrs() output or ''. */
function sdUiPostButton(string $label, array $hidden, string $variant = 'secondary', string $icon = '', string $confirm = '', string $action = ''): string
{
    $html = '<form method="post" class="ui-inline-form"' . ($action !== '' ? ' action="' . sdUiE($action) . '"' : '') . ($confirm !== '' ? ' ' . $confirm : '') . '>';
    foreach ($hidden as $k => $v) {
        $html .= '<input type="hidden" name="' . sdUiE($k) . '" value="' . sdUiE($v) . '">';
    }
    return $html . sdUiButton($label, null, $variant, $icon, ['type' => 'submit']) . '</form>';
}
