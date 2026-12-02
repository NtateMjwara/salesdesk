<?php
/**
 * SalesDesk — Desk SEO helpers
 *
 * Presentation only. Nothing in this file is read by lead submission,
 * tracking codes or commission — attribution still keys off the desk
 * slug in the URL (or a valid ?ref=).
 *
 * Title pattern for desk pages:  {Desk name} | Car Broker | SalesDesk
 * Suffixes are dropped from the right when the title would run past
 * what Google shows (~60 chars): "| SalesDesk" goes first — the site
 * name is shown above the result anyway via WebSite schema.
 *
 * Dec 2026 (Sfiso): the public organisation layer is retired. Organisations no longer appear in desk or car
 * titles, descriptions, breadcrumbs or structured data, and the /desks/{org}/ hubs redirect to /desks/
 * (docs/decisions/desk-org-seo.md). The org-hub helpers (sdDeskOrg, sdOrgHubPath, sdOrgCrumb,
 * sdOrgTitleSegment, sdBrandPhrase …) went with it.
 */

declare(strict_types=1);

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/functions.php';

/**
 * Build a <title> from a primary part plus optional suffixes, adding
 * each suffix only while the whole thing still fits in $max chars.
 * The primary part is always kept, however long.
 */
function sdSeoTitle(string $primary, array $suffixes, int $max = 60): string
{
    $title = trim($primary);
    foreach ($suffixes as $suffix) {
        $suffix = trim((string) $suffix);
        if ($suffix === '') {
            continue;
        }
        $candidate = $title . ' | ' . $suffix;
        if (mb_strlen($candidate) <= $max) {
            $title = $candidate;
        }
    }
    return $title;
}

/**
 * False for the onboarding default ("My SalesDesk") and other names
 * that would give hundreds of identical titles. Desks without a real
 * name are served with noindex until the broker renames them.
 */
function sdDeskHasRealName(?string $name): bool
{
    $n = mb_strtolower(trim((string) $name));
    return $n !== '' && !in_array($n, ['my salesdesk', 'my sales desk', 'salesdesk', 'my desk'], true);
}

/**
 * Meta description for a desk storefront, ≤160 chars.
 *   "Thabo's Desk: car broker in Sandton, Gauteng · 34 cars from verified dealerships. {tagline}"
 */
function sdDeskMetaDescription(string $deskName, string $location, int $carCount, ?string $tagline): string
{
    $parts   = [$deskName . ': car broker' . ($location !== '' ? ' in ' . $location : '')];
    $parts[] = $carCount . ' car' . ($carCount === 1 ? '' : 's') . ' from verified dealerships';

    $out = implode(' · ', $parts) . '.';
    if ($tagline) {
        $out .= ' ' . trim($tagline);
    }
    return mb_strimwidth($out, 0, 160, '…');
}
