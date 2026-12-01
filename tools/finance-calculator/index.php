<?php
/**
 * SalesDesk — Finance Calculator
 * Route: /tools/finance-calculator/
 *
 * A full vehicle finance calculator covering:
 *   - Monthly repayment (annuity formula)
 *   - Total cost of credit
 *   - Amortisation schedule (full term, downloadable)
 *   - Balloon payment support
 *   - Affordability reverse-calculator (target monthly → max price)
 *   - Rate sensitivity table (prime ± 4%)
 *   - Insurance & running cost estimator
 *
 * All arithmetic runs client-side (JS). No auth required.
 * Wired into layout-public.php.
 */

declare(strict_types=1);

require_once '../../includes/security.php';
require_once '../../includes/database.php';
require_once __DIR__ . '/../../includes/vip_network.php';   // 4a: network-only cars stay off platform listings
require_once '../../includes/functions.php';
require_once '../../includes/session.php';

applyCachePolicy('public');

$pdo = Database::getInstance();

// Live car count for nav badge
try {
    $totalCars = (int) $pdo->query("
        SELECT COUNT(DISTINCT c.id)
        FROM cars c
        JOIN broker_inventory bi ON bi.car_id = c.id
        WHERE c.status = 'active' AND " . sdPublicCarSql('c') . "
    ")->fetchColumn();
} catch (Throwable) {
    $totalCars = 0;
}

// ── Page meta ──────────────────────────────────────────────────
$pageTitle      = 'Vehicle Finance Calculator — Estimate Your Monthly Repayments | SalesDesk';
$ogTitle        = 'Vehicle Finance Calculator | SalesDesk';
$ogDescription  = 'Calculate your monthly car repayments, total cost of credit, and full amortisation schedule. Free SA vehicle finance calculator with balloon payment support.';
$canonicalUrl   = (defined('SITE_URL') ? SITE_URL : 'https://salesdesk.co.za') . '/tools/finance-calculator/';
$layoutVariant  = 'wide';
$showBreadcrumb = true;
$breadcrumbs    = [
    ['Tools & Services', null],
    ['Finance Calculator', null],
];

ob_start();
?>

<!-- ══════════════════════════════════════════════════════
     FINANCE CALCULATOR PAGE
     ══════════════════════════════════════════════════════ -->

<div class="fc-page">

  <!-- ── Page header ──────────────────────────────────── -->
  <div class="fc-page-header">
    <div class="fc-page-header__eyebrow">
      <i class="fa-solid fa-calculator"></i> Free Tool
    </div>
    <h1 class="fc-page-header__title">Vehicle Finance Calculator</h1>
    <p class="fc-page-header__sub">
      Estimate monthly repayments, total cost of credit, and your full amortisation
      schedule — based on South African NCA-regulated finance terms.
    </p>
    <div class="fc-rate-ribbon">
      <span class="fc-rate-ribbon__item">
        <span class="fc-rate-ribbon__label">Prime rate</span>
        <span class="fc-rate-ribbon__val" id="ribbonPrime">11.25%</span>
      </span>
      <span class="fc-rate-ribbon__sep"></span>
      <span class="fc-rate-ribbon__item">
        <span class="fc-rate-ribbon__label">Linked rate</span>
        <span class="fc-rate-ribbon__val" id="ribbonLinked">13.25%</span>
      </span>
      <span class="fc-rate-ribbon__sep"></span>
      <span class="fc-rate-ribbon__item">
        <span class="fc-rate-ribbon__label">NCA cap</span>
        <span class="fc-rate-ribbon__val">21%</span>
      </span>
    </div>
  </div>

  <!-- ── Mode tabs ─────────────────────────────────────── -->
  <div class="fc-tabs">
    <button class="fc-tab fc-tab--active" data-mode="repayment" type="button" aria-label="Monthly Repayment">
      <i class="fa-solid fa-money-bill-wave"></i>
      <span>Monthly Repayment</span>
    </button>
    <button class="fc-tab" data-mode="affordability" type="button" aria-label="Affordability Check">
      <i class="fa-solid fa-wallet"></i>
      <span>Affordability Check</span>
    </button>
    <button class="fc-tab" data-mode="comparison" type="button" aria-label="Rate Comparison">
      <i class="fa-solid fa-table-columns"></i>
      <span>Rate Comparison</span>
    </button>
    <button class="fc-tab" data-mode="running" type="button" aria-label="Running Costs">
      <i class="fa-solid fa-gas-pump"></i>
      <span>Running Costs</span>
    </button>
  </div>

  <!-- ══════════════════════════════════════════════════
       MODE: REPAYMENT CALCULATOR
       ══════════════════════════════════════════════════ -->
  <div class="fc-panel fc-panel--active" id="panel-repayment">
    <div class="fc-grid">

      <!-- Left: Inputs -->
      <div class="fc-inputs-col">
        <div class="fc-card">
          <div class="fc-card__title">
            <i class="fa-solid fa-sliders"></i> Loan details
          </div>

          <div class="fc-field">
            <label class="fc-label" for="vehiclePrice">
              Vehicle price
              <span class="fc-label__hint">incl. VAT</span>
            </label>
            <div class="fc-input-prefix-wrap">
              <span class="fc-prefix">R</span>
              <input class="fc-input" type="number" id="vehiclePrice"
                     value="450000" min="10000" max="10000000" step="1000">
            </div>
            <input type="range" class="fc-range" id="vehiclePriceSlider" aria-label="Vehicle price"
                   min="50000" max="5000000" step="10000" value="450000">
            <div class="fc-range-labels">
              <span>R 50k</span><span>R 5M</span>
            </div>
          </div>

          <div class="fc-field">
            <label class="fc-label" for="depositAmt">
              Deposit
              <span class="fc-label__hint" id="depositPctLabel">20% — R 90 000</span>
            </label>
            <div class="fc-input-prefix-wrap">
              <span class="fc-prefix">R</span>
              <input class="fc-input" type="number" id="depositAmt"
                     value="90000" min="0" step="1000">
            </div>
            <input type="range" class="fc-range" id="depositSlider" aria-label="Deposit percentage"
                   min="0" max="100" step="1" value="20">
            <div class="fc-range-labels">
              <span>0%</span><span>50%</span>
            </div>
          </div>

          <div class="fc-field">
            <label class="fc-label" for="interestRate">
              Interest rate (p.a.)
              <span class="fc-label__hint" id="interestRateLabel">Prime + 2%</span>
            </label>
            <div class="fc-input-prefix-wrap">
              <input class="fc-input fc-input--no-prefix" type="number"
                     id="interestRate" value="13.25" min="1" max="30" step="0.25">
              <span class="fc-suffix">%</span>
            </div>
            <input type="range" class="fc-range" id="interestRateSlider" aria-label="Interest rate"
                   min="7" max="25" step="0.25" value="13.25">
            <div class="fc-range-labels">
              <span>7%</span><span>25%</span>
            </div>
          </div>

          <div class="fc-field">
            <label class="fc-label" for="loanTerm">
              Loan term
              <span class="fc-label__hint" id="termLabel">60 months</span>
            </label>
            <input type="range" class="fc-range" id="loanTerm"
                   min="12" max="96" step="12" value="60">
            <div class="fc-term-chips" id="termChips">
              <button class="fc-term-chip" data-months="12" type="button">1 yr</button>
              <button class="fc-term-chip" data-months="24" type="button">2 yr</button>
              <button class="fc-term-chip" data-months="36" type="button">3 yr</button>
              <button class="fc-term-chip" data-months="48" type="button">4 yr</button>
              <button class="fc-term-chip fc-term-chip--active" data-months="60" type="button">5 yr</button>
              <button class="fc-term-chip" data-months="72" type="button">6 yr</button>
              <button class="fc-term-chip" data-months="84" type="button">7 yr</button>
              <button class="fc-term-chip" data-months="96" type="button">8 yr</button>
            </div>
          </div>

          <div class="fc-field">
            <label class="fc-label" for="balloonPct">
              Balloon / Residual payment
              <span class="fc-label__hint" id="balloonLabel">0% — R 0</span>
            </label>
            <input type="range" class="fc-range" id="balloonPct"
                   min="0" max="35" step="5" value="0">
            <div class="fc-range-labels">
              <span>0% (none)</span><span>35%</span>
            </div>
            <div class="fc-balloon-note" id="balloonNote">
              <i class="fa-solid fa-triangle-exclamation"></i>
              A balloon reduces your monthly payment but leaves a lump sum due at the end.
            </div>
          </div>

          <!-- Initiation & monthly fee -->
          <div class="fc-field-row">
            <div class="fc-field fc-field--half">
              <label class="fc-label" for="initiationFee">
                Initiation fee
                <span class="fc-label__hint">NCA max R 6 037.50</span>
              </label>
              <div class="fc-input-prefix-wrap">
                <span class="fc-prefix">R</span>
                <input class="fc-input" type="number" id="initiationFee"
                       value="6037.50" min="0" max="6037.50" step="0.5">
              </div>
            </div>
            <div class="fc-field fc-field--half">
              <label class="fc-label" for="monthlyFee">
                Monthly service fee
                <span class="fc-label__hint">NCA max R 69</span>
              </label>
              <div class="fc-input-prefix-wrap">
                <span class="fc-prefix">R</span>
                <input class="fc-input" type="number" id="monthlyFee"
                       value="69" min="0" max="69" step="1">
              </div>
            </div>
          </div>

          <div class="fc-field">
            <label class="fc-label">
              Include VAT on fees
            </label>
            <label class="fc-toggle">
              <input type="checkbox" id="includeVAT" checked>
              <span class="fc-toggle__track"></span>
              <span class="fc-toggle__label">VAT (15%) on initiation &amp; service fees</span>
            </label>
          </div>

        </div><!-- /fc-card -->

        <!-- Browse button -->
        <a href="/cars-for-sale/" class="fc-browse-cta">
          <i class="fa-solid fa-magnifying-glass"></i>
          Browse <?= $totalCars > 0 ? number_format($totalCars, 0, '.', ' ') . ' vehicles' : 'vehicles' ?> on SalesDesk
          <i class="fa-solid fa-arrow-right"></i>
        </a>
      </div><!-- /fc-inputs-col -->

      <!-- Right: Results -->
      <div class="fc-results-col">

        <!-- Hero result -->
        <div class="fc-result-hero">
          <div class="fc-result-hero__label">Estimated monthly repayment</div>
          <div class="fc-result-hero__amount" id="heroMonthly">R 0</div>
          <div class="fc-result-hero__sub" id="heroSub">incl. service fee &amp; VAT</div>
        </div>

        <!-- Key metrics grid -->
        <div class="fc-metrics">
          <div class="fc-metric">
            <div class="fc-metric__icon fc-metric__icon--blue">
              <i class="fa-solid fa-coins"></i>
            </div>
            <div class="fc-metric__body">
              <div class="fc-metric__label">Loan amount</div>
              <div class="fc-metric__val" id="metLoanAmount">R 0</div>
            </div>
          </div>
          <div class="fc-metric">
            <div class="fc-metric__icon fc-metric__icon--amber">
              <i class="fa-solid fa-percent"></i>
            </div>
            <div class="fc-metric__body">
              <div class="fc-metric__label">Total interest</div>
              <div class="fc-metric__val" id="metTotalInterest">R 0</div>
            </div>
          </div>
          <div class="fc-metric">
            <div class="fc-metric__icon fc-metric__icon--green">
              <i class="fa-solid fa-file-invoice-dollar"></i>
            </div>
            <div class="fc-metric__body">
              <div class="fc-metric__label">Total cost of credit</div>
              <div class="fc-metric__val" id="metTotalCredit">R 0</div>
            </div>
          </div>
          <div class="fc-metric">
            <div class="fc-metric__icon fc-metric__icon--purple">
              <i class="fa-solid fa-hourglass-end"></i>
            </div>
            <div class="fc-metric__body">
              <div class="fc-metric__label">Balloon at end</div>
              <div class="fc-metric__val" id="metBalloon">R 0</div>
            </div>
          </div>
        </div>

        <!-- Cost breakdown bar -->
        <div class="fc-card fc-card--breakdown">
          <div class="fc-card__title">
            <i class="fa-solid fa-chart-pie"></i> Cost breakdown
          </div>
          <div class="fc-breakdown-bar">
            <div class="fc-breakdown-bar__principal" id="barPrincipal"></div>
            <div class="fc-breakdown-bar__interest"  id="barInterest"></div>
            <div class="fc-breakdown-bar__fees"      id="barFees"></div>
          </div>
          <div class="fc-breakdown-legend">
            <div class="fc-legend-item">
              <span class="fc-legend-dot fc-legend-dot--principal"></span>
              <span class="fc-legend-label">Principal</span>
              <span class="fc-legend-val" id="legendPrincipal">—</span>
            </div>
            <div class="fc-legend-item">
              <span class="fc-legend-dot fc-legend-dot--interest"></span>
              <span class="fc-legend-label">Interest</span>
              <span class="fc-legend-val" id="legendInterest">—</span>
            </div>
            <div class="fc-legend-item">
              <span class="fc-legend-dot fc-legend-dot--fees"></span>
              <span class="fc-legend-label">Fees (incl. VAT)</span>
              <span class="fc-legend-val" id="legendFees">—</span>
            </div>
          </div>
        </div>

        <!-- Amortisation preview -->
        <div class="fc-card">
          <div class="fc-card__title">
            <i class="fa-solid fa-table-list"></i> Amortisation schedule
            <button class="fc-amort-toggle" id="amortToggle" type="button">
              Show full schedule <i class="fa-solid fa-chevron-down"></i>
            </button>
          </div>
          <div class="fc-amort-wrap" id="amortWrap">
            <table class="fc-amort-table" id="amortTable">
              <thead>
                <tr>
                  <th>Month</th>
                  <th>Payment</th>
                  <th>Principal</th>
                  <th>Interest</th>
                  <th>Balance</th>
                </tr>
              </thead>
              <tbody id="amortBody">
                <!-- Filled by JS -->
              </tbody>
            </table>
          </div>
          <button class="fc-download-btn" id="downloadCSV" type="button">
            <i class="fa-solid fa-download"></i> Download schedule (CSV)
          </button>
        </div>

      </div><!-- /fc-results-col -->
    </div><!-- /fc-grid -->
  </div><!-- /panel-repayment -->


  <!-- ══════════════════════════════════════════════════
       MODE: AFFORDABILITY CHECK
       ══════════════════════════════════════════════════ -->
  <div class="fc-panel" id="panel-affordability">
    <div class="fc-grid">
      <div class="fc-inputs-col">
        <div class="fc-card">
          <div class="fc-card__title">
            <i class="fa-solid fa-wallet"></i> Your budget
          </div>

          <div class="fc-field">
            <label class="fc-label" for="grossIncome">
              Gross monthly income
              <span class="fc-label__hint">before tax</span>
            </label>
            <div class="fc-input-prefix-wrap">
              <span class="fc-prefix">R</span>
              <input class="fc-input" type="number" id="grossIncome"
                     value="45000" min="5000" step="500">
            </div>
          </div>

          <div class="fc-field">
            <label class="fc-label" for="existingDebt">
              Existing monthly debt obligations
              <span class="fc-label__hint">bond, loans, credit cards</span>
            </label>
            <div class="fc-input-prefix-wrap">
              <span class="fc-prefix">R</span>
              <input class="fc-input" type="number" id="existingDebt"
                     value="5000" min="0" step="500">
            </div>
          </div>

          <div class="fc-field">
            <label class="fc-label" for="targetMonthly">
              Target monthly car payment
              <span class="fc-label__hint">leave blank to auto-calculate</span>
            </label>
            <div class="fc-input-prefix-wrap">
              <span class="fc-prefix">R</span>
              <input class="fc-input" type="number" id="targetMonthly"
                     placeholder="e.g. 8 500" min="500" step="100">
            </div>
          </div>

          <div class="fc-field">
            <label class="fc-label" for="aff_deposit">Deposit available</label>
            <div class="fc-input-prefix-wrap">
              <span class="fc-prefix">R</span>
              <input class="fc-input" type="number" id="aff_deposit"
                     value="50000" min="0" step="5000">
            </div>
          </div>

          <div class="fc-field">
            <label class="fc-label" for="aff_rate">Interest rate (p.a.)</label>
            <div class="fc-input-prefix-wrap">
              <input class="fc-input fc-input--no-prefix" type="number"
                     id="aff_rate" value="13.25" min="7" max="25" step="0.25">
              <span class="fc-suffix">%</span>
            </div>
          </div>

          <div class="fc-field">
            <label class="fc-label" for="aff_term">Loan term (months)</label>
            <div class="fc-term-chips" id="affTermChips">
              <button class="fc-term-chip" data-months="24" type="button">24</button>
              <button class="fc-term-chip" data-months="36" type="button">36</button>
              <button class="fc-term-chip" data-months="48" type="button">48</button>
              <button class="fc-term-chip fc-term-chip--active" data-months="60" type="button">60</button>
              <button class="fc-term-chip" data-months="72" type="button">72</button>
            </div>
            <input type="hidden" id="aff_term" value="60">
          </div>

          <button class="fc-calc-btn" id="calcAffordability" type="button">
            <i class="fa-solid fa-calculator"></i> Calculate my affordability
          </button>
        </div>
      </div>

      <div class="fc-results-col">
        <div class="fc-result-hero fc-result-hero--green" id="affResultHero">
          <div class="fc-result-hero__label">Maximum vehicle price</div>
          <div class="fc-result-hero__amount" id="affMaxPrice">R 0</div>
          <div class="fc-result-hero__sub" id="affMaxSub">at R 0 /month</div>
        </div>

        <div class="fc-metrics" id="affMetrics">
          <div class="fc-metric">
            <div class="fc-metric__icon fc-metric__icon--blue">
              <i class="fa-solid fa-hand-holding-dollar"></i>
            </div>
            <div class="fc-metric__body">
              <div class="fc-metric__label">NCA 30% rule budget</div>
              <div class="fc-metric__val" id="affNCABudget">R 0</div>
            </div>
          </div>
          <div class="fc-metric">
            <div class="fc-metric__icon fc-metric__icon--green">
              <i class="fa-solid fa-piggy-bank"></i>
            </div>
            <div class="fc-metric__body">
              <div class="fc-metric__label">Recommended budget</div>
              <div class="fc-metric__val" id="affRecomBudget">R 0</div>
            </div>
          </div>
          <div class="fc-metric">
            <div class="fc-metric__icon fc-metric__icon--amber">
              <i class="fa-solid fa-percent"></i>
            </div>
            <div class="fc-metric__body">
              <div class="fc-metric__label">Debt-to-income ratio</div>
              <div class="fc-metric__val" id="affDTI">0%</div>
            </div>
          </div>
          <div class="fc-metric">
            <div class="fc-metric__icon fc-metric__icon--purple">
              <i class="fa-solid fa-car"></i>
            </div>
            <div class="fc-metric__body">
              <div class="fc-metric__label">Suggested car budget</div>
              <div class="fc-metric__val" id="affSuggestedCar">R 0</div>
            </div>
          </div>
        </div>

        <div class="fc-aff-gauge-card fc-card">
          <div class="fc-card__title">
            <i class="fa-solid fa-gauge-high"></i> Affordability health
          </div>
          <div class="fc-gauge-wrap">
            <svg class="fc-gauge-svg" viewBox="0 0 200 110" xmlns="http://www.w3.org/2000/svg">
              <path d="M10 100 A90 90 0 0 1 190 100" fill="none" stroke="#e2e8f0" stroke-width="16" stroke-linecap="round"/>
              <path class="fc-gauge-arc" id="gaugeArc"
                    d="M10 100 A90 90 0 0 1 190 100" fill="none" stroke="#22c55e"
                    stroke-width="16" stroke-linecap="round"
                    stroke-dasharray="283" stroke-dashoffset="283"/>
              <text x="100" y="95" text-anchor="middle" class="fc-gauge-pct" id="gaugePct">0%</text>
              <text x="100" y="108" text-anchor="middle" class="fc-gauge-lbl" id="gaugeLbl">DTI ratio</text>
            </svg>
          </div>
          <div class="fc-gauge-bands">
            <span class="fc-band fc-band--green">
              <i class="fa-solid fa-circle"></i> &lt;25% Healthy
            </span>
            <span class="fc-band fc-band--amber">
              <i class="fa-solid fa-circle"></i> 25–35% Caution
            </span>
            <span class="fc-band fc-band--red">
              <i class="fa-solid fa-circle"></i> &gt;35% High risk
            </span>
          </div>
        </div>

        <a href="/cars-for-sale/" id="affBrowseLink" class="fc-browse-cta">
          <i class="fa-solid fa-car"></i>
          Browse cars within your budget
          <i class="fa-solid fa-arrow-right"></i>
        </a>
      </div>
    </div>
  </div><!-- /panel-affordability -->


  <!-- ══════════════════════════════════════════════════
       MODE: RATE COMPARISON TABLE
       ══════════════════════════════════════════════════ -->
  <div class="fc-panel" id="panel-comparison">
    <div class="fc-card">
      <div class="fc-card__title">
        <i class="fa-solid fa-table"></i> Rate sensitivity — how the rate affects your payment
      </div>
      <p class="fc-card__desc">
        Edit the loan amount and term below, then see how your monthly repayment changes
        across a range of interest rates.
      </p>
      <div class="fc-cmp-inputs">
        <div class="fc-field">
          <label class="fc-label" for="cmp_amount">Loan amount</label>
          <div class="fc-input-prefix-wrap">
            <span class="fc-prefix">R</span>
            <input class="fc-input" type="number" id="cmp_amount" value="360000" step="5000">
          </div>
        </div>
        <div class="fc-field">
          <label class="fc-label">Term</label>
          <div class="fc-term-chips" id="cmpTermChips">
            <button class="fc-term-chip" data-months="24" type="button">24 mo</button>
            <button class="fc-term-chip" data-months="36" type="button">36 mo</button>
            <button class="fc-term-chip" data-months="48" type="button">48 mo</button>
            <button class="fc-term-chip fc-term-chip--active" data-months="60" type="button">60 mo</button>
            <button class="fc-term-chip" data-months="72" type="button">72 mo</button>
          </div>
          <input type="hidden" id="cmp_term" value="60">
        </div>
      </div>

      <div class="fc-cmp-table-wrap">
        <table class="fc-cmp-table" id="cmpTable">
          <thead>
            <tr>
              <th>Rate (p.a.)</th>
              <th>Monthly</th>
              <th>Total interest</th>
              <th>Total repaid</th>
              <th>vs. prime + 2%</th>
            </tr>
          </thead>
          <tbody id="cmpBody">
            <!-- Filled by JS -->
          </tbody>
        </table>
      </div>
      <p class="fc-footnote">
        Comparison excludes initiation fee &amp; monthly service fee for clarity.
        Prime rate assumed at 11.25% p.a.
      </p>
    </div>
  </div><!-- /panel-comparison -->


  <!-- ══════════════════════════════════════════════════
       MODE: RUNNING COSTS
       ══════════════════════════════════════════════════ -->
  <div class="fc-panel" id="panel-running">
    <div class="fc-grid">
      <div class="fc-inputs-col">
        <div class="fc-card">
          <div class="fc-card__title">
            <i class="fa-solid fa-gas-pump"></i> Vehicle &amp; usage details
          </div>

          <div class="fc-field">
            <label class="fc-label" for="run_price">Vehicle price</label>
            <div class="fc-input-prefix-wrap">
              <span class="fc-prefix">R</span>
              <input class="fc-input" type="number" id="run_price" value="450000" step="5000">
            </div>
          </div>

          <div class="fc-field">
            <label class="fc-label" for="run_km">
              Monthly km driven
              <span class="fc-label__hint" id="runKmLabel">1 500 km/month</span>
            </label>
            <input type="range" class="fc-range" id="run_km"
                   min="500" max="5000" step="100" value="1500">
            <div class="fc-range-labels"><span>500 km</span><span>5 000 km</span></div>
          </div>

          <div class="fc-field">
            <label class="fc-label" for="run_fuel_type">Fuel type</label>
            <select class="fc-select" id="run_fuel_type">
              <option value="petrol_95">Petrol 95 (unleaded)</option>
              <option value="petrol_93">Petrol 93 (unleaded)</option>
              <option value="diesel">Diesel</option>
              <option value="electric">Electric (kWh)</option>
            </select>
          </div>

          <div class="fc-field">
            <label class="fc-label" for="run_consumption">
              Fuel consumption
              <span class="fc-label__hint" id="runConsLabel">7.5 L/100km</span>
            </label>
            <input type="range" class="fc-range" id="run_consumption"
                   min="3" max="20" step="0.5" value="7.5">
            <div class="fc-range-labels"><span>3 L/100km</span><span>20 L/100km</span></div>
          </div>

          <div class="fc-field">
            <label class="fc-label" for="run_service_interval">Service interval (km)</label>
            <select class="fc-select" id="run_service_interval">
              <option value="10000">10 000 km</option>
              <option value="15000" selected>15 000 km</option>
              <option value="20000">20 000 km</option>
              <option value="30000">30 000 km</option>
            </select>
          </div>

          <div class="fc-field">
            <label class="fc-label" for="run_service_cost">
              Average service cost
              <span class="fc-label__hint">per service visit</span>
            </label>
            <div class="fc-input-prefix-wrap">
              <span class="fc-prefix">R</span>
              <input class="fc-input" type="number" id="run_service_cost"
                     value="4500" min="500" step="100">
            </div>
          </div>

          <div class="fc-field">
            <label class="fc-label" for="run_insurance">
              Monthly insurance estimate
            </label>
            <div class="fc-input-prefix-wrap">
              <span class="fc-prefix">R</span>
              <input class="fc-input" type="number" id="run_insurance"
                     value="1200" min="0" step="50">
            </div>
          </div>

          <div class="fc-field">
            <label class="fc-label" for="run_tyres">
              Tyre replacement (per set)
            </label>
            <div class="fc-input-prefix-wrap">
              <span class="fc-prefix">R</span>
              <input class="fc-input" type="number" id="run_tyres"
                     value="8000" min="1000" step="500">
            </div>
          </div>

        </div>
      </div>

      <div class="fc-results-col">
        <div class="fc-result-hero fc-result-hero--orange">
          <div class="fc-result-hero__label">Estimated total monthly cost of ownership</div>
          <div class="fc-result-hero__amount" id="runTotalMonthly">R 0</div>
          <div class="fc-result-hero__sub">finance + fuel + insurance + maintenance</div>
        </div>

        <div class="fc-run-breakdown" id="runBreakdown">
          <div class="fc-run-item">
            <div class="fc-run-item__label">
              <span class="fc-run-dot fc-run-dot--blue"></span>Finance repayment
            </div>
            <div class="fc-run-item__bar-wrap">
              <div class="fc-run-item__bar fc-run-item__bar--blue" id="runBarFinance"></div>
            </div>
            <div class="fc-run-item__val" id="runValFinance">R 0</div>
          </div>
          <div class="fc-run-item">
            <div class="fc-run-item__label">
              <span class="fc-run-dot fc-run-dot--amber"></span>Fuel cost
            </div>
            <div class="fc-run-item__bar-wrap">
              <div class="fc-run-item__bar fc-run-item__bar--amber" id="runBarFuel"></div>
            </div>
            <div class="fc-run-item__val" id="runValFuel">R 0</div>
          </div>
          <div class="fc-run-item">
            <div class="fc-run-item__label">
              <span class="fc-run-dot fc-run-dot--green"></span>Insurance
            </div>
            <div class="fc-run-item__bar-wrap">
              <div class="fc-run-item__bar fc-run-item__bar--green" id="runBarIns"></div>
            </div>
            <div class="fc-run-item__val" id="runValIns">R 0</div>
          </div>
          <div class="fc-run-item">
            <div class="fc-run-item__label">
              <span class="fc-run-dot fc-run-dot--purple"></span>Service &amp; maintenance
            </div>
            <div class="fc-run-item__bar-wrap">
              <div class="fc-run-item__bar fc-run-item__bar--purple" id="runBarMaint"></div>
            </div>
            <div class="fc-run-item__val" id="runValMaint">R 0</div>
          </div>
          <div class="fc-run-item">
            <div class="fc-run-item__label">
              <span class="fc-run-dot fc-run-dot--red"></span>Tyres (amortised)
            </div>
            <div class="fc-run-item__bar-wrap">
              <div class="fc-run-item__bar fc-run-item__bar--red" id="runBarTyres"></div>
            </div>
            <div class="fc-run-item__val" id="runValTyres">R 0</div>
          </div>
        </div>

        <div class="fc-card fc-run-annual">
          <div class="fc-card__title">
            <i class="fa-solid fa-calendar-days"></i> Annual totals
          </div>
          <div class="fc-run-annual-grid">
            <div>
              <div class="fc-run-annual__label">Total annual cost</div>
              <div class="fc-run-annual__val" id="runAnnualTotal">R 0</div>
            </div>
            <div>
              <div class="fc-run-annual__label">Annual fuel spend</div>
              <div class="fc-run-annual__val" id="runAnnualFuel">R 0</div>
            </div>
            <div>
              <div class="fc-run-annual__label">Cost per km driven</div>
              <div class="fc-run-annual__val" id="runCostPerKm">R 0.00</div>
            </div>
            <div>
              <div class="fc-run-annual__label">Annual km</div>
              <div class="fc-run-annual__val" id="runAnnualKm">0 km</div>
            </div>
          </div>
        </div>

        <div class="fc-fuel-prices fc-card">
          <div class="fc-card__title">
            <i class="fa-solid fa-gas-pump"></i> Fuel price reference
            <span class="fc-card__title-note">edit to match current pump prices</span>
          </div>
          <div class="fc-fuel-grid">
            <div class="fc-fuel-item">
              <label class="fc-fuel-label" for="fp_95">Petrol 95 (R/L)</label>
              <div class="fc-input-prefix-wrap">
                <span class="fc-prefix">R</span>
                <input class="fc-input fc-input--sm" type="number" id="fp_95" value="22.80" step="0.01">
              </div>
            </div>
            <div class="fc-fuel-item">
              <label class="fc-fuel-label" for="fp_93">Petrol 93 (R/L)</label>
              <div class="fc-input-prefix-wrap">
                <span class="fc-prefix">R</span>
                <input class="fc-input fc-input--sm" type="number" id="fp_93" value="22.54" step="0.01">
              </div>
            </div>
            <div class="fc-fuel-item">
              <label class="fc-fuel-label" for="fp_diesel">Diesel (R/L)</label>
              <div class="fc-input-prefix-wrap">
                <span class="fc-prefix">R</span>
                <input class="fc-input fc-input--sm" type="number" id="fp_diesel" value="21.36" step="0.01">
              </div>
            </div>
            <div class="fc-fuel-item">
              <label class="fc-fuel-label" for="fp_elec">Electricity (R/kWh)</label>
              <div class="fc-input-prefix-wrap">
                <span class="fc-prefix">R</span>
                <input class="fc-input fc-input--sm" type="number" id="fp_elec" value="3.50" step="0.01">
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div><!-- /panel-running -->

  <!-- ── Disclaimer ───────────────────────────────────── -->
  <div class="fc-disclaimer">
    <i class="fa-solid fa-circle-info"></i>
    <p>
      All calculations are estimates only and do not constitute a formal finance offer or advice.
      Actual repayments depend on your credit profile, lender terms, and NCA regulations.
      Interest rates shown are indicative; prime rate assumed at 11.25% p.a. Consult your bank
      or a registered credit provider for a personalised quote.
    </p>
  </div>

</div><!-- /fc-page -->


<!-- ══════════════════════════════════════════════════════════
     STYLES
     ══════════════════════════════════════════════════════════ -->


<!-- ══════════════════════════════════════════════════════════
     JAVASCRIPT
     ══════════════════════════════════════════════════════════ -->

<?php
$pageContent = ob_get_clean();
$layoutVariant = 'wide';
require_once '../../includes/assets.php';
$extraCss = ($extraCss ?? '') . '<link rel="stylesheet" href="' . htmlspecialchars(sdAsset('/assets/css/finance-calculator.css')) . '">' . "\n";
$extraJs  = ['/assets/js/finance-calculator.js'];
require_once '../../views/layout-public.php';