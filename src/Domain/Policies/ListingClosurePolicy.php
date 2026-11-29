<?php
declare(strict_types=1);

namespace Bulbula\Domain\Policies;

use Bulbula\Domain\Enums\AvailabilityStatus;
use DateTimeImmutable;

/**
 * Inventory transition rules for a listing (available → reserved → sold/rented,
 * withdrawal and re-listing).
 *
 * Mirrors ListingLifecyclePolicy deliberately: explicit adjacency table, a
 * mandatory written reason, and an audited outcome. Unlike publication (which
 * is a QC/permission decision), this is the commercial record of what happened
 * to the item — it is never destroyed.
 */
final class ListingClosurePolicy
{
    /** How long a closed listing stays reachable by direct link before it is gone. */
    public const PUBLIC_TOMBSTONE_DAYS = 200;

    private const TRANSITIONS = [
        'AVAILABLE' => ['RESERVED', 'SOLD', 'RENTED', 'WITHDRAWN'],
        'RESERVED'  => ['AVAILABLE', 'SOLD', 'RENTED', 'WITHDRAWN'],
        'SOLD'      => ['AVAILABLE'],
        'RENTED'    => ['AVAILABLE'],
        'WITHDRAWN' => ['AVAILABLE'],
        'EXPIRED'   => ['AVAILABLE'],
    ];

    public const REASON_CODES = [
        'OWNER_SOLD',
        'OWNER_RENTED',
        'OWNER_WITHDREW',
        'OFF_PLATFORM',
        'DUPLICATE',
        'FRAUD',
        'EXPIRED',
        'OTHER',
    ];

    /**
     * @param array{reason_code?:mixed,notes?:mixed,final_price_amount?:mixed,final_price_currency?:mixed} $input
     * @return array{allowed:bool,error?:string,reason_code?:?string,notes?:?string,final_price?:?float,final_currency?:?string}
     */
    public static function evaluate(string $from, string $to, array $input): array
    {
        $from = strtoupper(trim($from));
        $to   = strtoupper(trim($to));

        if (AvailabilityStatus::tryFrom($from) === null) {
            return ['allowed' => false, 'error' => 'The current availability state is not recognised.'];
        }
        if (AvailabilityStatus::tryFrom($to) === null) {
            return ['allowed' => false, 'error' => 'Select a supported availability outcome.'];
        }
        if (!in_array($to, self::TRANSITIONS[$from] ?? [], true)) {
            return ['allowed' => false, 'error' => 'That inventory change is not allowed from the current state.'];
        }

        $reason = strtoupper(trim((string) ($input['reason_code'] ?? '')));
        $notes  = trim((string) ($input['notes'] ?? ''));
        if (mb_strlen($notes) > 500) {
            return ['allowed' => false, 'error' => 'Keep the note under 500 characters.'];
        }

        if ($reason !== '' && !in_array($reason, self::REASON_CODES, true)) {
            return ['allowed' => false, 'error' => 'Select a supported reason code.'];
        }

        $finalPrice = null;
        $currency   = null;

        if ($to === 'SOLD' || $to === 'RENTED') {
            $finalPrice = self::parseAmount($input['final_price_amount'] ?? null);
            if ($finalPrice === null || $finalPrice <= 0) {
                return ['allowed' => false, 'error' => 'Record the final agreed price before closing this listing.'];
            }
            if ($finalPrice > 999999999999.99) {
                return ['allowed' => false, 'error' => 'The final price is outside the supported range.'];
            }
            $currency = strtoupper(trim((string) ($input['final_price_currency'] ?? 'ETB'))) ?: 'ETB';
            if (!preg_match('/^[A-Z]{3}$/', $currency)) {
                return ['allowed' => false, 'error' => 'Use a three-letter currency code for the final price.'];
            }
            if ($reason === '') {
                return ['allowed' => false, 'error' => 'Select why the listing was concluded.'];
            }
            if ($reason === 'OTHER' && mb_strlen($notes) < 10) {
                return ['allowed' => false, 'error' => 'Explain the "Other" outcome in at least 10 characters.'];
            }
        }

        if ($to === 'WITHDRAWN') {
            if ($reason === '') {
                return ['allowed' => false, 'error' => 'Select why the listing is being withdrawn.'];
            }
            if (mb_strlen($notes) < 10) {
                return ['allowed' => false, 'error' => 'Provide a withdrawal note of at least 10 characters.'];
            }
        }

        if ($to === 'AVAILABLE' && mb_strlen($notes) < 10) {
            return ['allowed' => false, 'error' => 'Explain why the listing is being re-opened (at least 10 characters).'];
        }

        return [
            'allowed'        => true,
            'reason_code'    => $reason !== '' ? $reason : null,
            'notes'          => $notes !== '' ? $notes : null,
            'final_price'    => $finalPrice,
            'final_currency' => $currency,
        ];
    }

    /** A closed state is never publicly discoverable; it may only be reachable by direct link. */
    public static function forcesUnpublish(string $to): bool
    {
        $status = AvailabilityStatus::tryFrom(strtoupper(trim($to)));
        return $status !== null && $status->isClosed();
    }

    /**
     * Direct-link tombstone horizon for a closed listing. Returns null while the
     * tombstone is still allowed to render, or the moment it should be gone.
     */
    public static function tombstoneExpiredAt(?string $closedAt, ?DateTimeImmutable $now = null): ?DateTimeImmutable
    {
        if ($closedAt === null || trim($closedAt) === '') {
            return null;
        }
        try {
            $closed = new DateTimeImmutable($closedAt);
        } catch (\Throwable) {
            return null;
        }
        $now ??= new DateTimeImmutable('now');
        $deadline = $closed->modify('+' . self::PUBLIC_TOMBSTONE_DAYS . ' days');
        return $deadline <= $now ? $deadline : null;
    }

    private static function parseAmount(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        $clean = str_replace([',', ' '], '', (string) $value);
        if (!is_numeric($clean)) {
            return null;
        }
        return (float) $clean;
    }
}
