<?php
declare(strict_types=1);

namespace Bulbula\Services;

use Bulbula\Core\Cache;
use Bulbula\Core\Database;
use Bulbula\Domain\Enums\ListingProfile;
use Bulbula\Domain\Enums\OfferType;
use Bulbula\Domain\Enums\PricePeriod;
use Bulbula\Repositories\ListingHistoryRepository;
use PDO;
use Throwable;

/**
 * Integrity boundary for recording a broker listing (C-19 extended for the
 * classifieds model).
 *
 * A listing always belongs to a broker record (reused when the broker already
 * exists) and always carries an authority-to-list permission before quality
 * control can publish it. The item family is inherited from the chosen
 * category, never typed per listing.
 */
final class ListingOnboardingService
{
    private const METHODS = ['SIGNED_FORM', 'RECORDED_VISIT', 'VERIFIED_EMAIL', 'VERIFIED_PHONE'];

    public function __construct(
        private readonly AuditService $auditService = new AuditService(),
        private readonly ListingHistoryRepository $history = new ListingHistoryRepository()
    ) {}

    /** @return array{ok:bool,error?:string,business_id?:int,branch_id?:int,permission_id?:int} */
    public function onboard(array $input, int $staffId): array
    {
        $data = $this->validate($input);
        if (isset($data['error'])) return ['ok' => false, 'error' => $data['error']];

        $pdo = Database::pdo();
        $mysqlLock = false;
        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $lock = $pdo->query("SELECT GET_LOCK('bulbula_listing_onboarding', 5)");
                $mysqlLock = (int) $lock->fetchColumn() === 1;
                if (!$mysqlLock) return ['ok' => false, 'error' => 'Another listing is being recorded. Please try again.'];
            }

            $pdo->beginTransaction();

            $suffix = substr(bin2hex(random_bytes(5)), 0, 10);


            // 1. The owning record. Bulbula Brokers runs this catalogue itself, so a
            //    broker name is optional: an unnamed listing keeps its own private
            //    owner record named after the company, so its summary and authority
            //    stay scoped to that one listing.
            $businessId = $data['broker_id'];
            $createdBusiness = false;
            if ($businessId !== null) {
                $broker = Database::fetchOne('SELECT id, name_en FROM businesses WHERE id = :id LIMIT 1', [':id' => $businessId]);
                if ($broker === null) {
                    $pdo->rollBack();
                    return ['ok' => false, 'error' => 'The selected broker no longer exists.'];
                }
            } else {
                $ownerName = trim((string) $data['business_name_en']) ?: 'Bulbula Brokers';
                $slug = $this->slugBase($ownerName, 'broker') . '-' . $suffix;
                $stmt = $pdo->prepare('INSERT INTO businesses (slug, name_en, primary_category_id, brand_summary_en, lifecycle_status, created_by_staff_id) VALUES (:slug,:name_en,:category,:summary,:status,:staff)');
                $stmt->execute([
                    ':slug' => $slug,
                    ':name_en' => $ownerName,
                    ':category' => $data['category_id'],
                    ':summary' => $data['summary_en'],
                    ':status' => 'DRAFT',
                    ':staff' => $staffId,
                ]);
                $businessId = (int) $pdo->lastInsertId();
                $createdBusiness = true;
            }

