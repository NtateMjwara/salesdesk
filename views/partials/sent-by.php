<?php
/**
 * SalesDesk — "Did {desk} send you here?" (0081, includes/broker_memory.php, docs/decisions/broker-memory.md).
 * On the enquiry form and in the sign-up forms, only when somebody on the same connection and kind of device came
 * through that broker in the last few days and this browser doesn't say who brought it. The answer decides; the
 * connection never does. Optional: leaving it blank changes nothing.
 *
 * Needs: $sentByDesk (sdMemGuess()), $sentById (unique id prefix), $sentByWhat ('enquire' | 'signup').
 * Styles: public.css (.sent-by).
 */
$sbE = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
?>
<fieldset class="sent-by" aria-describedby="<?= $sbE($sentById) ?>Note">
  <legend class="pub-form-label">Did <?= $sbE($sentByDesk['name']) ?> send you here? <small>(optional)</small></legend>
  <div class="sent-by__opts">
    <label class="sent-by__opt"><input type="radio" name="sent_by" value="<?= (int) $sentByDesk['id'] ?>"><span>Yes</span></label>
    <label class="sent-by__opt"><input type="radio" name="sent_by" value="no"><span>No</span></label>
  </div>
  <p class="sent-by__note" id="<?= $sbE($sentById) ?>Note"><?= ($sentByWhat ?? 'enquire') === 'signup'
      ? 'If they did, they become your broker: for 6 months, enquiries you make on SalesDesk go to them.'
      : 'If they did, they’re your broker for this enquiry, and see your first name and this car. Never your number.' ?></p>
</fieldset>
