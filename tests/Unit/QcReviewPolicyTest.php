<?php
declare(strict_types=1);

use Bulbula\Domain\Policies\QcReviewPolicy;
use PHPUnit\Framework\TestCase;

final class QcReviewPolicyTest extends TestCase
{
    private array $complete = ['permission_verified'=>true,'coordinates_checked'=>true,'category_checked'=>true,'price_terms_checked'=>true];

    public function testIndependentReviewerCanPassOnlyWithCompleteChecklist(): void
    {
        self::assertTrue(QcReviewPolicy::evaluate('PASSED', $this->complete, '', 10, 11)['allowed']);
        $incomplete = $this->complete;
        $incomplete['coordinates_checked'] = false;
        self::assertFalse(QcReviewPolicy::evaluate('PASSED', $incomplete, '', 10, 11)['allowed']);
    }

    public function testPriceAndTermsMustBeConfirmedBeforePublication(): void
    {
        $incomplete = $this->complete;
        $incomplete['price_terms_checked'] = false;
        self::assertFalse(QcReviewPolicy::evaluate('PASSED', $incomplete, '', 10, 11)['allowed']);
    }

    public function testUnsupportedOutcomeIsRefused(): void
    {
        self::assertFalse(QcReviewPolicy::evaluate('MAYBE', $this->complete, '', 10, 11)['allowed']);
    }

    public function testSelfReviewIsAllowedAndRecorded(): void
    {
        // Bulbula Brokers owns this catalogue: the operator who recorded a listing
        // may review and publish it, and the decision is marked as a self-review.
        $result = QcReviewPolicy::evaluate('PASSED', $this->complete, 'Prepared and reviewed by the same person.', 10, 10);
        self::assertTrue($result['allowed']);
        self::assertTrue($result['checklist']['self_review_fallback']);
        self::assertSame(10, $result['checklist']['preparer_staff_id']);
    }

    public function testIndependentReviewIsStillMarkedAsSuch(): void
    {
        $result = QcReviewPolicy::evaluate('PASSED', $this->complete, '', 10, 11);
        self::assertTrue($result['allowed']);
        self::assertFalse($result['checklist']['self_review_fallback']);
    }

    public function testPassingNeedsNoWrittenReasonButOtherOutcomesDo(): void
    {
        self::assertTrue(QcReviewPolicy::evaluate('PASSED', $this->complete, '', 10, 11)['allowed']);
        self::assertFalse(QcReviewPolicy::evaluate('REJECTED', [], '', 10, 11)['allowed']);
        self::assertFalse(QcReviewPolicy::evaluate('RETURNED_FOR_FIXES', [], 'too short', 10, 11)['allowed']);
        self::assertTrue(QcReviewPolicy::evaluate('RETURNED_FOR_FIXES', [], 'Address evidence does not match the Branch.', 10, 11)['allowed']);
    }
}
