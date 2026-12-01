<?php
/**
 * SalesDesk — Stitch settings  (payments, 0043; Stitch Express)
 *
 * HOW TO USE
 *   1. Copy this file to   includes/stitch.config.php   on the server.
 *   2. Fill in the values below.
 *   3. Never commit stitch.config.php to GitHub: it holds your client secret.
 *      (includes/ is blocked from the web by .htaccess, so it isn't downloadable.)
 *
 * Until stitch.config.php exists, nothing is charged through Stitch: new monthly plans stay on PayFast (or "Request
 * Pro") and top-ups and invoices are paid by EFT.
 *
 * WHERE TO FIND THE VALUES
 *   Stitch Express dashboard (express.stitch.money) → Settings → API: the client ID and client secret. Test clients
 *   start with "test-". A secret is shown only once, and generating a new one stops the old one at once.
 *   You can also set them as environment variables STITCH_CLIENT_ID and STITCH_CLIENT_SECRET instead.
 *
 * TEST FIRST
 *   Use your TEST client with STITCH_MODE 'test' (no real money moves). Then, in Admin → Stitch:
 *     - "Check connection": the Payments lines must show OK.
 *     - "Connect to Stitch": registers the webhook and the return address with Stitch.
 *   Switch to your LIVE client and 'live' when the test payments look right.
 */

define('STITCH_MODE',          'test');   // 'test' or 'live'
define('STITCH_CLIENT_ID',     '');       // e.g. 'test-xxxxxxxx-xxxx-…'
define('STITCH_CLIENT_SECRET', '');

// Monthly plans by card. Leave false until Stitch has switched on recurring card payments (subscriptions) for your
// account and Admin → Stitch → Check connection shows "Subscriptions" OK; then set it to true. While false, new
// monthly sign-ups go to PayFast.
define('STITCH_SUBSCRIPTIONS', false);

// Optional. "Connect to Stitch" saves the webhook signing secret for you. Set this only if the webhook was added in
// Stitch's dashboard instead (the secret starts with "whsec_").
// define('STITCH_WEBHOOK_SECRET', 'whsec_…');