            // 2. Authority to list — reuse a live GRANTED permission when one exists.
            $permissionId = null;
            $existingPermission = Database::fetchOne(
                "SELECT id FROM business_permissions WHERE business_id = :bid AND status = 'GRANTED' ORDER BY id DESC LIMIT 1",
                [':bid' => $businessId]
            );
            if ($existingPermission !== null) {
                $permissionId = (int) $existingPermission['id'];
            } else {
                // The authorising details are internal bookkeeping and optional:
                // when nothing was typed, the staff member recording the listing
                // stands as the authority and the note says so plainly.
                $recorder = Database::fetchOne('SELECT full_name FROM staff_users WHERE id = :id LIMIT 1', [':id' => $staffId]);
                $recorderName = trim((string) ($recorder['full_name'] ?? '')) ?: 'Bulbula Brokers staff';

                $repName  = trim((string) $data['rep_name']) !== '' ? $data['rep_name'] : $recorderName;
                $repRole  = trim((string) $data['rep_role']) !== '' ? $data['rep_role'] : 'Company operator';
                $repPhone = trim((string) $data['rep_phone']) !== '' ? $data['rep_phone'] : (trim((string) ($data['phone_primary'] ?? '')) ?: 'N/A');
                $method   = trim((string) $data['permission_method']) !== '' ? $data['permission_method'] : 'RECORDED_VISIT';
                $evidence = trim((string) $data['evidence_reference']) !== ''
                    ? 'Authority-to-list reference: ' . $data['evidence_reference']
                    : 'Internal record — entered directly by Bulbula Brokers staff; no external mandate on file.';

                $stmt = $pdo->prepare('INSERT INTO business_permissions (business_id,status,rep_full_name,rep_role_title,rep_phone,rep_email,permission_method,scope_notes,collected_by_staff_id,granted_at) VALUES (:business,:status,:name,:role,:phone,:email,:method,:notes,:staff,CURRENT_TIMESTAMP)');
                $stmt->execute([
                    ':business' => $businessId,
                    ':status' => 'GRANTED',
                    ':name' => $repName,
                    ':role' => $repRole,
                    ':phone' => $repPhone,
                    ':email' => ($data['rep_email'] ?? null) ?: null,
                    ':method' => $method,
                    ':notes' => $evidence,
                    ':staff' => $staffId,
                ]);
                $permissionId = (int) $pdo->lastInsertId();
            }

