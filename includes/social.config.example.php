<?php
/**
 * SalesDesk — social sign-in apps  (new pricing, phase 9, 0056; includes/social_signin.php)
 *
 * HOW TO USE
 *   1. Copy this file to   includes/social.config.php   on the server.
 *   2. Fill in the client id and secret of each platform's app as it's approved. Leave the others empty.
 *   3. Never commit social.config.php to GitHub: it holds the client secrets.
 *      (includes/ is blocked from the web by .htaccess, so it isn't downloadable.)
 *
 * A platform with an empty id or secret shows no "Sign in" button: brokers add a link and a superadmin checks it in
 * Admin → Reach checks, as before. Admin → Reach checks → Sign-in apps shows which platforms are on.
 *
 * THE REDIRECT ADDRESS
 *   Register exactly   https://salesdesk.co.za/app/broker/social-callback   as the redirect / callback URL in every
 *   app (Admin → Reach checks shows it, built from SITE_URL).
 *
 * WHAT EACH APP NEEDS  (SalesDesk asks for read-only access to the broker's own profile, and keeps no token)
 *   YouTube    Google Cloud console: enable "YouTube Data API v3"; OAuth client type "Web application"; scope
 *              https://www.googleapis.com/auth/youtube.readonly on the consent screen (Google verifies the app).
 *   TikTok     developers.tiktok.com: an app with Login Kit (web) and the scopes user.info.basic, user.info.profile and
 *              user.info.stats (TikTok reviews the app). TikTok calls the id the "client key".
 *   X          developer.x.com: a project and app, OAuth 2.0 on, type "Web App" (confidential client), scopes
 *              users.read and tweet.read. The access level must allow GET /2/users/me (check X's current tiers).
 *   Facebook   developers.facebook.com: a Business app with Facebook Login for Business and the permissions
 *              pages_show_list and pages_read_engagement (Meta's app review and business verification). Reads a
 *              Facebook Page the broker manages: a personal profile has no follower count in Meta's API.
 *   Instagram  The same Meta app with "Instagram API with Instagram login" and instagram_business_basic. Works for
 *              professional (business or creator) accounts only. Use the Instagram app id and secret from that product.
 *
 * You can also set any of these as environment variables of the same name instead.
 */

define('SOCIAL_YOUTUBE_CLIENT_ID',       '');
define('SOCIAL_YOUTUBE_CLIENT_SECRET',   '');

define('SOCIAL_TIKTOK_CLIENT_ID',        '');   // TikTok's "client key"
define('SOCIAL_TIKTOK_CLIENT_SECRET',    '');

define('SOCIAL_X_CLIENT_ID',             '');
define('SOCIAL_X_CLIENT_SECRET',         '');

define('SOCIAL_FACEBOOK_CLIENT_ID',      '');   // the Meta app id
define('SOCIAL_FACEBOOK_CLIENT_SECRET',  '');

define('SOCIAL_INSTAGRAM_CLIENT_ID',     '');   // the Instagram app id (Instagram API with Instagram login)
define('SOCIAL_INSTAGRAM_CLIENT_SECRET', '');

// Local testing only: point a platform at a stand-in server. Never set this on the live site.
// define('SOCIAL_TEST_ENDPOINTS', ['youtube' => ['auth' => 'http://localhost:8080/…', 'token' => '…', 'api' => '…']]);
