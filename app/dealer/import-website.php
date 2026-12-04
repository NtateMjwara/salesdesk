<?php
/**
 * RETIRED (29 Nov 2026, Sfiso): website import is hidden from every page and marked for deletion
 * (docs/open-items.md). This page only sends people to the Import hub.
 *
 * Dec 2026 speed audit (P3): the old page body (never shown since the redirect was added) is gone, so the strict
 * Content-Security-Policy has no inline code to block here. Delete this file, includes/importers/WebsiteImporter.php
 * and SchemaOrgVehicleParser.php when that's decided (only website import loads them; keep MotusShowroomParser.php,
 * which Motus import needs). The page is in git history (branch claude/perf-p2) if it is ever revived.
 */
require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';

applyCachePolicy('auth');
require_once __DIR__ . '/../../includes/dealer_context.php';
$ws = requireDealerWorkspace(['inventory_refresh' => true]);
redirect('/app/dealer/import');
