<?php
/**
 * SalesDesk — /how-it-works/dealers (retired 21 Dec 2026)
 *
 * Sfiso, 21 Dec 2026 (docs/decisions/audience-homepages.md): the Dealerships homepage (/dealers, dealers.php) replaced
 * the how-it-works page, so this address moves there for good.
 */

declare(strict_types=1);

header('Location: /dealers', true, 301);
exit;
