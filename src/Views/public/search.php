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

<section class="b-section b-section--tint" style="padding: var(--space-8) 0;">
  <div class="b-container">
    <div class="b-section__eyebrow">Browse listings</div>
    <h1 style="margin-bottom: var(--space-4);">
      <?= $q !== '' ? 'Results for “' . View::e($q) . '”' : 'Houses, cars, land and more in Bole Bulbula' ?>
    </h1>

    <form action="/search" method="GET" class="b-card" style="padding: var(--space-4); border-radius: var(--radius-xl);">
      <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: var(--space-3); align-items: end;">
        <div>
          <label class="b-label" for="search-q">Keyword</label>
          <input id="search-q" type="search" name="q" value="<?= View::e($q) ?>" class="b-input" placeholder="Apartment, Vitz, 500 m² plot...">
        </div>

        <div>
          <label class="b-label" for="search-offer">Offer</label>
          <select id="search-offer" name="offer_type" class="b-select">
            <option value="">For sale or rent</option>
            <?php foreach (OfferType::all() as $offer): ?>
              <option value="<?= View::e($offer->value) ?>" <?= $offerFilter === $offer->value ? 'selected' : '' ?>><?= View::e($offer->label()) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <div>
          <label class="b-label" for="search-cat">Category</label>
          <select id="search-cat" name="category" class="b-select">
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

        <div>
          <label class="b-label" for="search-area">Area</label>
          <select id="search-area" name="area" class="b-select">
            <option value="">All areas</option>
            <?php foreach ($areas as $a): ?>
              <option value="<?= View::e($a['slug']) ?>" <?= ($areaFilter === $a['slug']) ? 'selected' : '' ?>>
                <?= View::e($a['name_en']) ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>

        <div>
          <label class="b-label" for="search-min">Min price (ETB)</label>
          <input id="search-min" type="number" min="0" step="1000" name="price_min" value="<?= View::e((string) $priceMin) ?>" class="b-input" placeholder="0">
        </div>
        <div>
          <label class="b-label" for="search-max">Max price (ETB)</label>
          <input id="search-max" type="number" min="0" step="1000" name="price_max" value="<?= View::e((string) $priceMax) ?>" class="b-input" placeholder="Any">
        </div>
        <div>
          <label class="b-label" for="search-beds">Bedrooms (min)</label>
          <select id="search-beds" name="bedrooms" class="b-select">
            <option value="">Any</option>
            <?php foreach ([1, 2, 3, 4, 5] as $count): ?>
              <option value="<?= $count ?>" <?= $bedrooms === $count ? 'selected' : '' ?>><?= $count ?>+</option>
            <?php endforeach; ?>
          </select>
        </div>

        <div>
          <label class="b-label" for="search-sort">Sort</label>
          <select id="search-sort" name="sort" class="b-select">
            <option value="organic" <?= ($sortFilter === 'organic') ? 'selected' : '' ?>>Recommended</option>
            <option value="newest" <?= ($sortFilter === 'newest') ? 'selected' : '' ?>>Newest first</option>
            <option value="price_asc" <?= ($sortFilter === 'price_asc') ? 'selected' : '' ?>>Price: low to high</option>
            <option value="price_desc" <?= ($sortFilter === 'price_desc') ? 'selected' : '' ?>>Price: high to low</option>
            <option value="rating" <?= ($sortFilter === 'rating') ? 'selected' : '' ?>>Best reviewed</option>
          </select>
        </div>

        <div style="display: flex; align-items: center; gap: 0.75rem; flex-wrap: wrap;">
          <label style="display: inline-flex; align-items: center; gap: 0.35rem; font-size: var(--text-xs); font-weight: 600; cursor: pointer;">
            <input type="checkbox" name="verified" value="1" <?= $isVerifiedOnly ? 'checked' : '' ?>>
            <span>Verified</span>
          </label>
          <button type="submit" class="b-btn b-btn--primary b-btn--sm" style="margin-left: auto;">Apply</button>
        </div>
      </div>
    </form>

    <div class="b-filter-pills" role="navigation" aria-label="Quick filters" style="margin-top: var(--space-4); margin-bottom: var(--space-2);">
      <a href="/search" class="b-filter-pill <?= ($offerFilter === '' && $catFilter === '') ? 'is-active' : '' ?>">All listings</a>
      <a href="/search?offer_type=SALE" class="b-filter-pill <?= $offerFilter === 'SALE' ? 'is-active' : '' ?>">For sale</a>
      <a href="/search?offer_type=RENT" class="b-filter-pill <?= $offerFilter === 'RENT' ? 'is-active' : '' ?>">For rent</a>
      <a href="/search?category=property" class="b-filter-pill <?= $catFilter === 'property' ? 'is-active' : '' ?>">Property</a>
      <a href="/search?category=vehicles" class="b-filter-pill <?= $catFilter === 'vehicles' ? 'is-active' : '' ?>">Vehicles</a>
      <a href="/search?category=land-plots" class="b-filter-pill <?= $catFilter === 'land-plots' ? 'is-active' : '' ?>">Land</a>
    </div>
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

    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: var(--space-5);">
      <span class="b-tabular" style="font-size: var(--text-sm); color: var(--neutral-600);">
        Showing <strong style="color: var(--neutral-900);"><?= count($branches) ?></strong> organic <?= count($branches) === 1 ? 'listing' : 'listings' ?>
      </span>
      <?php if ($hasFilters): ?>
        <a href="/search" style="font-size: var(--text-xs); font-weight: 600; color: var(--orange-600);">Reset filters</a>
      <?php endif; ?>
    </div>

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
