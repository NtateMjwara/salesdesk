<?php
/**
 * SalesDesk — "Is your car still for sale?" one-click answers from the email (0072, private sellers phase 2).
 * URL: /account/sell/still?t={token}&a=yes|sold|remove
 *
 * No sign-in: the link is for one car and works while its question is open (7 days). "Yes" is answered on the click
 * (it changes nothing a buyer would miss). "Sold" and "Take it off" ask once more with a button, so a mail scanner
 * opening every link can't take a car off SalesDesk. Anything else needs a sign-in (My SalesDesk → My cars).
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/session.php';
require_once '../../includes/csrf.php';
require_once '../../includes/database.php';
require_once '../../includes/functions.php';
require_once '../../includes/buyer_accounts.php';
require_once '../../includes/private_offers.php';
require_once '../../includes/assets.php';

applyCachePolicy('auth');
header('X-Robots-Tag: noindex, nofollow', true);
header('Referrer-Policy: no-referrer', true);

$token  = (string) ($_POST['t'] ?? $_GET['t'] ?? '');
$answer = (string) ($_POST['a'] ?? $_GET['a'] ?? '');
$answer = in_array($answer, ['yes', 'sold', 'remove'], true) ? $answer : '';
$l      = $answer !== '' ? sdPrivateStillByToken($token) : null;

$screen = 'expired';
$result = [false, ''];
if ($l) {
    if ($answer === 'yes' || $_SERVER['REQUEST_METHOD'] === 'POST') {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            validateCSRF();
        }
        try {
            $result = sdPrivateStillAnswer($l, $answer);
        } catch (Throwable $ex) {
            error_log('[SalesDesk still for sale] ' . $ex->getMessage());
            $result = [false, 'Something went wrong. Please answer in My SalesDesk.'];
        }
        $screen = $result[0] ? 'done' : 'error';
    } else {
        $screen = 'confirm';
    }
}

$e     = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$car   = $l ? sdPrivateCarTitle($l) : '';
$title = [
    'done'    => $answer === 'yes' ? 'Thanks, it stays on SalesDesk' : ($answer === 'sold' ? 'Congratulations on the sale' : 'Your car is off SalesDesk'),
    'confirm' => $answer === 'sold' ? 'Is your ' . ($l['model'] ?? 'car') . ' sold?' : 'Take your ' . ($l['model'] ?? 'car') . ' off SalesDesk?',
    'error'   => 'That didn’t work',
    'expired' => 'This link no longer works',
][$screen];

$pageTitle         = 'Still for sale? | SalesDesk';
$metaRobotsNoindex = true;
$bodyClass         = 'page-sell';
$extraCss          = '<link rel="stylesheet" href="' . sdAsset('/assets/css/account.css') . '">' . "\n"
                   . '<link rel="stylesheet" href="' . sdAsset('/assets/css/sell.css') . '">' . "\n";

ob_start();
?>
<div class="sd-container sl-wrap">
  <div class="sl-card sl-narrow sl-done" role="<?= $screen === 'confirm' ? 'region' : 'status' ?>" aria-label="Still for sale?">
    <?php if ($screen === 'done'): ?>
    <span class="sl-done__icon" aria-hidden="true"><i class="fa-solid fa-circle-check"></i></span>
    <?php endif; ?>
    <h1 class="sl-title"><?= $e($title) ?></h1>
    <?php if ($screen === 'done' || $screen === 'error'): ?>
    <p class="sl-lead"><?= $e($result[1]) ?></p>
    <?php elseif ($screen === 'confirm'): ?>
    <p class="sl-lead"><?= $answer === 'sold'
        ? 'Your ' . $e($car) . ' comes off SalesDesk, and buyers’ details on its enquiries are cleared. You can list another car.'
        : 'Buyers and dealerships no longer see your ' . $e($car) . '. Any open offers end.' ?></p>
    <form method="post" action="/account/sell/still" class="sl-form">
      <?= csrf_hidden_field() ?>
      <input type="hidden" name="t" value="<?= $e($token) ?>">
      <input type="hidden" name="a" value="<?= $e($answer) ?>">
      <button class="pub-btn pub-btn-accent pub-btn-lg pub-btn-full" type="submit"><?= $answer === 'sold' ? 'Yes, it’s sold' : 'Take it off SalesDesk' ?></button>
    </form>
    <p class="sl-hint">Still for sale after all? <a href="/account/sell/still?t=<?= $e(rawurlencode($token)) ?>&amp;a=yes">Yes, it’s still for sale</a></p>
    <?php else: ?>
    <p class="sl-lead">Links in our “still for sale?” emails work once, for 7 days. Sign in to see your car and answer in My SalesDesk → My cars.</p>
    <?php endif; ?>
    <a class="pub-btn pub-btn-ghost pub-btn-lg" href="/account/?tab=cars">Open My SalesDesk</a>
  </div>
</div>
<?php
$pageContent = ob_get_clean();
require_once '../../views/layout-public.php';
