<?php
/**
 * SalesDesk — a dealer who can't work right now (0084). Drawn by sdDealerStopPage() (includes/dealer_context.php).
 *
 * Expects: $why ('deactivated' | 'no_dealership'), $company, $reason, $choices (dealerships they can still open: a
 * business owner's others).
 */
require_once __DIR__ . '/../includes/assets.php';
require_once __DIR__ . '/../includes/csrf.php';
$e   = static fn ($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$off = $why === 'deactivated';
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title><?= $off ? 'Dealership deactivated' : 'No dealership' ?> | SalesDesk</title>
  <?php foreach (['fonts-app', 'global', 'components', 'icons', 'exec-guard'] as $css): ?>
  <link rel="stylesheet" href="<?= sdAsset('/assets/css/' . $css . '.css') ?>">
  <?php endforeach; ?>
</head>
<body>
<main class="status-card">
  <div class="brand">
    <div class="brand-logo"><i class="fa-solid fa-car-side" aria-hidden="true"></i></div>
    <div class="brand-name">Sales<em>Desk</em></div>
  </div>
  <div class="status-icon is-grey"><i class="fa-solid <?= $off ? 'fa-power-off' : 'fa-building-circle-xmark' ?>" aria-hidden="true"></i></div>
  <h1 class="status-title"><?= $off ? $e($company) . ' is deactivated' : 'You don’t run a dealership right now' ?></h1>
  <p class="status-message"><?= $off
      ? 'Its cars are off SalesDesk, and nobody can work in it for now. Nothing is deleted: once SalesDesk activates it again, everything is where you left it.'
      : 'Your account isn’t linked to a dealership. If you should be running one, write to us and we’ll sort it out.' ?></p>
  <?php if ($off && $reason !== ''): ?>
  <p class="status-message guard-flash">Reason: “<?= $e($reason) ?>”</p>
  <?php endif; ?>
  <?php foreach (['flash_ok', 'flash_error'] as $fk): if (!empty($_SESSION[$fk])): ?>
  <p class="status-message guard-flash"><strong><?= $e($_SESSION[$fk]) ?></strong></p>
  <?php unset($_SESSION[$fk]); endif; endforeach; ?>
  <?php foreach ($choices as $c): ?>
  <form class="guard-invite" method="post" action="/app/dealer/switch">
    <?= csrf_hidden_field() ?>
    <input type="hidden" name="dealer_id" value="<?= (int) $c['id'] ?>">
    <button class="btn btn-ghost guard-btn" type="submit">Open <?= $e($c['company_name']) ?></button>
  </form>
  <?php endforeach; ?>
  <div>
    <a href="/app/messages" class="btn btn-primary guard-btn">Write to SalesDesk</a>
    <a href="/auth/login.php?action=logout" class="btn btn-ghost guard-btn guard-btn--gap">Sign out</a>
  </div>
</main>
</body>
</html>
