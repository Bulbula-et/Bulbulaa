<?php
declare(strict_types=1);

use Bulbula\Core\Csrf;
use Bulbula\Core\View;
use Bulbula\Domain\Enums\AvailabilityStatus;
use Bulbula\Domain\Enums\OfferType;
use Bulbula\Domain\Enums\PricePeriod;
use Bulbula\Domain\ValueObjects\ListingPrice;

/**
 * Edit one listing (C-20).
 *
 * A rejected submission is handed back here with every value the operator
 * typed, so nothing is ever lost to a validation bounce.
 */
$branch       = $branch ?? [];
$categories   = $categories ?? [];
$areas        = $areas ?? [];
$oldEdit      = isset($oldEdit) && is_array($oldEdit) ? $oldEdit : [];
$editError    = isset($editError) ? (string) $editError : '';
$sharedBroker = !empty($sharedBroker);
$hasPhoto     = !empty($hasPhoto);
$media        = $media ?? [];
$uploadLimits = $uploadLimits ?? ['file' => 0, 'request' => 0, 'max_files' => 0, 'gd' => true];
$maxPhotos    = 12;
$mbLabel = static function (int $bytes): string {
    if ($bytes <= 0) return 'server default';
    return rtrim(rtrim(number_format($bytes / 1048576, 1, '.', ''), '0'), '.') . ' MB';
};
$fileLimitLabel    = $mbLabel((int) ($uploadLimits['file'] ?? 0));
$requestLimitLabel = $mbLabel((int) ($uploadLimits['request'] ?? 0));
$gdReady           = !empty($uploadLimits['gd']);

$branchId = (int) ($branch['branch_id'] ?? 0);
$price    = ListingPrice::fromRow($branch);
$offer    = OfferType::tryFrom((string) ($branch['offer_type'] ?? '')) ?? OfferType::SALE;
$state    = AvailabilityStatus::tryFrom((string) ($branch['availability_status'] ?? '')) ?? AvailabilityStatus::AVAILABLE;

$publicationLabel = [
    'DRAFT' => 'Draft', 'PENDING_QC' => 'Pending QC', 'PUBLISHED' => 'Published',
    'TEMPORARILY_CLOSED' => 'Temporarily closed', 'PERMANENTLY_CLOSED' => 'Permanently closed', 'UNPUBLISHED' => 'Unpublished',
];
$publication = strtoupper((string) ($branch['publication_status'] ?? 'DRAFT'));
$isLive = in_array($publication, ['PUBLISHED', 'TEMPORARILY_CLOSED'], true);

$date = static fn(?string $value): string => ($value !== null && $value !== '') ? substr((string) $value, 0, 10) : '';
$dec  = static fn(mixed $value): string => ($value === null || $value === '') ? '' : rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');

$defaults = [
    'branch_name_en'        => (string) ($branch['branch_name_en'] ?? ''),
    'brand_summary_en'      => (string) ($branch['brand_summary_en'] ?? ''),
    'primary_category_id'   => (string) (int) ($branch['primary_category_id'] ?? 0),
    'area_id'               => (string) (int) ($branch['area_id'] ?? 0),
    'offer_type'            => (string) ($branch['offer_type'] ?? ''),
    'price_amount'          => $dec($branch['price_amount'] ?? null),
    'price_currency'        => (string) ($branch['price_currency'] ?? 'ETB'),
    'price_period'          => (string) ($branch['price_period'] ?? ''),
    'price_negotiable'      => !empty($branch['price_negotiable']) ? '1' : '',
    'available_from'        => $date($branch['available_from'] ?? null),
    'expires_at'            => $date($branch['expires_at'] ?? null),
    'bedrooms'              => (string) ($branch['bedrooms'] ?? ''),
    'bathrooms'             => (string) ($branch['bathrooms'] ?? ''),
    'size_sqm'              => $dec($branch['size_sqm'] ?? null),
    'furnishing'            => (string) ($branch['furnishing'] ?? ''),
    'vehicle_year'          => (string) ($branch['vehicle_year'] ?? ''),
    'mileage_km'            => (string) ($branch['mileage_km'] ?? ''),
    'transmission'          => (string) ($branch['transmission'] ?? ''),
    'fuel_type'             => (string) ($branch['fuel_type'] ?? ''),
    'item_condition'        => (string) ($branch['item_condition'] ?? ''),
    'address_line_en'       => (string) ($branch['address_line_en'] ?? ''),
    'landmark_notes_en'     => (string) ($branch['landmark_notes_en'] ?? ''),
    'phone_primary'         => (string) ($branch['phone_primary'] ?? ''),
    'opening_hours_status'  => (string) ($branch['opening_hours_status'] ?? 'BY_APPOINTMENT'),
    'business_name_en'      => (string) ($branch['business_name_en'] ?? ''),
];
$values = $defaults;
foreach ($oldEdit as $key => $value) {
    if (!is_scalar($value) && $value !== null) continue;
    if (array_key_exists($key, $values)) $values[$key] = (string) ($value ?? '');
}

