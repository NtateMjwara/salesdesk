<?php
/**
 * Car form: the Features ticks. Shared by List a car (step 4) and Edit car.
 * Needs: $popularFeatures, $featuresByCategory (sdCarFeatureCatalogue()), $selectedIds (int[]).
 */
?>
      <?php if (!empty($popularFeatures)): ?>
      <h2 class="wz-group">Popular</h2>
      <div class="wz-chips">
        <?php foreach ($popularFeatures as $f): ?>
        <label class="wz-chip">
          <input class="sr-only" type="checkbox" name="features[]" value="<?= (int) $f['id'] ?>" <?= in_array((int) $f['id'], $selectedIds, true) ? 'checked' : '' ?>>
          <span><i class="fa-solid fa-check" aria-hidden="true"></i><?= htmlspecialchars($f['name']) ?></span>
        </label>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <h2 class="wz-group">All categories</h2>
      <?php foreach ($featuresByCategory as $category => $features):
        $catSelected = count(array_filter($features, static fn($f) => in_array((int) $f['id'], $selectedIds, true))); ?>
      <details class="wz-cat">
        <summary><span><?= htmlspecialchars($category) ?></span>
          <?php if ($catSelected > 0): ?><span class="ui-pill ui-pill--blue"><?= $catSelected ?> selected</span><?php endif; ?>
          <i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
        <div class="wz-cat__list">
          <?php foreach ($features as $f): ?>
          <label class="wz-check"><input type="checkbox" name="features[]" value="<?= (int) $f['id'] ?>" <?= in_array((int) $f['id'], $selectedIds, true) ? 'checked' : '' ?>> <?= htmlspecialchars($f['name']) ?></label>
          <?php endforeach; ?>
        </div>
      </details>
      <?php endforeach; ?>
