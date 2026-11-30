<?php
/**
 * Car form: the Specs and condition fields (all optional). Shared by List a car (step 2) and Edit car.
 * Needs: $v, $opts.
 */
?>
      <h2 class="wz-group">Engine and drivetrain</h2>
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="engine_capacity_cc">Engine capacity (cc)</label>
          <input class="finput" type="number" id="engine_capacity_cc" name="engine_capacity_cc" min="0" step="1" inputmode="numeric" placeholder="e.g. 1998" value="<?= sdCarNum($v['engine_capacity_cc']) ?>">
        </div>
        <div class="fgroup">
          <label class="flabel" for="cylinders">Cylinders</label>
          <input class="finput" type="number" id="cylinders" name="cylinders" min="0" step="1" inputmode="numeric" placeholder="e.g. 4" value="<?= sdCarNum($v['cylinders']) ?>">
        </div>
      </div>
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="induction">Induction</label>
          <select class="finput" id="induction" name="induction"><?= sdCarSelectOptions($opts['induction'], (string) $v['induction'], true) ?></select>
        </div>
        <div class="fgroup">
          <label class="flabel" for="power_kw">Power (kW)</label>
          <input class="finput" type="number" id="power_kw" name="power_kw" min="0" step="1" inputmode="numeric" placeholder="e.g. 110" value="<?= sdCarNum($v['power_kw']) ?>">
        </div>
      </div>
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="torque_nm">Torque (Nm)</label>
          <input class="finput" type="number" id="torque_nm" name="torque_nm" min="0" step="1" inputmode="numeric" placeholder="e.g. 250" value="<?= sdCarNum($v['torque_nm']) ?>">
        </div>
        <div class="fgroup">
          <label class="flabel" for="gears">Gears</label>
          <input class="finput" type="number" id="gears" name="gears" min="0" step="1" inputmode="numeric" placeholder="e.g. 7" value="<?= sdCarNum($v['gears']) ?>">
        </div>
      </div>
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="fuel_consumption_l100km">Fuel use (L/100 km)</label>
          <input class="finput" type="number" id="fuel_consumption_l100km" name="fuel_consumption_l100km" min="0" step="0.1" inputmode="decimal" placeholder="e.g. 6.5" value="<?= sdCarNum($v['fuel_consumption_l100km']) ?>">
        </div>
        <div class="fgroup">
          <label class="flabel" for="co2_emissions_gkm">CO₂ emissions (g/km)</label>
          <input class="finput" type="number" id="co2_emissions_gkm" name="co2_emissions_gkm" min="0" step="1" inputmode="numeric" placeholder="e.g. 145" value="<?= sdCarNum($v['co2_emissions_gkm']) ?>">
        </div>
      </div>

      <h2 class="wz-group">Interior and ownership</h2>
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="doors">Doors</label>
          <input class="finput" type="number" id="doors" name="doors" min="0" max="6" step="1" inputmode="numeric" placeholder="e.g. 5" value="<?= sdCarNum($v['doors']) ?>">
        </div>
        <div class="fgroup">
          <label class="flabel" for="seats">Seats</label>
          <input class="finput" type="number" id="seats" name="seats" min="0" max="17" step="1" inputmode="numeric" placeholder="e.g. 5" value="<?= sdCarNum($v['seats']) ?>">
        </div>
      </div>
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="interior_colour">Interior colour</label>
          <input class="finput" type="text" id="interior_colour" name="interior_colour" maxlength="40" placeholder="e.g. Black" value="<?= htmlspecialchars($v['interior_colour']) ?>">
        </div>
        <div class="fgroup">
          <label class="flabel" for="previous_owners">Previous owners</label>
          <input class="finput" type="number" id="previous_owners" name="previous_owners" min="0" step="1" inputmode="numeric" placeholder="e.g. 1" value="<?= sdCarNum($v['previous_owners']) ?>">
        </div>
      </div>
      <div class="fgroup">
        <label class="flabel" for="service_history">Service history</label>
        <select class="finput" id="service_history" name="service_history"><?= sdCarSelectOptions($opts['service_history'], (string) $v['service_history'], true) ?></select>
      </div>
      <div class="wz-checks">
        <label class="wz-check"><input type="checkbox" name="has_service_book" value="1" <?= $v['has_service_book'] ? 'checked' : '' ?>> Full service book present</label>
        <label class="wz-check wz-check--warn"><input type="checkbox" name="is_written_off" value="1" <?= $v['is_written_off'] ? 'checked' : '' ?>> Insurance write-off or accident-damaged</label>
      </div>

      <h2 class="wz-group">Warranty and service plan</h2>
      <div class="fgroup">
        <label class="flabel" for="warranty_type">Warranty</label>
        <select class="finput" id="warranty_type" name="warranty_type"><?= sdCarSelectOptions($opts['warranty_type'], (string) $v['warranty_type'], true) ?></select>
      </div>
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="warranty_expiry_date">Warranty ends (date)</label>
          <input class="finput" type="date" id="warranty_expiry_date" name="warranty_expiry_date" value="<?= htmlspecialchars($v['warranty_expiry_date']) ?>">
        </div>
        <div class="fgroup">
          <label class="flabel" for="warranty_expiry_km">Warranty ends (km)</label>
          <input class="finput" type="number" id="warranty_expiry_km" name="warranty_expiry_km" min="0" step="1" inputmode="numeric" placeholder="e.g. 100000" value="<?= sdCarNum($v['warranty_expiry_km']) ?>">
        </div>
      </div>
      <div class="frow">
        <div class="fgroup">
          <label class="flabel" for="service_plan_expiry_date">Service plan ends (date)</label>
          <input class="finput" type="date" id="service_plan_expiry_date" name="service_plan_expiry_date" value="<?= htmlspecialchars($v['service_plan_expiry_date']) ?>">
        </div>
        <div class="fgroup">
          <label class="flabel" for="service_plan_expiry_km">Service plan ends (km)</label>
          <input class="finput" type="number" id="service_plan_expiry_km" name="service_plan_expiry_km" min="0" step="1" inputmode="numeric" placeholder="e.g. 90000" value="<?= sdCarNum($v['service_plan_expiry_km']) ?>">
        </div>
      </div>
      <label class="wz-check"><input type="checkbox" name="vat_inclusive" value="1" <?= $v['vat_inclusive'] ? 'checked' : '' ?>>
        Price includes VAT (untick if sold under the second-hand margin scheme)</label>
