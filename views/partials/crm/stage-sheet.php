<?php
/**
 * UX phase 2: "Move stage" for an open lead — a bottom sheet on phones, a dropdown panel on desktop
 * (<details data-ui-sheet>, so it works without JavaScript). Pre-close stages with an optional note;
 * when $stageCanClose, "Close deal" and "Mark as lost" sit at the bottom of the sheet, away from
 * the thumb's resting place, and open their own dialogs (#closeModal, #lostModal).
 * Needs: $crmLead, $crmPostUrl, $csrf, $crmReady, $stageCanClose.
 */
$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$stages = ['new' => 'New', 'contacted' => 'Contacted', 'test_drive' => 'Test drive', 'negotiation' => 'Negotiating'];
?>
<details class="ui-filter__panel lead-move" data-ui-sheet>
  <summary class="ui-btn ui-btn--primary"><i class="fa-solid fa-arrow-right" aria-hidden="true"></i><span>Move stage</span></summary>
  <div class="ui-sheet" role="group" aria-label="Move stage">
    <div class="ui-sheet__grip" aria-hidden="true"></div>
    <div class="ui-sheet__head"><strong>Move stage</strong></div>
    <form method="POST" action="<?= $e($crmPostUrl) ?>" class="lead-move__form">
      <input type="hidden" name="csrf_token" value="<?= $e($csrf) ?>">
      <input type="hidden" name="action" value="update_status">
      <input type="hidden" name="lead_id" value="<?= (int) $crmLead['id'] ?>">
      <div class="ui-sheet__body">
        <fieldset class="lead-stages">
          <legend class="sr-only">Stage</legend>
          <?php foreach ($stages as $sv => $sl): $cur = $crmLead['status'] === $sv; ?>
          <label class="lead-stage<?= $cur ? ' is-current' : '' ?>">
            <input type="radio" name="new_status" value="<?= $sv ?>" <?= $cur ? 'checked' : '' ?>>
            <span class="lead-stage__label"><?= $sl ?></span>
            <?php if ($cur): ?><span class="lead-stage__now">Now</span><?php endif; ?>
          </label>
          <?php endforeach; ?>
        </fieldset>
        <div class="ui-field">
          <?php if ($crmReady): ?>
          <label class="ui-field__label" for="stageNote">Note with this change <span class="lead-opt">(optional)</span></label>
          <textarea class="ui-input" id="stageNote" name="dealer_notes" rows="2" maxlength="<?= SD_CRM_BODY_MAX ?>"
                    placeholder="e.g. Booked a test drive for Saturday"></textarea>
          <?php else: ?>
          <label class="ui-field__label" for="stageNote">Notes <span class="lead-opt">(internal)</span></label>
          <textarea class="ui-input" id="stageNote" name="dealer_notes" rows="3" maxlength="500"
                    placeholder="Call notes, test drive feedback…"><?= $e($crmLead['dealer_notes'] ?? '') ?></textarea>
          <?php endif; ?>
        </div>
        <?php if ($stageCanClose): ?>
        <div class="lead-move__end">
          <button class="ui-btn ui-btn--secondary lead-move__close" type="button" data-modal-open="closeModal">
            <i class="fa-solid fa-check" aria-hidden="true"></i><span>Close deal</span>
          </button>
          <button class="ui-btn ui-btn--danger" type="button" data-modal-open="lostModal">Mark as lost</button>
        </div>
        <?php else: ?>
        <p class="ui-field__help">Closing a deal or marking it lost is done by the dealership.</p>
        <?php endif; ?>
      </div>
      <div class="ui-sheet__foot">
        <button class="ui-btn ui-btn--primary" type="submit">Update stage</button>
      </div>
    </form>
  </div>
</details>
