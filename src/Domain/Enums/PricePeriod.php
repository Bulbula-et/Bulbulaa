<?php
declare(strict_types=1);

namespace Bulbula\Domain\Enums;

/**
 * Billing period attached to a listing price.
 *
 * A one-time price is the only valid period for a sale; rentals and leases may
 * be quoted per month, year, week or night.
 */
enum PricePeriod: string
{
    case ONE_TIME = 'ONE_TIME';
    case MONTH    = 'MONTH';
    case YEAR     = 'YEAR';
    case WEEK     = 'WEEK';
    case NIGHT    = 'NIGHT';

    public function suffix(): string
    {
        return match ($this) {
            self::ONE_TIME => '',
            self::MONTH    => ' / month',
            self::YEAR     => ' / year',
            self::WEEK     => ' / week',
            self::NIGHT    => ' / night',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::ONE_TIME => 'One-time price',
            self::MONTH    => 'Per month',
            self::YEAR     => 'Per year',
            self::WEEK     => 'Per week',
            self::NIGHT    => 'Per night',
        };
    }

    public static function tryFromInput(mixed $value): ?self
    {
        return self::tryFrom(strtoupper(trim((string) $value)));
    }
}
