<?php
declare(strict_types=1);

use Bulbula\Core\View;
use Bulbula\Domain\Enums\AvailabilityStatus;
use Bulbula\Domain\Enums\OfferType;
use Bulbula\Domain\ValueObjects\ListingPrice;

/** Permanent record of one listing: every state change, price and decision. */
$branch   = $branch ?? [];
$timeline = $timeline ?? [];
$price    = ListingPrice::fromRow($branch);
$offer    = OfferType::tryFrom((string) ($branch['offer_type'] ?? '')) ?? OfferType::SALE;
$state    = AvailabilityStatus::tryFrom((string) ($branch['availability_status'] ?? '')) ?? AvailabilityStatus::AVAILABLE;
?>

<section class="b-card" style="padding:var(--space-5);margin-bottom:var(--space-5);">
  <header style="display:flex;justify-content:space-between;gap:var(--space-4);flex-wrap:wrap;align-items:flex-start;">
    <div>
      <div class="b-section__eyebrow">Listing record #<?= (int) ($branch['branch_id'] ?? 0) ?></div>
      <h2 style="margin:.2rem 0;"><?= View::e((string) ($branch['branch_name_en'] ?? '')) ?></h2>
      <p style="margin:0;color:var(--neutral-600);">
        <?= View::e((string) ($branch['business_name_en'] ?? '')) ?> ·
        <?= View::e((string) ($branch['primary_category_name_en'] ?? '')) ?> ·
        <?= View::e((string) ($branch['area_name_en'] ?? '')) ?> (<?= View::e((string) ($branch['sub_city_en'] ?? '')) ?>)
      </p>
    </div>
    <div style="text-align:right;">
      <div class="b-tabular" style="font-size:1.3rem;font-weight:800;"><?= View::e($price->display()) ?></div>
      <div><span class="b-badge"><?= View::e($offer->label()) ?></span> <span class="b-badge b-badge--blue"><?= View::e($state->label()) ?></span></div>
      <div style="margin-top:.4rem;display:flex;gap:.4rem;justify-content:flex-end;flex-wrap:wrap;">
        <a class="b-btn b-btn--primary b-btn--sm" href="/staff/listings/<?= (int) ($branch['branch_id'] ?? 0) ?>/edit">Edit listing</a>
        <a class="b-btn b-btn--outline b-btn--sm" href="/staff/listings">Back to listings</a>
      </div>
    </div>
  </header>

  <?php if ($state->isTransacted()): ?>
    <div class="b-card" style="margin-top:var(--space-4);padding:var(--space-4);background:var(--neutral-50);">
      <strong>Concluded: <?= View::e($state->label()) ?></strong>
      <div style="font-size:var(--text-sm);color:var(--neutral-700);">
        Final price <?= View::e(number_format((float) ($branch['final_price_amount'] ?? 0), 2)) ?> <?= View::e((string) ($branch['final_price_currency'] ?? 'ETB')) ?>
        on <?= View::e((string) ($branch['closed_at'] ?? '')) ?>
        · reason <?= View::e(str_replace('_', ' ', (string) ($branch['close_reason_code'] ?? 'not recorded'))) ?>
      </div>
      <?php if (!empty($branch['close_notes'])): ?>
        <p style="margin:.4rem 0 0;color:var(--neutral-700);"><?= View::e((string) $branch['close_notes']) ?></p>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</section>

<section class="b-card" style="padding:var(--space-5);">
  <h3 style="margin-top:0;">Timeline</h3>
  <p style="color:var(--neutral-600);margin-top:0;">Append-only. Nothing here can be edited or deleted, including the final price and the actor.</p>
  <?php if ($timeline === []): ?>
    <p style="color:var(--neutral-600);">No timeline entries recorded yet.</p>
  <?php else: ?>
    <div class="b-table-wrap" style="border:0;box-shadow:none;">
      <table class="b-table">
        <thead>
          <tr><th>When</th><th>Event</th><th>Publication</th><th>Inventory</th><th>Price</th><th>Actor</th><th>Reason / note</th></tr>
        </thead>
        <tbody>
          <?php foreach ($timeline as $row): ?>
            <tr>
              <td class="b-tabular"><?= View::e((string) $row['created_at']) ?></td>
              <td><strong><?= View::e(str_replace('_', ' ', (string) $row['event_type'])) ?></strong></td>
              <td>
                <?php if (($row['from_publication_status'] ?? null) !== ($row['to_publication_status'] ?? null)): ?>
                  <?= View::e((string) ($row['from_publication_status'] ?? '—')) ?> → <?= View::e((string) ($row['to_publication_status'] ?? '—')) ?>
                <?php else: ?>
                  <?= View::e((string) ($row['to_publication_status'] ?? '—')) ?>
                <?php endif; ?>
              </td>
              <td>
                <?php if (($row['from_availability_status'] ?? null) !== ($row['to_availability_status'] ?? null)): ?>
                  <?= View::e((string) ($row['from_availability_status'] ?? '—')) ?> → <?= View::e((string) ($row['to_availability_status'] ?? '—')) ?>
                <?php else: ?>
                  <?= View::e((string) ($row['to_availability_status'] ?? '—')) ?>
                <?php endif; ?>
              </td>
              <td class="b-tabular">
                <?= $row['price_amount'] !== null
                    ? View::e(number_format((float) $row['price_amount'], 2) . ' ' . (string) ($row['price_currency'] ?? ''))
                    : '—' ?>
              </td>
              <td><?= View::e((string) ($row['staff_name'] ?? $row['actor_type'] ?? 'SYSTEM')) ?></td>
              <td>
                <?php if (!empty($row['reason_code'])): ?><span class="b-badge"><?= View::e(str_replace('_', ' ', (string) $row['reason_code'])) ?></span><?php endif; ?>
                <?php if (!empty($row['notes'])): ?><div style="font-size:var(--text-xs);color:var(--neutral-600);"><?= View::e((string) $row['notes']) ?></div><?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
