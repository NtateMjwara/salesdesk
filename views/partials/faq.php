<?php
/**
 * SalesDesk — shared FAQ accordion (.pub-faq in public.css), Dec 2026.
 *
 * One FAQ for the public site: the Brokers and Dealerships homepages, contact and the other public pages; was pricing and the three how-it-works pages (was .pr-faq, .bpv2-faq, .dpv2-faq
 * and the sales exec page's inline copy). Native <details>, so it works without JavaScript.
 *
 * Set before including:
 *   $faqItems      array of [question, answer]. Questions are escaped here.
 *   $faqAnswerHtml bool   true when the answers are trusted HTML written in the page (links, <strong>);
 *                         false (default) escapes them as plain text.
 *   $faqOpenFirst  bool   open the first question (default false).
 */
$faqItems      = $faqItems ?? [];
$faqAnswerHtml = $faqAnswerHtml ?? false;
$faqOpenFirst  = $faqOpenFirst ?? false;
?>
<div class="pub-faq">
  <?php foreach ($faqItems as $faqI => [$faqQ, $faqA]): ?>
  <details class="pub-faq__item"<?= ($faqOpenFirst && $faqI === 0) ? ' open' : '' ?>>
    <summary><span><?= htmlspecialchars($faqQ) ?></span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
    <div class="pub-faq__answer"><?= $faqAnswerHtml ? $faqA : htmlspecialchars($faqA) ?></div>
  </details>
  <?php endforeach; ?>
</div>
<?php unset($faqI, $faqQ, $faqA); ?>
