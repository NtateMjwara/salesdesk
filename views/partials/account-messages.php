<?php
/**
 * My SalesDesk → Messages (0073, docs/decisions/private-sellers.md): the buyer's conversations with private sellers.
 * Included by account/index.php, which sets $me, $threads (sdPrivateBuyerThreads()), $openThread, $threadMsgs, $e.
 * The list on the left (on a phone: the list, or the open conversation with "All messages"), the conversation on the
 * right (views/partials/private-thread.php).
 */
if (!isset($threads)) {
    http_response_code(404);
    exit;
}
$whenRow = static function (?string $at): string {
    if (!$at) { return ''; }
    $t = strtotime($at);
    if (date('Y-m-d', $t) === date('Y-m-d')) { return date('H:i', $t); }
    if (date('Y-m-d', $t) === date('Y-m-d', strtotime('-1 day'))) { return 'yesterday'; }
    return date('j M', $t);
};
?>
<h2 class="sr-only">Messages</h2>
<?php if (!$threads): ?>
<div class="pub-empty msd-empty">
  <span class="pub-empty__icon" aria-hidden="true"><i class="fa-solid fa-comments"></i></span>
  <h3 class="pub-empty__title">No messages yet</h3>
  <p class="pub-empty__sub">On a private seller’s car, press “Message the seller”. Your conversations show here, and neither of you sees the other’s number until you choose to share it.</p>
  <div class="pub-empty__actions"><a href="/cars-for-sale/?seller=private" class="pub-btn pub-btn-primary">Cars from private sellers</a></div>
</div>
<?php else: ?>
<div class="msd-chat<?= $openThread ? ' has-open' : '' ?>">
  <ul class="msd-chat__list" aria-label="Conversations">
    <?php foreach ($threads as $t):
        $car = trim($t['year'] . ' ' . $t['make'] . ' ' . $t['model']);
        $on  = $openThread && (int) $openThread['id'] === (int) $t['id']; ?>
    <li>
      <a class="msd-chat__row<?= $on ? ' is-on' : '' ?>" href="/account/?tab=messages&amp;t=<?= (int) $t['id'] ?>"<?= $on ? ' aria-current="true"' : '' ?>>
        <span class="msd-chat__name"><?= $e($t['seller_name']) ?><?php if ((int) $t['buyer_unread'] > 0 && !$on): ?> <span class="msd-tabs__count msd-tabs__count--new"><?= (int) $t['buyer_unread'] ?> new</span><?php endif; ?></span>
        <span class="msd-chat__car"><?= $e($car) ?> · <?= $e(sdRand($t['price'])) ?><?= $t['status'] !== 'open' ? ' · closed' : '' ?></span>
        <span class="msd-chat__last"><?= $e($t['last_text']) ?><?php if ($t['last_message_at']): ?> · <?= $e($whenRow((string) $t['last_message_at'])) ?><?php endif; ?></span>
      </a>
    </li>
    <?php endforeach; ?>
  </ul>
  <div class="msd-chat__open">
    <?php if ($openThread):
        $thr = $openThread; $thrMsgs = $threadMsgs;
        $car = trim($thr['year'] . ' ' . $thr['make'] . ' ' . $thr['model'] . ' ' . ($thr['variant'] ?? ''));
        $carOn = $thr['listing_status'] === 'live' && $thr['car_status'] === 'active'; ?>
    <a class="msd-chat__back" href="/account/?tab=messages"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> All messages</a>
    <header class="msd-chat__head">
      <p class="msd-chat__who"><?= $e($thr['seller_name']) ?>, a private seller<?= $thr['town'] ? ' in ' . $e($thr['town']) : '' ?></p>
      <p class="msd-chat__about"><?php if ($carOn): ?><a href="/cars-for-sale/car/<?= $e(rawurlencode((string) $thr['car_slug'])) ?>/"><?= $e($car) ?></a><?php else: ?><?= $e($car) ?><?php endif; ?> · <?= $e(sdRand($thr['price'])) ?></p>
    </header>
    <?php require __DIR__ . '/private-thread.php'; ?>
    <?php else: ?>
    <p class="msd-chat__pick">Choose a conversation.</p>
    <?php endif; ?>
  </div>
</div>
<p class="msd-note">We email you when a seller answers. Conversations are deleted <?= SD_PMSG_KEEP_DAYS ?> days after the car comes off SalesDesk.</p>
<?php endif; ?>
