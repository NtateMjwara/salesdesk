<?php
/**
 * SalesDesk — Stitch settings  (payments, 0043)
 *
 * HOW TO USE
 *   1. Copy this file to   includes/stitch.config.php   on the server.
 *   2. Fill in the values below.
 *   3. Never commit stitch.config.php to GitHub: it holds your client secret.
 *      (includes/ is blocked from the web by .htaccess, so it isn't downloadable.)
 *
 * Until stitch.config.php exists, nothing is charged through Stitch: new monthly plans show "Request Pro", top-ups
 * and invoices are paid by EFT, and payouts are recorded by hand.
 *
 * WHERE TO FIND THE VALUES
 *   Stitch dashboard → Developers / Clients: the client ID and client secret. Test clients start with "test-".
 *   You can also set them as environment variables STITCH_CLIENT_ID and STITCH_CLIENT_SECRET instead.
 *
 * TEST FIRST
 *   Use your TEST client with STITCH_MODE 'test' (no real money moves). Then:
 *     - Admin → Stitch → "Check connection": every scope and operation SalesDesk uses must show OK.
 *     - Admin → Stitch → "Connect webhooks": registers https://<your site>/api/billing/stitch-webhook with Stitch.
 *     - Ask Stitch to allowlist your site's domain for redirects (test clients only allow localhost by default).
 *   Switch to your LIVE client and 'live' when the test payments look right.
 */

define('STITCH_MODE',          'test');   // 'test' or 'live'
define('STITCH_CLIENT_ID',     '');       // e.g. 'test-xxxxxxxx-xxxx-…'
define('STITCH_CLIENT_SECRET', '');

// Optional. "Connect webhooks" in Admin → Stitch saves the signing secret for you. Set this only if you add the webhook
// yourself in Stitch's dashboard (it starts with "whsec_").
// define('STITCH_WEBHOOK_SECRET', 'whsec_…');
