<?php
/**
 * SalesDesk — Public header (Dec 2026)
 * views/partials/public-header.php
 *
 * The one header of the public site: skip link, the audience strip (Buyers · Brokers · Dealerships, Sfiso
 * 21 Dec 2026, docs/decisions/audience-homepages.md), nav bar (Buy a car · Finance & tools, search, saved cars,
 * Sign in, account menu), the phone search sheet and the phone menu (which carries the audience strip on phones).
 * Menu items have no icons (Sfiso, 21 Dec 2026).
 * Used by views/layout-public.php and views/layout-auth.php. Needs views/partials/public-nav-state.php first.
 * Styles: assets/css/public-shell.css · Behaviour: assets/js/public-nav.js.
 */
require_once __DIR__ . '/../../includes/vehicle_taxonomy.php';   // body type labels in the phone menu
?>
<a class="pub-skip-link" href="#main-content">Skip to content</a>

<!-- ══════════════════════════════════════════════════════
     PUBLIC NAV   (styles: public-shell.css §2–7 · behaviour: public-nav.js)
     ══════════════════════════════════════════════════════ -->
<header class="pub-nav" id="pubNav">
  <nav class="pub-aud" aria-label="Who SalesDesk is for">
    <div class="pub-aud__inner sd-container">
      <?php foreach ($navAudiences as [$audKey, $audHref, $audLabel]): ?>
      <a href="<?= $audHref ?>" class="pub-aud__link"<?= $audKey === $navAudience ? ' aria-current="page"' : '' ?>><?= htmlspecialchars($audLabel) ?></a>
      <?php endforeach; ?>
    </div>
  </nav>
  <div class="pub-nav__inner sd-container">

    <!-- Brand -->
    <a href="/" class="pub-nav__brand" aria-label="SalesDesk home">
      <img class="pub-nav__logo" src="/assets/img/brand/salesdesk-logo.svg?v=<?= SD_BRAND_V ?>"
           alt="SalesDesk" width="145" height="36" fetchpriority="high">
    </a>

    <!-- Primary links (hidden ≤ 1100px — drawer takes over) -->
    <nav class="pub-nav__links" aria-label="Main navigation">
      <!-- ── BUY ─────────────────────────────────────────── -->
      <div class="pub-nav__browse">
        <button class="pub-nav__trigger" id="navBuyBtn" type="button"
                aria-haspopup="true" aria-expanded="false" aria-controls="navBuyPanel">
          Buy a car
          <span class="pub-chevron" aria-hidden="true"><i class="fa-solid fa-chevron-down"></i></span>
        </button>

        <div class="pub-mega-panel pub-mega-panel--single" id="navBuyPanel">
          <div class="pub-mega-col">
            <a href="/cars-for-sale/?condition=new" class="pub-mega-item">
              <span class="pub-mega-item-text">New cars
                <span class="pub-mega-item-sub">Factory-fresh, full warranty</span>
              </span>
            </a>
            <a href="/cars-for-sale/?condition=used" class="pub-mega-item">
              <span class="pub-mega-item-text">Used cars
                <span class="pub-mega-item-sub">From verified dealerships</span>
              </span>
            </a>
            <a href="/cars-for-sale/?condition=demo" class="pub-mega-item">
              <span class="pub-mega-item-text">Demo cars
                <span class="pub-mega-item-sub">Low mileage, big savings</span>
              </span>
            </a>
            <a href="/cars-for-sale/?fuel_type[]=Electric" class="pub-mega-item">
              <span class="pub-mega-item-text">Electric vehicles
                <span class="pub-mega-item-sub">EVs &amp; plug-in hybrids</span>
              </span>
            </a>
            <a href="/dealerships/" class="pub-mega-item">
              <span class="pub-mega-item-text">Find a dealership
                <span class="pub-mega-item-sub">Search by town, group or brand</span>
              </span>
            </a>
            <a href="/desks/" class="pub-mega-item">
              <span class="pub-mega-item-text">Find a SalesDesk
                <span class="pub-mega-item-sub">Buy through a broker near you</span>
              </span>
            </a>
            <a href="/cars-for-sale/" class="pub-mega-all">
              Browse all cars <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
            </a>
          </div>
        </div>
      </div>

      <!-- ── SELL (private sellers phase 4, 31 Dec 2026) ─── -->
      <div class="pub-nav__browse">
        <button class="pub-nav__trigger" id="navSellBtn" type="button"
                aria-haspopup="true" aria-expanded="false" aria-controls="navSellPanel">
          Sell a car
          <span class="pub-chevron" aria-hidden="true"><i class="fa-solid fa-chevron-down"></i></span>
        </button>

        <div class="pub-mega-panel pub-mega-panel--single" id="navSellPanel">
          <div class="pub-mega-col">
            <a href="/sell-my-car" class="pub-mega-item">
              <span class="pub-mega-item-text">Sell your car
                <span class="pub-mega-item-sub">Free, to buyers and dealerships</span>
              </span>
            </a>
            <a href="/sell-my-car#estimate" class="pub-mega-item">
              <span class="pub-mega-item-text">What’s my car worth?
                <span class="pub-mega-item-sub">What similar cars are asking</span>
              </span>
            </a>
            <a href="/sell-my-car#dealerships" class="pub-mega-item">
              <span class="pub-mega-item-text">Sell to a dealership
                <span class="pub-mega-item-sub">Offers from dealerships near you</span>
              </span>
            </a>
            <a href="/brokers" class="pub-mega-item">
              <span class="pub-mega-item-text">For brokers
                <span class="pub-mega-item-sub">Run a desk and sell dealership cars</span>
              </span>
            </a>
            <a href="/dealers" class="pub-mega-item">
              <span class="pub-mega-item-text">For dealerships
                <span class="pub-mega-item-sub">List your stock on SalesDesk</span>
              </span>
            </a>
          </div>
        </div>
      </div>

      <!-- ── TOOLS ───────────────────────────────────────── -->
      <div class="pub-nav__browse">
        <button class="pub-nav__trigger" id="navToolsBtn" type="button"
                aria-haspopup="true" aria-expanded="false" aria-controls="navToolsPanel">
          Finance &amp; tools
          <span class="pub-chevron" aria-hidden="true"><i class="fa-solid fa-chevron-down"></i></span>
        </button>

        <div class="pub-mega-panel pub-mega-panel--single" id="navToolsPanel">
          <div class="pub-mega-col">
            <a href="/tools/finance-calculator/" class="pub-mega-item">
              <span class="pub-mega-item-text">Finance calculator
                <span class="pub-mega-item-sub">Estimate monthly repayments</span>
              </span>
            </a>
            <a href="/tools/compare/" class="pub-mega-item">
              <span class="pub-mega-item-text">Compare cars
                <span class="pub-mega-item-sub">Up to 3 cars side by side</span>
              </span>
            </a>
          </div>
        </div>
      </div>
    </nav><!-- /pub-nav__links -->

    <!-- Right: search, saved, account, hamburger -->
    <div class="pub-nav__actions">

      <?php if (!$hideNavSearch): ?>
      <form class="pub-nav__search" action="/cars-for-sale/" method="get" role="search">
        <i class="fa-solid fa-magnifying-glass pub-nav__search-icon" aria-hidden="true"></i>
        <input class="pub-nav__search-input" type="search" name="q" id="navSearch"
               placeholder="Search, e.g. bakkie under 300k" autocomplete="off"
               aria-label="Search cars" data-typeahead-box="navSearchBox">
        <div id="navSearchBox" class="typeahead-box" role="listbox" aria-label="Search suggestions"></div>
      </form>
      <?php endif; ?>

      <button class="pub-nav__icon-btn pub-nav__search-btn" type="button"
              data-search-open aria-controls="pubSearchSheet" aria-label="Search cars">
        <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
      </button>

      <a href="/account/wishlist/" class="pub-nav__icon-btn<?= $navWishlistCount ? ' has-saved' : '' ?>" aria-label="Saved cars (<?= $navWishlistCount ?>)" data-wishlist-link>
        <i class="fa-<?= $navWishlistCount ? 'solid' : 'regular' ?> fa-heart" aria-hidden="true"></i>
        <span class="pub-nav__count" data-wishlist-count <?= $navWishlistCount ? '' : 'hidden' ?>><?= $navWishlistCount ?></span>
      </a>

      <div class="pub-nav__acct-wrap">
        <?php if (!$navLoggedIn): ?>
        <a href="/auth/login" class="pub-nav__signin">Sign in</a>
        <?php endif; ?>

        <button class="pub-nav__acct-btn" id="navAcctBtn" type="button"
                aria-haspopup="true" aria-expanded="false" aria-controls="navAcctPanel"
                aria-label="<?= $navLoggedIn ? 'Account menu' : 'More options' ?>">
          <?php if ($navLoggedIn): ?>
          <span class="pub-nav__avatar" aria-hidden="true"><?= htmlspecialchars($navInitials) ?></span>
          <?php else: ?>
          <span class="pub-nav__avatar pub-nav__avatar--guest" aria-hidden="true"><i class="fa-regular fa-user"></i></span>
          <?php endif; ?>
          <span class="pub-chevron" aria-hidden="true"><i class="fa-solid fa-chevron-down"></i></span>
        </button>

        <div class="pub-mega-panel pub-acct-panel" id="navAcctPanel">
          <?php if ($navLoggedIn): ?>
          <div class="pub-acct-head">
            <span class="pub-nav__avatar" aria-hidden="true"><?= htmlspecialchars($navInitials) ?></span>
            <span>
              <span class="pub-acct-head__title">Hi<?= $navFirstName ? ', ' . htmlspecialchars($navFirstName) : '' ?></span><br>
              <span class="pub-acct-head__sub">Signed in</span>
            </span>
          </div>
          <a href="<?= htmlspecialchars($navDashLink) ?>" class="pub-acct-item">
            <i class="<?= $navBuyer ? 'fa-regular fa-user' : 'fa-solid fa-gauge' ?>"></i> <?= htmlspecialchars($navDashLabel) ?>
          </a>
          <div class="pub-acct-divider"></div>
          <?php endif; ?>

          <div class="pub-acct-section-label">My activity</div>
          <a href="/account/recently-viewed/" class="pub-acct-item"><i class="fa-solid fa-clock-rotate-left"></i> Recently viewed</a>
          <a href="/account/wishlist/" class="pub-acct-item"><i class="fa-regular fa-heart"></i> Saved cars</a>

          <div class="pub-acct-divider"></div>
          <?php if ($navLoggedIn): ?>
          <a href="<?= htmlspecialchars($navLogoutUrl) ?>" class="pub-acct-item danger"><i class="fa-solid fa-arrow-right-from-bracket"></i> Sign out</a>
          <?php else: ?>
          <div class="pub-acct-buttons">
            <a href="/auth/login" class="pub-btn pub-btn-ghost pub-btn-sm">Sign in</a>
            <a href="<?= htmlspecialchars($navSignupUrl) ?>" class="pub-btn pub-btn-primary pub-btn-sm">Sign up</a>
          </div>
          <?php endif; ?>
        </div>
      </div>

      <button class="pub-nav__hamburger" id="pubNavHamburger" type="button"
              aria-label="Open navigation menu" aria-expanded="false" aria-controls="pubMobileNav">
        <span></span><span></span><span></span>
      </button>
    </div><!-- /pub-nav__actions -->

  </div><!-- /pub-nav__inner -->
