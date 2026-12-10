<?php
/**
 * 0057 audit (E1): a broker's question about this lead, waiting for an answer from a fixed list (no free text, so no
 * contact details pass between broker and dealership). On the dealer and exec Leads screens.
 * Needs: $openQuery (lead_queries row), $crmPostUrl, $csrf, $detailLead.
 */
$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<div class="lead-confirm lead-outcome">
  <p class="lead-confirm__text"><strong>The broker asked: “<?= $e(SD_LEAD_QUESTIONS_TEXT[$openQuery['question']] ?? $openQuery['question']) ?>”</strong>
    <span class="lead-opt">Asked <?= $e(date('d M, H:i', strtotime((string) $openQuery['asked_at']))) ?>. They see your answer, nothing else.</span></p>
  <form method="POST" action="<?= $e($crmPostUrl) ?>" class="lead-confirm__form lead-answer">
    <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
    <input type="hidden" name="action" value="answer_query">
    <input type="hidden" name="lead_id" value="<?= (int) $detailLead['id'] ?>">
    <input type="hidden" name="query_id" value="<?= (int) $openQuery['id'] ?>">
    <label class="sr-only" for="queryAnswer">Answer</label>
    <select class="ui-input" id="queryAnswer" name="answer">
      <?php foreach (SD_LEAD_ANSWERS_TEXT as $ak => $at): ?>
      <option value="<?= $e($ak) ?>"><?= $e($at) ?></option>
      <?php endforeach; ?>
    </select>
    <button class="ui-btn ui-btn--secondary" type="submit"><i class="fa-regular fa-paper-plane" aria-hidden="true"></i><span>Answer</span></button>
  </form>
</div>
