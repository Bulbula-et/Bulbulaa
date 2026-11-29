<?php
declare(strict_types=1);

namespace Bulbula\Domain\Enums;

/**
 * Inventory state of a listing — orthogonal to its publication status.
 *
 * Publication answers "may the public see it?" (QC + permission gate).
 * Availability answers "can a broker still transact on it?".
 * Keeping the two axes separate is what allows sold and rented records to be
 * retained forever while disappearing from active discovery.
 */
enum AvailabilityStatus: string
{
    case AVAILABLE = 'AVAILABLE';
    case RESERVED  = 'RESERVED';
    case SOLD      = 'SOLD';
    case RENTED    = 'RENTED';
    case WITHDRAWN = 'WITHDRAWN';
    case EXPIRED   = 'EXPIRED';

    /** Still part of the working inventory (may be shown publicly). */
    public function isActive(): bool
    {
        return $this === self::AVAILABLE || $this === self::RESERVED;
    }

    /** Transaction finished or withdrawn — record retained, listing retired. */
    public function isClosed(): bool
    {
        return !$this->isActive();
    }

    public function isTransacted(): bool
    {
        return $this === self::SOLD || $this === self::RENTED;
    }

    public function label(): string
    {
        return match ($this) {
            self::AVAILABLE => 'Available',
            self::RESERVED  => 'Reserved',
            self::SOLD      => 'Sold',
            self::RENTED    => 'Rented',
            self::WITHDRAWN => 'Withdrawn',
            self::EXPIRED   => 'Expired',
        };
    }

    /** Short public badge label, e.g. "SOLD". */
    public function badge(): string
    {
        return strtoupper($this->label());
    }

    public function cssModifier(): string
    {
        return match ($this) {
            self::AVAILABLE => 'available',
            self::RESERVED  => 'reserved',
            self::SOLD      => 'sold',
            self::RENTED    => 'rented',
            self::WITHDRAWN => 'withdrawn',
            self::EXPIRED   => 'expired',
        };
    }

    public static function tryFromInput(mixed $value): ?self
    {
        return self::tryFrom(strtoupper(trim((string) $value)));
    }

    /** @return list<self> */
    public static function activeCases(): array
    {
        return [self::AVAILABLE, self::RESERVED];
    }
}