</header>

<!-- ══════════════════════════════════════════════════════
     MOBILE SEARCH SHEET   (public-shell.css §8 · public-nav.js)
     ══════════════════════════════════════════════════════ -->
<div class="pub-search-sheet" id="pubSearchSheet" role="dialog" aria-modal="true" aria-label="Search cars">
  <div class="pub-search-sheet__head">
    <form class="pub-search-sheet__form" action="/cars-for-sale/" method="get" role="search">
      <i class="fa-solid fa-magnifying-glass pub-search-sheet__icon" aria-hidden="true"></i>
      <input class="pub-search-sheet__input" type="search" name="q" id="sheetSearch"
             placeholder="e.g. diesel bakkie under 300k" autocomplete="off" enterkeyhint="search"
             aria-label="Search cars" data-typeahead-box="sheetSearchBox">
      <div id="sheetSearchBox" class="typeahead-box" role="listbox" aria-label="Search suggestions"></div>
    </form>
    <button class="pub-nav__icon-btn" type="button" data-search-close aria-label="Close search">
      <i class="fa-solid fa-xmark" aria-hidden="true"></i>
    </button>
  </div>
  <div class="pub-search-sheet__body">
    <p class="pub-search-sheet__label">Popular searches</p>
    <div class="pub-search-sheet__chips">
      <a class="pub-chip" href="/cars-for-sale/?make=Toyota&amp;model=Hilux">Toyota Hilux</a>
      <a class="pub-chip" href="/cars-for-sale/?make=Volkswagen&amp;model=Polo">VW Polo</a>
      <a class="pub-chip" href="/cars-for-sale/?make=Ford&amp;model=Ranger">Ford Ranger</a>
      <a class="pub-chip" href="/cars-for-sale/?make=Toyota&amp;model=Fortuner">Fortuner</a>
      <a class="pub-chip" href="/cars-for-sale/?make=BMW">BMW</a>
    </div>
    <p class="pub-search-sheet__label">Shop by</p>
    <div class="pub-search-sheet__chips">
      <a class="pub-chip" href="/cars-for-sale/?body_type[]=Bakkie"><i class="fa-solid fa-truck-pickup"></i> Bakkies</a>
      <a class="pub-chip" href="/cars-for-sale/?body_type[]=SUV"><i class="fa-solid fa-truck-monster"></i> SUVs</a>
      <a class="pub-chip" href="/cars-for-sale/?body_type[]=Hatchback"><i class="fa-solid fa-car-side"></i> Hatchbacks</a>
      <a class="pub-chip" href="/cars-for-sale/?price_max=200000"><i class="fa-solid fa-tag"></i> Under R200k</a>
      <a class="pub-chip" href="/cars-for-sale/?fuel_type[]=Electric"><i class="fa-solid fa-bolt"></i> Electric</a>
    </div>
  </div>
