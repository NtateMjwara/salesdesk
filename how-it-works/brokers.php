<?php
/**
 * SalesDesk — /how-it-works/brokers (retired 21 Dec 2026)
 *
 * Sfiso, 21 Dec 2026 (docs/decisions/audience-homepages.md): the Brokers homepage (/brokers, brokers.php) replaced the
 * how-it-works page, so this address moves there for good.
 */

declare(strict_types=1);

header('Location: /brokers', true, 301);
exit;
