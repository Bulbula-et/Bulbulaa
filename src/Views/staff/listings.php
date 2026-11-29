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

$itemStates = [
    'AVAILABLE' => ['Reserve', 'RESERVED'],
    'RESERVED'  => ['Lift reservation', 'AVAILABLE'],
];
$lifecycleTransitions = [
    'PUBLISHED'          => ['TEMPORARILY_CLOSED' => 'Temporarily close', 'PERMANENTLY_CLOSED' => 'Permanently close', 'UNPUBLISHED' => 'Unpublish'],
    'TEMPORARILY_CLOSED' => ['PENDING_QC' => 'Reopen through QC', 'PERMANENTLY_CLOSED' => 'Permanently close', 'UNPUBLISHED' => 'Unpublish'],
    'PERMANENTLY_CLOSED' => ['PENDING_QC' => 'Reopen through QC'],
    'UNPUBLISHED'        => ['PENDING_QC' => 'Return to QC'],
    'DRAFT'              => ['PENDING_QC' => 'Submit to QC', 'UNPUBLISHED' => 'Unpublish'],
    'PENDING_QC'         => ['DRAFT' => 'Return to draft', 'UNPUBLISHED' => 'Unpublish'],
];
$returnTo = '/staff/listings?' . http_build_query(array_filter($filters, static fn($v): bool => $v !== '' && $v !== null));
?>

<section class="b-listing-summary" style="display:flex;gap:var(--space-4);flex-wrap:wrap;align-items:center;">
  <strong><?= (int) $activeTotal ?> active</strong><span>·</span>
  <strong><?= (int) $archiveTotal ?> archived (sold / rented / withdrawn)</strong><span>·</span>
  <span>Every concluded deal keeps its full record.</span>
</section>