</div>

<!-- ══════════════════════════════════════════════════════
     MOBILE NAV DRAWER   (public-shell.css §9 · public-nav.js)
     ══════════════════════════════════════════════════════ -->
<div class="pub-mobile-nav" id="pubMobileNav" role="dialog" aria-modal="true" aria-label="Navigation menu">
  <div class="pub-mobile-nav__panel">

    <div class="pub-mobile-nav__head">
      <a href="/" class="pub-nav__brand" aria-label="SalesDesk home">
        <img class="pub-nav__logo" src="/assets/img/brand/salesdesk-logo.svg?v=<?= SD_BRAND_V ?>"
             alt="SalesDesk" width="129" height="32" loading="lazy">
      </a>
      <button class="pub-nav__icon-btn" type="button" data-nav-close aria-label="Close menu">
        <i class="fa-solid fa-xmark" aria-hidden="true"></i>
      </button>
    </div>

    <div class="pub-mobile-nav__body">
      <nav class="pub-mobile-aud" aria-label="Who SalesDesk is for">
        <?php foreach ($navAudiences as [$audKey, $audHref, $audLabel]): ?>
        <a href="<?= $audHref ?>" class="pub-mobile-aud__link"<?= $audKey === $navAudience ? ' aria-current="page"' : '' ?>><?= htmlspecialchars($audLabel) ?></a>
        <?php endforeach; ?>
      </nav>

      <a href="/cars-for-sale/" class="pub-mobile-nav__primary">
        Browse all cars <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
      </a>

      <details class="pub-mobile-nav__group" open>
        <summary>Buy a car</summary>
        <div class="pub-mobile-nav__links">
          <a href="/cars-for-sale/?condition=new"        class="pub-mobile-nav__item">New cars</a>
          <a href="/cars-for-sale/?condition=used"       class="pub-mobile-nav__item">Used cars</a>
          <a href="/cars-for-sale/?condition=demo"       class="pub-mobile-nav__item">Demo cars</a>
          <a href="/cars-for-sale/?body_type[]=Bakkie"   class="pub-mobile-nav__item"><?= htmlspecialchars(SD_TAX_BODY_TYPES['Bakkie'][1]) ?></a>
          <a href="/cars-for-sale/?body_type[]=SUV"      class="pub-mobile-nav__item"><?= htmlspecialchars(SD_TAX_BODY_TYPES['SUV'][1]) ?></a>
          <a href="/cars-for-sale/?fuel_type[]=Electric" class="pub-mobile-nav__item">Electric vehicles</a>
          <a href="/dealerships/"                        class="pub-mobile-nav__item">Find a dealership</a>
          <a href="/desks/"                              class="pub-mobile-nav__item">Find a SalesDesk</a>
        </div>
      </details>

      <details class="pub-mobile-nav__group">
        <summary>Sell a car</summary>
        <div class="pub-mobile-nav__links">
          <a href="/sell-my-car"             class="pub-mobile-nav__item">Sell your car</a>
          <a href="/sell-my-car#estimate"    class="pub-mobile-nav__item">What’s my car worth?</a>
          <a href="/sell-my-car#dealerships" class="pub-mobile-nav__item">Sell to a dealership</a>
          <a href="/brokers"                 class="pub-mobile-nav__item">For brokers</a>
          <a href="/dealers"                 class="pub-mobile-nav__item">For dealerships</a>
        </div>
      </details>

      <details class="pub-mobile-nav__group">
        <summary>Finance &amp; tools</summary>
        <div class="pub-mobile-nav__links">
          <a href="/tools/finance-calculator/" class="pub-mobile-nav__item">Finance calculator</a>
          <a href="/tools/compare/"            class="pub-mobile-nav__item">Compare cars</a>
        </div>
      </details>

      <details class="pub-mobile-nav__group">
        <summary>My activity</summary>
        <div class="pub-mobile-nav__links">
          <?php if ($navLoggedIn): ?>
          <a href="<?= htmlspecialchars($navDashLink) ?>" class="pub-mobile-nav__item"><?= htmlspecialchars($navDashLabel) ?></a>
          <?php endif; ?>
          <a href="/account/wishlist/"        class="pub-mobile-nav__item">Saved cars <span data-wishlist-inline><?= $navWishlistCount ? '(' . $navWishlistCount . ')' : '' ?></span></a>
          <a href="/account/recently-viewed/" class="pub-mobile-nav__item">Recently viewed</a>
          <?php if ($navLoggedIn): ?>
          <a href="<?= htmlspecialchars($navLogoutUrl) ?>" class="pub-mobile-nav__item pub-mobile-nav__item--danger">Sign out</a>
          <?php endif; ?>
        </div>
      </details>

    </div>

    <div class="pub-mobile-nav__foot<?= $navLoggedIn ? ' pub-mobile-nav__foot--single' : '' ?>">
      <?php if ($navLoggedIn): ?>
      <a href="<?= htmlspecialchars($navDashLink) ?>" class="pub-btn pub-btn-ghost pub-btn-full"><i class="<?= $navBuyer ? 'fa-regular fa-user' : 'fa-solid fa-gauge' ?>"></i> <?= htmlspecialchars($navDashLabel) ?></a>
      <?php else: ?>
      <a href="/auth/login" class="pub-btn pub-btn-ghost pub-btn-full">Sign in</a>
      <a href="<?= htmlspecialchars($navSignupUrl) ?>" class="pub-btn pub-btn-primary pub-btn-full">Sign up</a>
      <?php endif; ?>
    </div>

  </div>
</div><!-- /pubMobileNav -->
