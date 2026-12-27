<?php
/**
 * One conversation between a buyer and a private seller (0073, docs/decisions/private-sellers.md), for either side.
 * Included by views/partials/account-messages.php (the buyer) and views/partials/account-my-cars.php (the seller).
 * Expects $thr (sdPrivateThreadFor(): with 'side'), $thrMsgs (sdPrivateThreadMessages()), $me, $e.
 *
 * Neither side sees the other's number until they press "Share my number with …" (one way: sharing yours doesn't show
 * you theirs). Messages that mention deposits, couriers or payment links bring up a warning for both. Report this car
 * (buyer) / Report this buyer (seller).
 */
if (!isset($thr, $thrMsgs)) {
    http_response_code(404);
    exit;
}
$side    = $thr['side'];
$other   = $side === 'buyer' ? 'seller' : 'buyer';
$theirs  = $side === 'buyer' ? $thr['seller_name'] : $thr['buyer_name'];
$action  = '/account/?tab=' . ($side === 'buyer' ? 'messages' : 'cars');
$tid     = (int) $thr['id'];
$isOpen  = $thr['status'] === 'open';
$risky   = (int) $thr['flagged'] === 1;
$myPhone = (string) ($thr[$side . '_phone'] ?? '');
$myNum   = sdPrivatePhoneNumber((string) ($me['phone'] ?? ''));
$theirPh = (string) ($thr[$other . '_phone'] ?? '');
$hidden  = csrf_hidden_field() . '<input type="hidden" name="thread" value="' . $tid . '">';
$whenMsg = static function (string $at): string {
    $t = strtotime($at);
    if (date('Y-m-d', $t) === date('Y-m-d')) { return date('H:i', $t); }
    if (date('Y-m-d', $t) === date('Y-m-d', strtotime('-1 day'))) { return 'yesterday ' . date('H:i', $t); }
    return date('j M, H:i', $t);
};
?>
<section class="pmsg" id="thread-<?= $tid ?>" aria-label="Messages with <?= $e($theirs) ?>">
  <?php if ($risky): ?>
  <div class="pub-alert pub-alert--warn pmsg__warn" role="note">
    <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
    <span><strong>Careful.</strong> Messages about deposits, couriers or payment links are how most car scams start. See the car and its papers first, and never pay to “hold” a car.</span>
  </div>
  <?php endif; ?>

  <ol class="pmsg__list">
    <?php foreach ($thrMsgs as $m):
        $mine = $m['sender'] === $side;
        $sys  = $m['sender'] === 'system'; ?>
    <li class="pmsg__m <?= $sys ? 'pmsg__m--sys' : ($mine ? 'pmsg__m--me' : 'pmsg__m--them') ?>">
      <?php if ($sys): ?>
      <p class="pmsg__sys"><?= $e($m['body']) ?> <span class="pmsg__when"><?= $e($whenMsg((string) $m['created_at'])) ?></span></p>
      <?php else: ?>
      <p class="pmsg__text"><?= nl2br($e($m['body'])) ?></p>
      <p class="pmsg__when"><?= $mine ? 'You' : $e($theirs) ?> · <?= $e($whenMsg((string) $m['created_at'])) ?><?= (int) $m['flagged'] === 1 && !$mine ? ' · <span class="pmsg__flag">check this</span>' : '' ?></p>
      <?php endif; ?>
    </li>
    <?php endforeach; ?>
  </ol>

  <div class="pmsg__numbers">
    <?php if ($theirPh !== ''): ?>
    <p class="pmsg__num"><i class="fa-solid fa-phone" aria-hidden="true"></i> <?= $e($theirs) ?> shared their number:
      <a href="tel:<?= $e(preg_replace('/[^\d+]/', '', $theirPh)) ?>"><?= $e($theirPh) ?></a></p>
    <?php endif; ?>
    <?php if ($myPhone !== ''): ?>
    <p class="pmsg__num pmsg__num--mine">You shared your number (<?= $e(sdPrivateMaskPhone($myPhone)) ?>) with <?= $e($theirs) ?>.<?= $theirPh === '' ? ' ' . $e($theirs) . ' hasn’t shared theirs.' : '' ?></p>
    <?php elseif ($isOpen && $theirPh === ''): ?>
    <p class="pmsg__num pmsg__num--mine">Numbers stay hidden until one of you shares.</p>
    <?php endif; ?>
  </div>

  <?php if ($isOpen): ?>
  <form class="pmsg__form" method="post" action="<?= $e($action) ?>">
    <?= $hidden ?><input type="hidden" name="do" value="msg_send">
    <label class="pub-form-label" for="pmText<?= $tid ?>">Reply to <?= $e($theirs) ?></label>
    <textarea class="pub-form-input pmsg__input" id="pmText<?= $tid ?>" name="body" rows="2" maxlength="<?= SD_PMSG_MAX_LEN ?>" required></textarea>
    <button class="pub-btn pub-btn-primary" type="submit"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i> Send</button>
  </form>

  <div class="pmsg__tools">
    <?php if ($myPhone === ''): ?>
    <details class="pmsg__share">
      <summary class="pub-btn pub-btn-ghost pub-btn-sm"><i class="fa-solid fa-phone" aria-hidden="true"></i> Share my number with <?= $e($theirs) ?></summary>
      <form class="pmsg__share-form" method="post" action="<?= $e($action) ?>">
        <?= $hidden ?><input type="hidden" name="do" value="msg_share">
        <?php if ($myNum === null): ?>
        <label class="pub-form-label" for="pmPhone<?= $tid ?>">Your mobile number</label>
        <input class="pub-form-input" type="tel" id="pmPhone<?= $tid ?>" name="phone" inputmode="tel" autocomplete="tel" placeholder="e.g. 082 555 1234" required>
        <?php endif; ?>
        <p class="msd-hint"><?= $e($theirs) ?> sees <?= $myNum !== null ? 'your number (' . $e(sdPrivateMaskPhone($myNum)) . ')' : 'it' ?> in this conversation only. You don’t see theirs unless they share it too.</p>
        <button class="pub-btn pub-btn-accent pub-btn-sm" type="submit">Share my number</button>
      </form>
    </details>
    <?php endif; ?>
    <details class="pmsg__report">
      <summary class="bx-link"><i class="fa-solid fa-flag" aria-hidden="true"></i> <?= $side === 'buyer' ? 'Report this car' : 'Report this buyer' ?></summary>
      <form class="pmsg__report-form" method="post" action="<?= $e($action) ?>">
        <?= $hidden ?><input type="hidden" name="do" value="report">
        <p class="msd-hint">SalesDesk checks every report within one working day. <?= $e($theirs) ?> isn’t told who reported <?= $side === 'buyer' ? 'the car' : 'them' ?>.</p>
        <fieldset class="pmsg__reasons">
          <legend class="pub-form-label">What’s wrong?</legend>
          <?php $ri = 0; foreach (SD_PREPORT_REASONS[$side] as $rk => $rl): ?>
          <label class="pmsg__reason"><input type="radio" name="reason" value="<?= $e($rk) ?>"<?= $ri++ === 0 ? ' checked' : '' ?>> <?= $e($rl) ?></label>
          <?php endforeach; ?>
        </fieldset>
        <label class="pub-form-label" for="pmDetail<?= $tid ?>">More detail <small>(optional)</small></label>
        <textarea class="pub-form-input" id="pmDetail<?= $tid ?>" name="detail" rows="2" maxlength="<?= SD_PREPORT_DETAIL_MAX ?>"></textarea>
        <button class="pub-btn pub-btn-ghost pub-btn-sm" type="submit">Send report</button>
      </form>
    </details>
  </div>
  <?php else: ?>
  <p class="pmsg__closed"><?= $thr['closed_reason'] === 'admin' ? 'SalesDesk closed this conversation.' : 'This car isn’t on SalesDesk any more, so the conversation is closed. It’s deleted after ' . SD_PMSG_KEEP_DAYS . ' days.' ?></p>
  <?php endif; ?>
</section>
