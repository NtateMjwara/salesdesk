<?php
/**
 * SalesDesk — /how-it-works/sales-exec (retired 9 Dec 2026)
 *
 * Sfiso, 9 Dec 2026: the public site keeps only the Brokers and Dealers pages. Sales executives join through their
 * dealership, so this address moves permanently to the Dealers page.
 */

declare(strict_types=1);

header('Location: /dealers', true, 301);   // the Dealerships homepage since 21 Dec 2026
exit;
