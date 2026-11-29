<?php
declare(strict_types=1);

use Bulbula\Core\View;
use Bulbula\Domain\Enums\OfferType;

$filters        = $filters ?? [];
$branches       = $branches ?? ($organicResults ?? []);
$sponsoredItems = $sponsoredItems ?? ($sponsoredResults ?? []);
$categories     = $categories ?? [];
$areas          = $areas ?? [];
$q              = (string) ($query ?? ($filters['q'] ?? ''));
$catFilter      = (string) (($selectedCategory['slug'] ?? null) ?? ($filters['category_slug'] ?? ($filters['category'] ?? '')));
$areaFilter     = (string) (($selectedArea['slug'] ?? null) ?? ($filters['area_slug'] ?? ($filters['area'] ?? '')));
$sortFilter     = (string) ($filters['sort'] ?? 'organic');
$offerFilter    = (string) ($filters['offer_type'] ?? '');
$priceMin       = $filters['price_min'] ?? '';
$priceMax       = $filters['price_max'] ?? '';
$bedrooms       = (int) ($filters['bedrooms'] ?? 0);
$isVerifiedOnly = !empty($verifiedOnly) || !empty($filters['verified_only']);
$hasFilters     = $q !== '' || $catFilter !== '' || $areaFilter !== '' || $offerFilter !== '' || $priceMin !== '' || $priceMax !== '' || $bedrooms > 0 || $isVerifiedOnly;
?>

