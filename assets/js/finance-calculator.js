/**
 * SalesDesk — Finance calculator (tools/finance-calculator/index.php)
 * Moved out of the page's inline <script>, Dec 2026. Styles: assets/css/finance-calculator.css.
 */
(function () {
  'use strict';

  /* ── Utilities ────────────────────────────────────────────── */
  var PRIME = 11.25;
  var DEFAULT_LINKED = 13.25;

  function fmt(n) {
    return 'R\u00a0' + Math.round(n).toLocaleString('en-ZA');
  }
  function fmtExact(n, dp) {
    dp = dp || 0;
    return 'R\u00a0' + n.toLocaleString('en-ZA', { minimumFractionDigits: dp, maximumFractionDigits: dp });
  }

  /* Annuity formula: monthly payment on loan P, monthly rate r, n months */
  function monthlyPayment(P, annualRate, n) {
    if (P <= 0) return 0;
    var r = annualRate / 100 / 12;
    if (r === 0) return P / n;
    return P * r * Math.pow(1 + r, n) / (Math.pow(1 + r, n) - 1);
  }

  /* Reverse annuity: maximum loan given monthly budget M */
  function maxLoan(M, annualRate, n) {
    var r = annualRate / 100 / 12;
    if (r === 0) return M * n;
    return M * (1 - Math.pow(1 + r, -n)) / r;
  }


  /* ══════════════════════════════════════════════════════
     TAB SWITCHER
     ══════════════════════════════════════════════════════ */
  document.querySelectorAll('.fc-tab').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var mode = btn.getAttribute('data-mode');
      document.querySelectorAll('.fc-tab').forEach(function (b) {
        b.classList.remove('fc-tab--active');
      });
      btn.classList.add('fc-tab--active');
      document.querySelectorAll('.fc-panel').forEach(function (p) {
        p.classList.remove('fc-panel--active');
      });
      document.getElementById('panel-' + mode).classList.add('fc-panel--active');

      // Trigger recalc on switch
      if (mode === 'comparison') buildCmpTable();
      if (mode === 'running') calcRunning();
      if (mode === 'affordability') calcAffordability();
    });
  });


  /* ══════════════════════════════════════════════════════
     MODE 1: REPAYMENT CALCULATOR
     ══════════════════════════════════════════════════════ */

  var repInputs = {
    price:    document.getElementById('vehiclePrice'),
    priceSlider: document.getElementById('vehiclePriceSlider'),
    deposit:  document.getElementById('depositAmt'),
    depSlider: document.getElementById('depositSlider'),
    rate:     document.getElementById('interestRate'),
    rateSlider: document.getElementById('interestRateSlider'),
    term:     document.getElementById('loanTerm'),
    balloon:  document.getElementById('balloonPct'),
    initFee:  document.getElementById('initiationFee'),
    monthlyFee: document.getElementById('monthlyFee'),
    vat:      document.getElementById('includeVAT'),
  };

  var amortData = [];

  function getRepValues() {
    var price   = parseFloat(repInputs.price.value)    || 0;
    var dep     = parseFloat(repInputs.deposit.value)   || 0;
    var rate    = parseFloat(repInputs.rate.value)      || DEFAULT_LINKED;
    var n       = parseInt(repInputs.term.value, 10)    || 60;
    var ballPct = parseFloat(repInputs.balloon.value)   || 0;
    var initFee = parseFloat(repInputs.initFee.value)   || 0;
    var svcFee  = parseFloat(repInputs.monthlyFee.value) || 0;
    var useVAT  = repInputs.vat.checked;
    var vatMult = useVAT ? 1.15 : 1;

    dep = Math.min(dep, price);
    var balloon   = price * ballPct / 100;
    var principal = price - dep;       // before balloon
    var loanPrin  = principal - balloon; // amount amortised over term

    var initFeeFinal = initFee * vatMult;
    var svcFeeFinal  = svcFee * vatMult;

    // Finance charge: on loan principal + initiation fee (capitalised)
    var loanWithFee = loanPrin + initFeeFinal;
    var monthlyBase = monthlyPayment(loanWithFee, rate, n);
    var monthlyTotal = monthlyBase + svcFeeFinal;

    var totalPaid     = monthlyBase * n + balloon;
    var totalFees     = initFeeFinal + svcFeeFinal * n;
    var totalInterest = totalPaid - loanWithFee + totalFees - initFeeFinal;
    // Simpler: total repaid = months * monthlyBase + balloon
    var totalRepaid   = monthlyTotal * n + balloon;
    var totalCredit   = totalRepaid;

    return {
      price, dep, rate, n, balloon, ballPct,
      principal, loanPrin, loanWithFee,
      initFee: initFeeFinal, svcFee: svcFeeFinal,
      monthlyBase, monthlyTotal,
      totalPaid, totalFees, totalInterest, totalRepaid, totalCredit,
    };
  }

  function buildAmortTable(v) {
    var rows = [];
    var balance = v.loanWithFee;
    var r = v.rate / 100 / 12;
    for (var i = 1; i <= v.n; i++) {
      var interest  = balance * r;
      var principal = v.monthlyBase - interest;
      balance -= principal;
      if (balance < 0) balance = 0;
      rows.push({ month: i, payment: v.monthlyBase, principal: principal, interest: interest, balance: balance });
    }
    // Balloon row
    if (v.balloon > 0) {
      rows.push({ month: 'Balloon', payment: v.balloon, principal: v.balloon, interest: 0, balance: 0 });
    }
    return rows;
  }

  function renderAmortTable(rows, showAll) {
    var tbody = document.getElementById('amortBody');
    tbody.innerHTML = '';
    var limit = showAll ? rows.length : Math.min(6, rows.length);
    for (var i = 0; i < limit; i++) {
      var row = rows[i];
      var tr = document.createElement('tr');
      var isYearEnd = (typeof row.month === 'number') && (row.month % 12 === 0);
      if (isYearEnd) tr.className = 'fc-amort-row--year';
      tr.innerHTML =
        '<td>' + row.month + '</td>' +
        '<td>' + fmt(row.payment) + '</td>' +
        '<td>' + fmt(row.principal) + '</td>' +
        '<td>' + fmt(row.interest) + '</td>' +
        '<td>' + fmt(row.balance) + '</td>';
      tbody.appendChild(tr);
    }
  }

  function calcRepayment() {
    var v = getRepValues();
    amortData = buildAmortTable(v);

    // Hero
    document.getElementById('heroMonthly').textContent = fmt(v.monthlyTotal);
    document.getElementById('heroSub').textContent = v.balloon > 0
      ? 'excl. balloon of ' + fmt(v.balloon) + ' at end'
      : 'incl. service fee & VAT';

    // Metrics
    document.getElementById('metLoanAmount').textContent  = fmt(v.loanPrin);
    document.getElementById('metTotalInterest').textContent = fmt(v.totalInterest);
    document.getElementById('metTotalCredit').textContent  = fmt(v.totalCredit);
    document.getElementById('metBalloon').textContent      = fmt(v.balloon);

    // Breakdown bar
    var totForBar = v.totalRepaid || 1;
    var pPct = v.loanPrin / totForBar * 100;
    var iPct = v.totalInterest / totForBar * 100;
    var fPct = v.totalFees / totForBar * 100;
    document.getElementById('barPrincipal').style.width = pPct + '%';
    document.getElementById('barInterest').style.width  = iPct + '%';
    document.getElementById('barFees').style.width      = fPct + '%';
    document.getElementById('legendPrincipal').textContent = fmt(v.loanPrin);
    document.getElementById('legendInterest').textContent  = fmt(v.totalInterest);
    document.getElementById('legendFees').textContent      = fmt(v.totalFees);

    // Rate ribbon hint
    document.getElementById('ribbonLinked').textContent = v.rate.toFixed(2) + '%';
    document.getElementById('ribbonPrime').textContent  = PRIME.toFixed(2) + '%';

    // Deposit label
    var depPct = v.price > 0 ? Math.round(v.dep / v.price * 100) : 0;
    document.getElementById('depositPctLabel').textContent =
      depPct + '% — ' + fmt(v.dep);

    // Balloon label & note
    document.getElementById('balloonLabel').textContent = v.ballPct + '% — ' + fmt(v.balloon);
    document.getElementById('balloonNote').style.display = v.balloon > 0 ? 'flex' : 'none';

    // Rate label
    var diff = v.rate - PRIME;
    document.getElementById('interestRateLabel').textContent =
      diff >= 0 ? 'Prime + ' + diff.toFixed(2) + '%' : 'Prime − ' + Math.abs(diff).toFixed(2) + '%';

    // Term label
    document.getElementById('termLabel').textContent = v.n + ' months (' + (v.n / 12).toFixed(1) + ' yrs)';

    // Amort table
    var isExpanded = document.getElementById('amortWrap').classList.contains('fc-amort--expanded');
    renderAmortTable(amortData, isExpanded);
  }

  // ── Slider ↔ input sync ────────────────────────────────────
  function syncRepSliders() {
    var price = parseFloat(repInputs.price.value) || 0;
    var dep   = parseFloat(repInputs.deposit.value) || 0;
    var depSlMax = price * 0.5;

    // price slider ↔ price input
    repInputs.priceSlider.addEventListener('input', function () {
      repInputs.price.value = this.value;
      // Adjust deposit if it exceeds 50% of new price
      var maxDep = parseFloat(this.value) * 0.5;
      if (parseFloat(repInputs.deposit.value) > maxDep) {
        repInputs.deposit.value = Math.round(maxDep);
      }
      calcRepayment();
    });
    repInputs.price.addEventListener('input', function () {
      repInputs.priceSlider.value = Math.min(this.value, 5000000);
      calcRepayment();
    });

    // deposit slider: 0–50% of vehicle price
    repInputs.depSlider.addEventListener('input', function () {
      var p = parseFloat(repInputs.price.value) || 0;
      repInputs.deposit.value = Math.round(p * this.value / 100);
      calcRepayment();
    });
    repInputs.deposit.addEventListener('input', function () {
      var p = parseFloat(repInputs.price.value) || 1;
      repInputs.depSlider.value = Math.min(Math.round(parseFloat(this.value) / p * 100), 100);
      calcRepayment();
    });

    // rate slider
    repInputs.rateSlider.addEventListener('input', function () {
      repInputs.rate.value = this.value;
      calcRepayment();
    });
    repInputs.rate.addEventListener('input', function () {
      repInputs.rateSlider.value = this.value;
      calcRepayment();
    });

    // term slider
    repInputs.term.addEventListener('input', function () {
      // sync term chips
      document.querySelectorAll('#termChips .fc-term-chip').forEach(function (c) {
        c.classList.toggle('fc-term-chip--active', parseInt(c.dataset.months) === parseInt(repInputs.term.value));
      });
      calcRepayment();
    });

    // balloon
    repInputs.balloon.addEventListener('input', calcRepayment);

    // fee & vat
    repInputs.initFee.addEventListener('input', calcRepayment);
    repInputs.monthlyFee.addEventListener('input', calcRepayment);
    repInputs.vat.addEventListener('change', calcRepayment);
  }

  // Term chips (repayment)
  document.querySelectorAll('#termChips .fc-term-chip').forEach(function (btn) {
    btn.addEventListener('click', function () {
      document.querySelectorAll('#termChips .fc-term-chip').forEach(function (b) {
        b.classList.remove('fc-term-chip--active');
      });
      btn.classList.add('fc-term-chip--active');
      repInputs.term.value = btn.dataset.months;
      calcRepayment();
    });
  });

  // Amortisation expand/collapse
  var amortExpanded = false;
  document.getElementById('amortToggle').addEventListener('click', function () {
    amortExpanded = !amortExpanded;
    var wrap = document.getElementById('amortWrap');
    wrap.classList.toggle('fc-amort--expanded', amortExpanded);
    this.innerHTML = amortExpanded
      ? 'Hide <i class="fa-solid fa-chevron-up"></i>'
      : 'Show full schedule <i class="fa-solid fa-chevron-down"></i>';
    renderAmortTable(amortData, amortExpanded);
  });

  // Download CSV
  document.getElementById('downloadCSV').addEventListener('click', function () {
    if (!amortData.length) return;
    var csv = 'Month,Payment (R),Principal (R),Interest (R),Balance (R)\n';
    amortData.forEach(function (r) {
      csv += [r.month, Math.round(r.payment), Math.round(r.principal),
              Math.round(r.interest), Math.round(r.balance)].join(',') + '\n';
    });
    var blob = new Blob([csv], { type: 'text/csv' });
    var url  = URL.createObjectURL(blob);
    var a    = document.createElement('a');
    a.href = url; a.download = 'amortisation-schedule.csv'; a.click();
    URL.revokeObjectURL(url);
  });


  /* ══════════════════════════════════════════════════════
     MODE 2: AFFORDABILITY
     ══════════════════════════════════════════════════════ */
  var affTerm = 60;

  document.querySelectorAll('#affTermChips .fc-term-chip').forEach(function (btn) {
    btn.addEventListener('click', function () {
      document.querySelectorAll('#affTermChips .fc-term-chip').forEach(function (b) {
        b.classList.remove('fc-term-chip--active');
      });
      btn.classList.add('fc-term-chip--active');
      affTerm = parseInt(btn.dataset.months);
      document.getElementById('aff_term').value = affTerm;
      calcAffordability();
    });
  });

  function calcAffordability() {
    var gross  = parseFloat(document.getElementById('grossIncome').value) || 0;
    var debt   = parseFloat(document.getElementById('existingDebt').value) || 0;
    var target = parseFloat(document.getElementById('targetMonthly').value) || 0;
    var dep    = parseFloat(document.getElementById('aff_deposit').value) || 0;
    var rate   = parseFloat(document.getElementById('aff_rate').value) || DEFAULT_LINKED;
    var n      = affTerm;

    // NCA guideline: total debt obligations ≤ 30% of gross
    var ncaBudget   = gross * 0.30;
    var ncaCar      = Math.max(0, ncaBudget - debt);
    var recomBudget = gross * 0.15;   // more conservative: 15%
    var carPayment  = target > 0 ? target : Math.min(ncaCar, recomBudget);

    // Max loan from monthly budget
    var maxLoanAmt  = maxLoan(carPayment, rate, n);
    var maxPrice    = maxLoanAmt + dep;

    // DTI
    var totalDebt  = debt + carPayment;
    var dti        = gross > 0 ? (totalDebt / gross * 100) : 0;
    var dtiColor   = dti < 25 ? '#22c55e' : dti < 35 ? '#d97706' : '#dc2626';

    // Update outputs
    document.getElementById('affMaxPrice').textContent = fmt(maxPrice);
    document.getElementById('affMaxSub').textContent   = 'at ' + fmt(carPayment) + '/month';
    document.getElementById('affNCABudget').textContent   = fmt(ncaCar);
    document.getElementById('affRecomBudget').textContent = fmt(recomBudget);
    document.getElementById('affDTI').textContent         = dti.toFixed(1) + '%';
    document.getElementById('affSuggestedCar').textContent = fmt(Math.min(maxPrice, dep + maxLoan(recomBudget, rate, n)));

    // Gauge (semicircle arc = 283 units for 180 deg)
    var dashOffset = 283 - (Math.min(dti, 50) / 50 * 283);
    var arc = document.getElementById('gaugeArc');
    arc.style.strokeDashoffset = dashOffset;
    arc.style.stroke = dtiColor;
    document.getElementById('gaugePct').textContent = dti.toFixed(0) + '%';
    document.getElementById('gaugePct').style.fill = dtiColor;

    // Browse link
    var browseLink = document.getElementById('affBrowseLink');
    browseLink.href = '/cars-for-sale/?price_max=' + Math.round(maxPrice);
    browseLink.style.display = 'flex';
  }

  // Trigger on input
  ['grossIncome','existingDebt','targetMonthly','aff_deposit','aff_rate'].forEach(function (id) {
    var el = document.getElementById(id);
    if (el) el.addEventListener('input', calcAffordability);
  });
  document.getElementById('calcAffordability').addEventListener('click', calcAffordability);


  /* ══════════════════════════════════════════════════════
     MODE 3: RATE COMPARISON
     ══════════════════════════════════════════════════════ */
  var cmpTerm = 60;

  document.querySelectorAll('#cmpTermChips .fc-term-chip').forEach(function (btn) {
    btn.addEventListener('click', function () {
      document.querySelectorAll('#cmpTermChips .fc-term-chip').forEach(function (b) {
        b.classList.remove('fc-term-chip--active');
      });
      btn.classList.add('fc-term-chip--active');
      cmpTerm = parseInt(btn.dataset.months);
      document.getElementById('cmp_term').value = cmpTerm;
      buildCmpTable();
    });
  });

  document.getElementById('cmp_amount').addEventListener('input', buildCmpTable);

  function buildCmpTable() {
    var amount  = parseFloat(document.getElementById('cmp_amount').value) || 360000;
    var n       = cmpTerm;
    var baseRate = DEFAULT_LINKED;

    var rates = [];
    for (var r = 7; r <= 22; r += 0.5) {
      rates.push(parseFloat(r.toFixed(2)));
    }

    var baseMonthly = monthlyPayment(amount, baseRate, n);
    var baseTotalInterest = baseMonthly * n - amount;

    var tbody = document.getElementById('cmpBody');
    tbody.innerHTML = '';

    rates.forEach(function (rate) {
      var pm      = monthlyPayment(amount, rate, n);
      var total   = pm * n;
      var interst = total - amount;
      var diff    = pm - baseMonthly;
      var isBase  = Math.abs(rate - baseRate) < 0.01;

      var tr = document.createElement('tr');
      if (isBase) tr.className = 'fc-cmp-row--highlight';

      var diffStr;
      if (isBase) {
        diffStr = '<span class="fc-cmp-diff--zero">baseline</span>';
      } else if (diff > 0) {
        diffStr = '<span class="fc-cmp-diff--pos">+' + fmt(diff) + '/mo</span>';
      } else {
        diffStr = '<span class="fc-cmp-diff--neg">' + fmt(diff) + '/mo</span>';
      }

      var primeDiff = rate - PRIME;
      var rateLabel = primeDiff >= 0
        ? rate.toFixed(2) + '% (P+' + primeDiff.toFixed(2) + ')'
        : rate.toFixed(2) + '% (P−' + Math.abs(primeDiff).toFixed(2) + ')';

      tr.innerHTML =
        '<td>' + rateLabel + '</td>' +
        '<td>' + fmt(pm) + '</td>' +
        '<td>' + fmt(interst) + '</td>' +
        '<td>' + fmt(total) + '</td>' +
        '<td>' + diffStr + '</td>';
      tbody.appendChild(tr);
    });
  }


  /* ══════════════════════════════════════════════════════
     MODE 4: RUNNING COSTS
     ══════════════════════════════════════════════════════ */
  function fuelPriceForType(type) {
    var map = { petrol_95: 'fp_95', petrol_93: 'fp_93', diesel: 'fp_diesel', electric: 'fp_elec' };
    return parseFloat(document.getElementById(map[type]).value) || 0;
  }

  function calcRunning() {
    var price    = parseFloat(document.getElementById('run_price').value) || 0;
    var km       = parseFloat(document.getElementById('run_km').value) || 1500;
    var fuelType = document.getElementById('run_fuel_type').value;
    var cons     = parseFloat(document.getElementById('run_consumption').value) || 7.5;
    var svcIntvl = parseInt(document.getElementById('run_service_interval').value, 10) || 15000;
    var svcCost  = parseFloat(document.getElementById('run_service_cost').value) || 4500;
    var insurance = parseFloat(document.getElementById('run_insurance').value) || 1200;
    var tyresCost = parseFloat(document.getElementById('run_tyres').value) || 8000;

    // Finance: use current repayment calc values (price, 20% dep, default rate/term)
    var dep      = price * 0.20;
    var loanAmt  = price - dep;
    var finance  = monthlyPayment(loanAmt, DEFAULT_LINKED, 60);

    // Fuel: L/100km × km/month × price/L (or kWh for EV)
    var fuelPrice = fuelPriceForType(fuelType);
    var fuelMonthlyCost = (cons / 100) * km * fuelPrice;

    // Service: cost / (interval km / monthly km)
    var svcMonths = svcIntvl / km;
    var maintMonthly = svcCost / svcMonths;

    // Tyres: assume 1 set per 40k km
    var tyreMonthly = (tyresCost / 40000) * km;

    var total = finance + fuelMonthlyCost + insurance + maintMonthly + tyreMonthly;

    document.getElementById('runTotalMonthly').textContent = fmt(total);

    // Bar widths
    function bar(id, val) {
      var pct = total > 0 ? (val / total * 100) : 0;
      document.getElementById('runBar' + id).style.width = pct + '%';
      document.getElementById('runVal' + id).textContent = fmt(val);
    }
    bar('Finance', finance);
    bar('Fuel',    fuelMonthlyCost);
    bar('Ins',     insurance);
    bar('Maint',   maintMonthly);
    bar('Tyres',   tyreMonthly);

    // Annual
    document.getElementById('runAnnualTotal').textContent = fmt(total * 12);
    document.getElementById('runAnnualFuel').textContent  = fmt(fuelMonthlyCost * 12);
    var annualKm = km * 12;
    document.getElementById('runCostPerKm').textContent   =
      'R\u00a0' + (total / km).toFixed(2);
    document.getElementById('runAnnualKm').textContent    =
      annualKm.toLocaleString('en-ZA') + ' km';

    // Slider labels
    document.getElementById('runKmLabel').textContent  = km.toLocaleString('en-ZA') + ' km/month';
    document.getElementById('runConsLabel').textContent = cons + (fuelType === 'electric' ? ' kWh/100km' : ' L/100km');
  }

  var runIds = ['run_price','run_km','run_fuel_type','run_consumption',
                'run_service_interval','run_service_cost','run_insurance',
                'run_tyres','fp_95','fp_93','fp_diesel','fp_elec'];
  runIds.forEach(function (id) {
    var el = document.getElementById(id);
    if (el) el.addEventListener('input', calcRunning);
    if (el) el.addEventListener('change', calcRunning);
  });


  /* ── Initial renders ──────────────────────────────────────── */
  syncRepSliders();
  calcRepayment();
  calcAffordability();
  buildCmpTable();
  calcRunning();

})();