<section class="b-card b-listing-onboard" style="margin-bottom:var(--space-5);">
  <header class="b-listing-onboard__header">
    <div><h2>Record a listing</h2><p>Item family comes from the category. Price, offer type and the item's own facts are captured here; publication still requires authority evidence and QC.</p></div>
    <span class="b-listing-onboard__step">Authority required</span>
  </header>

  <details class="b-listing-control" open>
    <summary>New listing form</summary>
    <form action="/staff/listings/create" method="POST" class="b-listing-form">
      <?= Csrf::field() ?>

      <div>
        <label class="b-label" for="lst-broker">Existing broker / agency</label>
        <select id="lst-broker" name="broker_id" class="b-select">
          <option value="">— New broker (fill the fields below) —</option>
          <?php foreach ($brokers as $broker): ?>
            <option value="<?= (int) $broker['id'] ?>"><?= View::e((string) $broker['name_en']) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="b-label" for="lst-biz">New broker name (EN)</label>
        <input id="lst-biz" type="text" name="business_name_en" class="b-input" maxlength="180" placeholder="e.g. Sheger Auto Gallery">
      </div>
      <div>
        <label class="b-label" for="lst-biz-am">Broker name (AM)</label>
        <input id="lst-biz-am" type="text" name="business_name_am" class="b-input" maxlength="180" lang="am" placeholder="optional">
      </div>
      <div>
        <label class="b-label" for="lst-title">Listing title (EN)</label>
        <input id="lst-title" type="text" name="branch_name_en" class="b-input" maxlength="180" required placeholder="e.g. 2-bedroom apartment, Bole Bulbula">
      </div>
      <div>
        <label class="b-label" for="lst-title-am">Listing title (AM)</label>
        <input id="lst-title-am" type="text" name="branch_name_am" class="b-input" maxlength="180" lang="am" placeholder="optional">
      </div>

      <div>
        <label class="b-label" for="lst-cat">Category (defines the item family)</label>
        <select id="lst-cat" name="primary_category_id" class="b-select" required>
          <?php foreach ($categories as $cat): ?>
            <option value="<?= (int) $cat['id'] ?>"><?= View::e($cat['name_en']) ?> (<?= View::e((string) ($cat['listing_profile'] ?? 'GENERIC')) ?>)</option>
            <?php foreach ($cat['subcategories'] ?? [] as $sub): ?>
              <option value="<?= (int) $sub['id'] ?>">&nbsp;&nbsp;— <?= View::e($sub['name_en']) ?></option>
            <?php endforeach; ?>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="b-label" for="lst-area">Area</label>
        <select id="lst-area" name="area_id" class="b-select" required>
          <?php foreach ($areas as $a): ?>
            <option value="<?= (int) $a['id'] ?>"><?= View::e($a['name_en']) ?> (<?= View::e((string) ($a['sub_city_en'] ?? '')) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>

      <div>
        <label class="b-label" for="lst-offer">Offer type</label>
        <select id="lst-offer" name="offer_type" class="b-select" required>
          <?php foreach (OfferType::all() as $offer): ?>
            <option value="<?= View::e($offer->value) ?>"><?= View::e($offer->label()) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="b-label" for="lst-price">Asking price</label>
        <input id="lst-price" type="number" step="0.01" min="0.01" name="price_amount" class="b-input" required placeholder="e.g. 45000">
      </div>
      <div>
        <label class="b-label" for="lst-currency">Currency</label>
        <input id="lst-currency" type="text" name="price_currency" class="b-input" value="ETB" maxlength="3" required>
      </div>
      <div>
        <label class="b-label" for="lst-period">Price period</label>
        <select id="lst-period" name="price_period" class="b-select" required>
          <?php foreach (PricePeriod::cases() as $period): ?>
            <option value="<?= View::e($period->value) ?>"><?= View::e($period->label()) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label class="b-label" for="lst-negotiable">Negotiable</label>
        <label style="display:flex;gap:.4rem;align-items:center;min-height:38px;font-size:var(--text-xs);">
          <input id="lst-negotiable" type="checkbox" name="price_negotiable" value="1"> Price can be negotiated
        </label>
      </div>

      <div>
        <label class="b-label" for="lst-beds">Bedrooms <span style="font-weight:400;">(property)</span></label>
        <input id="lst-beds" type="number" min="0" max="50" name="bedrooms" class="b-input">
      </div>
      <div>
        <label class="b-label" for="lst-baths">Bathrooms <span style="font-weight:400;">(property)</span></label>
        <input id="lst-baths" type="number" min="0" max="50" name="bathrooms" class="b-input">
      </div>
      <div>
        <label class="b-label" for="lst-size">Size in m²</label>
        <input id="lst-size" type="number" step="0.01" min="0" name="size_sqm" class="b-input">
      </div>
      <div>
        <label class="b-label" for="lst-furnishing">Furnishing</label>
        <select id="lst-furnishing" name="furnishing" class="b-select">
          <option value="">—</option>
          <option value="UNFURNISHED">Unfurnished</option>
          <option value="SEMI">Semi-furnished</option>
          <option value="FURNISHED">Furnished</option>
        </select>
      </div>
      <div>
        <label class="b-label" for="lst-year">Vehicle model year</label>
        <input id="lst-year" type="number" min="1950" max="2030" name="vehicle_year" class="b-input">
      </div>
      <div>
        <label class="b-label" for="lst-mileage">Mileage (km)</label>
        <input id="lst-mileage" type="number" min="0" name="mileage_km" class="b-input">
      </div>
      <div>
        <label class="b-label" for="lst-trans">Transmission</label>
        <select id="lst-trans" name="transmission" class="b-select">
          <option value="">—</option>
          <option value="MANUAL">Manual</option>
          <option value="AUTOMATIC">Automatic</option>
        </select>
      </div>
      <div>
        <label class="b-label" for="lst-fuel">Fuel</label>
        <select id="lst-fuel" name="fuel_type" class="b-select">
          <option value="">—</option>
          <option value="PETROL">Petrol</option>
          <option value="DIESEL">Diesel</option>
          <option value="HYBRID">Hybrid</option>
          <option value="ELECTRIC">Electric</option>
          <option value="OTHER">Other</option>
        </select>
      </div>
      <div>
        <label class="b-label" for="lst-cond">Condition / furnishing state</label>
        <select id="lst-cond" name="item_condition" class="b-select">
          <option value="">—</option>
          <option value="NEW">New</option>
          <option value="USED">Used</option>
          <option value="REFURBISHED">Refurbished</option>
        </select>
      </div>
      <div>
        <label class="b-label" for="lst-available">Available from</label>
        <input id="lst-available" type="date" name="available_from" class="b-input">
      </div>
      <div>
        <label class="b-label" for="lst-expires">Advertising expiry (optional)</label>
        <input id="lst-expires" type="date" name="expires_at" class="b-input">
      </div>

      <div>
        <label class="b-label" for="lst-addr">Location address / landmark</label>
        <input id="lst-addr" type="text" name="address_line_en" class="b-input" maxlength="300" placeholder="93 Mazoria, next to..." required>
      </div>
      <div>
        <label class="b-label" for="lst-landmark">Wayfinding note</label>
        <input id="lst-landmark" type="text" name="landmark_notes_en" class="b-input" maxlength="300">
      </div>
      <div>
        <label class="b-label" for="lst-phone">Contact phone</label>
        <input id="lst-phone" type="tel" name="phone_primary" class="b-input" maxlength="40" placeholder="+251 911 ...">
      </div>
      <div>
        <label class="b-label" for="lst-sum">Short summary</label>
        <input id="lst-sum" type="text" name="brand_summary_en" class="b-input" maxlength="500" placeholder="One line shown on cards">
      </div>

      <div>
        <label class="b-label" for="lst-rep">Authorising representative</label>
        <input id="lst-rep" type="text" name="rep_full_name" class="b-input" maxlength="160" placeholder="Owner / broker name">
      </div>
      <div>
        <label class="b-label" for="lst-rep-role">Representative role</label>
        <input id="lst-rep-role" type="text" name="rep_role_title" class="b-input" maxlength="120" placeholder="Owner, Managing Broker">
      </div>
      <div>
        <label class="b-label" for="lst-rep-phone">Representative phone</label>
        <input id="lst-rep-phone" type="tel" name="rep_phone" class="b-input" maxlength="40">
      </div>
      <div>
        <label class="b-label" for="lst-rep-email">Representative email</label>
        <input id="lst-rep-email" type="email" name="rep_email" class="b-input" maxlength="190">
      </div>
      <div>
        <label class="b-label" for="lst-method">Authority method</label>
        <select id="lst-method" name="permission_method" class="b-select">
          <option value="">— Not applicable (broker already verified) —</option>
          <option value="SIGNED_FORM">Signed mandate / title document</option>
          <option value="RECORDED_VISIT">Recorded site visit</option>
          <option value="VERIFIED_PHONE">Verified phone confirmation</option>
          <option value="VERIFIED_EMAIL">Verified email confirmation</option>
        </select>
      </div>
      <div>
        <label class="b-label" for="lst-evidence">Evidence reference</label>
        <input id="lst-evidence" type="text" name="permission_evidence_reference" class="b-input" maxlength="180" placeholder="Mandate or title reference">
      </div>

      <div class="b-listing-form__wide">
        <button type="submit" class="b-btn b-btn--primary b-btn--sm">Record listing &amp; queue for QC</button>
      </div>
    </form>
  </details>
</section>

<section class="b-card" style="padding:var(--space-4);margin-bottom:var(--space-4);">
  <form action="/staff/listings" method="GET" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:var(--space-3);align-items:end;">
    <div>
      <label class="b-label" for="flt-q">Search</label>
      <input id="flt-q" type="search" name="q" value="<?= View::e((string) ($filters['q'] ?? '')) ?>" class="b-input" placeholder="Title, broker, area">
    </div>
    <div>
      <label class="b-label" for="flt-avail">Inventory</label>
      <select id="flt-avail" name="availability" class="b-select">
        <?php foreach (['ACTIVE' => 'Active inventory', 'ARCHIVED' => 'Archive (sold / rented / withdrawn)'] + array_combine(array_map(static fn(AvailabilityStatus $s): string => $s->value, AvailabilityStatus::cases()), array_map(static fn(AvailabilityStatus $s): string => $s->label(), AvailabilityStatus::cases())) as $value => $label): ?>
          <option value="<?= View::e($value) ?>" <?= ($filters['availability'] ?? 'ACTIVE') === $value ? 'selected' : '' ?>><?= View::e($label) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label class="b-label" for="flt-offer">Offer</label>
      <select id="flt-offer" name="offer_type" class="b-select">
        <option value="">All offers</option>
        <?php foreach (OfferType::all() as $offer): ?>
          <option value="<?= View::e($offer->value) ?>" <?= ($filters['offer_type'] ?? '') === $offer->value ? 'selected' : '' ?>><?= View::e($offer->label()) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div>
      <label class="b-label" for="flt-pub">Publication</label>
      <select id="flt-pub" name="publication" class="b-select">
        <option value="">All publications</option>
        <?php foreach (['DRAFT', 'PENDING_QC', 'PUBLISHED', 'TEMPORARILY_CLOSED', 'UNPUBLISHED'] as $status): ?>
          <option value="<?= View::e($status) ?>" <?= ($filters['publication'] ?? '') === $status ? 'selected' : '' ?>><?= View::e(str_replace('_', ' ', $status)) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div><button type="submit" class="b-btn b-btn--outline b-btn--sm">Filter</button></div>
  </form>
</section>

<div class="b-table-wrap">
  <table class="b-table b-listings-table">
    <thead>
      <tr>
        <th>ID</th>
        <th>Listing</th>
        <th>Broker</th>
        <th>Offer &amp; price</th>
        <th>Area</th>
        <th>Inventory</th>
        <th>Publication</th>
        <th>Record &amp; actions</th>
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
          <td class="b-tabular">#<?= $branchId ?></td>
          <td class="b-listing-name">
            <strong><?= View::e((string) $br['branch_name_en']) ?></strong>
            <?php if (!empty($br['branch_name_am'])): ?>
              <div class="b-lang-am" lang="am" style="font-size:var(--text-xs);color:var(--orange-600);"><?= View::e((string) $br['branch_name_am']) ?></div>
            <?php endif; ?>
            <div style="font-size:var(--text-xs);color:var(--neutral-600);"><?= View::e((string) $br['primary_category_name_en']) ?></div>
            <?php if (!empty($br['latest_history'])): ?>
              <div style="font-size:11px;color:var(--neutral-500);">Last event: <?= View::e(str_replace('_', ' ', (string) $br['latest_history']['event_type'])) ?> · <?= View::e((string) $br['latest_history']['created_at']) ?></div>
            <?php endif; ?>
          </td>
          <td><?= View::e((string) $br['business_name_en']) ?></td>
          <td>
            <span class="b-badge"><?= View::e($offer->label()) ?></span>
            <div class="b-tabular" style="margin-top:.2rem;font-weight:700;"><?= View::e($price->display()) ?></div>
          </td>
          <td><?= View::e((string) $br['area_name_en']) ?> (<?= View::e((string) $br['sub_city_en']) ?>)</td>
          <td>
            <span class="b-badge b-badge--<?= $availability === AvailabilityStatus::AVAILABLE ? 'verified' : 'orange' ?>"><?= View::e($availability->label()) ?></span>
            <?php if ($availability->isTransacted()): ?>
              <div style="font-size:11px;color:var(--neutral-600);">
                Final: <?= View::e(number_format((float) ($br['final_price_amount'] ?? 0), 0)) ?> <?= View::e((string) ($br['final_price_currency'] ?? 'ETB')) ?><br>
                <?= View::e((string) ($br['closed_at'] ?? '')) ?>
              </div>
            <?php endif; ?>
          </td>
          <td><span class="b-badge b-badge--blue"><?= View::e(str_replace('_', ' ', (string) $br['publication_status'])) ?></span></td>
          <td class="b-listing-actions">
            <a class="b-btn b-btn--outline b-btn--sm" href="/staff/listings/<?= $branchId ?>/history">Record</a>

            <?php if ($availability === AvailabilityStatus::AVAILABLE || $availability === AvailabilityStatus::RESERVED): ?>
              <details class="b-listing-control">
                <summary><?= $availability === AvailabilityStatus::AVAILABLE ? 'Reserve' : 'Lift reservation' ?></summary>
                <form action="/staff/listings/<?= $branchId ?>/inventory" method="POST" class="b-listing-actions__lifecycle">
                  <?= Csrf::field() ?>
                  <input type="hidden" name="return_to" value="<?= View::e($returnTo) ?>">
                  <input type="hidden" name="target_status" value="<?= $availability === AvailabilityStatus::AVAILABLE ? 'RESERVED' : 'AVAILABLE' ?>">
                  <?php if ($availability === AvailabilityStatus::RESERVED): ?>
                    <label><span>Why is the reservation being lifted?</span><textarea name="notes" class="b-input" minlength="10" maxlength="500" rows="2" required></textarea></label>
                  <?php endif; ?>
                  <button type="submit" class="b-btn b-btn--outline b-btn--sm"><?= $availability === AvailabilityStatus::AVAILABLE ? 'Mark reserved' : 'Return to available' ?></button>
                </form>
              </details>

              <details class="b-listing-control">
                <summary>Close the deal</summary>
                <form action="/staff/listings/<?= $branchId ?>/inventory" method="POST" class="b-listing-actions__lifecycle">
                  <?= Csrf::field() ?>
                  <input type="hidden" name="return_to" value="<?= View::e($returnTo) ?>">
                  <label><span>Outcome</span>
                    <select name="target_status" class="b-select" required>
                      <option value="SOLD">Sold</option>
                      <option value="RENTED">Rented</option>
                    </select>
                  </label>
                  <label><span>Final agreed price</span><input type="number" step="0.01" min="0.01" name="final_price_amount" class="b-input" required></label>
                  <label><span>Currency</span><input type="text" name="final_price_currency" class="b-input" value="<?= View::e((string) ($br['price_currency'] ?? 'ETB')) ?>" maxlength="3" required></label>
                  <label><span>Reason</span>
                    <select name="reason_code" class="b-select" required>
                      <option value="OWNER_SOLD">Owner concluded a sale</option>
                      <option value="OWNER_RENTED">Owner concluded a rental</option>
                      <option value="OFF_PLATFORM">Concluded outside the platform</option>
                      <option value="OTHER">Other (explain below)</option>
                    </select>
                  </label>
                  <label><span>Note</span><textarea name="notes" class="b-input" maxlength="500" rows="2" placeholder="Required when 'Other' is selected"></textarea></label>
                  <p>Closing removes the listing from public discovery immediately. The record, price and date stay in the archive permanently.</p>
                  <button type="submit" class="b-btn b-btn--primary b-btn--sm">Record conclusion</button>
                </form>
              </details>

              <details class="b-listing-control">
                <summary>Withdraw</summary>
                <form action="/staff/listings/<?= $branchId ?>/inventory" method="POST" class="b-listing-actions__lifecycle">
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
              <details class="b-listing-control">
                <summary>Re-open</summary>
                <form action="/staff/listings/<?= $branchId ?>/inventory" method="POST" class="b-listing-actions__lifecycle">
                  <?= Csrf::field() ?>
                  <input type="hidden" name="return_to" value="<?= View::e($returnTo) ?>">
                  <input type="hidden" name="target_status" value="AVAILABLE">
                  <label><span>Why is this record being re-opened?</span><textarea name="notes" class="b-input" minlength="10" maxlength="500" rows="2" required></textarea></label>
                  <p>Re-opening returns the listing to QC before it is advertised again. The previous conclusion stays in the record.</p>
                  <button type="submit" class="b-btn b-btn--outline b-btn--sm">Re-open &amp; queue for QC</button>
                </form>
              </details>
            <?php endif; ?>

            <details class="b-listing-control">
              <summary>Correct details</summary>
              <form action="/staff/listings/<?= $branchId ?>/update" method="POST" class="b-listing-actions__edit">
                <?= Csrf::field() ?>
                <label><span>Broker name</span><input type="text" name="business_name_en" value="<?= View::e((string) $br['business_name_en']) ?>" class="b-input" maxlength="180" required></label>
                <label><span>Summary</span><input type="text" name="brand_summary_en" value="<?= View::e((string) ($br['brand_summary_en'] ?? '')) ?>" class="b-input" maxlength="500"></label>
                <label><span>Address</span><input type="text" name="address_line_en" value="<?= View::e((string) ($br['address_line_en'] ?? '')) ?>" class="b-input" maxlength="300" required></label>
                <label><span>Phone</span><input type="text" name="phone_primary" value="<?= View::e((string) ($br['phone_primary'] ?? '')) ?>" class="b-input" maxlength="40"></label>
                <label><span>Viewing arrangement</span>
                  <select name="opening_hours_status" class="b-select">
                    <?php foreach (['BY_APPOINTMENT', 'KNOWN', 'UNKNOWN'] as $hours): ?>
                      <option value="<?= $hours ?>" <?= ($br['opening_hours_status'] ?? '') === $hours ? 'selected' : '' ?>><?= View::e(str_replace('_', ' ', $hours)) ?></option>
                    <?php endforeach; ?>
                  </select>
                </label>
                <p>Correcting a live listing removes it from discovery until QC passes again.</p>
                <button type="submit" class="b-btn b-btn--outline b-btn--sm">Save correction</button>
              </form>
            </details>

            <details class="b-listing-control b-listing-control--lifecycle">
              <summary>Publication status</summary>
              <form action="/staff/listings/<?= $branchId ?>/lifecycle" method="POST" class="b-listing-actions__lifecycle">
                <?= Csrf::field() ?>
                <label><span>Next status</span>
                  <select name="target_status" class="b-select" required>
                    <?php foreach ($lifecycleTransitions[(string) $br['publication_status']] ?? [] as $status => $label): ?>
                      <option value="<?= View::e($status) ?>"><?= View::e($label) ?></option>
                    <?php endforeach; ?>
                  </select>
                </label>
                <label><span>Reason</span><textarea name="reason" class="b-input" minlength="10" maxlength="500" rows="2" required></textarea></label>
                <p>Unpublishing removes the listing from discovery. Republishing always returns to QC.</p>
                <button type="submit" class="b-btn b-btn--outline b-btn--sm">Apply</button>
              </form>
            </details>

            <form action="/staff/listings/<?= $branchId ?>/media" method="POST" enctype="multipart/form-data" class="b-listing-actions__media">
              <?= Csrf::field() ?>
              <input type="hidden" name="MAX_FILE_SIZE" value="8388608">
              <input type="file" name="branch_image" accept="image/jpeg,image/png,image/webp" required class="b-input" style="width:170px;min-height:30px;padding:.2rem;font-size:.68rem;">
              <input type="text" name="alt_text_en" value="<?= View::e((string) $br['branch_name_en']) ?>" required maxlength="180" class="b-input" style="width:125px;min-height:30px;padding:.2rem .4rem;font-size:.68rem;" aria-label="Image alternative text">
              <button type="submit" class="b-btn b-btn--outline b-btn--sm" style="padding:.2rem .5rem;font-size:.7rem;"><?= empty($br['active_media']) ? 'Add' : 'Replace' ?> photo</button>
            </form>
            <?php foreach ($br['active_media'] ?? [] as $media): ?>
              <form action="/staff/listings/<?= $branchId ?>/media/<?= (int) $media['id'] ?>/remove" method="POST" class="b-listing-actions__media">
                <?= Csrf::field() ?>
                <input name="reason" class="b-input" minlength="10" maxlength="500" required placeholder="Media removal reason">
                <button class="b-btn b-btn--outline b-btn--sm">Remove <?= View::e(str_replace('_', ' ', (string) $media['media_type'])) ?></button>
              </form>
            <?php endforeach; ?>

            <?php if (!empty($br['active_permission_id'])): ?>
              <details class="b-listing-control">
                <summary>Withdraw authority</summary>
                <form action="/staff/listings/<?= $branchId ?>/permission/revoke" method="POST" class="b-listing-actions__lifecycle">
                  <?= Csrf::field() ?>
                  <label><span>Withdrawal reason</span><textarea name="reason" class="b-input" minlength="10" maxlength="500" required></textarea></label>
                  <p>This unpublishes every listing of this broker and removes the media collected under that authority.</p>
                  <button class="b-btn b-btn--outline b-btn--sm">Withdraw authority</button>
                </form>
              </details>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if ($branches === []): ?>
        <tr><td colspan="8" style="text-align:center;padding:var(--space-8);color:var(--neutral-600);">No listings match this filter.</td></tr>
      <?php endif; ?>
    </tbody>
  </table>
</div>