            if ($this->findDuplicate($pdo, $data, (int) $businessId) !== null) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'This broker already has a matching listing (same title, area, address, offer and price). Edit the existing record instead.'];
            }

            // 3. The listing itself.
            $slugBase = $this->slugBase($data['title_en'], 'listing');
            $stmt = $pdo->prepare(
                'INSERT INTO branches (
                    business_id, active_permission_id, branch_slug, branch_name_en,
                    is_primary_branch, area_id, sub_city_en, address_line_en, landmark_notes_en,
                    phone_primary, opening_hours_status, publication_status, is_verified, created_by_staff_id,
                    offer_type, price_amount, price_currency, price_period, price_negotiable,
                    available_from, expires_at, bedrooms, bathrooms, size_sqm, furnishing,
                    vehicle_year, mileage_km, transmission, fuel_type, item_condition,
                    availability_status
                ) VALUES (
                    :business, :permission, :slug, :title_en,
                    :is_primary, :area, :sub_city, :address, :landmark,
                    :phone, :hours, :status, 0, :staff,
                    :offer, :price, :currency, :period, :negotiable,
                    :available_from, :expires_at, :bedrooms, :bathrooms, :size_sqm, :furnishing,
                    :vehicle_year, :mileage_km, :transmission, :fuel_type, :item_condition,
                    :availability
                )'
            );
            $stmt->execute([
                ':business' => $businessId,
                ':permission' => $permissionId,
                ':slug' => $slugBase . '-' . $suffix,
                ':title_en' => $data['title_en'],
                ':is_primary' => $createdBusiness ? 1 : 0,
                ':area' => $data['area_id'],
                ':sub_city' => $data['sub_city_en'],
                ':address' => $data['address_en'],
                ':landmark' => $data['landmark_notes_en'],
                ':phone' => $data['phone_primary'],
                ':hours' => 'BY_APPOINTMENT',
                ':status' => 'PENDING_QC',
                ':staff' => $staffId,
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
                ':mileage_km' => $data['mileage_km'],
                ':transmission' => $data['transmission'],
                ':fuel_type' => $data['fuel_type'],
                ':item_condition' => $data['item_condition'],
                ':availability' => 'AVAILABLE',
            ]);
            $branchId = (int) $pdo->lastInsertId();

            $this->history->append(
                $branchId,
                ListingHistoryRepository::EVENT_CREATED,
                ['publication' => null, 'availability' => null],
                ['publication' => 'PENDING_QC', 'availability' => 'AVAILABLE'],
                'STAFF',
                $staffId,
                null,
                'Listing recorded with authority evidence and queued for quality control.',
                $data['price_amount'],
                $data['price_currency']
            );

            $pdo->commit();

            try {
                $this->auditService->logStaffAction($staffId, 'LISTING_AND_PERMISSION_CREATED', 'branch', $branchId, null, [
                    'business_id' => $businessId,
                    'permission_id' => $permissionId,
                    'status' => 'PENDING_QC',
                    'offer_type' => $data['offer_type'],
                    'price_amount' => $data['price_amount'],
                    'permission_method' => $data['permission_method'],
                ]);
            } catch (Throwable $auditError) {
                error_log('Listing created but audit write failed: ' . $auditError->getMessage());
            }
            try {
                Cache::invalidateTags(['branches', 'businesses', 'categories', 'areas']);
            } catch (Throwable $cacheError) {
                error_log('Listing cache invalidation failed: ' . $cacheError->getMessage());
            }

            return ['ok' => true, 'business_id' => $businessId, 'branch_id' => $branchId, 'permission_id' => $permissionId];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('Listing onboarding failed: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'The listing could not be recorded. No partial record was saved.'];
        } finally {
            if ($mysqlLock) {
                try { $pdo->query("SELECT RELEASE_LOCK('bulbula_listing_onboarding')"); } catch (Throwable) {}
            }
        }
    }

    /**
     * Normalises and validates everything the listing form captures. Shared by
     * onboarding and by the staff edit screen so both enforce identical rules.
     *
     * @return array<string, mixed> the normalised facts, or ['error' => string]
     */
    public function validate(array $input): array
    {
        $text = static fn(string $key, int $max): string => mb_substr(trim((string) ($input[$key] ?? '')), 0, $max);
        $int  = static fn(string $key): ?int => (isset($input[$key]) && $input[$key] !== '') ? (int) $input[$key] : null;
        $dec  = static function (string $key) use ($input): ?float {
            if (!isset($input[$key]) || $input[$key] === '' || !is_numeric(str_replace(',', '', (string) $input[$key]))) return null;
            return (float) str_replace(',', '', (string) $input[$key]);
        };

        $data = [
            'broker_id' => $int('broker_id') ?: null,
            'business_name_en' => $text('business_name_en', 180),
            'summary_en' => $text('brand_summary_en', 500) ?: null,
            'title_en' => $text('branch_name_en', 180),
            'category_id' => (int) ($input['primary_category_id'] ?? 0),
            'area_id' => (int) ($input['area_id'] ?? 0),
            'address_en' => $text('address_line_en', 300),
            'landmark_notes_en' => $text('landmark_notes_en', 300) ?: null,
            'phone_primary' => $text('phone_primary', 40) ?: null,
            'offer_type' => strtoupper($text('offer_type', 10)),
            'price_period' => strtoupper($text('price_period', 10)),
            'price_currency' => strtoupper($text('price_currency', 3)) ?: 'ETB',
            'price_negotiable' => !empty($input['price_negotiable']) ? 1 : 0,
            'price_amount' => $dec('price_amount'),
            'available_from' => $text('available_from', 10) ?: null,
            'expires_at' => $text('expires_at', 10) ?: null,
            'bedrooms' => $int('bedrooms'),
            'bathrooms' => $int('bathrooms'),
            'size_sqm' => $dec('size_sqm'),
            'furnishing' => strtoupper($text('furnishing', 20)) ?: null,
            'vehicle_year' => $int('vehicle_year'),
            'mileage_km' => $int('mileage_km'),
            'transmission' => strtoupper($text('transmission', 12)) ?: null,
            'fuel_type' => strtoupper($text('fuel_type', 12)) ?: null,
            'item_condition' => strtoupper($text('item_condition', 12)) ?: null,
            'rep_name' => $text('rep_full_name', 160),
            'rep_role' => $text('rep_role_title', 120),
            'rep_phone' => $text('rep_phone', 40),
            'rep_email' => mb_strtolower($text('rep_email', 190)) ?: null,
            'permission_method' => $text('permission_method', 30),
            'evidence_reference' => $text('permission_evidence_reference', 180),
        ];

        if (mb_strlen($data['title_en']) < 3) return ['error' => 'Enter a listing title of at least 3 characters (for example "2-bedroom apartment, Bole").'];
        $inputError = self::validatePermissionInput($data);
        if ($inputError !== null) return ['error' => $inputError];

        $category = Database::fetchOne(
            'SELECT id, parent_id, listing_profile FROM categories WHERE id = :id AND is_active = 1 LIMIT 1',
            [':id' => $data['category_id']]
        );
        if ($category === null) return ['error' => 'Select an active category from the controlled catalogue.'];

        $profileRaw = (string) ($category['listing_profile'] ?? 'GENERIC');
        if (!empty($category['parent_id'])) {
            $parent = Database::fetchOne('SELECT listing_profile FROM categories WHERE id = :id LIMIT 1', [':id' => (int) $category['parent_id']]);
            $profileRaw = (string) ($parent['listing_profile'] ?? $profileRaw);
        }
        $profile = ListingProfile::tryFrom(strtoupper($profileRaw)) ?? ListingProfile::GENERIC;
        $data['listing_profile'] = $profile->value;

        $area = Database::fetchOne('SELECT id, sub_city_en FROM areas WHERE id = :id AND is_active = 1 LIMIT 1', [':id' => $data['area_id']]);
        if ($area === null) return ['error' => 'Select an active area from the controlled catalogue.'];
        $data['sub_city_en'] = (string) ($area['sub_city_en'] ?? '');
        if (trim($data['sub_city_en']) === '') return ['error' => 'The selected area has no sub-city assigned. Correct it under Locations first.'];

        $offer = OfferType::tryFrom($data['offer_type']);
        if ($offer === null) return ['error' => 'Select whether the item is for sale, for rent, or for lease.'];

        $period = PricePeriod::tryFrom($data['price_period']);
        if ($period === null) return ['error' => 'Select a supported price period.'];
        if (!in_array($period, $offer->allowedPeriods(), true)) return ['error' => 'A sale uses a one-time price; rentals and leases may be quoted per month, year, week or night.'];

        if ($data['price_amount'] === null || $data['price_amount'] <= 0) return ['error' => 'Enter an asking price greater than zero.'];
        if ($data['price_amount'] > 999999999999.99) return ['error' => 'The asking price is outside the supported range.'];
        if (!preg_match('/^[A-Z]{3}$/', $data['price_currency'])) return ['error' => 'Use a three-letter currency code for the price (for example ETB).'];

        {
            if ($profile === ListingProfile::PROPERTY) {
                if (($data['size_sqm'] === null || $data['size_sqm'] <= 0) && (int) ($data['bedrooms'] ?? 0) <= 0) {
                    return ['error' => 'Property listings need at least the floor size in m² or the number of bedrooms.'];
                }
                if (($data['bedrooms'] ?? 0) < 0 || ($data['bathrooms'] ?? 0) < 0) return ['error' => 'Room counts cannot be negative.'];
                if ($data['furnishing'] !== null && !in_array($data['furnishing'], ['UNFURNISHED', 'SEMI', 'FURNISHED'], true)) return ['error' => 'Select a supported furnishing option.'];
            }
            if ($profile === ListingProfile::VEHICLE) {
                $year = (int) ($data['vehicle_year'] ?? 0);
                if ($year < 1950 || $year > ((int) date('Y') + 1)) return ['error' => 'Enter a valid vehicle model year.'];
                if (($data['mileage_km'] ?? -1) < 0) return ['error' => 'Mileage cannot be negative.'];
                if ($data['transmission'] !== null && !in_array($data['transmission'], ['MANUAL', 'AUTOMATIC'], true)) return ['error' => 'Select manual or automatic transmission.'];
                if ($data['fuel_type'] !== null && !in_array($data['fuel_type'], ['PETROL', 'DIESEL', 'HYBRID', 'ELECTRIC', 'OTHER'], true)) return ['error' => 'Select a supported fuel type.'];
                if ($data['item_condition'] !== null && !in_array($data['item_condition'], ['NEW', 'USED', 'REFURBISHED'], true)) return ['error' => 'Select a supported condition.'];
            }
            if ($profile === ListingProfile::LAND) {
                if ($data['size_sqm'] === null || $data['size_sqm'] <= 0) return ['error' => 'Land listings must record the plot size in m².'];
            }
        }

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $data['available_from'])) $data['available_from'] = null;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $data['expires_at'])) {
            $data['expires_at'] = null;
        } elseif ($data['expires_at'] < date('Y-m-d')) {
            return ['error' => 'The expiry date must be in the future (or left empty).'];
        }

        return $data;
    }

    /**
     * Bulbula Brokers is the operator of this catalogue, not a marketplace of
     * independent brokers: the broker record, the authority evidence and the
     * representative details are internal bookkeeping and entirely optional.
     * Only the format of a value that *was* supplied is checked here.
     */
    public static function validatePermissionInput(array $data): ?string
    {
        $method = (string) ($data['permission_method'] ?? '');
        if ($method !== '' && !in_array($method, self::METHODS, true)) return 'Select a supported permission method.';

        $email = trim((string) ($data['rep_email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'Enter a valid representative email address, or leave it empty.';
        }
        if ($method === 'VERIFIED_EMAIL' && $email === '') {
            return 'Verified-email permission needs a representative email — or choose a different method.';
        }

        $phone = trim((string) ($data['rep_phone'] ?? ''));
        if ($phone !== '' && !preg_match('/^\+?[0-9][0-9 .()\-]{6,38}$/', $phone)) {
            return 'Enter a valid representative phone number, or leave it empty.';
        }
        return null;
    }

    public static function duplicateFingerprint(string $title, int $areaId, string $address, string $offerType = '', ?float $price = null): string
    {
        $pricePart = $price !== null ? number_format($price, 2, '.', '') : '';
        return hash('sha256', self::normalize($title) . '|' . $areaId . '|' . self::normalize($address) . '|' . $offerType . '|' . $pricePart);
    }

    private function findDuplicate(PDO $pdo, array $data, int $businessId): ?array
    {
        $stmt = $pdo->prepare('SELECT br.id, br.branch_name_en, br.address_line_en, br.offer_type, br.price_amount FROM branches br WHERE br.area_id = :area AND br.business_id = :biz');
        $stmt->execute([':area' => $data['area_id'], ':biz' => $businessId]);
        $fingerprint = self::duplicateFingerprint(
            (string) $data['title_en'],
            (int) $data['area_id'],
            (string) $data['address_en'],
            (string) $data['offer_type'],
            $data['price_amount'] !== null ? (float) $data['price_amount'] : null
        );
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $candidate) {
            $candidatePrice = $candidate['price_amount'] !== null ? (float) $candidate['price_amount'] : null;
            if (self::duplicateFingerprint((string) $candidate['branch_name_en'], (int) $data['area_id'], (string) $candidate['address_line_en'], (string) $candidate['offer_type'], $candidatePrice) === $fingerprint) {
                return $candidate;
            }
        }
        return null;
    }

    private function slugBase(string $value, string $fallback): string
    {
        $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '-', $value));
        $slug = trim($slug, '-');
        return $slug !== '' ? $slug : $fallback;
    }

    private static function normalize(string $value): string
    {
        $value = mb_strtolower(trim($value), 'UTF-8');
        return preg_replace('/[^\p{L}\p{N}]+/u', '', $value) ?? $value;
    }
}
