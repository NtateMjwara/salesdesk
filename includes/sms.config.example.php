<?php
/**
 * SalesDesk — SMS settings (private sellers' mobile check, 0071; docs/decisions/private-sellers.md)
 *
 * HOW TO USE
 *   1. Copy this file to   includes/sms.config.php   on the server.
 *   2. Fill in the values below.
 *   3. Never commit sms.config.php to GitHub: it holds your API token.
 *
 * Until sms.config.php exists, private sellers can't be sent an SMS: their mobile number is saved as "not confirmed",
 * the car page doesn't say "Mobile number confirmed", and Admin → Private cars shows the number as not confirmed so
 * you can check it yourself before approving the car.
 *
 * PROVIDER
 *   'bulksms' — BulkSMS (bulksms.com): Settings → API Tokens → Create Token gives a Token ID and a Token Secret.
 *   'log'     — local testing only: the SMS is written to the PHP error log instead of being sent.
 *
 * TEST: Admin → Private cars → "Send a test SMS" sends one to the number you type.
 */

define('SD_SMS_PROVIDER',     'bulksms');
define('SD_SMS_TOKEN_ID',     '');
define('SD_SMS_TOKEN_SECRET', '');
// Optional: the name SMSes come from, if your provider has approved it (BulkSMS: "Sender IDs"). Leave '' for the default.
define('SD_SMS_SENDER',       '');
