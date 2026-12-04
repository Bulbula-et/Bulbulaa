<?php
declare(strict_types=1);

use Bulbula\Core\Csrf;
use Bulbula\Core\View;
use Bulbula\Domain\Enums\AvailabilityStatus;
use Bulbula\Domain\Enums\OfferType;
use Bulbula\Domain\Enums\PricePeriod;
use Bulbula\Domain\ValueObjects\ListingPrice;

$branches    = $branches ?? [];
$categories  = $categories ?? [];
$areas       = $areas ?? [];
$brokers     = $brokers ?? [];
$filters     = $filters ?? [];
$activeTotal = $active_total ?? 0;
$archiveTotal = $archive_total ?? 0;

$lifecycleTransitions = [
    'PUBLISHED'          => ['TEMPORARILY_CLOSED' => 'Temporarily close', 'PERMANENTLY_CLOSED' => 'Permanently close', 'UNPUBLISHED' => 'Unpublish'],
    'TEMPORARILY_CLOSED' => ['PENDING_QC' => 'Reopen through QC', 'PERMANENTLY_CLOSED' => 'Permanently close', 'UNPUBLISHED' => 'Unpublish'],
    'PERMANENTLY_CLOSED' => ['PENDING_QC' => 'Reopen through QC'],
    'UNPUBLISHED'        => ['PENDING_QC' => 'Return to QC'],
    'DRAFT'              => ['PENDING_QC' => 'Submit to QC', 'UNPUBLISHED' => 'Unpublish'],
    'PENDING_QC'         => ['DRAFT' => 'Return to draft', 'UNPUBLISHED' => 'Unpublish'],
];
$returnTo = '/staff/listings?' . http_build_query(array_filter($filters, static fn($v): bool => $v !== '' && $v !== null));

/* A rejected "Record a listing" submission is handed back intact. */
$oldListing   = isset($oldListing) && is_array($oldListing) ? $oldListing : [];
$listingError = isset($listingError) ? (string) $listingError : '';
$ov = static fn(string $key, string $default = ''): string => View::e((string) ($oldListing[$key] ?? $default));
$sel = static fn(string $key, string $value): string => (string) ($oldListing[$key] ?? '') === $value ? ' selected' : '';
$on = static fn(string $key): string => !empty($oldListing[$key]) ? ' checked' : '';
$formOpen = $oldListing !== [] || $listingError !== '';
$hasFilters = array_filter(
    $filters,
    static fn($v, $k): bool => $v !== '' && $v !== null && !($k === 'availability' && $v === 'ACTIVE'),
    ARRAY_FILTER_USE_BOTH
) !== [];
?>

<!-- Summary strip ------------------------------------------------------------ -->
<section class="b-lst-stats" aria-label="Inventory summary">
  <div class="b-lst-stat">
    <span class="b-lst-stat__num b-tabular"><?= (int) $activeTotal ?></span>
    <span class="b-lst-stat__label">Active listings</span>
  </div>
  <div class="b-lst-stat b-lst-stat--muted">
    <span class="b-lst-stat__num b-tabular"><?= (int) $archiveTotal ?></span>
    <span class="b-lst-stat__label">Archived · sold / rented / withdrawn</span>
  </div>
  <p class="b-lst-stats__note">Every concluded deal keeps its full record.</p>
</section>

