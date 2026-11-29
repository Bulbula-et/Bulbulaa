<?php
declare(strict_types=1);

use Bulbula\Domain\Policies\ListingClosurePolicy;
use PHPUnit\Framework\TestCase;

/**
 * Inventory-axis rules: only the documented transitions are allowed, a sale or
 * rental must carry its final price, and nothing may be concluded without a
 * recorded reason.
 */
final class ListingClosurePolicyTest extends TestCase
{
    public function testAvailableListingCanBeReservedOrConcluded(): void
    {
        self::assertTrue(ListingClosurePolicy::evaluate('AVAILABLE', 'RESERVED', [])['allowed']);
        self::assertTrue(ListingClosurePolicy::evaluate('AVAILABLE', 'SOLD', [
            'reason_code' => 'OWNER_SOLD',
            'final_price_amount' => '1150000',
            'final_price_currency' => 'ETB',
        ])['allowed']);
    }

    public function testSoldRequiresAFinalPriceAndReason(): void
    {
        $missingPrice = ListingClosurePolicy::evaluate('AVAILABLE', 'SOLD', ['reason_code' => 'OWNER_SOLD']);
        self::assertFalse($missingPrice['allowed']);

        $missingReason = ListingClosurePolicy::evaluate('AVAILABLE', 'RENTED', ['final_price_amount' => '72000']);
        self::assertFalse($missingReason['allowed']);

        $zeroPrice = ListingClosurePolicy::evaluate('AVAILABLE', 'SOLD', [
            'reason_code' => 'OWNER_SOLD',
            'final_price_amount' => '0',
        ]);
        self::assertFalse($zeroPrice['allowed']);
    }

    public function testOtherOutcomeNeedsAnExplanation(): void
    {
        $short = ListingClosurePolicy::evaluate('AVAILABLE', 'SOLD', [
            'reason_code' => 'OTHER',
            'final_price_amount' => '100000',
            'notes' => 'sold',
        ]);
        self::assertFalse($short['allowed']);

        $explained = ListingClosurePolicy::evaluate('AVAILABLE', 'SOLD', [
            'reason_code' => 'OTHER',
            'final_price_amount' => '100000',
            'notes' => 'Exchanged for another vehicle plus cash difference.',
        ]);
        self::assertTrue($explained['allowed']);
    }

    public function testClosedRecordsCanOnlyBeReopenedAndNeedAReason(): void
    {
        self::assertTrue(ListingClosurePolicy::evaluate('SOLD', 'AVAILABLE', [
            'notes' => 'Owner asked to re-list at a lower price.',
        ])['allowed']);

        self::assertFalse(ListingClosurePolicy::evaluate('SOLD', 'AVAILABLE', ['notes' => 'relist'])['allowed']);
        self::assertFalse(ListingClosurePolicy::evaluate('SOLD', 'RESERVED', ['notes' => 'holding for a new buyer'])['allowed']);
    }

    public function testWithdrawalNeedsReasonAndNote(): void
    {
        self::assertFalse(ListingClosurePolicy::evaluate('AVAILABLE', 'WITHDRAWN', [
            'reason_code' => 'OWNER_WITHDREW',
        ])['allowed']);

        self::assertTrue(ListingClosurePolicy::evaluate('AVAILABLE', 'WITHDRAWN', [
            'reason_code' => 'OWNER_WITHDREW',
            'notes' => 'Owner decided to keep the apartment for family use.',
        ])['allowed']);
    }

    public function testClosedStatesForceUnpublishAndExpireAfterTombstoneWindow(): void
    {
        self::assertTrue(ListingClosurePolicy::forcesUnpublish('SOLD'));
        self::assertTrue(ListingClosurePolicy::forcesUnpublish('RENTED'));
        self::assertFalse(ListingClosurePolicy::forcesUnpublish('RESERVED'));

        $recent = (new DateTimeImmutable('now'))->modify('-30 days')->format('Y-m-d H:i:s');
        self::assertNull(ListingClosurePolicy::tombstoneExpiredAt($recent));

        $old = (new DateTimeImmutable('now'))->modify('-' . (ListingClosurePolicy::PUBLIC_TOMBSTONE_DAYS + 1) . ' days')->format('Y-m-d H:i:s');
        self::assertNotNull(ListingClosurePolicy::tombstoneExpiredAt($old));
    }
}