$v   = static fn(string $key, string $default = ''): string => View::e($values[$key] ?? $default);
$sel = static fn(string $key, string $value): string => (string) ($values[$key] ?? '') === $value ? ' selected' : '';
$on  = static fn(string $key): string => !empty($values[$key]) ? ' checked' : '';
?>
<div class="b-edit">
  <nav class="b-edit__crumb" aria-label="Breadcrumb">
    <a href="/staff/listings">Listings</a>
    <span aria-hidden="true">/</span>
    <a href="/staff/listings/<?= $branchId ?>/history">Record #<?= $branchId ?></a>
    <span aria-hidden="true">/</span>
    <strong>Edit</strong>
  </nav>

  <form id="listing-details-form" action="/staff/listings/<?= $branchId ?>/update" method="POST" class="b-edit__form"
        data-listing-form data-busy-label="Saving…"
        data-dirty-warning="Leave this page? Your unsaved edits will be discarded.">
    <?= Csrf::field() ?>

    <header class="b-edit__head">
      <div class="b-edit__identity">
        <p class="b-edit__eyebrow">Editing listing #<?= $branchId ?></p>
        <h2 class="b-edit__title"><?= View::e((string) ($branch['branch_name_en'] ?? 'Listing')) ?></h2>
        <p class="b-edit__meta">
          <?= View::e((string) ($branch['business_name_en'] ?? '')) ?>
          <span aria-hidden="true">·</span> <?= View::e((string) ($branch['primary_category_name_en'] ?? '')) ?>
          <span aria-hidden="true">·</span> <?= View::e((string) ($branch['area_name_en'] ?? '')) ?> (<?= View::e((string) ($branch['sub_city_en'] ?? '')) ?>)
        </p>
      </div>
      <div class="b-edit__badges">
        <span class="b-badge <?= $isLive ? 'b-badge--verified' : '' ?>"><?= View::e($publicationLabel[$publication] ?? $publication) ?></span>
        <span class="b-badge b-badge--blue"><?= View::e($state->label()) ?></span>
        <span class="b-badge"><?= View::e($offer->label()) ?></span>
        <span class="b-edit__price b-tabular"><?= View::e($price->display()) ?></span>
      </div>
    </header>

    <?php if ($editError !== ''): ?>
      <div class="b-lst-form__error b-edit__error" role="alert">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16.2v.1"/></svg>
        <span><?= View::e($editError) ?></span>
      </div>
    <?php endif; ?>

    <div class="b-edit__cols">
      <div class="b-edit__main">

        <section class="b-edit__card">
          <h3 class="b-edit__card-title">Listing</h3>
          <p class="b-edit__card-note">What buyers see first: the title, the one-line summary and where the item sits in the catalogue.</p>
          <div class="b-lst-grid">
            <div class="b-lst-field b-lst-field--wide">
              <label class="b-label" for="ed-title">Listing title (EN)</label>
              <input id="ed-title" type="text" name="branch_name_en" class="b-input" maxlength="180" required value="<?= $v('branch_name_en') ?>">
            </div>
            <div class="b-lst-field b-lst-field--wide">
              <label class="b-label" for="ed-summary">Short summary <em>shown on cards</em></label>
              <input id="ed-summary" type="text" name="brand_summary_en" class="b-input" maxlength="500" value="<?= $v('brand_summary_en') ?>">
            </div>
            <div class="b-lst-field">
              <label class="b-label" for="ed-cat">Category</label>
              <select id="ed-cat" name="primary_category_id" class="b-select" required>
                <?php foreach ($categories as $cat): ?>
                  <option value="<?= (int) $cat['id'] ?>"<?= $sel('primary_category_id', (string) (int) $cat['id']) ?>><?= View::e((string) $cat['name_en']) ?> (<?= View::e((string) ($cat['listing_profile'] ?? 'GENERIC')) ?>)</option>
                  <?php foreach ($cat['subcategories'] ?? [] as $sub): ?>
                    <option value="<?= (int) $sub['id'] ?>"<?= $sel('primary_category_id', (string) (int) $sub['id']) ?>>&nbsp;&nbsp;— <?= View::e((string) $sub['name_en']) ?></option>
                  <?php endforeach; ?>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="b-lst-field">
              <label class="b-label" for="ed-area">Area</label>
              <select id="ed-area" name="area_id" class="b-select" required>
                <?php foreach ($areas as $area): ?>
                  <option value="<?= (int) $area['id'] ?>"<?= $sel('area_id', (string) (int) $area['id']) ?>><?= View::e((string) $area['name_en']) ?> (<?= View::e((string) ($area['sub_city_en'] ?? '')) ?>)</option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>
        </section>

        <section class="b-edit__card">
          <h3 class="b-edit__card-title">Price &amp; availability</h3>
          <p class="b-edit__card-note">Changing the price keeps the old value on the listing timeline.</p>
          <div class="b-lst-grid">
            <div class="b-lst-field">
              <label class="b-label" for="ed-offer">Offer type</label>
              <select id="ed-offer" name="offer_type" class="b-select" required>
                <?php foreach (OfferType::all() as $option): ?>
                  <option value="<?= View::e($option->value) ?>"<?= $sel('offer_type', $option->value) ?>><?= View::e($option->label()) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="b-lst-field">
              <label class="b-label" for="ed-price">Asking price</label>
              <input id="ed-price" type="number" step="0.01" min="0.01" name="price_amount" class="b-input" required value="<?= $v('price_amount') ?>">
            </div>
            <div class="b-lst-field">
              <label class="b-label" for="ed-currency">Currency</label>
              <input id="ed-currency" type="text" name="price_currency" class="b-input" maxlength="3" required value="<?= $v('price_currency', 'ETB') ?>">
            </div>
            <div class="b-lst-field">
              <label class="b-label" for="ed-period">Price period</label>
              <select id="ed-period" name="price_period" class="b-select" required>
                <?php foreach (PricePeriod::cases() as $period): ?>
                  <option value="<?= View::e($period->value) ?>"<?= $sel('price_period', $period->value) ?>><?= View::e($period->label()) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="b-lst-field">
              <label class="b-label" for="ed-available">Available from</label>
              <input id="ed-available" type="date" name="available_from" class="b-input" value="<?= $v('available_from') ?>">
            </div>
            <div class="b-lst-field">
              <label class="b-label" for="ed-expires">Advertising expiry <em>optional</em></label>
              <input id="ed-expires" type="date" name="expires_at" class="b-input" value="<?= $v('expires_at') ?>">
            </div>
            <label class="b-lst-check" for="ed-negotiable">
              <input id="ed-negotiable" type="checkbox" name="price_negotiable" value="1"<?= $on('price_negotiable') ?>>
              <span>Price can be negotiated</span>
            </label>
          </div>
        </section>

        <section class="b-edit__card">
          <h3 class="b-edit__card-title">Item specifics</h3>
          <p class="b-edit__card-note">Only the facts that apply to this kind of item are shown on the public page.</p>
          <div class="b-lst-grid">
            <div class="b-lst-field">
              <label class="b-label" for="ed-beds">Bedrooms</label>
              <input id="ed-beds" type="number" min="0" max="50" name="bedrooms" class="b-input" value="<?= $v('bedrooms') ?>">
            </div>
            <div class="b-lst-field">
              <label class="b-label" for="ed-baths">Bathrooms</label>
              <input id="ed-baths" type="number" min="0" max="50" name="bathrooms" class="b-input" value="<?= $v('bathrooms') ?>">
            </div>
            <div class="b-lst-field">
              <label class="b-label" for="ed-size">Size in m²</label>
              <input id="ed-size" type="number" step="0.01" min="0" name="size_sqm" class="b-input" value="<?= $v('size_sqm') ?>">
            </div>
            <div class="b-lst-field">
              <label class="b-label" for="ed-furnishing">Furnishing</label>
              <select id="ed-furnishing" name="furnishing" class="b-select">
                <option value="">—</option>
                <option value="UNFURNISHED"<?= $sel('furnishing', 'UNFURNISHED') ?>>Unfurnished</option>
                <option value="SEMI"<?= $sel('furnishing', 'SEMI') ?>>Semi-furnished</option>
                <option value="FURNISHED"<?= $sel('furnishing', 'FURNISHED') ?>>Furnished</option>
              </select>
            </div>
            <div class="b-lst-field">
              <label class="b-label" for="ed-condition">Condition</label>
              <select id="ed-condition" name="item_condition" class="b-select">
                <option value="">—</option>
                <option value="NEW"<?= $sel('item_condition', 'NEW') ?>>New</option>
                <option value="USED"<?= $sel('item_condition', 'USED') ?>>Used</option>
                <option value="REFURBISHED"<?= $sel('item_condition', 'REFURBISHED') ?>>Refurbished</option>
              </select>
            </div>
            <div class="b-lst-field">
              <label class="b-label" for="ed-year">Vehicle model year</label>
              <input id="ed-year" type="number" min="1950" max="2030" name="vehicle_year" class="b-input" value="<?= $v('vehicle_year') ?>">
            </div>
            <div class="b-lst-field">
              <label class="b-label" for="ed-mileage">Mileage (km)</label>
              <input id="ed-mileage" type="number" min="0" name="mileage_km" class="b-input" value="<?= $v('mileage_km') ?>">
            </div>
            <div class="b-lst-field">
              <label class="b-label" for="ed-transmission">Transmission</label>
              <select id="ed-transmission" name="transmission" class="b-select">
                <option value="">—</option>
                <option value="MANUAL"<?= $sel('transmission', 'MANUAL') ?>>Manual</option>
                <option value="AUTOMATIC"<?= $sel('transmission', 'AUTOMATIC') ?>>Automatic</option>
              </select>
            </div>
            <div class="b-lst-field">
              <label class="b-label" for="ed-fuel">Fuel</label>
              <select id="ed-fuel" name="fuel_type" class="b-select">
                <option value="">—</option>
                <option value="PETROL"<?= $sel('fuel_type', 'PETROL') ?>>Petrol</option>
                <option value="DIESEL"<?= $sel('fuel_type', 'DIESEL') ?>>Diesel</option>
                <option value="HYBRID"<?= $sel('fuel_type', 'HYBRID') ?>>Hybrid</option>
                <option value="ELECTRIC"<?= $sel('fuel_type', 'ELECTRIC') ?>>Electric</option>
                <option value="OTHER"<?= $sel('fuel_type', 'OTHER') ?>>Other</option>
              </select>
            </div>
          </div>
        </section>

        <section class="b-edit__card">
          <h3 class="b-edit__card-title">Location &amp; contact</h3>
          <p class="b-edit__card-note">The street address is an internal note. Buyers see the corridor, the wayfinding note and the phone number.</p>
          <div class="b-lst-grid">
            <div class="b-lst-field b-lst-field--wide">
              <label class="b-label" for="ed-address">Street address <em>internal only</em></label>
              <input id="ed-address" type="text" name="address_line_en" class="b-input" maxlength="300" value="<?= $v('address_line_en') ?>">
            </div>
            <div class="b-lst-field b-lst-field--wide">
              <label class="b-label" for="ed-landmark">Wayfinding note <em>shown publicly</em></label>
              <input id="ed-landmark" type="text" name="landmark_notes_en" class="b-input" maxlength="300" value="<?= $v('landmark_notes_en') ?>">
            </div>
            <div class="b-lst-field">
              <label class="b-label" for="ed-phone">Contact phone <em>shown publicly</em></label>
              <input id="ed-phone" type="tel" name="phone_primary" class="b-input" maxlength="40" value="<?= $v('phone_primary') ?>">
            </div>
            <div class="b-lst-field">
              <label class="b-label" for="ed-hours">Opening hours</label>
              <select id="ed-hours" name="opening_hours_status" class="b-select">
                <option value="KNOWN"<?= $sel('opening_hours_status', 'KNOWN') ?>>Known hours</option>
                <option value="BY_APPOINTMENT"<?= $sel('opening_hours_status', 'BY_APPOINTMENT') ?>>By appointment</option>
                <option value="UNKNOWN"<?= $sel('opening_hours_status', 'UNKNOWN') ?>>Not published</option>
              </select>
            </div>
          </div>
        </section>

        <details class="b-edit__card b-edit__card--fold">
          <summary>Internal record <span>broker note — never shown publicly</span></summary>
          <div class="b-lst-grid">
            <div class="b-lst-field b-lst-field--wide">
              <label class="b-label" for="ed-broker">Broker / agency name <em>optional</em></label>
              <input id="ed-broker" type="text" name="business_name_en" class="b-input" maxlength="180" value="<?= $v('business_name_en') ?>"<?= $sharedBroker ? ' disabled' : '' ?>>
              <p class="b-edit__hint">
                <?= $sharedBroker
                    ? 'This owner record holds more than one listing, so it is renamed from the record it belongs to rather than from here.'
                    : 'Leave empty and the record stays named Bulbula Brokers.' ?>
              </p>
              <?php if ($sharedBroker): ?>
                <input type="hidden" name="business_name_en" value="<?= $v('business_name_en') ?>">
              <?php endif; ?>
            </div>
          </div>
        </details>

        </form>

        <section class="b-edit__card" id="photos">
          <h3 class="b-edit__card-title">Photos</h3>
          <p class="b-edit__card-note">
            One cover plus up to <?= (int) $maxPhotos ?> photos per listing. The first photo is the cover — use “Make cover” or the order controls to change which photo appears first; every photo appears in the gallery on the public page.
          </p>

          <?php if (!$gdReady): ?>
            <div class="b-lst-form__error" role="alert">
              <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16.2v.1"/></svg>
              <span>This server cannot process images: PHP GD or Fileinfo is missing. Uploads will be rejected until the hosting enables <code>php-gd</code>.</span>
            </div>
          <?php endif; ?>

          <?php if ($media !== []): ?>
            <div class="b-edit__media">
              <?php foreach ($media as $index => $item): ?>
                <?php $mediaId = (int) ($item['id'] ?? 0); ?>
                <?php $isCover = $index === 0; ?>
                <?php $altValue = (string) ($item['alt_text_en'] ?? ''); ?>
                <figure class="b-edit__media-item">
                  <span class="b-edit__media-tag"><?= $isCover ? 'Cover' : 'Photo ' . ($index + 1) ?></span>
                  <img src="<?= View::e(View::media((string) ($item['file_path'] ?? ''), true)) ?>" alt="<?= View::e($altValue) ?>" loading="lazy">
                  <figcaption>
                    <span class="b-edit__media-meta"><?= (int) ($item['width_px'] ?? 0) ?>×<?= (int) ($item['height_px'] ?? 0) ?> · <?= View::e((string) ($item['created_at'] ?? '')) ?></span>

                    <form action="/staff/listings/<?= $branchId ?>/media/<?= $mediaId ?>/alt" method="POST" class="b-edit__media-alt">
                      <?= Csrf::field() ?>
                      <input type="hidden" name="return_to" value="/staff/listings/<?= $branchId ?>/edit">
                      <input name="alt_text_en" class="b-input" maxlength="160" required value="<?= View::e($altValue) ?>" placeholder="Describe this photo for screen readers">
                      <button type="submit" class="b-btn b-btn--outline b-btn--sm">Save description</button>
                    </form>

                    <div class="b-edit__media-order">
                      <?php if (!$isCover): ?>
                        <form action="/staff/listings/<?= $branchId ?>/media/<?= $mediaId ?>/cover" method="POST">
                          <?= Csrf::field() ?>
                          <input type="hidden" name="return_to" value="/staff/listings/<?= $branchId ?>/edit">
                          <button type="submit" class="b-btn b-btn--outline b-btn--sm">Make cover</button>
                        </form>
                      <?php endif; ?>
                      <form action="/staff/listings/<?= $branchId ?>/media/<?= $mediaId ?>/move" method="POST">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="direction" value="earlier">
                        <input type="hidden" name="return_to" value="/staff/listings/<?= $branchId ?>/edit">
                        <button type="submit" class="b-btn b-btn--outline b-btn--sm" <?= $isCover ? 'disabled' : '' ?>>&lsaquo; Earlier</button>
                      </form>
                      <form action="/staff/listings/<?= $branchId ?>/media/<?= $mediaId ?>/move" method="POST">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="direction" value="later">
                        <input type="hidden" name="return_to" value="/staff/listings/<?= $branchId ?>/edit">
                        <button type="submit" class="b-btn b-btn--outline b-btn--sm" <?= $index === count($media) - 1 ? 'disabled' : '' ?>>Later &rsaquo;</button>
                      </form>
                    </div>

                    <form action="/staff/listings/<?= $branchId ?>/media/<?= $mediaId ?>/remove" method="POST" class="b-edit__media-remove"
                          data-confirm="Remove this photo? It disappears from the public page immediately." data-busy-label="Removing…">
                      <?= Csrf::field() ?>
                      <input type="hidden" name="return_to" value="/staff/listings/<?= $branchId ?>/edit">
                      <input name="reason" class="b-input" minlength="10" maxlength="500" required
                             placeholder="Reason — at least 10 characters">
                      <button type="submit" class="b-btn b-btn--outline b-btn--sm">Remove photo</button>
                      <span class="b-edit__media-hint">The reason is kept in the audit record and must be at least 10 characters (e.g. “Replaced with updated professional photos”).</span>
                    </form>
                  </figcaption>
                </figure>
              <?php endforeach; ?>
            </div>
          <?php else: ?>
            <p class="b-edit__hint">No photos yet — publishing is blocked until at least one is added.</p>
          <?php endif; ?>

          <form action="/staff/listings/<?= $branchId ?>/media" method="POST" enctype="multipart/form-data"
                class="b-edit__upload" data-photo-upload
                data-max-files="<?= (int) $maxPhotos ?>"
                data-existing="<?= count($media) ?>"
                data-max-file-bytes="<?= (int) $uploadLimits['file'] ?>"
                data-max-request-bytes="<?= (int) $uploadLimits['request'] ?>">
            <?= Csrf::field() ?>
            <input type="hidden" name="return_to" value="/staff/listings/<?= $branchId ?>/edit">
            <input type="hidden" name="MAX_FILE_SIZE" value="<?= (int) min(8388608, $uploadLimits['file'] ?: 8388608) ?>">
            <div class="b-lst-field">
              <label class="b-label" for="ed-photo">Photos <em>JPEG, PNG or WebP · <?= View::e($fileLimitLabel) ?> each · up to <?= (int) $maxPhotos ?> in total</em></label>
              <div class="b-dropzone" data-image-drop-zone>
                <input id="ed-photo" type="file" name="branch_images[]" accept="image/jpeg,image/png,image/webp" multiple class="b-sr-file" data-image-drop>
                <div class="b-dropzone__body">
                  <strong>Drag photos here</strong>
                  <span>or paste a screenshot with Ctrl+V / ⌘V</span>
                  <button type="button" class="b-btn b-btn--outline b-btn--sm" data-dropzone-browse>Choose files</button>
                </div>
                <ul class="b-dropzone__thumbs" data-dropzone-thumbs hidden></ul>
              </div>
            </div>
            <div class="b-lst-field">
              <label class="b-label" for="ed-alt">Alternative text <em>optional — defaults to the listing title</em></label>
              <input id="ed-alt" type="text" name="alt_text_en" maxlength="180" placeholder="<?= View::e((string) ($branch['branch_name_en'] ?? '')) ?>" class="b-input">
            </div>
            <button type="submit" class="b-btn b-btn--outline b-btn--sm" data-submit-label="Upload photos">Upload photos</button>
          </form>

          <div class="b-edit__upload-status" data-upload-status role="status" aria-live="polite"></div>
          <div class="b-edit__progress" data-upload-progress hidden><span></span></div>
          <p class="b-edit__hint">
            This server accepts about <?= View::e($fileLimitLabel) ?> per photo and <?= View::e($requestLimitLabel) ?> per upload.
          </p>
        </section>

      </div>

      <aside class="b-edit__rail">
        <section class="b-edit__card b-edit__card--rail">
          <h3 class="b-edit__card-title">Status</h3>
          <dl class="b-edit__facts">
            <div><dt>Publication</dt><dd><span class="b-badge <?= $isLive ? 'b-badge--verified' : '' ?>"><?= View::e($publicationLabel[$publication] ?? $publication) ?></span></dd></div>
            <div><dt>Inventory</dt><dd><span class="b-badge b-badge--blue"><?= View::e($state->label()) ?></span></dd></div>
            <div><dt>Verified</dt><dd><?= !empty($branch['is_verified']) ? 'Yes' : 'No' ?></dd></div>
            <div><dt>Last updated</dt><dd class="b-tabular"><?= View::e((string) ($branch['updated_at'] ?? '—')) ?></dd></div>
          </dl>
          <?php if (!$isLive): ?>
            <div class="b-edit__rail-publish">
              <form action="/staff/listings/<?= $branchId ?>/publish" method="POST"
                    data-busy-label="Publishing…"
                    data-confirm="Publish this listing now? It becomes visible on the public website immediately, and the four quality checks are recorded under your name.">
                <?= Csrf::field() ?>
                <button type="submit" class="b-btn b-btn--primary b-btn--sm"<?= $hasPhoto ? '' : ' disabled' ?>>Publish to website</button>
              </form>
              <p class="b-edit__hint">
                <?= $hasPhoto ? 'Publishes immediately and records the four quality checks under your name.' : 'Add a cover photo first — publishing needs one.' ?>
              </p>
            </div>
          <?php endif; ?>

          <div class="b-edit__rail-links">
            <a href="/staff/listings/<?= $branchId ?>/history">Open record &amp; timeline</a>
            <?php if ($publication === 'PUBLISHED' && !empty($branch['business_slug']) && !empty($branch['branch_slug'])): ?>
              <a href="/b/<?= View::e((string) $branch['business_slug']) ?>/<?= View::e((string) $branch['branch_slug']) ?>" target="_blank" rel="noopener">View public page</a>
            <?php endif; ?>
          </div>
        </section>

        <section class="b-edit__card b-edit__card--rail b-edit__card--note">
          <h3 class="b-edit__card-title"><?= $isLive ? 'This listing is live' : 'How this goes public' ?></h3>
          <p>
            <?= $isLive
                ? 'Saving takes the listing out of public discovery and back to quality control. Publish it again once the change is checked.'
                : 'Quality control is our four-point check — authority, location, category and price. <strong>Publish to website</strong> above runs it in one step and records it under your name.' ?>
          </p>
          <p class="b-edit__hint">
            <?= $isLive
                ? 'Price changes are kept on the listing timeline; nothing is overwritten silently.'
                : 'A cover photo is required: add it under Photos on this page.' ?>
          </p>
          <p class="b-edit__hint"><a href="/staff/verification#listing-<?= $branchId ?>">Open the quality-control register instead &rarr;</a></p>
        </section>
      </aside>
    </div>

    <div class="b-edit__bar">
      <div class="b-edit__bar-actions">
        <button type="submit" class="b-btn b-btn--primary" data-submit-label="Save changes" form="listing-details-form">Save changes</button>
        <a class="b-btn b-btn--outline" href="/staff/listings">Cancel</a>
      </div>
      <span class="b-edit__bar-hint">
        <?= $isLive ? 'Saving details returns this listing to QC. Photo actions save separately.' : 'Nothing is published without QC. Photo actions save separately.' ?>
      </span>
    </div>
</div>
