<?php
declare(strict_types=1);

namespace Bulbula\Domain\ValueObjects;

use Bulbula\Domain\Enums\PricePeriod;

/**
 * Price presentation for a listing.
 *
 * Never invents an amount: a listing without a price renders as
 * "Price on request" (the "no missing data" rule that already governs
 * OpeningHours).
 */
final class ListingPrice
{
    public function __construct(
        public readonly ?float $amount,
        public readonly string $currency = 'ETB',
        public readonly string $period = 'ONE_TIME',
        public readonly bool $negotiable = false
    ) {}

    public static function fromRow(array $row): self
    {
        $amount = $row['price_amount'] ?? null;
        $currency = strtoupper(trim((string) ($row['price_currency'] ?? 'ETB'))) ?: 'ETB';
        $period = strtoupper(trim((string) ($row['price_period'] ?? 'ONE_TIME'))) ?: 'ONE_TIME';

        return new self(
            $amount === null || $amount === '' ? null : (float) $amount,
            mb_substr($currency, 0, 3),
            PricePeriod::tryFrom($period) !== null ? $period : 'ONE_TIME',
            !empty($row['price_negotiable'])
        );
    }

    public function isKnown(): bool
    {
        return $this->amount !== null && $this->amount > 0;
    }

    public function amountLabel(): string
    {
        if (!$this->isKnown()) {
            return 'Price on request';
        }
        $decimals = fmod((float) $this->amount, 1.0) === 0.0 ? 0 : 2;
        return number_format((float) $this->amount, $decimals) . ' ' . $this->currency;
    }

    /** "18,000 ETB / month" or "1,450,000 ETB". */
    public function display(bool $withNegotiable = true): string
    {
        if (!$this->isKnown()) {
            return 'Price on request';
        }
        $period = PricePeriod::tryFrom($this->period);
        $label = $this->amountLabel() . ($period?->suffix() ?? '');
        if ($withNegotiable && $this->negotiable) {
            $label .= ' · Negotiable';
        }
        return $label;
    }

    /** Price-per-unit hint used by filters, e.g. "Per month". */
    public function periodLabel(): ?string
    {
        return PricePeriod::tryFrom($this->period)?->label();
    }

}