<!-- Record a listing --------------------------------------------------------- -->
<details class="b-lst-onboard" id="record-listing"<?= $formOpen ? ' open' : '' ?>>
  <summary class="b-lst-onboard__bar">
    <span class="b-lst-onboard__mark" aria-hidden="true">
      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"><path d="M12 5v14M5 12h14"/></svg>
    </span>
    <span class="b-lst-onboard__text">
      <strong>Record a listing</strong>
      <span><?= $listingError !== '' ? 'Your draft is still here — fix the highlighted field and save again.' : "Only the listing facts are required. Broker, address and authority details are optional internal notes; publish immediately or queue for review — the four checks are recorded under your name." ?></span>
    </span>
    <span class="b-lst-onboard__pill">Your own check, under your name</span>
  </summary>

  <form action="/staff/listings/create" method="POST" enctype="multipart/form-data" class="b-lst-form" data-listing-form data-busy-label="Recording listing…" data-dirty-warning="Discard this listing? Your details have not been saved.">
    <?= Csrf::field() ?>

    <?php if ($listingError !== ''): ?>
      <div class="b-lst-form__error" role="alert">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16.2v.1"/></svg>
        <span><?= View::e($listingError) ?></span>
      </div>
    <?php endif; ?>

    <fieldset class="b-lst-group">
      <legend>Listing</legend>
      <div class="b-lst-grid">
        <div class="b-lst-field b-lst-field--wide">
          <label class="b-label" for="lst-title">Listing title (EN)</label>
          <input id="lst-title" type="text" name="branch_name_en" class="b-input" maxlength="180" required placeholder="e.g. 2-bedroom apartment, Bole Bulbula" value="<?= $ov('branch_name_en') ?>">
        </div>
        <div class="b-lst-field b-lst-field--wide">
          <label class="b-label" for="lst-cat">Category (defines the item family)</label>
          <select id="lst-cat" name="primary_category_id" class="b-select" required>
            <?php foreach ($categories as $cat): ?>
              <option value="<?= (int) $cat['id'] ?>"<?= $sel('primary_category_id', (string) (int) $cat['id']) ?>><?= View::e($cat['name_en']) ?> (<?= View::e((string) ($cat['listing_profile'] ?? 'GENERIC')) ?>)</option>
              <?php foreach ($cat['subcategories'] ?? [] as $sub): ?>
                <option value="<?= (int) $sub['id'] ?>"<?= $sel('primary_category_id', (string) (int) $sub['id']) ?>>&nbsp;&nbsp;— <?= View::e($sub['name_en']) ?></option>
              <?php endforeach; ?>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-area">Area</label>
          <select id="lst-area" name="area_id" class="b-select" required>
            <?php foreach ($areas as $a): ?>
              <option value="<?= (int) $a['id'] ?>"<?= $sel('area_id', (string) (int) $a['id']) ?>><?= View::e($a['name_en']) ?> (<?= View::e((string) ($a['sub_city_en'] ?? '')) ?>)</option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="b-lst-field b-lst-field--wide">
          <label class="b-label" for="lst-sum">Short summary</label>
          <input id="lst-sum" type="text" name="brand_summary_en" class="b-input" maxlength="500" placeholder="One line shown on cards" value="<?= $ov('brand_summary_en') ?>">
        </div>
      </div>
    </fieldset>

    <fieldset class="b-lst-group">
      <legend>Price &amp; availability</legend>
      <div class="b-lst-grid">
        <div class="b-lst-field">
          <label class="b-label" for="lst-offer">Offer type</label>
          <select id="lst-offer" name="offer_type" class="b-select" required>
            <?php foreach (OfferType::all() as $offer): ?>
              <option value="<?= View::e($offer->value) ?>"<?= $sel('offer_type', $offer->value) ?>><?= View::e($offer->label()) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-price">Asking price</label>
          <input id="lst-price" type="number" step="0.01" min="0.01" name="price_amount" class="b-input" required placeholder="e.g. 45000" value="<?= $ov('price_amount') ?>">
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-currency">Currency</label>
          <input id="lst-currency" type="text" name="price_currency" class="b-input" value="<?= $ov('price_currency', 'ETB') ?>" maxlength="3" required>
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-period">Price period</label>
          <select id="lst-period" name="price_period" class="b-select" required>
            <?php foreach (PricePeriod::cases() as $period): ?>
              <option value="<?= View::e($period->value) ?>"<?= $sel('price_period', $period->value) ?>><?= View::e($period->label()) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-available">Available from</label>
          <input id="lst-available" type="date" name="available_from" class="b-input" value="<?= $ov('available_from') ?>">
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-expires">Advertising expiry (optional)</label>
          <input id="lst-expires" type="date" name="expires_at" class="b-input" value="<?= $ov('expires_at') ?>">
        </div>
        <label class="b-lst-check" for="lst-negotiable">
          <input id="lst-negotiable" type="checkbox" name="price_negotiable" value="1"<?= $on('price_negotiable') ?>>
          <span>Price can be negotiated</span>
        </label>
      </div>
    </fieldset>

    <details class="b-lst-group b-lst-group--fold"<?= $formOpen ? ' open' : '' ?>>
      <summary>Item specifics <span>property and vehicle facts — only the ones that apply</span></summary>
      <div class="b-lst-grid">
        <div class="b-lst-field">
          <label class="b-label" for="lst-beds">Bedrooms</label>
          <input id="lst-beds" type="number" min="0" max="50" name="bedrooms" class="b-input" value="<?= $ov('bedrooms') ?>">
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-baths">Bathrooms</label>
          <input id="lst-baths" type="number" min="0" max="50" name="bathrooms" class="b-input" value="<?= $ov('bathrooms') ?>">
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-size">Size in m²</label>
          <input id="lst-size" type="number" step="0.01" min="0" name="size_sqm" class="b-input" value="<?= $ov('size_sqm') ?>">
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-furnishing">Furnishing</label>
          <select id="lst-furnishing" name="furnishing" class="b-select">
            <option value="">—</option>
            <option value="UNFURNISHED"<?= $sel('furnishing', 'UNFURNISHED') ?>>Unfurnished</option>
            <option value="SEMI"<?= $sel('furnishing', 'SEMI') ?>>Semi-furnished</option>
            <option value="FURNISHED"<?= $sel('furnishing', 'FURNISHED') ?>>Furnished</option>
          </select>
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-cond">Condition</label>
          <select id="lst-cond" name="item_condition" class="b-select">
            <option value="">—</option>
            <option value="NEW"<?= $sel('item_condition', 'NEW') ?>>New</option>
            <option value="USED"<?= $sel('item_condition', 'USED') ?>>Used</option>
            <option value="REFURBISHED"<?= $sel('item_condition', 'REFURBISHED') ?>>Refurbished</option>
          </select>
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-year">Vehicle model year</label>
          <input id="lst-year" type="number" min="1950" max="2030" name="vehicle_year" class="b-input" value="<?= $ov('vehicle_year') ?>">
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-mileage">Mileage (km)</label>
          <input id="lst-mileage" type="number" min="0" name="mileage_km" class="b-input" value="<?= $ov('mileage_km') ?>">
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-trans">Transmission</label>
          <select id="lst-trans" name="transmission" class="b-select">
            <option value="">—</option>
            <option value="MANUAL"<?= $sel('transmission', 'MANUAL') ?>>Manual</option>
            <option value="AUTOMATIC"<?= $sel('transmission', 'AUTOMATIC') ?>>Automatic</option>
          </select>
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-fuel">Fuel</label>
          <select id="lst-fuel" name="fuel_type" class="b-select">
            <option value="">—</option>
            <option value="PETROL"<?= $sel('fuel_type', 'PETROL') ?>>Petrol</option>
            <option value="DIESEL"<?= $sel('fuel_type', 'DIESEL') ?>>Diesel</option>
            <option value="HYBRID"<?= $sel('fuel_type', 'HYBRID') ?>>Hybrid</option>
            <option value="ELECTRIC"<?= $sel('fuel_type', 'ELECTRIC') ?>>Electric</option>
            <option value="OTHER"<?= $sel('fuel_type', 'OTHER') ?>>Other</option>
          </select>
        </div>
      </div>
    </details>

    <fieldset class="b-lst-group">
      <legend>Location &amp; contact</legend>
      <div class="b-lst-grid">
        <div class="b-lst-field b-lst-field--wide">
          <label class="b-label" for="lst-addr">Street address <em>internal only</em></label>
          <input id="lst-addr" type="text" name="address_line_en" class="b-input" maxlength="300" placeholder="93 Mazoria, next to..." value="<?= $ov('address_line_en') ?>">
        </div>
        <div class="b-lst-field b-lst-field--wide">
          <label class="b-label" for="lst-landmark">Wayfinding note <em>shown publicly</em></label>
          <input id="lst-landmark" type="text" name="landmark_notes_en" class="b-input" maxlength="300" value="<?= $ov('landmark_notes_en') ?>">
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-phone">Contact phone <em>shown publicly</em></label>
          <input id="lst-phone" type="tel" name="phone_primary" class="b-input" maxlength="40" placeholder="+251 911 ..." value="<?= $ov('phone_primary') ?>">
        </div>
      </div>
    </fieldset>

    <details class="b-lst-group b-lst-group--fold"<?= $formOpen ? ' open' : '' ?>>
      <summary>Broker &amp; authority <span>optional — internal record only, never shown publicly</span></summary>
      <div class="b-lst-grid">
        <div class="b-lst-field b-lst-field--wide">
          <label class="b-label" for="lst-broker">Existing record</label>
          <select id="lst-broker" name="broker_id" class="b-select">
            <option value="">— Default record (Bulbula Brokers) —</option>
            <?php foreach ($brokers as $broker): ?>
              <option value="<?= (int) $broker['id'] ?>"<?= $sel('broker_id', (string) (int) $broker['id']) ?>><?= View::e((string) $broker['name_en']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-biz">Broker / agency name <em>optional</em></label>
          <input id="lst-biz" type="text" name="business_name_en" class="b-input" maxlength="180" placeholder="Leave empty for Bulbula Brokers" value="<?= $ov('business_name_en') ?>">
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-rep">Authorising representative <em>optional</em></label>
          <input id="lst-rep" type="text" name="rep_full_name" class="b-input" maxlength="160" placeholder="Owner / broker name" value="<?= $ov('rep_full_name') ?>">
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-rep-role">Representative role <em>optional</em></label>
          <input id="lst-rep-role" type="text" name="rep_role_title" class="b-input" maxlength="120" placeholder="Owner, Managing Broker" value="<?= $ov('rep_role_title') ?>">
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-rep-phone">Representative phone <em>optional</em></label>
          <input id="lst-rep-phone" type="tel" name="rep_phone" class="b-input" maxlength="40" value="<?= $ov('rep_phone') ?>">
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-rep-email">Representative email <em>optional</em></label>
          <input id="lst-rep-email" type="email" name="rep_email" class="b-input" maxlength="190" value="<?= $ov('rep_email') ?>">
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-method">Authority method <em>optional</em></label>
          <select id="lst-method" name="permission_method" class="b-select">
            <option value="">— Not applicable (broker already verified) —</option>
            <option value="SIGNED_FORM"<?= $sel('permission_method', 'SIGNED_FORM') ?>>Signed mandate / title document</option>
            <option value="RECORDED_VISIT"<?= $sel('permission_method', 'RECORDED_VISIT') ?>>Recorded site visit</option>
            <option value="VERIFIED_PHONE"<?= $sel('permission_method', 'VERIFIED_PHONE') ?>>Verified phone confirmation</option>
            <option value="VERIFIED_EMAIL"<?= $sel('permission_method', 'VERIFIED_EMAIL') ?>>Verified email confirmation</option>
          </select>
        </div>
        <div class="b-lst-field">
          <label class="b-label" for="lst-evidence">Evidence reference <em>optional</em></label>
          <input id="lst-evidence" type="text" name="permission_evidence_reference" class="b-input" maxlength="180" placeholder="Mandate or title reference" value="<?= $ov('permission_evidence_reference') ?>">
        </div>
      </div>
    </details>

    <fieldset class="b-lst-group">
      <legend>Photos</legend>
      <div class="b-dropzone" data-image-drop-zone>
        <input id="lst-photos" type="file" name="branch_images[]" accept="image/jpeg,image/png,image/webp" multiple class="b-sr-file" data-image-drop>
        <div class="b-dropzone__body">
          <strong>Drag photos here</strong>
          <span>or paste a screenshot with Ctrl+V / ⌘V · JPEG, PNG or WebP · at least one is required to publish</span>
          <button type="button" class="b-btn b-btn--outline b-btn--sm" data-dropzone-browse>Choose files</button>
        </div>
        <ul class="b-dropzone__thumbs" data-dropzone-thumbs hidden></ul>
      </div>
    </fieldset>

    <div class="b-lst-form__actions">
      <button type="submit" class="b-btn b-btn--primary b-btn--sm" data-submit-label="Record listing &amp; queue for QC">Record listing &amp; queue for QC</button>
      <button type="submit" name="publish_now" value="1" class="b-btn b-btn--outline b-btn--sm" data-submit-label="Save &amp; publish now">Save &amp; publish now</button>
      <span class="b-lst-form__hint">Queueing saves a draft; "Save &amp; publish now" puts it live in the same click — the four checks are recorded under your name, so no second reviewer is needed.</span>
    </div>
  </form>
</details>

<!-- Filters ----------------------------------------------------------------- -->
<form action="/staff/listings" method="GET" class="b-lst-filters" role="search" aria-label="Filter listings">
  <div class="b-lst-field b-lst-filters__q">
    <label class="b-label" for="flt-q">Search</label>
    <input id="flt-q" type="search" name="q" value="<?= View::e((string) ($filters['q'] ?? '')) ?>" class="b-input" placeholder="Title, broker, area">
  </div>
  <div class="b-lst-field">
    <label class="b-label" for="flt-avail">Inventory</label>
    <select id="flt-avail" name="availability" class="b-select">
      <?php foreach (['ACTIVE' => 'Active inventory', 'ARCHIVED' => 'Archive (sold / rented / withdrawn)'] + array_combine(array_map(static fn(AvailabilityStatus $s): string => $s->value, AvailabilityStatus::cases()), array_map(static fn(AvailabilityStatus $s): string => $s->label(), AvailabilityStatus::cases())) as $value => $label): ?>
        <option value="<?= View::e($value) ?>" <?= ($filters['availability'] ?? 'ACTIVE') === $value ? 'selected' : '' ?>><?= View::e($label) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="b-lst-field">
    <label class="b-label" for="flt-offer">Offer</label>
    <select id="flt-offer" name="offer_type" class="b-select">
      <option value="">All offers</option>
      <?php foreach (OfferType::all() as $offer): ?>
        <option value="<?= View::e($offer->value) ?>" <?= ($filters['offer_type'] ?? '') === $offer->value ? 'selected' : '' ?>><?= View::e($offer->label()) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="b-lst-field">
    <label class="b-label" for="flt-pub">Publication</label>
    <select id="flt-pub" name="publication" class="b-select">
      <option value="">All publications</option>
      <?php foreach (['DRAFT', 'PENDING_QC', 'PUBLISHED', 'TEMPORARILY_CLOSED', 'UNPUBLISHED'] as $status): ?>
        <option value="<?= View::e($status) ?>" <?= ($filters['publication'] ?? '') === $status ? 'selected' : '' ?>><?= View::e(str_replace('_', ' ', $status)) ?></option>
      <?php endforeach; ?>
    </select>
  </div>
  <div class="b-lst-filters__actions">
    <?php if ($hasFilters): ?><a href="/staff/listings" class="b-lst-filters__reset">Reset</a><?php endif; ?>
    <button type="submit" class="b-btn b-btn--outline b-btn--sm">Filter</button>
  </div>
</form>

<!-- Inventory table ---------------------------------------------------------- -->
<div class="b-table-wrap b-lst-table-wrap">
  <table class="b-table b-lst-table">
    <thead>
      <tr>
        <th class="b-lst-col-id">ID</th>
        <th>Listing</th>
        <th>Broker</th>
        <th>Offer &amp; price</th>
        <th>Area</th>
        <th>Status</th>
        <th class="b-lst-col-actions">Actions</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($branches as $br): ?>
        <?php
          $price = ListingPrice::fromRow($br);
          $availability = AvailabilityStatus::tryFrom((string) ($br['availability_status'] ?? '')) ?? AvailabilityStatus::AVAILABLE;
          $offer = OfferType::tryFrom((string) ($br['offer_type'] ?? '')) ?? OfferType::SALE;
          $branchId = (int) $br['branch_id'];
        ?>
        <tr>
          <td class="b-lst-id b-tabular">#<?= $branchId ?></td>

          <td class="b-lst-name">
            <strong><?= View::e((string) $br['branch_name_en']) ?></strong>
            <span class="b-lst-name__meta"><?= View::e((string) $br['primary_category_name_en']) ?></span>
            <?php if (!empty($br['latest_history'])): ?>
              <span class="b-lst-name__event"><?= View::e(str_replace('_', ' ', (string) $br['latest_history']['event_type'])) ?> · <?= View::e((string) $br['latest_history']['created_at']) ?></span>
            <?php endif; ?>
          </td>

          <td class="b-lst-broker"><?= View::e((string) $br['business_name_en']) ?></td>

          <td class="b-lst-offer">
            <span class="b-badge"><?= View::e($offer->label()) ?></span>
            <span class="b-lst-price b-tabular"><?= View::e($price->display()) ?></span>
          </td>

          <td class="b-lst-area">
            <?= View::e((string) $br['area_name_en']) ?>
            <span class="b-lst-area__sub"><?= View::e((string) $br['sub_city_en']) ?></span>
          </td>

          <td class="b-lst-status">
            <?php
            $publication = strtoupper((string) $br['publication_status']);
            $hasPhoto = !empty($br['active_media']);
            $expired = !empty($br['expires_at']) && strtotime((string) $br['expires_at']) <= time();
            $isPublic = $publication === 'PUBLISHED' && !$availability->isTransacted() && !$expired;
            $visibility = match (true) {
                $availability->isTransacted() => 'Concluded — kept off the website',
                $publication !== 'PUBLISHED' => $hasPhoto ? 'Not on the website yet' : 'Not public · needs a photo',
                $expired => 'Not on the website · expired',
                default => 'Live on the website',
            };
            ?><span class="b-badge b-badge--<?= $availability === AvailabilityStatus::AVAILABLE ? 'verified' : 'orange' ?>"><?= View::e($availability->label()) ?></span>
            <span class="b-badge b-badge--blue"><?= View::e(str_replace('_', ' ', (string) $br['publication_status'])) ?></span>
            <span class="b-lst-visibility<?= $isPublic ? ' is-live' : '' ?>"><?= View::e($visibility) ?></span>
            <?php if ($availability->isTransacted()): ?>
              <span class="b-lst-status__final b-tabular">
                <?= View::e(number_format((float) ($br['final_price_amount'] ?? 0), 0)) ?> <?= View::e((string) ($br['final_price_currency'] ?? 'ETB')) ?> · <?= View::e((string) ($br['closed_at'] ?? '')) ?>
              </span>
            <?php endif; ?>
          </td>

          <td class="b-lst-actions-cell">
            <a class="b-lst-edit-btn" href="/staff/listings/<?= $branchId ?>/edit" title="Edit this listing">
              <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L20 8l-4-4L4 16v4Z"/><path d="m14 6 4 4"/></svg>
              <span>Edit</span>
            </a>
            <details class="b-lst-menu">
              <summary>
                <span>Actions</span>
                <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>
              </summary>

              <div class="b-lst-menu__panel">
                <?php if ($publication !== 'PUBLISHED'): ?>
                  <form action="/staff/listings/<?= $branchId ?>/publish" method="POST" class="b-lst-menu__act"
                        data-busy-label="Publishing…"
                        data-confirm="Publish this listing now? It becomes visible on the public website immediately, and the four quality checks are recorded under your name.">
                    <?= Csrf::field() ?>
                    <button type="submit" class="b-lst-menu__link b-lst-menu__link--act">
                      <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 19V5m0 0-6 6m6-6 6 6"/><path d="M5 20h14"/></svg>
                      Publish to website
                    </button>
                  </form>
                <?php endif; ?>
                <a class="b-lst-menu__link" href="/staff/listings/<?= $branchId ?>/edit">
                  <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L20 8l-4-4L4 16v4Z"/><path d="m14 6 4 4"/></svg>
                  Edit listing
                </a>
                <a class="b-lst-menu__link" href="/staff/listings/<?= $branchId ?>/history">
                  <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M12 8v5l3 2"/><circle cx="12" cy="12" r="9"/></svg>
                  Open record
                </a>

                <?php if ($availability === AvailabilityStatus::AVAILABLE || $availability === AvailabilityStatus::RESERVED): ?>
                  <details class="b-lst-menu__item">
                    <summary><?= $availability === AvailabilityStatus::AVAILABLE ? 'Reserve' : 'Lift reservation' ?></summary>
                    <form action="/staff/listings/<?= $branchId ?>/inventory" method="POST">
                      <?= Csrf::field() ?>
                      <input type="hidden" name="return_to" value="<?= View::e($returnTo) ?>">
                      <input type="hidden" name="target_status" value="<?= $availability === AvailabilityStatus::AVAILABLE ? 'RESERVED' : 'AVAILABLE' ?>">
                      <?php if ($availability === AvailabilityStatus::RESERVED): ?>
                        <label><span>Why is the reservation being lifted?</span><textarea name="notes" class="b-input" minlength="10" maxlength="500" rows="2" required></textarea></label>
                      <?php endif; ?>
                      <button type="submit" class="b-btn b-btn--outline b-btn--sm"><?= $availability === AvailabilityStatus::AVAILABLE ? 'Mark reserved' : 'Return to available' ?></button>
                    </form>
                  </details>

                  <details class="b-lst-menu__item">
                    <summary>Close the deal</summary>
                    <form action="/staff/listings/<?= $branchId ?>/inventory" method="POST">
                      <?= Csrf::field() ?>
                      <input type="hidden" name="return_to" value="<?= View::e($returnTo) ?>">
                      <div class="b-lst-menu__pair">
                        <label><span>Outcome</span>
                          <select name="target_status" class="b-select" required>
                            <option value="SOLD">Sold</option>
                            <option value="RENTED">Rented</option>
                          </select>
                        </label>
                        <label><span>Currency</span><input type="text" name="final_price_currency" class="b-input" value="<?= View::e((string) ($br['price_currency'] ?? 'ETB')) ?>" maxlength="3" required></label>
                      </div>
                      <label><span>Final agreed price</span><input type="number" step="0.01" min="0.01" name="final_price_amount" class="b-input" required></label>
                      <label><span>Reason</span>
                        <select name="reason_code" class="b-select" required>
                          <option value="OWNER_SOLD">Owner concluded a sale</option>
                          <option value="OWNER_RENTED">Owner concluded a rental</option>
                          <option value="OFF_PLATFORM">Concluded outside the platform</option>
                          <option value="OTHER">Other (explain below)</option>
                        </select>
                      </label>
                      <label><span>Note</span><textarea name="notes" class="b-input" maxlength="500" rows="2" placeholder="Required when 'Other' is selected"></textarea></label>
                      <p class="b-lst-menu__hint">Closing removes the listing from public discovery immediately. The record, price and date stay in the archive permanently.</p>
                      <button type="submit" class="b-btn b-btn--primary b-btn--sm">Record conclusion</button>
                    </form>
                  </details>

                  <details class="b-lst-menu__item">
                    <summary>Withdraw</summary>
                    <form action="/staff/listings/<?= $branchId ?>/inventory" method="POST">
                      <?= Csrf::field() ?>
                      <input type="hidden" name="return_to" value="<?= View::e($returnTo) ?>">
                      <input type="hidden" name="target_status" value="WITHDRAWN">
                      <label><span>Reason</span>
                        <select name="reason_code" class="b-select" required>
                          <option value="OWNER_WITHDREW">Owner withdrew the item</option>
                          <option value="OFF_PLATFORM">Concluded outside the platform</option>
                          <option value="DUPLICATE">Duplicate listing</option>
                          <option value="FRAUD">Fraud or misrepresentation</option>
                          <option value="OTHER">Other (explain below)</option>
                        </select>
                      </label>
                      <label><span>Note</span><textarea name="notes" class="b-input" minlength="10" maxlength="500" rows="2" required></textarea></label>
                      <button type="submit" class="b-btn b-btn--outline b-btn--sm">Withdraw listing</button>
                    </form>
                  </details>
                <?php else: ?>
                  <details class="b-lst-menu__item">
                    <summary>Re-open</summary>
                    <form action="/staff/listings/<?= $branchId ?>/inventory" method="POST">
                      <?= Csrf::field() ?>
                      <input type="hidden" name="return_to" value="<?= View::e($returnTo) ?>">
                      <input type="hidden" name="target_status" value="AVAILABLE">
                      <label><span>Why is this record being re-opened?</span><textarea name="notes" class="b-input" minlength="10" maxlength="500" rows="2" required></textarea></label>
                      <p class="b-lst-menu__hint">Re-opening returns the listing to QC before it is advertised again. The previous conclusion stays in the record.</p>
                      <button type="submit" class="b-btn b-btn--outline b-btn--sm">Re-open &amp; queue for QC</button>
                    </form>
                  </details>
                <?php endif; ?>

                <details class="b-lst-menu__item">
                  <summary>Publication status</summary>
                  <form action="/staff/listings/<?= $branchId ?>/lifecycle" method="POST">
                    <?= Csrf::field() ?>
                    <label><span>Next status</span>
                      <select name="target_status" class="b-select" required>
                        <?php foreach ($lifecycleTransitions[(string) $br['publication_status']] ?? [] as $status => $label): ?>
                          <option value="<?= View::e($status) ?>"><?= View::e($label) ?></option>
                        <?php endforeach; ?>
                      </select>
                    </label>
                    <label><span>Reason</span><textarea name="reason" class="b-input" minlength="10" maxlength="500" rows="2" required></textarea></label>
                    <p class="b-lst-menu__hint">Unpublishing removes the listing from discovery. Republishing always returns to QC.</p>
                    <button type="submit" class="b-btn b-btn--outline b-btn--sm">Apply</button>
                  </form>
                </details>

                <a class="b-lst-menu__link" href="/staff/listings/<?= $branchId ?>/edit#photos">
                  <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="8.5" cy="10" r="1.5"/><path d="m21 16-5-5-9 9"/></svg>
                  Photos &amp; cover<?= empty($br['active_media']) ? ' (none yet)' : ' (' . count($br['active_media']) . ')' ?>
                </a>

                <?php if (!empty($br['active_permission_id'])): ?>
                  <details class="b-lst-menu__item b-lst-menu__item--danger">
                    <summary>Withdraw authority</summary>
                    <form action="/staff/listings/<?= $branchId ?>/permission/revoke" method="POST">
                      <?= Csrf::field() ?>
                      <label><span>Withdrawal reason</span><textarea name="reason" class="b-input" minlength="10" maxlength="500" required></textarea></label>
                      <p class="b-lst-menu__hint">This unpublishes every listing of this broker and removes the media collected under that authority.</p>
                      <button class="b-btn b-btn--outline b-btn--sm">Withdraw authority</button>
                    </form>
                  </details>
                <?php endif; ?>
              </div>
            </details>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if ($branches === []): ?>
        <tr><td colspan="7" class="b-lst-empty">No listings match this filter.</td></tr>
      <?php endif; ?>
    </tbody>
  </table>
</div>
