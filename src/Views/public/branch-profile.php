<?php
declare(strict_types=1);
use Bulbula\Core\Config;
use Bulbula\Core\View;
use Bulbula\Core\SecurityHeaders;
use Bulbula\Domain\Enums\AvailabilityStatus;
use Bulbula\Domain\Enums\OfferType;
use Bulbula\Domain\ValueObjects\ListingPrice;

/**
 * C-08..C-14 Branch Profile Details View — Cloned from Image 1 Middle-Left "Details" Screen
 */
$b              = $branch ?? [];
$reviews        = $reviews ?? [];
$isSaved        = !empty($isSaved);
$canonicalPath  = '/b/' . ($b['business_slug'] ?? '') . '/' . ($b['branch_slug'] ?? '');
$actionEndpoint = $canonicalPath . '/act';
$flashSuccess   = $flashSuccess ?? null;
$flashError     = $flashError ?? null;
$photoSlides    = [];
foreach (($b['media'] ?? []) as $photoRow) {
    $photoPath = trim((string) ($photoRow['file_path'] ?? ''));
    if ($photoPath === '') continue;
    $photoSlides[] = [
        'src'   => View::media($photoPath),
        'label' => trim((string) ($photoRow['alt_text_en'] ?? '')) ?: (string) ($b['branch_name_en'] ?? 'Listing photo'),
    ];
    if (count($photoSlides) >= 12) break;
}
$coverImg       = $photoSlides !== [] ? (string) $photoSlides[0]['src'] : View::branchImage($b);
$price          = ListingPrice::fromRow($b);
$offer          = OfferType::tryFrom((string) ($b['offer_type'] ?? '')) ?? OfferType::SALE;
$availability   = AvailabilityStatus::tryFrom((string) ($b['availability_status'] ?? '')) ?? AvailabilityStatus::AVAILABLE;
$isClosed       = $availability->isClosed();
$attributeChips = $b['attribute_summary'] ?? [];

