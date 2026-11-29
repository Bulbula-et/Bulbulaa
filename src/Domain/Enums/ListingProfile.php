<?php
declare(strict_types=1);

namespace Bulbula\Domain\Enums;

/**
 * Attribute profile attached to a category (never typed by staff per listing).
 *
 * The item family is decided by the controlled category tree: a root category
 * such as "Property" or "Vehicles" declares its profile, and every listing in
 * that branch inherits it. New families can therefore be added from the
 * taxonomy console without a code change.
 */
enum ListingProfile: string
{
    case PROPERTY = 'PROPERTY';
    case VEHICLE  = 'VEHICLE';
    case LAND     = 'LAND';
    case GENERIC  = 'GENERIC';

    public function label(): string
    {
        return match ($this) {
            self::PROPERTY => 'Property',
            self::VEHICLE  => 'Vehicle',
            self::LAND     => 'Land',
            self::GENERIC  => 'General goods & services',
        };
    }

    /** Attribute columns that are meaningful for this profile. */
    public function attributeKeys(): array
    {
        return match ($this) {
            self::PROPERTY => ['bedrooms', 'bathrooms', 'size_sqm', 'furnishing'],
            self::LAND     => ['size_sqm'],
            self::VEHICLE  => ['vehicle_year', 'mileage_km', 'transmission', 'fuel_type', 'item_condition'],
            self::GENERIC  => ['item_condition'],
        };
    }

    public function hasAttribute(string $key): bool
    {
        return in_array($key, $this->attributeKeys(), true);
    }

    public static function tryFromCategoryRow(?array $category): self
    {
        $raw = strtoupper(trim((string) ($category['listing_profile'] ?? '')));
        return self::tryFrom($raw) ?? self::GENERIC;
    }
}
