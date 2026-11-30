<?php
/**
 * Car form: the Commission fields (type, value, live preview, network-only). Shared by List a car
 * (step 5) and Edit car. The enclosing form carries data-car-price for the preview (car-upload.js).
 * Needs: $v (commission_type, commission_value, price, network_only), $commPreview, $canNetOnly.
 */
?>
      <fieldset class="wz-fieldset">
        <legend class="sr-only">Commission type</legend>
        <div class="wz-options">
          <label class="wz-option">
            <input class="sr-only" type="radio" name="commission_type" value="fixed" <?= $v['commission_type'] === 'fixed' ? 'checked' : '' ?> data-comm-type>
            <span class="wz-option__icon" aria-hidden="true">R</span>
            <span class="wz-option__title">Fixed amount</span>
            <span class="wz-option__hint">e.g. R 8 000 per sale</span>
          </label>
          <label class="wz-option">
            <input class="sr-only" type="radio" name="commission_type" value="percentage" <?= $v['commission_type'] === 'percentage' ? 'checked' : '' ?> data-comm-type>
            <span class="wz-option__icon" aria-hidden="true">%</span>
            <span class="wz-option__title">Percentage</span>
            <span class="wz-option__hint">e.g. 2.5% of the price</span>
          </label>
        </div>
      </fieldset>

      <div class="fgroup">
        <label class="flabel" for="commission_value" data-comm-label><?= $v['commission_type'] === 'percentage' ? 'Commission percentage (%)' : 'Commission amount (R)' ?> <span class="wz-req">required</span></label>
        <input class="finput" type="number" id="commission_value" name="commission_value" required min="0.01" step="any" inputmode="decimal"
               placeholder="<?= $v['commission_type'] === 'percentage' ? '2.5' : '8000' ?>"
               value="<?= (float)$v['commission_value'] > 0 ? (float)$v['commission_value'] : '' ?>" data-comm-value>
      </div>

      <div class="wz-earn" data-comm-preview<?= $commPreview === '' ? ' hidden' : '' ?>>
        <span class="wz-earn__label">A broker earns per sale</span>
        <span class="wz-earn__amount" data-comm-amount><?= htmlspecialchars(explode(' (', $commPreview)[0]) ?></span>
        <span class="wz-earn__note" data-comm-note><?= $v['commission_type'] === 'percentage' && $commPreview !== '' ? htmlspecialchars((float) $v['commission_value'] . '% of R ' . number_format((float) $v['price'], 0, '.', ' ')) : ($commPreview !== '' ? 'Fixed amount per sale' : '') ?></span>
      </div>

      <?php if ($canNetOnly): /* 4a */ ?>
      <label class="cu-netonly wz-check">
        <input type="checkbox" name="network_only" value="1" <?= !empty($v['network_only']) ? 'checked' : '' ?>>
        <span><strong>Network only</strong>
          <span class="cu-netonly__help">Only your network brokers can list and share this car. Change it any time under Network → VIP perks.</span></span>
      </label>
      <?php endif; ?>
