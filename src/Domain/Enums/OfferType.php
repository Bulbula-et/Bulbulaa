<?php
declare(strict_types=1);

namespace Bulbula\Domain\Enums;

/**
 * Commercial intent of a listing (sale vs rental vs lease).
 *
 * Kept separate from the category tree on purpose: the item family
 * (Property, Vehicles, Land, ...) is expressed by the category, while the same
 * item can legitimately be offered for sale in one listing and for rent in
 * another.
 */
enum OfferType: string
{
    case SALE  = 'SALE';
    case RENT  = 'RENT';
    case LEASE = 'LEASE';

    public function label(): string
    {
        return match ($this) {
            self::SALE  => 'For sale',
            self::RENT  => 'For rent',
            self::LEASE => 'For lease',
        };
    }

    public function isRecurring(): bool
    {
        return $this !== self::SALE;
    }

    /** Price periods accepted for this offer type. */
    public function allowedPeriods(): array
    {
        return $this->isRecurring()
            ? [PricePeriod::MONTH, PricePeriod::YEAR, PricePeriod::WEEK, PricePeriod::NIGHT, PricePeriod::ONE_TIME]
            : [PricePeriod::ONE_TIME];
    }

    public static function tryFromInput(mixed $value): ?self
    {
        $raw = strtoupper(trim((string) $value));
        return self::tryFrom($raw);
    }

    /** @return list<self> */
    public static function all(): array
    {
        return [self::SALE, self::RENT, self::LEASE];
    }
}
