<?php
/**
 * SalesDesk — a buyer confirms their enquiry from the button in the email (new pricing, phase 4, 0054).
 * Route: /enquiry/?t={token}
 *
 * The page shows the car and a Confirm button (a POST), so a mail scanner opening the link confirms nothing.
 * Logic: includes/lead_confirm.php.
 */

declare(strict_types=1);

require_once '../includes/security.php';
require_once '../includes/database.php';
require_once '../includes/functions.php';
require_once '../includes/session.php';
require_once '../includes/csrf.php';
require_once '../includes/assets.php';
require_once '../includes/lead_confirm.php';

applyCachePolicy('auth');   // personal: never stored by a browser or proxy

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    validateCSRF();
    [$ok, $msg, $lead] = sdLeadConfirmByToken((string) ($_POST['t'] ?? ''));
    $_SESSION['enquiry_flash'] = [
        'ok'    => $ok,
        'msg'   => $msg,
        'car'   => $lead ? trim($lead['year'] . ' ' . $lead['make'] . ' ' . $lead['model']) : '',
        'path'  => $lead ? sdLeadConfirmCarPath($lead) : '',
        'who'   => $lead ? (string) $lead['dealer_name'] : '',
    ];
    header('Location: /enquiry/', true, 303);
    exit;
}
$flash = $_SESSION['enquiry_flash'] ?? null;
unset($_SESSION['enquiry_flash']);

$token = (string) ($_GET['t'] ?? '');
$lead  = $flash ? null : sdLeadConfirmByTokenLead($token);
$e     = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$pageTitle    = 'Confirm your enquiry | SalesDesk';
$canonicalUrl = (defined('SITE_URL') ? rtrim((string) SITE_URL, '/') : '') . '/enquiry/';
$metaRobotsNoindex = true;
$layoutVariant = 'narrow';
$includeHowItWorksCss = false;
$extraCss = '<link rel="stylesheet" href="' . sdAsset('/assets/css/car-requests.css') . '">';

ob_start();
?>
<div class="creq sd-container">
  <h1 class="creq__title">Your enquiry</h1>

  <?php if ($flash): ?>
  <div class="pub-alert pub-alert--<?= $flash['ok'] ? 'success' : 'error' ?>" role="status"><span><?= $e($flash['msg']) ?></span></div>
  <?php if ($flash['ok']): ?>
  <div class="creq__card">
    <span class="creq__label">You enquired about</span>
    <p class="creq__what"><?= $e($flash['car']) ?></p>
    <p class="creq__text"><?= $e($flash['who'] ?: 'The seller') ?> will be in touch shortly.</p>
    <a class="pub-btn pub-btn-primary" href="<?= $e($flash['path']) ?>">Back to the car</a>
  </div>
  <?php else: ?>
  <a class="pub-btn pub-btn-primary" href="/cars-for-sale/">Browse cars</a>
  <?php endif; ?>

  <?php elseif (!$lead): ?>
  <p class="creq__text">This link has expired or was already used. Your enquiry was still sent to the seller: nothing
    more is needed.</p>
  <a class="pub-btn pub-btn-primary" href="/cars-for-sale/">Browse cars</a>

  <?php else: ?>
  <div class="creq__card">
    <span class="creq__label">You enquired about</span>
    <p class="creq__what"><?= $e(trim($lead['year'] . ' ' . $lead['make'] . ' ' . $lead['model'])) ?></p>
    <?php if ($lead['buyer_confirmed_at'] !== null): ?>
    <p class="creq__text"><span class="creq__on"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Confirmed</span>
      Thanks, there’s nothing more to do.</p>
    <a class="pub-btn pub-btn-primary" href="<?= $e(sdLeadConfirmCarPath($lead)) ?>">Back to the car</a>
    <?php else: ?>
    <p class="creq__text">Your enquiry has been sent to <?= $e($lead['dealer_name'] ?: 'the seller') ?>. Confirm that
      <strong><?= $e($lead['buyer_email']) ?></strong> is your email address, so they know it’s really you.</p>
    <form method="post" action="/enquiry/">
      <input type="hidden" name="t" value="<?= $e($token) ?>">
      <?= csrf_hidden_field() ?>
      <button class="pub-btn pub-btn-primary pub-btn-lg" type="submit">Confirm my enquiry</button>
    </form>
    <?php endif; ?>
  </div>
  <?php endif; ?>
  <p class="creq__small">Your details go only to the seller of this car. See our <a href="/privacy">privacy policy</a>.</p>
</div>
<?php
$pageContent = ob_get_clean();
require_once '../views/layout-public.php';
