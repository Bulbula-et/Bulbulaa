<?php
declare(strict_types=1);

namespace Bulbula\Services;

use Bulbula\Core\Cache;
use Bulbula\Core\Database;
use Bulbula\Domain\Enums\AvailabilityStatus;
use Bulbula\Domain\Policies\ListingClosurePolicy;
use Bulbula\Domain\Policies\ListingLifecyclePolicy;
use Bulbula\Repositories\BranchRepository;
use Bulbula\Repositories\ListingHistoryRepository;
use Throwable;

final class ListingLifecycleService
{
    public function __construct(
        private readonly BranchRepository $branches = new BranchRepository(),
        private readonly AuditService $audit = new AuditService(),
        private readonly ListingHistoryRepository $history = new ListingHistoryRepository()
    ) {}

    /** @return array{ok:bool,error?:string} */
    public function transition(int $branchId, string $target, string $reason, int $staffId): array
    {
        $branch = $this->branches->findByIdForStaff($branchId);
        if ($branch === null) return ['ok'=>false, 'error'=>'Branch not found.'];
        $from = (string)$branch['publication_status'];
        $target = strtoupper(trim($target));
        $reason = trim($reason);
        $evaluation = ListingLifecyclePolicy::evaluate($from, $target, $reason);
        if (!$evaluation['allowed']) return ['ok'=>false, 'error'=>(string)$evaluation['error']];

        $pdo = Database::pdo();
        try {
            $pdo->beginTransaction();
            $verified = $target === 'TEMPORARILY_CLOSED' ? (int)$branch['is_verified'] : 0;
            $stmt = $pdo->prepare('UPDATE branches SET publication_status=:status,is_verified=:verified,updated_at=CURRENT_TIMESTAMP WHERE id=:id AND publication_status=:from');
            $stmt->execute([':status'=>$target, ':verified'=>$verified, ':id'=>$branchId, ':from'=>$from]);
            if ($stmt->rowCount() !== 1) throw new \RuntimeException('The listing changed before this action completed.');

            $businessId = (int)$branch['business_id'];
            $publicCount = $pdo->prepare("SELECT COUNT(*) FROM branches WHERE business_id=:id AND publication_status IN ('PUBLISHED','TEMPORARILY_CLOSED')");
            $publicCount->execute([':id'=>$businessId]);
            $hasPublicBranch = (int)$publicCount->fetchColumn() > 0;
            $businessStatus = $hasPublicBranch ? 'PUBLISHED' : match ($target) {
                'PERMANENTLY_CLOSED' => 'CLOSED',
                'UNPUBLISHED' => 'UNPUBLISHED',
                default => 'DRAFT',
            };
            $pdo->prepare('UPDATE businesses SET lifecycle_status=:status,updated_by_staff_id=:staff,updated_at=CURRENT_TIMESTAMP WHERE id=:id')
                ->execute([':status'=>$businessStatus, ':staff'=>$staffId, ':id'=>$businessId]);
            $this->audit->logStaffAction($staffId, 'BRANCH_LIFECYCLE_'.$target, 'branch', $branchId, ['publication_status'=>$from, 'is_verified'=>$branch['is_verified']], ['publication_status'=>$target, 'is_verified'=>$verified], $reason);
            $this->history->append(
                $branchId,
                $this->publicationEvent($target),
                ['publication' => $from, 'availability' => (string) ($branch['availability_status'] ?? 'AVAILABLE')],
                ['publication' => $target, 'availability' => (string) ($branch['availability_status'] ?? 'AVAILABLE')],
                'STAFF',
                $staffId,
                null,
                $reason
            );
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Listing lifecycle transition failed: '.$e->getMessage());
            return ['ok'=>false, 'error'=>'The listing changed or could not be updated. Refresh and try again.'];
        }

        try { Cache::invalidateTags(['branches','businesses','categories','areas','campaigns']); } catch (Throwable $e) { error_log('Listing lifecycle cache invalidation failed: '.$e->getMessage()); }
        return ['ok'=>true];
    }

