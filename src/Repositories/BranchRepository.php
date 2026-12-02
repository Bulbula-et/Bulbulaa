<?php
declare(strict_types=1);

namespace Bulbula\Repositories;

use Bulbula\Core\Cache;
use Bulbula\Core\Database;
use Bulbula\Domain\Policies\ListingClosurePolicy;
use Bulbula\Domain\ValueObjects\Coordinates;

/**
 * Physical Branch Repository (Page 3, C-01..C-12, C-19..C-22).
 * Handles all discovery queries with smart tag-based caching and non-persistent PDO.
 */
final class BranchRepository
{
    /**
     * %CATEGORY_IMAGE% is resolved by publicSelect() once the schema allows it.
     *
     * The cover-image subquery deliberately prefers branch-specific media by
     * sorting on m.branch_id IS NULL (business-wide rows last) instead of
     * (m.branch_id = br.id) DESC: SQLite refuses to prepare a correlated
     * subquery whose ORDER BY references the outer query, which took the whole
     * catalogue down in the SQLite path (BranchQueryTest).
     */
    private const BASE_PUBLIC_SELECT = "
        SELECT
            br.id AS branch_id,
            br.business_id,
            br.active_permission_id,
            br.branch_slug,
            br.branch_name_en,
            br.branch_name_am,
            br.is_primary_branch,
            br.area_id,
            br.sub_city_en,
            br.address_line_en,
            br.landmark_notes_en,
            br.latitude,
            br.longitude,
            br.phone_primary,
            br.phone_secondary,
            br.branch_email,
            br.opening_hours_status,
            br.opening_hours_json,
            br.services_products_json,
            br.offer_type,
            br.price_amount,
            br.price_currency,
            br.price_period,
            br.price_negotiable,
            br.available_from,
            br.expires_at,
            br.attributes_json,
            br.bedrooms,
            br.bathrooms,
            br.size_sqm,
            br.furnishing,
            br.vehicle_year,
            br.mileage_km,
            br.transmission,
            br.fuel_type,
            br.item_condition,
            br.availability_status,
            br.reserved_at,
            br.closed_at,
            br.closed_by_staff_id,
            br.close_reason_code,
            br.close_notes,
            br.final_price_amount,
            br.final_price_currency,
            br.publication_status,
            br.is_verified,
            br.last_verified_at,
            br.published_at,
            br.published_rating_avg,
            br.published_review_count,
            bz.slug AS business_slug,
            bz.name_en AS business_name_en,
            bz.name_am AS business_name_am,
            bz.brand_summary_en,
            bz.brand_description_en,
            bz.website_url,
            bz.primary_category_id,
            c.slug AS primary_category_slug,
            c.name_en AS primary_category_name_en,
            c.name_am AS primary_category_name_am,
            c.icon_key AS primary_category_icon,
            %CATEGORY_IMAGE%,
            c.listing_profile AS listing_profile,
            a.slug AS area_slug,
            a.name_en AS area_name_en,
            a.name_am AS area_name_am,
            (
                SELECT m.file_path
                FROM media_assets m
                WHERE m.is_active = 1
                  AND (m.branch_id = br.id OR (m.branch_id IS NULL AND m.business_id = br.business_id))
                ORDER BY (m.branch_id IS NULL) ASC, (m.media_type = 'COVER') DESC, m.display_order ASC, m.id ASC
                LIMIT 1
            ) AS cover_image_url
        FROM branches br
        INNER JOIN businesses bz ON bz.id = br.business_id
        INNER JOIN categories c ON c.id = bz.primary_category_id
        INNER JOIN areas a ON a.id = br.area_id
    ";

    /**
     * The shared branch select, with the category cover image included only when
     * the categories.image_path column exists. A database that has not run the
     * latest migration therefore keeps working — it simply gets NULL there.
     */
    private static function publicSelect(): string
    {
        static $sql = null;
        if ($sql !== null) return $sql;

        $column = Database::columnExists('categories', 'image_path')
            ? 'c.image_path AS primary_category_image'
            : 'NULL AS primary_category_image';

        return $sql = str_replace('%CATEGORY_IMAGE%', $column, self::BASE_PUBLIC_SELECT);
    }

