<?php
declare(strict_types=1);

namespace Bulbula\Domain\Policies;

use Bulbula\Domain\Enums\ListingProfile;
use Bulbula\Domain\Enums\OfferType;

/**
 * Hard Publication Gate Policy (C-19, C-21, Page 3 & Page 7).
 *
 * V1 Product Rule:
 * "No business listing may be published without a linked Permission record
 *  and the required quality-control step."
 */
final class PublicationGate
{
    /**
     * Evaluates whether a Branch and its parent Business satisfy all V1 rules for publication.
     *
     * @param array      $business       Row from `businesses`
     * @param array      $branch         Row from `branches`
     * @param array|null $permission     Linked row from `business_permissions`
     * @param array|null $latestQcReview Latest row from `verification_reviews`
     * @return array{allowed: bool, violations: string[]}
     */
    public static function evaluate(
        array $business,
        array $branch,
        ?array $permission,
        ?array $latestQcReview
    ): array {
        $violations = [];

        // 1. Business-level completeness checks (Page 3)
        if (trim((string) ($business['name_en'] ?? '')) === '') {
            $violations[] = 'Business English name (name_en) is required.';
        }
        if (empty($business['primary_category_id'])) {
            $violations[] = 'Every published listing must have exactly one primary category.';
        }

        // 2. Branch-level completeness checks (Page 3 & Page 5)
        if (trim((string) ($branch['branch_name_en'] ?? '')) === '') {
            $violations[] = 'Branch name (branch_name_en) is required.';
        }
        if (empty($branch['area_id']) || trim((string) ($branch['sub_city_en'] ?? '')) === '') {
            $violations[] = 'Branch area and sub-city must be assigned.';
        }
        // The street address is an internal staff note (round 6b) and is never
        // shown to visitors, so it must not block publication. The public page
        // renders the corridor, sub-city and wayfinding landmark instead.

        // 3. Commercial completeness (broker listings)
        $offer = OfferType::tryFrom(strtoupper(trim((string) ($branch['offer_type'] ?? ''))));
        if ($offer === null) {
            $violations[] = 'Every published listing must state whether it is for sale, for rent, or for lease.';
        }

        $price = $branch['price_amount'] ?? null;
        if ($price === null || !is_numeric((string) $price) || (float) $price <= 0) {
            $violations[] = 'A published listing must carry an asking price greater than zero.';
        }

        $currency = strtoupper(trim((string) ($branch['price_currency'] ?? '')));
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            $violations[] = 'The listing price needs a three-letter currency code (for example ETB).';
        }

        $profile = ListingProfile::tryFromCategoryRow($branch);
        if ($profile === ListingProfile::PROPERTY) {
            $hasSize = is_numeric((string) ($branch['size_sqm'] ?? '')) && (float) $branch['size_sqm'] > 0;
            $hasRooms = (int) ($branch['bedrooms'] ?? 0) > 0;
            if (!$hasSize && !$hasRooms) {
                $violations[] = 'Property listings must record at least the floor size in m² or the number of bedrooms.';
            }
        }
        if ($profile === ListingProfile::VEHICLE) {
            $year = (int) ($branch['vehicle_year'] ?? 0);
            if ($year < 1950 || $year > ((int) date('Y') + 1)) {
                $violations[] = 'Vehicle listings must record a valid model year.';
            }
        }
        if ($profile === ListingProfile::LAND) {
            if (!is_numeric((string) ($branch['size_sqm'] ?? '')) || (float) $branch['size_sqm'] <= 0) {
                $violations[] = 'Land listings must record the plot size in m².';
            }
        }

        // 4. Hard Permission Gate (C-19)
        if ($permission === null) {
            $violations[] = 'Publication blocked: no business permission record is linked to this branch.';
        } elseif (($permission['status'] ?? '') !== 'GRANTED') {
            $violations[] = sprintf(
                'Publication blocked: linked business permission status is "%s" (must be granted).',
                (string) ($permission['status'] ?? 'UNKNOWN')
            );
        }

        // 5. Hard Quality Control & Verification Gate (C-21)
        if ($latestQcReview === null) {
            $violations[] = 'Publication blocked: the branch has not completed a quality-control review.';
        } elseif (($latestQcReview['outcome'] ?? '') !== 'PASSED') {
            $violations[] = sprintf(
                'Publication blocked: the latest quality-control outcome is "%s" (must be passed).',
                (string) ($latestQcReview['outcome'] ?? 'UNKNOWN')
            );
        }

        return [
            'allowed'    => count($violations) === 0,
            'violations' => $violations,
        ];
    }
}
