<?php
/**
 * Car form: the Details fields (make to description). Shared by List a car (step 1) and Edit car.
 * Needs: $v (form values, keys as in sdCarFormValues()), $opts (sdCarFieldOptions()).
 */
?>
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="make">Make <span class="wz-req">required</span></label>
          <?php
          // Known models per make, for the model field's suggestions (the vehicle vocabulary, 0033).
          $modelLists = [];
          foreach ($opts['makes'] as $mk) {
              $modelLists[$mk] = sdVocabModels($mk);
          }
          ?>
          <select class="finput" id="make" name="make" required data-model-lists="<?= htmlspecialchars(json_encode($modelLists, JSON_UNESCAPED_UNICODE)) ?>">
            <option value="">Choose a make</option>
            <?= sdCarSelectOptions(array_merge($opts['makes'], ['Other']), (string) $v['make']) ?>
          </select>
        </div>
        <div class="fgroup">
          <label class="flabel" for="model">Model <span class="wz-req">required</span></label>
          <input class="finput" type="text" id="model" name="model" required maxlength="100" placeholder="e.g. Corolla Cross"
                 list="model-suggestions" autocomplete="off" value="<?= htmlspecialchars($v['model']) ?>">
          <datalist id="model-suggestions">
            <?php foreach ($modelLists[(string) $v['make']] ?? [] as $md): ?>
              <option value="<?= htmlspecialchars($md) ?>"></option>
            <?php endforeach; ?>
          </datalist>
        </div>
      </div>

      <div class="fgroup">
        <label class="flabel" for="variant">Variant or trim <span class="flabel-opt">(optional)</span></label>
        <input class="finput" type="text" id="variant" name="variant" maxlength="150" placeholder="e.g. 1.4T Comfortline DSG"
               value="<?= htmlspecialchars($v['variant']) ?>">
      </div>

      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="year">Year <span class="wz-req">required</span></label>
          <select class="finput" id="year" name="year" required>
            <option value="">Choose a year</option>
            <?php for ($y = date('Y') + 1; $y >= 1990; $y--): ?>
            <option value="<?= $y ?>" <?= (int)$v['year'] === $y ? 'selected' : '' ?>><?= $y ?></option>
            <?php endfor; ?>
          </select>
        </div>
        <div class="fgroup">
          <label class="flabel" for="price">Asking price (R) <span class="wz-req">required</span></label>
          <input class="finput" type="number" id="price" name="price" required min="1000" step="1" inputmode="numeric" placeholder="350000"
                 value="<?= $v['price'] > 0 ? (int)$v['price'] : '' ?>">
        </div>
      </div>

      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="mileage">Mileage (km)</label>
          <input class="finput" type="number" id="mileage" name="mileage" min="0" step="1" inputmode="numeric" placeholder="28000"
                 value="<?= sdCarNum($v['mileage']) ?>">
        </div>
        <fieldset class="fgroup wz-fieldset">
          <legend class="flabel">Condition</legend>
          <div class="wz-choices">
            <?php foreach (['used' => 'Used', 'demo' => 'Demo', 'new' => 'New'] as $cond => $condLabel): ?>
            <label class="wz-choice">
              <input class="sr-only" type="radio" name="condition" value="<?= $cond ?>" <?= $v['condition'] === $cond ? 'checked' : '' ?>>
              <span><?= $condLabel ?></span>
            </label>
            <?php endforeach; ?>
          </div>
        </fieldset>
      </div>

      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="body_type">Body type</label>
          <select class="finput" id="body_type" name="body_type">
            <option value="">Choose…</option>
            <?= sdCarSelectOptions($opts['body_types'], (string) $v['body_type']) ?>
          </select>
        </div>
        <div class="fgroup">
          <label class="flabel" for="colour">Colour</label>
          <input class="finput" type="text" id="colour" name="colour" maxlength="40" placeholder="e.g. Pearl White"
                 value="<?= htmlspecialchars($v['colour']) ?>">
        </div>
      </div>

      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="transmission">Transmission</label>
          <select class="finput" id="transmission" name="transmission">
            <option value="">Choose…</option>
            <?= sdCarSelectOptions($opts['transmissions'], (string) $v['transmission']) ?>
          </select>
        </div>
        <div class="fgroup">
          <label class="flabel" for="fuel_type">Fuel type</label>
          <select class="finput" id="fuel_type" name="fuel_type">
            <option value="">Choose…</option>
            <?= sdCarSelectOptions($opts['fuel_types'], (string) $v['fuel_type']) ?>
          </select>
        </div>
      </div>

      <div class="fgroup">
        <label class="flabel" for="drivetrain">Drivetrain</label>
        <select class="finput" id="drivetrain" name="drivetrain">
          <option value="">Choose…</option>
          <?= sdCarSelectOptions($opts['drivetrains'], (string) $v['drivetrain']) ?>
        </select>
      </div>

      <!-- FEAT-2: VIN + M&M code — identity fields from migration 0010 -->
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="vin">VIN <span class="flabel-opt">(optional, 17 characters)</span></label>
          <input class="finput wz-mono" type="text" id="vin" name="vin" maxlength="17" placeholder="e.g. 1HGCM82633A004352"
                 autocapitalize="characters" value="<?= htmlspecialchars($v['vin']) ?>">
        </div>
        <div class="fgroup">
          <label class="flabel" for="mm_code">M&amp;M code <span class="flabel-opt">(optional)</span></label>
          <input class="finput" type="text" id="mm_code" name="mm_code" maxlength="20" placeholder="TransUnion vehicle code"
                 value="<?= htmlspecialchars($v['mm_code']) ?>">
        </div>
      </div>

      <div class="fgroup">
        <label class="flabel" for="description">Description <span class="flabel-opt">(optional)</span></label>
        <textarea class="finput" id="description" name="description" maxlength="2000" rows="4"
                  placeholder="Service history, features, condition notes…"><?= htmlspecialchars($v['description']) ?></textarea>
      </div>
