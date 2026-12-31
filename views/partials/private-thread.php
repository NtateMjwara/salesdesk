<?php
/**
 * One conversation between a buyer and a private seller (0073, docs/decisions/private-sellers.md), for either side.
 * Included by views/partials/account-messages.php (the buyer) and views/partials/account-my-cars.php (the seller).
 * Expects $thr (sdPrivateThreadFor(): with 'side'), $thrMsgs (sdPrivateThreadMessages()), $me, $e.
 *
 * Neither side sees the other's number until they press "Share my number with …" (one way: sharing yours doesn't show
 * you theirs). Messages that mention deposits, couriers or payment links bring up a warning for both. Report this car
 * (buyer) / Report this buyer (seller).
 *
 * 0085 (phase 4): viewings. Either side suggests up to 3 times; the other picks one or suggests others ("None suit me");
 * a booked viewing shows Add to calendar, Google Calendar and "Can't make it". No address is ever asked for.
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

  <?php
  // ── Viewing (0085) ──
  $pv = $isOpen && function_exists('sdPrivateViewingCurrent') ? sdPrivateViewingCurrent($tid) : null;
  $pvDays  = $isOpen && function_exists('sdPrivateViewingDays') && sdPrivatePhase4Ready() ? sdPrivateViewingDays() : [];
  $pvTimes = $pvDays ? sdPrivateViewingTimes() : [];
  $pvCar   = trim($thr['year'] . ' ' . $thr['make'] . ' ' . $thr['model']);
  $pvPicker = static function (string $label, string $btn, bool $open) use ($pvDays, $pvTimes, $hidden, $action, $tid, $theirs, $e): void { ?>
    <details class="pview__suggest"<?= $open ? ' open' : '' ?>>
      <summary class="pub-btn pub-btn-ghost pub-btn-sm"><i class="fa-regular fa-calendar" aria-hidden="true"></i> <?= $e($label) ?></summary>
      <form class="pview__form" method="post" action="<?= $e($action) ?>">
        <?= $hidden ?><input type="hidden" name="do" value="view_propose">
        <p class="msd-hint">Up to 3 times. <?= $e($theirs) ?> picks one. Daytime (<?= $e(SD_PVIEW_FIRST) ?>–<?= $e(SD_PVIEW_LAST) ?>), in the next <?= SD_PVIEW_DAYS ?> days.</p>
        <?php for ($n = 1; $n <= 3; $n++): ?>
        <div class="pview__row">
          <div class="pub-field">
            <label class="pub-form-label" for="pvD<?= $tid ?>_<?= $n ?>">Day<?= $n > 1 ? ' <small>(optional)</small>' : '' ?></label>
            <select class="pub-form-input" id="pvD<?= $tid ?>_<?= $n ?>" name="slot[<?= $n ?>][date]"<?= $n === 1 ? ' required' : '' ?>>
              <option value="">Choose</option>
              <?php foreach ($pvDays as $dk => $dl): ?><option value="<?= $e($dk) ?>"><?= $e($dl) ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="pub-field">
            <label class="pub-form-label" for="pvT<?= $tid ?>_<?= $n ?>">Time</label>
            <select class="pub-form-input" id="pvT<?= $tid ?>_<?= $n ?>" name="slot[<?= $n ?>][time]"<?= $n === 1 ? ' required' : '' ?>>
              <option value="">Choose</option>
              <?php foreach ($pvTimes as $tm): ?><option value="<?= $e($tm) ?>"><?= $e($tm) ?></option><?php endforeach; ?>
            </select>
          </div>
        </div>
        <?php endfor; ?>
        <button class="pub-btn pub-btn-accent pub-btn-sm" type="submit"><?= $e($btn) ?></button>
      </form>
    </details>
  <?php };
  ?>
  <?php if ($pv && $pv['status'] === 'proposed'):
      $pvSlots = sdPrivateViewingSlots($pv);
      $pvMine  = $pv['proposed_by'] === $side; ?>
  <div class="pview pview--proposed" id="viewing-<?= $tid ?>">
    <p class="pview__title"><i class="fa-regular fa-calendar" aria-hidden="true"></i> Viewing · <?= $pvMine ? 'you suggested' : $e($theirs) . ' suggested' ?> <?= count($pvSlots) === 1 ? 'a time' : count($pvSlots) . ' times' ?></p>
    <?php if ($pvMine): ?>
    <ul class="pview__slots">
      <?php foreach ($pvSlots as $sl): ?><li class="pview__slot pview__slot--static"><?= $e(sdPrivateViewingLabel($sl)) ?></li><?php endforeach; ?>
    </ul>
    <p class="msd-hint">Waiting for <?= $e($theirs) ?> to pick one. We’ll email you.</p>
    <form method="post" action="<?= $e($action) ?>">
      <?= $hidden ?><input type="hidden" name="do" value="view_cancel"><input type="hidden" name="viewing" value="<?= (int) $pv['id'] ?>">
      <button class="bx-link" type="submit">Take back these times</button>
    </form>
    <?php elseif ($pvSlots): ?>
    <p class="msd-hint">Pick the one that suits you.</p>
    <form class="pview__slots" method="post" action="<?= $e($action) ?>">
      <?= $hidden ?><input type="hidden" name="do" value="view_pick"><input type="hidden" name="viewing" value="<?= (int) $pv['id'] ?>">
      <?php foreach ($pvSlots as $sn => $sl): ?>
      <button class="pview__slot" type="submit" name="slot" value="<?= (int) $sn ?>"><?= $e(sdPrivateViewingLabel($sl)) ?></button>
      <?php endforeach; ?>
    </form>
    <?php $pvPicker('None suit me: suggest other times', 'Send to ' . $theirs, false); ?>
    <?php else: ?>
    <p class="msd-hint">Those times have passed.</p>
    <?php $pvPicker('Suggest other times', 'Send to ' . $theirs, true); ?>
    <?php endif; ?>
  </div>
  <?php elseif ($pv && $pv['status'] === 'booked'): ?>
  <div class="pview pview--booked" id="viewing-<?= $tid ?>">
    <p class="pview__title"><i class="fa-solid fa-calendar-check" aria-hidden="true"></i> Viewing booked</p>
    <p class="pview__when"><?= $e(sdPrivateViewingLabel((string) $pv['starts_at'])) ?></p>
    <p class="msd-hint">It’s in your email with a calendar invite. We’ll remind you both that morning. Agree here where to meet.</p>
    <div class="pview__actions">
      <a class="pub-btn pub-btn-ghost pub-btn-sm" href="<?= $e(sdPrivateViewingIcsPath($pv)) ?>"><i class="fa-regular fa-calendar" aria-hidden="true"></i> Add to calendar</a>
      <a class="pub-btn pub-btn-ghost pub-btn-sm" href="<?= $e(sdPrivateViewingGoogleUrl($pv, $pvCar)) ?>" target="_blank" rel="noopener">Google Calendar</a>
      <form method="post" action="<?= $e($action) ?>">
        <?= $hidden ?><input type="hidden" name="do" value="view_cancel"><input type="hidden" name="viewing" value="<?= (int) $pv['id'] ?>">
        <button class="pub-btn pub-btn-ghost pub-btn-sm" type="submit">Can’t make it</button>
      </form>
    </div>
    <p class="pview__safe"><strong>Meet safely:</strong> in daylight, somewhere public, and bring someone. Never pay a deposit to “hold” a car.</p>
  </div>
  <?php elseif ($pvDays): ?>
  <div class="pview pview--none">
    <?php $pvPicker('Suggest a viewing', 'Send to ' . $theirs, false); ?>
  </div>
  <?php endif; ?>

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