$jsonLd = [
    '@context'    => 'https://schema.org',
    '@type'       => 'Product',
    'name'        => (string) ($b['branch_name_en'] ?? $b['business_name_en'] ?? 'Listing'),
    'description' => (string) ($b['brand_summary_en'] ?? ''),
    'url'         => rtrim((string) Config::get('app.url', 'https://bulbula.et'), '/') . $canonicalPath,
    'address'     => [
        '@type'           => 'PostalAddress',
        'addressLocality' => (string) ($b['area_name_en'] ?? 'Bole Bulbula'),
        'addressRegion'   => 'Addis Ababa',
        'addressCountry'  => 'ET',
    ],
];
if (!empty($b['phone_primary'])) {
    $jsonLd['telephone'] = (string) $b['phone_primary'];
}
if ($price->isKnown()) {
    $jsonLd['offers'] = [
        '@type'         => 'Offer',
        'price'         => (string) (float) $price->amount,
        'priceCurrency' => $price->currency,
        'availability'  => $isClosed ? 'https://schema.org/SoldOut' : 'https://schema.org/InStock',
    ];
}
if (!empty($b['latitude']) && !empty($b['longitude'])) {
    $jsonLd['geo'] = [
        '@type'     => 'GeoCoordinates',
        'latitude'  => (float) $b['latitude'],
        'longitude' => (float) $b['longitude'],
    ];
}
if ((int) ($b['published_review_count'] ?? 0) > 0 && $b['published_rating_avg'] !== null) {
    $jsonLd['aggregateRating'] = [
        '@type'       => 'AggregateRating',
        'ratingValue' => round((float) $b['published_rating_avg'], 2),
        'reviewCount' => (int) $b['published_review_count'],
    ];
}
?>
<script nonce="<?= SecurityHeaders::nonce() ?>" type="application/ld+json"><?= json_encode($jsonLd, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?></script>

<section class="b-section" style="padding-top: var(--space-5);">
  <div class="b-container">
    <?php if(($b['publication_status']??'')==='TEMPORARILY_CLOSED'): ?><div class="b-alert b-alert--info" role="status"><div><strong>Temporarily closed</strong><p style="margin:.2rem 0 0">This Branch is not currently serving visitors. Its verified profile and history remain available while Bulbula confirms reopening details.</p></div></div><?php endif; ?>
    <!-- Top App Details Bar: < Back | Details | Bookmark (Cloned from Image 1 "Details" Screen) -->
    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: var(--space-4);">
      <a href="/search" class="b-btn b-btn--outline b-btn--sm" style="border-radius: 12px;">
        <span>&larr; Back</span>
      </a>
      <span style="font-size: var(--text-sm); font-weight: 700; color: var(--neutral-900);">
        <?= View::e($b['primary_category_name_en'] ?? 'Listing details') ?>
      </span>
      <div>
        <?php if (!empty($customer)): ?>
          <form action="/account/saved/toggle" method="POST" class="b-save-form" data-save-form>
            <?= View::csrfField() ?>
            <input type="hidden" name="branch_id" value="<?= (int) ($b['branch_id'] ?? 0) ?>">
            <input type="hidden" name="return_to" value="<?= View::e($canonicalPath) ?>">
            <button type="submit" class="b-save-toggle b-save-toggle--detail<?= $isSaved ? ' is-saved' : '' ?>" data-save-toggle title="<?= $isSaved ? 'Remove from saved places' : 'Save place' ?>" aria-label="<?= $isSaved ? 'Remove this branch from saved places' : 'Save this branch' ?>" aria-pressed="<?= $isSaved ? 'true' : 'false' ?>">
              <svg class="b-save-toggle__icon" viewBox="0 0 24 24" aria-hidden="true" data-lucide="bookmark"><path d="m19 21-7-4-7 4V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"/></svg>
              <span class="b-save-toggle__burst" aria-hidden="true"></span>
            </button>
          </form>
        <?php else: ?>
          <a href="/auth/login?return_to=<?= rawurlencode($canonicalPath) ?>" class="b-save-toggle b-save-toggle--detail" title="Sign in to save" aria-label="Sign in to save this branch">
            <svg class="b-save-toggle__icon" viewBox="0 0 24 24" aria-hidden="true" data-lucide="bookmark"><path d="m19 21-7-4-7 4V5a2 2 0 0 1 2-2h10a2 2 0 0 1 2 2z"/></svg>
          </a>
        <?php endif; ?>
      </div>
    </div>

    <?php if ($flashSuccess): ?>
      <div class="b-alert b-alert--success"><?= View::e((string) $flashSuccess) ?></div>
    <?php endif; ?>
    <?php if ($flashError): ?>
      <div class="b-alert b-alert--error"><?= View::e((string) $flashError) ?></div>
    <?php endif; ?>

    <!-- Listing Photo Gallery with accessible slider + full-screen zoom viewer -->
    <?php
      $catImg  = View::categoryImageFor(['image_path' => $b['primary_category_image'] ?? '', 'slug' => $b['primary_category_slug'] ?? '']);
      $areaImg = View::areaImage((string) ($b['area_slug'] ?? ''));
      $listingName = (string) ($b['branch_name_en'] ?? 'Listing');
      $gallerySlides = $photoSlides !== [] ? $photoSlides : [
          ['src' => $coverImg, 'label' => $listingName . ' — Main View'],
          ['src' => $catImg,   'label' => ($b['primary_category_name_en'] ?? 'Category') . ' — Interior'],
          ['src' => $areaImg,  'label' => ($b['area_name_en'] ?? 'Bole Bulbula') . ' — Corridor'],
      ];
      $slideCount = count($gallerySlides);
    ?>
    <div class="b-profile-header">
      <div class="b-gallery" data-profile-gallery aria-label="Listing photos">
        <div class="b-gallery__stage" data-gallery-stage>
          <button type="button" class="b-gallery__open" data-gallery-open aria-label="Open enlarged photo viewer">
            <img class="b-gallery__image" src="<?= View::e($gallerySlides[0]['src']) ?>" alt="<?= View::e($gallerySlides[0]['label']) ?>" data-gallery-main-img loading="eager">
          </button>
          <?php if ($slideCount > 1): ?>
            <button type="button" class="b-gallery__nav b-gallery__nav--prev" data-gallery-prev aria-label="Show previous photo">&lsaquo;</button>
            <button type="button" class="b-gallery__nav b-gallery__nav--next" data-gallery-next aria-label="Show next photo">&rsaquo;</button>
          <?php endif; ?>
          <span class="b-gallery__caption" data-gallery-caption><?= View::e($gallerySlides[0]['label']) ?></span>
          <span class="b-gallery__counter" data-gallery-counter>1 / <?= (int) $slideCount ?></span>
          <button type="button" class="b-gallery__expand" data-gallery-open aria-label="Open full-screen photo viewer">
            <svg width="15" height="15" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M8 3H3v5"/><path d="M16 3h5v5"/><path d="M8 21H3v-5"/><path d="M16 21h5v-5"/></svg>
            <span>View</span>
          </button>
        </div>
        <div class="b-gallery__thumbs" data-gallery-thumbs aria-label="Photo thumbnails">
          <?php foreach ($gallerySlides as $idx => $slide): ?>
            <button type="button"
                    class="b-gallery__thumb<?= $idx === 0 ? ' is-active' : '' ?>"
                    data-gallery-dot="<?= $idx ?>"
                    data-gallery-src="<?= View::e($slide['src']) ?>"
                    data-gallery-label="<?= View::e($slide['label']) ?>"
                    aria-label="View photo <?= $idx + 1 ?>"
                    aria-current="<?= $idx === 0 ? 'true' : 'false' ?>">
              <img src="<?= View::e($slide['src']) ?>" alt="" loading="lazy">
            </button>
          <?php endforeach; ?>
        </div>
      </div>

      <!-- Full-screen photo viewer: zoom, pan, swipe/keys, thumbnails -->
      <div class="b-lightbox" data-gallery-lightbox role="dialog" aria-modal="true" aria-labelledby="gallery-lightbox-title" hidden>
        <button type="button" class="b-lightbox__backdrop" data-gallery-close aria-label="Close photo viewer"></button>
        <div class="b-lightbox__panel" role="document">
          <header class="b-lightbox__topbar">
            <div>
              <div class="b-lightbox__eyebrow" id="gallery-lightbox-title">Photo viewer</div>
              <div class="b-lightbox__count" data-lightbox-counter>1 / <?= (int) $slideCount ?></div>
            </div>
            <div class="b-lightbox__tools" aria-label="Zoom controls">
              <button type="button" class="b-lightbox__tool" data-zoom-out aria-label="Zoom out">&minus;</button>
              <button type="button" class="b-lightbox__tool b-lightbox__tool--pct" data-zoom-reset aria-label="Reset zoom">100%</button>
              <button type="button" class="b-lightbox__tool" data-zoom-in aria-label="Zoom in">+</button>
              <button type="button" class="b-lightbox__tool" data-gallery-close aria-label="Close viewer">&times;</button>
            </div>
          </header>
          <div class="b-lightbox__viewport" data-lightbox-viewport tabindex="0" aria-label="Photo viewer. Use left and right arrows to change photos, plus and minus to zoom, zero to reset zoom, Escape to close.">
            <img class="b-lightbox__image" data-lightbox-image src="<?= View::e($gallerySlides[0]['src']) ?>" alt="<?= View::e($gallerySlides[0]['label']) ?>" draggable="false">
          </div>
          <footer class="b-lightbox__footer">
            <button type="button" class="b-lightbox__nav" data-lightbox-prev aria-label="Previous photo">&lsaquo; Previous</button>
            <div class="b-lightbox__thumbs" data-lightbox-thumbs aria-label="Photo thumbnails">
              <?php foreach ($gallerySlides as $idx => $slide): ?>
                <button type="button"
                        class="b-lightbox__thumb<?= $idx === 0 ? ' is-active' : '' ?>"
                        data-gallery-dot="<?= $idx ?>"
                        data-gallery-src="<?= View::e($slide['src']) ?>"
                        data-gallery-label="<?= View::e($slide['label']) ?>"
                        aria-label="View photo <?= $idx + 1 ?>"
                        aria-current="<?= $idx === 0 ? 'true' : 'false' ?>">
                  <img src="<?= View::e($slide['src']) ?>" alt="" loading="lazy">
                </button>
              <?php endforeach; ?>
            </div>
            <button type="button" class="b-lightbox__nav" data-lightbox-next aria-label="Next photo">Next &rsaquo;</button>
          </footer>
          <p class="b-lightbox__caption" data-lightbox-caption><?= View::e($gallerySlides[0]['label']) ?></p>
        </div>
      </div>

      <!-- Title, Availability & Rating Row (Cloned from Image 1 "Rice Seeds" Details layout) -->
      <div style="display: flex; flex-wrap: wrap; justify-content: space-between; gap: var(--space-4); align-items: flex-start;">
        <div>
          <h1 style="font-size: clamp(1.35rem, 2.8vw, 2.1rem);"><?= View::e($b['branch_name_en'] ?? '') ?></h1>

          <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 0.6rem; margin-top: var(--space-2);">
            <span class="b-badge b-badge--orange"><?= View::e($offer->label()) ?></span>
            <span class="b-status-pill b-status-pill--<?= $isClosed ? 'closed' : 'open' ?>">
              <span class="b-status-pill__dot"></span>
              <span><?= View::e($availability->label()) ?></span>
            </span>

            <?php if ((int) ($b['published_review_count'] ?? 0) > 0): ?>
              <span class="b-rating b-tabular" style="font-size: var(--text-sm);">
                <span class="b-rating__star">&#9733;</span>
                <span><?= number_format((float) $b['published_rating_avg'], 1) ?></span>
                <span style="color: var(--neutral-500); font-weight: 400;">(<?= (int) $b['published_review_count'] ?>)</span>
              </span>
            <?php endif; ?>
          </div>
        </div>

        <div style="display: flex; flex-direction: column; align-items: flex-end; gap: 0.4rem;">
          <div class="b-tabular" style="font-size: clamp(1.15rem, 2.4vw, 1.6rem); font-weight: 800; color: var(--orange-700);">
            <?= View::e($price->display()) ?>
          </div>
          <?= View::component('trust-badge', [
              'isVerified' => !empty($b['is_verified']),
              'verifiedAt' => $b['last_verified_at'] ?? null,
          ]) ?>
          <span class="b-badge b-badge--orange"><?= View::e($b['area_name_en'] ?? 'Bole Bulbula') ?></span>
        </div>
      </div>

      <?php if ($isClosed): ?>
        <div class="b-card" style="margin-top: var(--space-4); padding: var(--space-4); background: var(--neutral-100); border: 1px solid var(--color-border-subtle);">
          <strong>This listing is no longer available.</strong>
          <p style="margin: .3rem 0 0; font-size: var(--text-sm); color: var(--neutral-700);">
            It was <?= View::e(strtolower($availability->label())) ?> and is kept here as a record. The broker may have similar listings available.
          </p>
        </div>
      <?php endif; ?>

      <!-- Description, other listings from the same broker, and item facts -->
      <div style="margin-top: var(--space-4); padding-top: var(--space-4); border-top: 1px solid var(--color-border-subtle);">
        <?php if ($attributeChips !== []): ?>
          <div style="display: flex; flex-wrap: wrap; gap: 0.4rem; margin-bottom: var(--space-4);">
            <?php foreach ($attributeChips as $label => $value): ?>
              <span class="b-badge" style="font-weight:600;"><?= View::e((string) $label) ?>: <?= View::e((string) $value) ?></span>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
        <?php if (!empty($b['sibling_branches']) && count($b['sibling_branches']) > 1): ?>
          <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 0.65rem; padding: var(--space-3) var(--space-4); background: var(--orange-50); border: 1px solid var(--orange-200); border-radius: var(--radius-md); margin-bottom: var(--space-4);">
            <span style="font-size: var(--text-xs); font-weight: 700; color: var(--orange-700);">
              Other listings from this broker (<?= count($b['sibling_branches']) ?>):
            </span>
            <select class="b-select" data-branch-switcher aria-label="Switch to another listing from this broker" style="max-width: 280px; min-height: 36px; font-size: var(--text-xs);">
              <?php foreach ($b['sibling_branches'] as $sib): ?>
                <?php $sibUrl = '/b/' . ($b['business_slug'] ?? '') . '/' . ($sib['branch_slug'] ?? ''); ?>
                <option value="<?= View::e($sibUrl) ?>" <?= ($sib['branch_slug'] ?? '') === ($b['branch_slug'] ?? '') ? 'selected' : '' ?>>
                  <?= View::e($sib['branch_name_en']) ?> — <?= View::e($sib['area_name_en'] ?? 'Bole Bulbula') ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>
        <?php endif; ?>

        <h2 style="font-size: var(--text-base); margin-bottom: 0.35rem;">Description</h2>
        <p style="font-size: var(--text-sm); color: var(--neutral-600); line-height: 1.6;">
          <?= View::e($b['brand_summary_en'] ?? '') ?>
        </p>

        <?php if (!empty($b['services_list']) || !empty($b['secondary_categories'])): ?>
          <div style="display: flex; flex-wrap: wrap; gap: 0.4rem; margin-top: var(--space-3);">
            <?php foreach (($b['secondary_categories'] ?? []) as $secCat): ?>
              <a href="/c/<?= View::e($secCat['slug']) ?>" class="b-badge b-badge--orange">
                <?= View::e($secCat['name_en']) ?>
              </a>
            <?php endforeach; ?>
            <?php foreach (($b['services_list'] ?? []) as $srv): ?>
              <span class="b-subcat-pill"><?= View::e(is_scalar($srv) ? (string) $srv : '') ?></span>
            <?php endforeach; ?>
          </div>
        <?php endif; ?>
      </div>

      <!-- Direct Action Bar (C-10) -->
      <?php if (!$isClosed): ?>
      <div class="b-action-bar">
        <?php if (!empty($b['phone_primary'])): ?>
          <a href="tel:<?= View::e($b['phone_primary']) ?>"
             class="b-btn b-btn--primary"
             data-branch-action="call"
             data-action-endpoint="<?= View::e($actionEndpoint) ?>">
            <span>Call <?= View::e($b['phone_primary']) ?></span>
          </a>
        <?php endif; ?>

        <?php if (!empty($b['directions_url'])): ?>
          <a href="<?= View::e($b['directions_url']) ?>"
             target="_blank"
             rel="noopener noreferrer"
             class="b-btn b-btn--outline"
             data-branch-action="directions"
             data-action-endpoint="<?= View::e($actionEndpoint) ?>">
            <span>Get Directions</span>
          </a>
        <?php endif; ?>

        <?php if (!empty($b['telegram_handle'])): ?>
          <a href="https://t.me/<?= View::e(ltrim((string) $b['telegram_handle'], '@')) ?>"
             target="_blank"
             rel="noopener noreferrer"
             class="b-btn b-btn--outline"
             data-branch-action="telegram"
             data-action-endpoint="<?= View::e($actionEndpoint) ?>">
            <span>Telegram (<?= View::e($b['telegram_handle']) ?>)</span>
          </a>
        <?php endif; ?>

        <button type="button"
                class="b-btn b-btn--ghost-orange"
                data-share-btn
                data-share-title="<?= View::e($b['branch_name_en'] ?? '') ?>"
                data-share-url="<?= View::e($canonicalPath) ?>"
                data-branch-action="share"
                data-action-endpoint="<?= View::e($actionEndpoint) ?>">
          <span>Share</span>
        </button>
      </div>
      <?php else: ?>
        <div class="b-action-bar">
          <a href="/search?offer_type=<?= View::e($offer->value) ?>" class="b-btn b-btn--outline"><span>Browse <?= View::e($offer->label()) ?></span></a>
          <button type="button" class="b-btn b-btn--ghost-orange" data-share-btn
                  data-share-title="<?= View::e($b['branch_name_en'] ?? '') ?>"
                  data-share-url="<?= View::e($canonicalPath) ?>">
            <span>Share</span>
          </button>
        </div>
      <?php endif; ?>
    </div>

    <!-- 2-Column Detail Layout -->
    <div class="b-profile-grid">
      <div style="display: flex; flex-direction: column; gap: var(--space-5);">
        <?php
        // Street addresses are an internal staff note; visitors only ever see
        // the corridor and the public wayfinding landmark.
        $areaText = trim((string) ($b['area_name_en'] ?? ''));
        $subCityText = trim((string) ($b['sub_city_en'] ?? ''));
        $areaLine = implode(', ', array_filter([$areaText, $subCityText]));
        ?>
        <div class="b-card" style="padding: var(--space-5);">
          <h2 style="font-size: var(--text-lg); margin-bottom: var(--space-2);">Location &amp; Landmark</h2>
          <?php if ($areaLine !== ''): ?>
            <p style="color: var(--neutral-800); font-size: var(--text-sm); font-weight: 500;"><?= View::e($areaLine) ?></p>
          <?php endif; ?>
          <?php $landmarkText = $b['landmark_notes_en'] ?? ($b['landmark_en'] ?? ''); ?>
          <?php if (!empty($landmarkText)): ?>
            <div style="margin-top: var(--space-3); padding: var(--space-3) var(--space-4); background: var(--orange-50); border-radius: var(--radius-md); font-size: var(--text-xs); color: var(--neutral-800);">
              <strong style="color: var(--orange-700);">Landmark:</strong> <?= View::e((string) $landmarkText) ?>
            </div>
          <?php endif; ?>

          <div style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.5rem; margin-top: var(--space-3); padding-top: var(--space-3); border-top: 1px solid var(--color-border-subtle);">
            <?php if (!empty($b['area_slug'])): ?>
              <a href="/a/<?= View::e((string) $b['area_slug']) ?>" class="b-subcat-pill">
                Corridor: <?= View::e($b['area_name_en'] ?? 'Bole Bulbula') ?> &rarr;
              </a>
            <?php endif; ?>
            <?php if (!empty($b['latitude']) && !empty($b['longitude'])): ?>
              <a href="/search?area=<?= View::e((string) ($b['area_slug'] ?? '')) ?>"
                 style="font-size: var(--text-xs); font-weight: 700; color: var(--orange-500);">
                More listings in <?= View::e($b['area_name_en'] ?? 'Bole Bulbula') ?> &rarr;
              </a>
            <?php endif; ?>
          </div>
        </div>

        <!-- Reviews (C-13) -->
        <div class="b-card" style="padding: var(--space-5);">
          <h2 style="font-size: var(--text-lg); margin-bottom: var(--space-3);">Customer Reviews</h2>

          <?php if (empty($reviews)): ?>
            <p style="font-size: var(--text-sm); margin-bottom: var(--space-4);">No published reviews yet.</p>
          <?php else: ?>
            <div style="display: flex; flex-direction: column; gap: var(--space-3); margin-bottom: var(--space-4);">
              <?php foreach ($reviews as $rev): ?>
                <div style="padding: var(--space-3); background: var(--orange-25); border: 1px solid var(--color-border-subtle); border-radius: var(--radius-md);">
                  <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.25rem;">
                    <strong style="font-size: var(--text-xs); color: var(--neutral-900);"><?= View::e($rev['customer_name'] ?? ($rev['author_name'] ?? 'Verified Customer')) ?></strong>
                    <span class="b-rating b-tabular">
                      <span class="b-rating__star">&#9733;</span> <?= (int) $rev['rating'] ?>/5
                    </span>
                  </div>
                  <?php if (!empty($rev['title'])): ?>
                    <div style="font-weight: 600; font-size: var(--text-xs); color: var(--neutral-900);"><?= View::e($rev['title']) ?></div>
                  <?php endif; ?>
                  <p style="font-size: var(--text-xs); margin-top: 0.2rem;"><?= View::e($rev['review_text'] ?? ($rev['body'] ?? '')) ?></p>
                </div>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>

          <div style="border-top: 1px solid var(--color-border-subtle); padding-top: var(--space-4);">
            <h3 style="font-size: var(--text-sm); margin-bottom: var(--space-2);">Write a Review</h3>
            <?php if (!empty($customer)): ?>
              <form action="/account/reviews/submit" method="POST" style="display: flex; flex-direction: column; gap: var(--space-3);">
                <?= View::csrfField() ?>
                <input type="hidden" name="branch_id" value="<?= (int) ($b['branch_id'] ?? 0) ?>">
                <input type="hidden" name="return_to" value="<?= View::e($canonicalPath) ?>">
                <div>
                  <label class="b-label" for="rev-rating">Rating</label>
                  <select id="rev-rating" name="rating" class="b-select" required>
                    <option value="5">5 Stars — Excellent</option>
                    <option value="4">4 Stars — Good</option>
                    <option value="3">3 Stars — Average</option>
                    <option value="2">2 Stars — Below Average</option>
                    <option value="1">1 Star — Poor</option>
                  </select>
                </div>
                <div>
                  <label class="b-label" for="rev-title">Summary</label>
                  <input id="rev-title" type="text" name="title" class="b-input" placeholder="Short summary of your visit" required>
                </div>
                <div>
                  <label class="b-label" for="rev-body">Experience</label>
                  <textarea id="rev-body" name="body" class="b-textarea" placeholder="Share helpful details..." required></textarea>
                </div>
                <button type="submit" class="b-btn b-btn--primary">Submit Review</button>
              </form>
            <?php else: ?>
              <p style="font-size: var(--text-xs); margin-bottom: var(--space-3);">Sign in to submit a review.</p>
              <a href="/auth/login" class="b-btn b-btn--outline b-btn--sm">Sign In to Review</a>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <!-- Right Column: Report Issue (C-14) -->
      <div>
        <div class="b-card" style="padding: var(--space-5);">
          <h2 style="font-size: var(--text-lg); margin-bottom: var(--space-2);">Report an Update</h2>
          <p style="font-size: var(--text-xs); margin-bottom: var(--space-4);">
            Notice a changed price, phone number, availability, sold/rented status, or location? Let our operations team know so we can re-verify this listing.
          </p>

          <form action="/reports/submit" method="POST" style="display: flex; flex-direction: column; gap: var(--space-3);">
            <?= View::csrfField() ?>
            <input type="hidden" name="branch_id" value="<?= (int) ($b['branch_id'] ?? 0) ?>">
            <input type="hidden" name="return_to" value="<?= View::e($canonicalPath) ?>">
            <div>
              <label class="b-label" for="rep-type">What needs updating?</label>
              <select id="rep-type" name="issue_type" class="b-select" required>
                <option value="wrong_details">Price or Details Changed</option>
                <option value="wrong_phone">Phone Number Wrong or Unreachable</option>
                <option value="wrong_pin">Location / Landmark Correction</option>
                <option value="closed_branch">Listing Sold, Rented or Withdrawn</option>
                <option value="other">Other Listing Correction</option>
              </select>
            </div>
            <div>
              <label class="b-label" for="rep-desc">Details</label>
              <textarea id="rep-desc" name="description" class="b-textarea" placeholder="What should our team verify — price, availability, phone, location, photos?" required></textarea>
            </div>
            <div>
              <label class="b-label" for="rep-contact">Your Phone or Telegram (Optional)</label>
              <input id="rep-contact" type="text" name="reporter_contact" class="b-input" placeholder="+251 9... or @username">
            </div>
            <button type="submit" class="b-btn b-btn--outline">Send Report</button>
          </form>
        </div>
      </div>
    </div>
  </div>
</section>