    /**
     * Staff edit of a listing (C-20). Every fact that was captured when the
     * listing was recorded can be corrected here — title, category, area,
     * price, item specifics, contact and the internal broker note. A listing
     * that is live in public discovery always drops back to QC afterwards.
     *
     * @return array{ok:bool,error?:string,reverification_required?:bool,changed?:bool}
     */
    public function updateListingDetails(int $branchId, array $input, int $staffId): array
    {
        $branch = $this->branches->findByIdForStaff($branchId);
        if ($branch === null) return ['ok' => false, 'error' => 'That listing no longer exists.'];

        $data = (new ListingOnboardingService())->validate($input);
        if (isset($data['error'])) return ['ok' => false, 'error' => (string) $data['error']];

        $hours = strtoupper(trim((string) ($input['opening_hours_status'] ?? $branch['opening_hours_status'])));
        if (!in_array($hours, ['KNOWN', 'UNKNOWN', 'BY_APPOINTMENT'], true)) {
            return ['ok' => false, 'error' => 'Select a supported opening-hours status.'];
        }

        $businessId = (int) $branch['business_id'];

        // A house record can host several Bulbula Brokers listings: renaming it
        // from one listing would rewrite the others, so it stays put.
        $sharedOwner = $this->branches->countForBusiness($businessId) > 1;
        if ($sharedOwner && (int) $data['category_id'] !== (int) ($branch['primary_category_id'] ?? 0)) {
            return ['ok' => false, 'error' => 'This owner record holds several listings and shares one category. Change the category from the record that owns it, or record the item under a new broker entry.'];
        }

        $businessName = $sharedOwner
            ? (string) ($branch['business_name_en'] ?? '')
            : (string) $data['business_name_en'];
        if (trim($businessName) === '') $businessName = (string) ($branch['business_name_en'] ?: 'Bulbula Brokers');

        $norm = static function (mixed $value): string {
            if ($value === null) return '';
            if (is_bool($value)) return $value ? '1' : '0';
            if (is_numeric($value)) return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.') ?: '0';
            return trim((string) $value);
        };

        $before = [
            'branch_name_en'    => $branch['branch_name_en'] ?? null,
            'business_name_en'  => $branch['business_name_en'] ?? null,
            'brand_summary_en'  => $branch['brand_summary_en'] ?? null,
            'primary_category_id' => $branch['primary_category_id'] ?? null,
            'area_id'           => $branch['area_id'] ?? null,
            'offer_type'        => $branch['offer_type'] ?? null,
            'price_amount'      => $branch['price_amount'] ?? null,
            'price_currency'    => $branch['price_currency'] ?? null,
            'price_period'      => $branch['price_period'] ?? null,
            'price_negotiable'  => $branch['price_negotiable'] ?? null,
            'available_from'    => $branch['available_from'] ?? null,
            'expires_at'        => $branch['expires_at'] ?? null,
            'bedrooms'          => $branch['bedrooms'] ?? null,
            'bathrooms'         => $branch['bathrooms'] ?? null,
            'size_sqm'          => $branch['size_sqm'] ?? null,
            'furnishing'        => $branch['furnishing'] ?? null,
            'vehicle_year'      => $branch['vehicle_year'] ?? null,
            'mileage_km'        => $branch['mileage_km'] ?? null,
            'transmission'      => $branch['transmission'] ?? null,
            'fuel_type'         => $branch['fuel_type'] ?? null,
            'item_condition'    => $branch['item_condition'] ?? null,
            'address_line_en'   => $branch['address_line_en'] ?? null,
            'landmark_notes_en' => $branch['landmark_notes_en'] ?? null,
            'phone_primary'     => $branch['phone_primary'] ?? null,
            'opening_hours_status' => $branch['opening_hours_status'] ?? null,
        ];

        $after = [
            'branch_name_en'    => $data['title_en'],
            'business_name_en'  => $businessName,
            'brand_summary_en'  => $data['summary_en'],
            'primary_category_id' => $data['category_id'],
            'area_id'           => $data['area_id'],
            'offer_type'        => $data['offer_type'],
            'price_amount'      => $data['price_amount'],
            'price_currency'    => $data['price_currency'],
            'price_period'      => $data['price_period'],
            'price_negotiable'  => $data['price_negotiable'],
            'available_from'    => $data['available_from'],
            'expires_at'        => $data['expires_at'],
            'bedrooms'          => $data['bedrooms'],
            'bathrooms'         => $data['bathrooms'],
            'size_sqm'          => $data['size_sqm'],
            'furnishing'        => $data['furnishing'],
            'vehicle_year'      => $data['vehicle_year'],
            'mileage_km'        => $data['mileage_km'],
            'transmission'      => $data['transmission'],
            'fuel_type'         => $data['fuel_type'],
            'item_condition'    => $data['item_condition'],
            'address_line_en'   => $data['address_en'],
            'landmark_notes_en' => $data['landmark_notes_en'],
            'phone_primary'     => $data['phone_primary'],
            'opening_hours_status' => $hours,
        ];

        $changedKeys = [];
        foreach ($after as $key => $value) {
            if ($norm($value) !== $norm($before[$key] ?? null)) $changedKeys[] = $key;
        }
        if ($changedKeys === []) {
            return ['ok' => true, 'changed' => false, 'reverification_required' => false];
        }

        $publication = (string) ($branch['publication_status'] ?? 'DRAFT');
        $wasLive = in_array($publication, ['PUBLISHED', 'TEMPORARILY_CLOSED'], true);
        $newStatus = $wasLive ? 'PENDING_QC' : $publication;
        $businessRenamed = $norm($after['business_name_en']) !== $norm($before['business_name_en']);

        $pdo = Database::pdo();
        try {
            $pdo->beginTransaction();

            $pdo->prepare(
                'UPDATE businesses SET name_en=:name, brand_summary_en=:summary, primary_category_id=:category,
                        updated_by_staff_id=:staff, updated_at=CURRENT_TIMESTAMP WHERE id=:id'
            )->execute([
                ':name' => $businessName,
                ':summary' => $data['summary_en'],
                ':category' => $data['category_id'],
                ':staff' => $staffId,
                ':id' => $businessId,
            ]);

            $pdo->prepare(
                'UPDATE branches SET branch_name_en=:title, area_id=:area, sub_city_en=:sub_city,
                        address_line_en=:address, landmark_notes_en=:landmark, phone_primary=:phone,
                        opening_hours_status=:hours, offer_type=:offer, price_amount=:price,
                        price_currency=:currency, price_period=:period, price_negotiable=:negotiable,
                        available_from=:available_from, expires_at=:expires_at,
                        bedrooms=:bedrooms, bathrooms=:bathrooms, size_sqm=:size_sqm, furnishing=:furnishing,
                        vehicle_year=:vehicle_year, mileage_km=:mileage, transmission=:transmission,
                        fuel_type=:fuel, item_condition=:item_condition,
                        publication_status=:status, is_verified=:verified, updated_at=CURRENT_TIMESTAMP
                 WHERE id=:id'
            )->execute([
                ':title' => $data['title_en'],
                ':area' => $data['area_id'],
                ':sub_city' => $data['sub_city_en'],
                ':address' => $data['address_en'],
                ':landmark' => $data['landmark_notes_en'],
                ':phone' => $data['phone_primary'],
                ':hours' => $hours,
                ':offer' => $data['offer_type'],
                ':price' => $data['price_amount'],
                ':currency' => $data['price_currency'],
                ':period' => $data['price_period'],
                ':negotiable' => $data['price_negotiable'],
                ':available_from' => $data['available_from'],
                ':expires_at' => $data['expires_at'],
                ':bedrooms' => $data['bedrooms'],
                ':bathrooms' => $data['bathrooms'],
                ':size_sqm' => $data['size_sqm'],
                ':furnishing' => $data['furnishing'],
                ':vehicle_year' => $data['vehicle_year'],
                ':mileage' => $data['mileage_km'],
                ':transmission' => $data['transmission'],
                ':fuel' => $data['fuel_type'],
                ':item_condition' => $data['item_condition'],
                ':status' => $newStatus,
                ':verified' => $wasLive ? 0 : (int) ($branch['is_verified'] ?? 0),
                ':id' => $branchId,
            ]);

            if ($businessRenamed) {
                $pdo->prepare(
                    "UPDATE branches SET publication_status='PENDING_QC', is_verified=0, updated_at=CURRENT_TIMESTAMP
                     WHERE business_id=:business AND id <> :id AND publication_status IN ('PUBLISHED','TEMPORARILY_CLOSED')"
                )->execute([':business' => $businessId, ':id' => $branchId]);
            }

            if ($wasLive || $businessRenamed) {
                $public = $pdo->prepare("SELECT COUNT(*) FROM branches WHERE business_id=:id AND publication_status IN ('PUBLISHED','TEMPORARILY_CLOSED')");
                $public->execute([':id' => $businessId]);
                $businessStatus = (int) $public->fetchColumn() > 0 ? 'PUBLISHED' : 'DRAFT';
                $pdo->prepare('UPDATE businesses SET lifecycle_status=:status WHERE id=:id')
                    ->execute([':status' => $businessStatus, ':id' => $businessId]);
            }

            $note = $wasLive
                ? 'Details corrected; the listing was removed from public discovery and returned to QC.'
                : 'Draft details corrected.';

            $this->audit->logStaffAction(
                $staffId,
                'LISTING_DETAILS_CORRECTED',
                'branch',
                $branchId,
                array_intersect_key($before, array_flip($changedKeys)),
                array_intersect_key($after, array_flip($changedKeys)),
                $note
            );

            $this->history->append(
                $branchId,
                ListingHistoryRepository::EVENT_DETAILS_CORRECTED,
                ['publication' => $publication, 'availability' => (string) ($branch['availability_status'] ?? 'AVAILABLE')],
                ['publication' => $newStatus, 'availability' => (string) ($branch['availability_status'] ?? 'AVAILABLE')],
                'STAFF',
                $staffId,
                null,
                $note . ' Fields: ' . implode(', ', $changedKeys) . '.',
                $data['price_amount'],
                $data['price_currency']
            );

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Listing correction failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'The correction could not be saved. No partial change was retained.'];
        }