<section class="b-sh">
  <div class="b-container">
    <div class="b-sh__head">
      <span class="b-sh__eyebrow">Browse listings</span>
      <h1 class="b-sh__title">
        <?= $q !== '' ? 'Results for “' . View::e($q) . '”' : 'Houses, cars, land and more in Bole Bulbula' ?>
      </h1>
      <div class="b-sh__meta">
        <span class="b-sh__count">
          <strong class="b-tabular"><?= count($branches) ?></strong>
          <?= count($branches) === 1 ? 'listing' : 'listings' ?> available
        </span>
        <span class="b-sh__meta-sep" aria-hidden="true"></span>
        <span>Bole Bulbula, Addis Ababa</span>
        <?php if ($hasFilters): ?>
          <a href="/search" class="b-sh__clear">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M18 6L6 18M6 6l12 12"/></svg>
            Clear all
          </a>
        <?php endif; ?>
      </div>
    </div>

    <form action="/search" method="GET" class="b-sh__panel" role="search" aria-label="Filter listings">
      <div class="b-sh__grid">
        <div class="b-sh__field b-sh__field--q">
          <label class="b-sh__label" for="search-q">Keyword</label>
          <div class="b-sh__control">
            <svg class="b-sh__control-icon" width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true">
              <circle cx="11" cy="11" r="7"/><path d="M20 20l-3.6-3.6"/>
            </svg>
            <input class="b-sh__input" id="search-q" type="search" name="q" value="<?= View::e($q) ?>" placeholder="Apartment, Vitz, 500 m² plot…" autocomplete="off">
          </div>
        </div>

        <div class="b-sh__field">
          <label class="b-sh__label" for="search-offer">Offer</label>
          <div class="b-sh__control b-sh__control--select">
            <select class="b-sh__select" id="search-offer" name="offer_type">
              <option value="">Any offer</option>
              <?php foreach (OfferType::all() as $offer): ?>
                <option value="<?= View::e($offer->value) ?>" <?= $offerFilter === $offer->value ? 'selected' : '' ?>><?= View::e($offer->label()) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>

        <div class="b-sh__field">
          <label class="b-sh__label" for="search-cat">Category</label>
          <div class="b-sh__control b-sh__control--select">
            <select class="b-sh__select" id="search-cat" name="category">
              <option value="">All categories</option>
              <?php foreach ($categories as $cat): ?>
                <option value="<?= View::e($cat['slug']) ?>" <?= ($catFilter === $cat['slug']) ? 'selected' : '' ?>>
                  <?= View::e($cat['name_en']) ?>
                </option>
                <?php foreach (($cat['subcategories'] ?? []) as $sub): ?>
                  <option value="<?= View::e($sub['slug']) ?>" <?= ($catFilter === $sub['slug']) ? 'selected' : '' ?>>
                    &nbsp;&nbsp;— <?= View::e($sub['name_en']) ?>
                  </option>
                <?php endforeach; ?>
              <?php endforeach; ?>
            </select>
          </div>
        </div>

        <div class="b-sh__field">
          <label class="b-sh__label" for="search-area">Area</label>
          <div class="b-sh__control b-sh__control--select">
            <select class="b-sh__select" id="search-area" name="area">
              <option value="">All areas</option>
              <?php foreach ($areas as $a): ?>
                <option value="<?= View::e($a['slug']) ?>" <?= ($areaFilter === $a['slug']) ? 'selected' : '' ?>>
                  <?= View::e($a['name_en']) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>

        <div class="b-sh__field b-sh__field--price">
          <span class="b-sh__label" id="search-price-label">Price (ETB)</span>
          <div class="b-sh__range" role="group" aria-labelledby="search-price-label">
            <div class="b-sh__control">
              <input class="b-sh__input" id="search-min" type="number" min="0" step="1000" name="price_min" value="<?= View::e((string) $priceMin) ?>" placeholder="Min" inputmode="numeric" aria-label="Minimum price (ETB)">
            </div>
            <span class="b-sh__range-dash" aria-hidden="true"></span>
            <div class="b-sh__control">
              <input class="b-sh__input" id="search-max" type="number" min="0" step="1000" name="price_max" value="<?= View::e((string) $priceMax) ?>" placeholder="Max" inputmode="numeric" aria-label="Maximum price (ETB)">
            </div>
          </div>
        </div>

        <div class="b-sh__field">
          <label class="b-sh__label" for="search-beds">Bedrooms</label>
          <div class="b-sh__control b-sh__control--select">
            <select class="b-sh__select" id="search-beds" name="bedrooms">
              <option value="">Any</option>
              <?php foreach ([1, 2, 3, 4, 5] as $count): ?>
                <option value="<?= $count ?>" <?= $bedrooms === $count ? 'selected' : '' ?>><?= $count ?>+</option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
      </div>

      <div class="b-sh__foot">
        <label class="b-sh__toggle">
          <input type="checkbox" name="verified" value="1" <?= $isVerifiedOnly ? 'checked' : '' ?>>
          <span class="b-sh__toggle-track" aria-hidden="true"><span class="b-sh__toggle-knob"></span></span>
          <span class="b-sh__toggle-text">Verified only</span>
        </label>

        <div class="b-sh__sort">
          <label class="b-sh__label b-sh__label--inline" for="search-sort">Sort by</label>
          <div class="b-sh__control b-sh__control--select b-sh__control--compact">
            <select class="b-sh__select" id="search-sort" name="sort">
              <option value="organic" <?= ($sortFilter === 'organic') ? 'selected' : '' ?>>Recommended</option>
              <option value="newest" <?= ($sortFilter === 'newest') ? 'selected' : '' ?>>Newest first</option>
              <option value="price_asc" <?= ($sortFilter === 'price_asc') ? 'selected' : '' ?>>Price: low to high</option>
              <option value="price_desc" <?= ($sortFilter === 'price_desc') ? 'selected' : '' ?>>Price: high to low</option>
              <option value="rating" <?= ($sortFilter === 'rating') ? 'selected' : '' ?>>Best reviewed</option>
            </select>
          </div>
        </div>

        <div class="b-sh__actions">
          <?php if ($hasFilters): ?>
            <a class="b-sh__reset" href="/search">Reset</a>
          <?php endif; ?>
          <button class="b-sh__submit" type="submit">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><path d="M4 6h16M7 12h10M10 18h4"/></svg>
            <span>Apply filters</span>
          </button>
        </div>
      </div>
    </form>

    <nav class="b-sh__tabs" aria-label="Quick filters">
      <a href="/search" class="b-sh__tab <?= ($offerFilter === '' && $catFilter === '') ? 'is-active' : '' ?>">All listings</a>
      <a href="/search?offer_type=SALE" class="b-sh__tab <?= $offerFilter === 'SALE' ? 'is-active' : '' ?>">For sale</a>
      <a href="/search?offer_type=RENT" class="b-sh__tab <?= $offerFilter === 'RENT' ? 'is-active' : '' ?>">For rent</a>
      <a href="/search?category=property" class="b-sh__tab <?= $catFilter === 'property' ? 'is-active' : '' ?>">Property</a>
      <a href="/search?category=vehicles" class="b-sh__tab <?= $catFilter === 'vehicles' ? 'is-active' : '' ?>">Vehicles</a>
      <a href="/search?category=land-plots" class="b-sh__tab <?= $catFilter === 'land-plots' ? 'is-active' : '' ?>">Land</a>
    </nav>
  </div>
</section>

<section class="b-section">
  <div class="b-container">
    <?php if (!empty($sponsoredItems)): ?>
      <?= View::component('sponsored-slot', [
          'sponsoredItems' => $sponsoredItems,
          'slotTitle'      => 'Sponsored listing',
      ]) ?>
    <?php endif; ?>

    <?php if (empty($branches)): ?>
      <div class="b-card" style="text-align: center; padding: var(--space-12);">
        <h3>No listings match these filters</h3>
        <p style="max-width: 44ch; margin: var(--space-2) auto var(--space-5);">
          Try widening the price range, removing a category, or browsing everything available in Bole Bulbula.
        </p>
        <div style="display: flex; justify-content: center; gap: 0.75rem;">
          <a href="/search" class="b-btn b-btn--primary">View all listings</a>
          <a href="/categories" class="b-btn b-btn--outline">Browse categories</a>
        </div>
      </div>
    <?php else: ?>
      <div class="b-grid b-grid--branches">
        <?php foreach ($branches as $branch): ?>
          <?= View::component('branch-card', ['branch' => $branch]) ?>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</section>
