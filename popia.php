<?php
/**
 * SalesDesk — /popia: the POPIA section of the privacy policy (13 Dec 2026, docs/decisions/legal-pages.md).
 * The footer's "POPIA" link and any old link land on /privacy#popia.
 */

declare(strict_types=1);

header('Location: /privacy#popia', true, 301);
exit;