        try { Cache::invalidateTags(['branches', 'businesses', 'categories', 'areas', 'campaigns']); } catch (Throwable $e) { error_log('Listing correction cache invalidation failed: ' . $e->getMessage()); }

        return ['ok' => true, 'changed' => true, 'reverification_required' => $wasLive];
    }

    /**
     * Move a listing along the inventory axis: reserve, sell, rent, withdraw or
     * re-open. Every change is recorded on the listing timeline and in the audit
     * log, and a closed listing is always removed from public discovery.
     *
     * @param array{reason_code?:mixed,notes?:mixed,final_price_amount?:mixed,final_price_currency?:mixed} $input
     * @return array{ok:bool,error?:string,message?:string}
     */
    public function changeAvailability(int $branchId, string $target, array $input, int $staffId): array
    {
        $branch = $this->branches->findByIdForStaff($branchId);
        if ($branch === null) return ['ok' => false, 'error' => 'Listing not found.'];

        $from = strtoupper(trim((string) ($branch['availability_status'] ?? 'AVAILABLE'))) ?: 'AVAILABLE';
        $target = strtoupper(trim($target));
        $evaluation = ListingClosurePolicy::evaluate($from, $target, $input);
        if (!$evaluation['allowed']) return ['ok' => false, 'error' => (string) $evaluation['error']];

        $publication = (string) ($branch['publication_status'] ?? 'DRAFT');
        $isVerified = !empty($branch['is_verified']);

        if (ListingClosurePolicy::forcesUnpublish($target)) {
            $publication = 'UNPUBLISHED';
            $isVerified = false;
        } elseif ($target === 'AVAILABLE' && $from !== 'RESERVED') {
            // Re-opened inventory must pass quality control again before it is advertised.
            $publication = 'PENDING_QC';
            $isVerified = false;
        }

        $closure = [
            'reason_code'    => $evaluation['reason_code'] ?? null,
            'notes'          => $evaluation['notes'] ?? null,
            'final_price'    => $evaluation['final_price'] ?? null,
            'final_currency' => $evaluation['final_currency'] ?? null,
        ];

        $pdo = Database::pdo();
        try {
            $pdo->beginTransaction();
            $updated = $this->branches->updateAvailability(
                $branchId,
                $from,
                $target,
                $publication,
                $isVerified,
                $closure,
                $staffId
            );
            if (!$updated) {
                throw new \RuntimeException('The listing inventory state changed before this action completed.');
            }

            $this->history->append(
                $branchId,
                $this->availabilityEvent($target, $from),
                ['publication' => (string) ($branch['publication_status'] ?? ''), 'availability' => $from],
                ['publication' => $publication, 'availability' => $target],
                'STAFF',
                $staffId,
                $closure['reason_code'],
                $closure['notes'],
                $closure['final_price'],
                $closure['final_currency']
            );

            $this->audit->logStaffAction(
                $staffId,
                'LISTING_AVAILABILITY_' . $target,
                'branch',
                $branchId,
                ['availability_status' => $from, 'publication_status' => (string) ($branch['publication_status'] ?? '')],
                [
                    'availability_status' => $target,
                    'publication_status'  => $publication,
                    'final_price'         => $closure['final_price'],
                    'final_currency'      => $closure['final_currency'],
                    'reason_code'         => $closure['reason_code'],
                ],
                $closure['notes']
            );
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Listing availability change failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'The listing could not be updated. Refresh and try again.'];
        }

        try {
            Cache::invalidateTags(['branches', 'businesses', 'categories', 'areas', 'campaigns', 'reviews']);
        } catch (Throwable $e) {
            error_log('Listing availability cache invalidation failed: ' . $e->getMessage());
        }

        return ['ok' => true, 'message' => $this->availabilityMessage($target, $from)];
    }

    /** @param array{reason_code?:mixed,notes?:mixed,final_price_amount?:mixed,final_price_currency?:mixed} $input */
    public function finalize(int $branchId, string $target, array $input, int $staffId): array
    {
        if (!in_array(strtoupper(trim($target)), ['SOLD', 'RENTED'], true)) {
            return ['ok' => false, 'error' => 'A listing is concluded as sold or rented.'];
        }
        return $this->changeAvailability($branchId, $target, $input, $staffId);
    }

    private function availabilityEvent(string $target, string $from): string
    {
        return match ($target) {
            'RESERVED'  => ListingHistoryRepository::EVENT_RESERVED,
            'SOLD'      => ListingHistoryRepository::EVENT_SOLD,
            'RENTED'    => ListingHistoryRepository::EVENT_RENTED,
            'WITHDRAWN' => ListingHistoryRepository::EVENT_WITHDRAWN,
            'AVAILABLE' => $from === 'RESERVED'
                ? ListingHistoryRepository::EVENT_RESERVATION_LIFTED
                : ListingHistoryRepository::EVENT_RELISTED,
            default     => 'AVAILABILITY_CHANGED',
        };
    }

    private function availabilityMessage(string $target, string $from): string
    {
        return match ($target) {
            'RESERVED'  => 'Listing marked as reserved.',
            'SOLD'      => 'Listing recorded as sold and removed from public discovery. The record is retained.',
            'RENTED'    => 'Listing recorded as rented and removed from public discovery. The record is retained.',
            'WITHDRAWN' => 'Listing withdrawn and removed from public discovery. The record is retained.',
            'AVAILABLE' => $from === 'RESERVED'
                ? 'Reservation lifted; the listing is available again.'
                : 'Listing re-opened and queued for quality control before it is advertised again.',
            default     => 'Listing inventory updated.',
        };
    }

    private function publicationEvent(string $target): string
    {
        return match ($target) {
            'PENDING_QC'         => ListingHistoryRepository::EVENT_QC_SUBMITTED,
            'PERMANENTLY_CLOSED' => ListingHistoryRepository::EVENT_UNPUBLISHED,
            'UNPUBLISHED'        => ListingHistoryRepository::EVENT_UNPUBLISHED,
            'DRAFT'              => ListingHistoryRepository::EVENT_QC_RETURNED,
            default              => 'PUBLICATION_CHANGED',
        };
    }
}