    /**
     * Publicly discoverable inventory: published, still transactable, not expired.
     * SOLD / RENTED / WITHDRAWN / EXPIRED records are deliberately excluded —
     * they remain in the console and on their direct-link tombstone only.
     */
    public static function activeListingSql(string $alias = 'br'): string
    {
        return "({$alias}.publication_status = 'PUBLISHED'
                 AND {$alias}.availability_status IN ('AVAILABLE','RESERVED')
                 AND ({$alias}.expires_at IS NULL OR {$alias}.expires_at > CURRENT_TIMESTAMP))";
    }

    /** Published or "temporarily closed" listing that is still transactable. */
    public static function liveListingSql(string $alias = 'br'): string
    {
        return "({$alias}.publication_status IN ('PUBLISHED','TEMPORARILY_CLOSED')
                 AND {$alias}.availability_status IN ('AVAILABLE','RESERVED')
                 AND ({$alias}.expires_at IS NULL OR {$alias}.expires_at > CURRENT_TIMESTAMP))";
    }

    /**
     * C-01 Homepage Featured / Verified Listings, optionally per offer type.
     */
    public function listPublishedForHome(int $limit = 9, ?string $offerType = null): array
    {
        $offerType = $offerType !== null ? strtoupper(trim($offerType)) : null;
        $cacheKey = 'branches:home:' . $limit . ':' . ($offerType ?? 'ALL');

        return Cache::remember($cacheKey, 600, ['branches'], function () use ($limit, $offerType): array {
            $conditions = [self::activeListingSql('br')];
            $params = [];
            if ($offerType !== null && $offerType !== '') {
                $conditions[] = 'br.offer_type = :offer_type';
                $params[':offer_type'] = $offerType;
            }
            $sql = self::publicSelect() . '
                WHERE ' . implode(' AND ', $conditions) . '
                ORDER BY br.is_verified DESC, COALESCE(br.published_rating_avg, 0) DESC, br.id ASC
                LIMIT ' . max(1, min(24, $limit));
            return Database::fetchAll($sql, $params);
        });
    }

    /**
     * C-02 Listing search across titles, descriptions, categories, areas and aliases.
     * Organic ordering stays strictly independent of paid sponsorship (C-16).
     *
     * @param array{offer_type?:string,price_min?:mixed,price_max?:mixed,bedrooms?:mixed,sort?:string} $filters
     */
    public function searchOrganic(
        string $query = '',
        ?int $categoryId = null,
        ?int $areaId = null,
        bool $verifiedOnly = false,
        int $limit = 30,
        array $filters = []
    ): array {
        $qNorm     = mb_strtolower(trim($query), 'UTF-8');
        $offerType = strtoupper(trim((string) ($filters['offer_type'] ?? '')));
        $priceMin  = self::numericFilter($filters['price_min'] ?? null);
        $priceMax  = self::numericFilter($filters['price_max'] ?? null);
        $bedrooms  = (int) ($filters['bedrooms'] ?? 0);
        $sort      = strtolower(trim((string) ($filters['sort'] ?? 'organic')));

        $cacheKey = sprintf(
            'branches:search:%s:%d:%d:%d:%d:%s',
            md5($qNorm),
            (int) $categoryId,
            (int) $areaId,
            $verifiedOnly ? 1 : 0,
            $limit,
            md5(json_encode([$offerType, $priceMin, $priceMax, $bedrooms, $sort]) ?: '')
        );

        return Cache::remember($cacheKey, 300, ['branches', 'categories', 'areas'], function () use ($qNorm, $categoryId, $areaId, $verifiedOnly, $limit, $offerType, $priceMin, $priceMax, $bedrooms, $sort): array {
            $conditions = [self::activeListingSql('br')];
            $params = [];

            if ($categoryId !== null && $categoryId > 0) {
                $conditions[] = "(
                    bz.primary_category_id = :cat_id_1
                    OR bz.primary_category_id IN (SELECT sub.id FROM categories sub WHERE sub.parent_id = :cat_id_2)
                    OR EXISTS (SELECT 1 FROM business_secondary_categories bsc WHERE bsc.business_id = bz.id AND bsc.category_id = :cat_id_3)
                )";
                $params[':cat_id_1'] = $categoryId;
                $params[':cat_id_2'] = $categoryId;
                $params[':cat_id_3'] = $categoryId;
            }

            if ($areaId !== null && $areaId > 0) {
                $conditions[] = 'br.area_id = :area_id';
                $params[':area_id'] = $areaId;
            }

            if ($verifiedOnly) {
                $conditions[] = 'br.is_verified = 1';
            }

            if (in_array($offerType, ['SALE', 'RENT', 'LEASE'], true)) {
                $conditions[] = 'br.offer_type = :offer_type';
                $params[':offer_type'] = $offerType;
            }

            if ($priceMin !== null) {
                $conditions[] = 'br.price_amount >= :price_min';
                $params[':price_min'] = $priceMin;
            }

            if ($priceMax !== null) {
                $conditions[] = 'br.price_amount <= :price_max';
                $params[':price_max'] = $priceMax;
            }

            if ($bedrooms > 0) {
                $conditions[] = 'br.bedrooms >= :bedrooms';
                $params[':bedrooms'] = $bedrooms;
            }

            if ($qNorm !== '') {
                $like = '%' . $qNorm . '%';
                $conditions[] = "(
                    LOWER(bz.name_en) LIKE :q1
                    OR LOWER(COALESCE(bz.name_am, '')) LIKE :q2
                    OR LOWER(br.branch_name_en) LIKE :q3
                    OR LOWER(COALESCE(bz.brand_summary_en, '')) LIKE :q4
                    OR LOWER(COALESCE(bz.brand_description_en, '')) LIKE :q5
                    OR LOWER(c.name_en) LIKE :q6
                    OR LOWER(COALESCE(c.name_am, '')) LIKE :q7
                    OR LOWER(a.name_en) LIKE :q8
                    OR LOWER(COALESCE(br.landmark_notes_en, '')) LIKE :q9
                    OR LOWER(COALESCE(br.address_line_en, '')) LIKE :q10
                    OR LOWER(COALESCE(br.attributes_json, '')) LIKE :q11
                    OR EXISTS (
                        SELECT 1 FROM category_aliases ca
                        WHERE (ca.category_id = bz.primary_category_id
                               OR ca.category_id IN (SELECT bsc2.category_id FROM business_secondary_categories bsc2 WHERE bsc2.business_id = bz.id))
                          AND LOWER(ca.alias_term) LIKE :q12
                    )
                    OR EXISTS (
                        SELECT 1 FROM area_aliases aa
                        WHERE aa.area_id = br.area_id AND LOWER(aa.alias_term) LIKE :q13
                    )
                )";
                for ($i = 1; $i <= 13; $i++) {
                    $params[':q' . $i] = $like;
                }
            }

            $orderBy = match ($sort) {
                'price_asc'  => 'CASE WHEN br.price_amount IS NULL THEN 1 ELSE 0 END ASC, br.price_amount ASC, br.id DESC',
                'price_desc' => 'CASE WHEN br.price_amount IS NULL THEN 1 ELSE 0 END ASC, br.price_amount DESC, br.id DESC',
                'newest'     => 'CASE WHEN br.published_at IS NULL THEN 1 ELSE 0 END ASC, br.published_at DESC, br.id DESC',
                'rating'     => 'COALESCE(br.published_rating_avg, 0) DESC, br.published_review_count DESC, br.id DESC',
                default      => 'br.is_verified DESC, COALESCE(br.published_rating_avg, 0) DESC, bz.name_en ASC',
            };

            $safeLimit = max(1, min(60, $limit));
            $sql = self::publicSelect() . "
                WHERE " . implode(' AND ', $conditions) . "
                ORDER BY {$orderBy}
                LIMIT {$safeLimit}
            ";

            return Database::fetchAll($sql, $params);
        });
    }

    private static function numericFilter(mixed $value): ?float
    {
        if ($value === null || $value === '' || !is_numeric(str_replace(',', '', (string) $value))) {
            return null;
        }
        $number = (float) str_replace(',', '', (string) $value);
        return $number >= 0 ? $number : null;
    }

    /**
     * C-03 Search Autocomplete across controlled Categories, Areas, and Published Branches.
     */
    public function autocompleteSuggestions(string $prefix, int $limit = 8): array
    {
        $clean = mb_strtolower(trim($prefix), 'UTF-8');
        if ($clean === '') {
            return [];
        }

        return Cache::remember('autocomplete:' . md5($clean), 300, ['branches', 'categories', 'areas'], function () use ($clean, $limit): array {
            $likePrefix = $clean . '%';
            $likeAny    = '%' . $clean . '%';
            $suggestions = [];

            // 1. Controlled Category / Subcategory matches
            $cats = Database::fetchAll(
                "SELECT DISTINCT c.slug, c.name_en, c.name_am, c.depth_level
                 FROM categories c
                 LEFT JOIN category_aliases ca ON ca.category_id = c.id
                 WHERE c.is_active = 1
                   AND (LOWER(c.name_en) LIKE :p1 OR LOWER(COALESCE(c.name_am, '')) LIKE :p2 OR LOWER(COALESCE(ca.alias_term, '')) LIKE :p3)
                 ORDER BY c.depth_level ASC, c.display_order ASC
                 LIMIT 3",
                [':p1' => $likeAny, ':p2' => $likeAny, ':p3' => $likePrefix]
            );
            foreach ($cats as $cat) {
                $suggestions[] = [
                    'type'     => 'CATEGORY',
                    'label_en' => $cat['name_en'],
                    'label_am' => $cat['name_am'],
                    'url'      => '/c/' . $cat['slug'],
                    'badge'    => ((int) $cat['depth_level'] === 1) ? 'Category' : 'Subcategory',
                ];
            }

            // 2. Controlled Area matches
            $areas = Database::fetchAll(
                "SELECT DISTINCT a.slug, a.name_en, a.name_am, a.sub_city_en
                 FROM areas a
                 LEFT JOIN area_aliases aa ON aa.area_id = a.id
                 WHERE a.is_active = 1
                   AND (LOWER(a.name_en) LIKE :a1 OR LOWER(COALESCE(a.name_am, '')) LIKE :a2 OR LOWER(COALESCE(aa.alias_term, '')) LIKE :a3)
                 LIMIT 2",
                [':a1' => $likeAny, ':a2' => $likeAny, ':a3' => $likePrefix]
            );
            foreach ($areas as $area) {
                $suggestions[] = [
                    'type'     => 'AREA',
                    'label_en' => $area['name_en'] . ' (' . $area['sub_city_en'] . ')',
                    'label_am' => $area['name_am'],
                    'url'      => '/a/' . $area['slug'],
                    'badge'    => 'Local Area',
                ];
            }

            // 3. Live listing matches (title, area, broker)
            $branches = Database::fetchAll(
                "SELECT br.branch_slug, br.branch_name_en, br.branch_name_am, br.offer_type,
                        br.price_amount, br.price_currency, br.price_period,
                        bz.slug AS business_slug, bz.name_en AS business_name_en,
                        a.name_en AS area_name_en, c.name_en AS category_name_en
                 FROM branches br
                 INNER JOIN businesses bz ON bz.id = br.business_id
                 INNER JOIN areas a ON a.id = br.area_id
                 INNER JOIN categories c ON c.id = bz.primary_category_id
                 WHERE " . self::activeListingSql('br') . "
                   AND (LOWER(bz.name_en) LIKE :b1 OR LOWER(br.branch_name_en) LIKE :b2)
                 ORDER BY br.is_verified DESC, br.id DESC
                 LIMIT 5",
                [':b1' => $likeAny, ':b2' => $likeAny]
            );
            foreach ($branches as $br) {
                $price = \Bulbula\Domain\ValueObjects\ListingPrice::fromRow($br);
                $suggestions[] = [
                    'type'     => 'BRANCH',
                    'label_en' => $br['branch_name_en'] . ' — ' . $br['area_name_en'],
                    'label_am' => $br['branch_name_am'],
                    'url'      => '/b/' . $br['business_slug'] . '/' . $br['branch_slug'],
                    'badge'    => $price->amountLabel(),
                ];
            }

            return array_slice($suggestions, 0, $limit);
        });
    }

    /**
     * C-07 Nearby & Distance Discovery using Bounding-Box + PHP Haversine calculation
     * (Compatible with both MySQL 8 and SQLite without requiring PostGIS extensions).
     */
    public function findNearby(Coordinates $visitorCoords, int $radiusMeters = 5000, int $limit = 20): array
    {
        $box = $visitorCoords->boundingBox($radiusMeters);

        $sql = self::publicSelect() . "
            WHERE " . self::activeListingSql('br') . "
              AND br.latitude IS NOT NULL
              AND br.longitude IS NOT NULL
              AND br.latitude BETWEEN :min_lat AND :max_lat
              AND br.longitude BETWEEN :min_lng AND :max_lng
        ";

        $rows = Database::fetchAll($sql, [
            ':min_lat' => $box['min_lat'],
            ':max_lat' => $box['max_lat'],
            ':min_lng' => $box['min_lng'],
            ':max_lng' => $box['max_lng'],
        ]);

        $qualified = [];
        foreach ($rows as $row) {
            $branchCoords = new Coordinates((float) $row['latitude'], (float) $row['longitude']);
            $distMeters   = $visitorCoords->distanceMetersTo($branchCoords);

            if ($distMeters <= $radiusMeters) {
                $row['distance_meters'] = $distMeters;
                $row['distance_label']  = Coordinates::formatDistanceLabel($distMeters);
                $qualified[] = $row;
            }
        }

        usort($qualified, static fn(array $a, array $b): int => $a['distance_meters'] <=> $b['distance_meters']);
        return array_slice($qualified, 0, $limit);
    }

    /**
     * C-08 Full Branch Profile lookup with Business context, Sibling Branches, Secondary Categories, and Permitted Media.
     */
    public function findPublicBranchProfile(string $businessSlug, ?string $branchSlug = null): ?array
    {
        $cacheKey = 'branch:profile:' . $businessSlug . ':' . ($branchSlug ?? 'primary');

        return Cache::remember($cacheKey, 600, ['branches', 'reviews'], function () use ($businessSlug, $branchSlug): ?array {
            $params = [':biz_slug' => $businessSlug];
            $branchFilter = $branchSlug !== null
                ? 'AND br.branch_slug = :br_slug'
                : 'ORDER BY br.is_primary_branch DESC, br.id ASC';

            if ($branchSlug !== null) {
                $params[':br_slug'] = $branchSlug;
            }

            // Live inventory, plus the 200-day direct-link tombstone for closed records.
            $tombstoneCutoff = (new \DateTimeImmutable('now'))
                ->modify('-' . ListingClosurePolicy::PUBLIC_TOMBSTONE_DAYS . ' days')
                ->format('Y-m-d H:i:s');
            $params[':tombstone_cutoff'] = $tombstoneCutoff;
            $sql = self::publicSelect() . "
                WHERE bz.slug = :biz_slug
                  AND (
                        " . self::liveListingSql('br') . "
                        OR (br.availability_status IN ('SOLD','RENTED','WITHDRAWN','EXPIRED')
                            AND br.closed_at IS NOT NULL
                            AND br.closed_at >= :tombstone_cutoff)
                  )
                {$branchFilter}
                LIMIT 1
            ";

            $branch = Database::fetchOne($sql, $params);
            if ($branch === null) {
                return null;
            }

            // Load Secondary Categories (C-04)
            $branch['secondary_categories'] = Database::fetchAll(
                'SELECT c.id, c.slug, c.name_en, c.name_am
                 FROM business_secondary_categories bsc
                 INNER JOIN categories c ON c.id = bsc.category_id
                 WHERE bsc.business_id = :bid AND c.is_active = 1
                 ORDER BY c.display_order ASC',
                [':bid' => $branch['business_id']]
            );

            // Load Sibling Branches under the same Business (C-08 Multi-branch context)
            $branch['sibling_branches'] = Database::fetchAll(
                "SELECT br.id AS branch_id, br.branch_slug, br.branch_name_en, br.branch_name_am,
                        br.is_primary_branch, br.address_line_en, br.phone_primary, br.is_verified,
                        a.name_en AS area_name_en
                 FROM branches br
                 INNER JOIN areas a ON a.id = br.area_id
                 WHERE br.business_id = :bid
                   AND " . self::liveListingSql('br') . "
                 ORDER BY br.is_primary_branch DESC, br.id ASC",
                [':bid' => $branch['business_id']]
            );

            // Load Permitted Media (C-22)
            $branch['media'] = Database::fetchAll(
                'SELECT id, media_type, file_path, alt_text_en, branch_id
                 FROM media_assets
                 WHERE business_id = :bid
                   AND (branch_id IS NULL OR branch_id = :brid)
                   AND is_active = 1
                 ORDER BY display_order ASC, id ASC',
                [
                    ':bid'  => $branch['business_id'],
                    ':brid' => $branch['branch_id'],
                ]
            );

            return $branch;
        });
    }

    public function preparerStaffId(int $branchId): ?int
    {
        $row = Database::fetchOne(
            'SELECT COALESCE(bz.updated_by_staff_id, br.created_by_staff_id) AS preparer_id FROM branches br INNER JOIN businesses bz ON bz.id=br.business_id WHERE br.id=:id LIMIT 1',
            [':id'=>$branchId]
        );
        return $row === null ? null : (int)$row['preparer_id'];
    }

    /** How many listings hang off one owner record. */
    public function countForBusiness(int $businessId): int
    {
        $stmt = Database::pdo()->prepare('SELECT COUNT(*) FROM branches WHERE business_id = :id');
        $stmt->execute([':id' => $businessId]);
        return (int) $stmt->fetchColumn();
    }

    public function findByIdForStaff(int $branchId): ?array
    {
        return Database::fetchOne(
            self::publicSelect() . ' WHERE br.id = :id LIMIT 1',
            [':id' => $branchId]
        );
    }

    /**
     * Staff console register. Supports the working inventory, the sold/rented
     * archive, and free-text lookup by title, broker or area.
     *
     * @param array{availability?:string,offer_type?:string,q?:string,publication?:string} $filters
     */
    public function listAllForStaffConsole(int $limit = 100, array $filters = []): array
    {
        $conditions = [];
        $params = [];

        $availability = strtoupper(trim((string) ($filters['availability'] ?? '')));
        if ($availability === 'ARCHIVED') {
            $conditions[] = "br.availability_status IN ('SOLD','RENTED','WITHDRAWN','EXPIRED')";
        } elseif ($availability === 'ACTIVE') {
            $conditions[] = "br.availability_status IN ('AVAILABLE','RESERVED')";
        } elseif (in_array($availability, ['AVAILABLE', 'RESERVED', 'SOLD', 'RENTED', 'WITHDRAWN', 'EXPIRED'], true)) {
            $conditions[] = 'br.availability_status = :availability';
            $params[':availability'] = $availability;
        }

        $publication = strtoupper(trim((string) ($filters['publication'] ?? '')));
        if (in_array($publication, ['DRAFT', 'PENDING_QC', 'PUBLISHED', 'TEMPORARILY_CLOSED', 'PERMANENTLY_CLOSED', 'UNPUBLISHED'], true)) {
            $conditions[] = 'br.publication_status = :publication';
            $params[':publication'] = $publication;
        }

        $offerType = strtoupper(trim((string) ($filters['offer_type'] ?? '')));
        if (in_array($offerType, ['SALE', 'RENT', 'LEASE'], true)) {
            $conditions[] = 'br.offer_type = :offer_type';
            $params[':offer_type'] = $offerType;
        }

        $q = mb_strtolower(trim((string) ($filters['q'] ?? '')), 'UTF-8');
        if ($q !== '') {
            $conditions[] = '(LOWER(br.branch_name_en) LIKE :q1 OR LOWER(bz.name_en) LIKE :q2 OR LOWER(a.name_en) LIKE :q3)';
            $like = '%' . $q . '%';
            $params[':q1'] = $like;
            $params[':q2'] = $like;
            $params[':q3'] = $like;
        }

        $where = $conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : '';
        $sql = self::publicSelect() . $where . ' ORDER BY br.updated_at DESC, br.id DESC LIMIT ' . max(1, min(250, $limit));
        return Database::fetchAll($sql, $params);
    }

    /** Every live listing for the sitemap (no card-limit clamp). */
    public function listForSitemap(int $limit = 2000): array
    {
        $sql = 'SELECT br.branch_slug, bz.slug AS business_slug
                FROM branches br
                INNER JOIN businesses bz ON bz.id = br.business_id
                WHERE ' . self::activeListingSql('br') . '
                ORDER BY br.id ASC
                LIMIT ' . max(1, min(5000, $limit));
        return Database::fetchAll($sql);
    }

    /** Count inventory by availability scope (ACTIVE / ARCHIVED / a specific state). */
    public function countByAvailabilityScope(string $scope): int
    {
        $scope = strtoupper(trim($scope));
        $sql = 'SELECT COUNT(*) AS total FROM branches br';
        if ($scope === 'ARCHIVED') {
            $sql .= " WHERE br.availability_status IN ('SOLD','RENTED','WITHDRAWN','EXPIRED')";
        } elseif ($scope === 'ACTIVE') {
            $sql .= " WHERE br.availability_status IN ('AVAILABLE','RESERVED')";
        } elseif (in_array($scope, ['AVAILABLE', 'RESERVED', 'SOLD', 'RENTED', 'WITHDRAWN', 'EXPIRED'], true)) {
            $row = Database::fetchOne('SELECT COUNT(*) AS total FROM branches WHERE availability_status = :s', [':s' => $scope]);
            return (int) ($row['total'] ?? 0);
        }
        $row = Database::fetchOne($sql);
        return (int) ($row['total'] ?? 0);
    }

    /**
     * Move a listing along the inventory axis. Publication is changed in the same
     * statement because a closed listing must never stay publicly discoverable.
     *
     * @param array{reason_code?:?string,notes?:?string,final_price?:?float,final_currency?:?string} $closure
     */
    public function updateAvailability(
        int $branchId,
        string $fromAvailability,
        string $toAvailability,
        string $publicationStatus,
        bool $isVerified,
        array $closure,
        int $staffId
    ): bool {
        $sql = 'UPDATE branches
                SET availability_status = :to_avail,
                    publication_status = :publication,
                    is_verified = :verified,
                    reserved_at = CASE WHEN :reserving = 1 THEN CURRENT_TIMESTAMP ELSE reserved_at END,
                    closed_at = CASE WHEN :closing = 1 THEN CURRENT_TIMESTAMP ELSE NULL END,
                    closed_by_staff_id = CASE WHEN :closing_actor = 1 THEN :staff_id ELSE NULL END,
                    close_reason_code = :reason,
                    close_notes = :notes,
                    final_price_amount = :final_price,
                    final_price_currency = :final_currency,
                    updated_at = CURRENT_TIMESTAMP
                WHERE id = :id AND availability_status = :from_avail';

        $affected = Database::execute($sql, [
            ':to_avail'       => $toAvailability,
            ':publication'    => $publicationStatus,
            ':verified'       => $isVerified ? 1 : 0,
            ':reserving'      => $toAvailability === 'RESERVED' ? 1 : 0,
            ':closing'        => in_array($toAvailability, ['SOLD', 'RENTED', 'WITHDRAWN', 'EXPIRED'], true) ? 1 : 0,
            ':closing_actor'  => in_array($toAvailability, ['SOLD', 'RENTED', 'WITHDRAWN', 'EXPIRED'], true) ? 1 : 0,
            ':reason'         => $closure['reason_code'] ?? null,
            ':notes'          => $closure['notes'] ?? null,
            ':final_price'    => $closure['final_price'] ?? null,
            ':final_currency' => $closure['final_currency'] ?? null,
            ':staff_id'       => $staffId,
            ':id'             => $branchId,
            ':from_avail'     => $fromAvailability,
        ]);

        if ($affected === 1) {
            Cache::invalidateTags(['branches', 'reviews', 'campaigns']);
        }
        return $affected === 1;
    }

    public function updateStatusAndVerification(
        int $branchId,
        string $publicationStatus,
        bool $isVerified,
        ?int $permissionId,
        int $staffId
    ): void {
        Database::execute(
            'UPDATE branches
             SET publication_status = :status,
                 is_verified = :verified,
                 active_permission_id = COALESCE(:perm_id, active_permission_id),
                 last_verified_at = CASE WHEN :verified_flag = 1 THEN CURRENT_TIMESTAMP ELSE last_verified_at END,
                 last_verified_by_staff_id = CASE WHEN :verified_flag_2 = 1 THEN :staff_id ELSE last_verified_by_staff_id END,
                 published_at = CASE WHEN :is_pub = 1 AND published_at IS NULL THEN CURRENT_TIMESTAMP ELSE published_at END,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = :id',
            [
                ':status'          => $publicationStatus,
                ':verified'        => $isVerified ? 1 : 0,
                ':perm_id'         => $permissionId,
                ':verified_flag'   => $isVerified ? 1 : 0,
                ':verified_flag_2' => $isVerified ? 1 : 0,
                ':staff_id'        => $staffId,
                ':is_pub'          => $publicationStatus === 'PUBLISHED' ? 1 : 0,
                ':id'              => $branchId,
            ]
        );

        Cache::invalidateTags(['branches']);
    }
}
