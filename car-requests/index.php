<?php
/**
 * SalesDesk — a buyer's car request (buyer experience phase 4, 0036).
 * Route: /car-requests/?t={token}   (the link in the confirmation email and in every digest)
 *
 * Confirm a new request, keep it for another 90 days, or stop it. Each is a button (POST), never the link alone, so a
 * mail scanner opening the link can't confirm or stop anything. Logic: includes/car_requests.php.
 */

declare(strict_types=1);

require_once '../includes/security.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/session.php';
require_once '../includes/csrf.php';
require_once '../includes/assets.php';
require_once '../includes/car_requests.php';

applyCachePolicy('auth');   // personal: never stored by a browser or proxy

$token = (string) ($_GET['t'] ?? $_POST['t'] ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    [$ok, $msg] = match ((string) ($_POST['action'] ?? '')) {
        'confirm' => sdCarRequestConfirm($token),
        'keep'    => sdCarRequestKeep($token),
        'stop'    => sdCarRequestStop($token),
        default   => [false, 'Unknown action.'],
    };
    $_SESSION['car_request_flash'] = [$ok ? 'success' : 'error', $msg];
    header('Location: /car-requests/?t=' . rawurlencode($token), true, 303);
    exit;
}
$flash = $_SESSION['car_request_flash'] ?? null;
unset($_SESSION['car_request_flash']);

$req   = sdCarRequestByToken($token);
$e     = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$label = $req ? sdCarRequestLabel($req) : '';

$pageTitle   = 'Your car request | SalesDesk';
$canonicalUrl = (defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '') . '/car-requests/';
$metaRobotsNoindex = true;
$layoutVariant = 'narrow';
$includeHowItWorksCss = false;
$extraCss = '<link rel="stylesheet" href="' . sdAsset('/assets/css/car-requests.css') . '">';
$hidden   = '<input type="hidden" name="t" value="' . $e($token) . '">' . csrf_hidden_field();

ob_start();
?>
<div class="creq sd-container">
  <h1 class="creq__title">Your car request</h1>

  <?php if ($flash): ?>
  <div class="pub-alert pub-alert--<?= $e($flash[0]) ?>" role="status"><span><?= $e($flash[1]) ?></span></div>
  <?php endif; ?>

  <?php if (!$req): ?>
  <p class="creq__text">This link isn’t valid any more. Requests that weren’t confirmed within <?= SD_REQ_PENDING_DAYS ?> days are removed.</p>
  <a class="pub-btn pub-btn-primary" href="/cars-for-sale/">Browse cars</a>
  <?php else: ?>
  <div class="creq__card">
    <span class="creq__label">Looking for</span>
    <p class="creq__what"><?= $e($label) ?></p>

    <?php if ($req['status'] === 'pending'): ?>
    <p class="creq__text">Confirm and we’ll email <strong><?= $e($req['email']) ?></strong> when a matching car is listed:
      at most one short email a day, for <?= SD_REQ_TTL_DAYS ?> days.</p>
    <form method="post" action="/car-requests/"><?= $hidden ?>
      <button class="pub-btn pub-btn-primary pub-btn-lg" type="submit" name="action" value="confirm">Yes, email me matching cars</button>
    </form>

    <?php elseif ($req['status'] === 'active'): ?>
    <p class="creq__text"><span class="creq__on"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> On</span>
      We email <strong><?= $e($req['email']) ?></strong> when a matching car is listed, until
      <?= $e(date('j F Y', strtotime((string) $req['expires_at']))) ?>.</p>
    <div class="creq__actions">
      <a class="pub-btn pub-btn-primary" href="<?= $e(sdCarRequestBrowsePath($req)) ?>">See matching cars now</a>
      <form method="post" action="/car-requests/"><?= $hidden ?>
        <button class="pub-btn pub-btn-ghost" type="submit" name="action" value="keep">Keep for another <?= SD_REQ_TTL_DAYS ?> days</button>
      </form>
      <form method="post" action="/car-requests/"><?= $hidden ?>
        <button class="pub-btn pub-btn-ghost creq__stop" type="submit" name="action" value="stop">Stop these emails</button>
      </form>
    </div>

    <?php elseif ($req['status'] === 'paused'): ?>
    <p class="creq__text">This request is paused: we don’t email about it until you start it again in
      <a href="/account/?tab=alerts">My SalesDesk</a>.</p>
    <div class="creq__actions">
      <a class="pub-btn pub-btn-primary" href="<?= $e(sdCarRequestBrowsePath($req)) ?>">See matching cars now</a>
      <form method="post" action="/car-requests/"><?= $hidden ?>
        <button class="pub-btn pub-btn-ghost creq__stop" type="submit" name="action" value="stop">Stop it for good</button>
      </form>
    </div>

    <?php else: ?>
    <p class="creq__text">This request is <?= $req['status'] === 'expired' ? 'over' : 'stopped' ?>: we don’t email about it any more and we’ve removed the email address.</p>
    <a class="pub-btn pub-btn-primary" href="<?= $e(sdCarRequestBrowsePath($req)) ?>">See matching cars</a>
    <?php endif; ?>
  </div>
  <p class="creq__small">Car requests are kept only while they’re on. See our <a href="/privacy">privacy policy</a>.</p>
  <?php endif; ?>
</div>
<?php
$pageContent = ob_get_clean();
require_once '../views/layout-public.php';
