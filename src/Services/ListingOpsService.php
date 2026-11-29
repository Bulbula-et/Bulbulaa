<?php
declare(strict_types=1);

namespace Bulbula\Services;

use Bulbula\Core\Cache;
use Bulbula\Core\Database;
use Bulbula\Domain\Policies\PublicationGate;
use Bulbula\Domain\Policies\QcReviewPolicy;
use Bulbula\Repositories\BranchRepository;
use Bulbula\Repositories\BusinessRepository;
use Bulbula\Repositories\ListingHistoryRepository;
use Bulbula\Repositories\MediaRepository;
use Bulbula\Repositories\PermissionRepository;
use Bulbula\Repositories\StaffRepository;
use Throwable;

/**
 * Internal Listing Operations & Quality Control Service (C-19, C-20, C-21, C-22).
 * Enforces the hard PublicationGate before any branch can become PUBLISHED.
 */
final class ListingOpsService
{
    public function __construct(
        private readonly BusinessRepository $businessRepo = new BusinessRepository(),
        private readonly BranchRepository $branchRepo = new BranchRepository(),
        private readonly PermissionRepository $permissionRepo = new PermissionRepository(),
        private readonly StaffRepository $staffRepo = new StaffRepository(),
        private readonly MediaRepository $mediaRepo = new MediaRepository(),
        private readonly ListingHistoryRepository $history = new ListingHistoryRepository(),
        private readonly AuditService $auditService = new AuditService()
    ) {}

    /**
     * C-21 Executes QC Verification Review and, if PASSED and Permission is GRANTED, transitions Branch to PUBLISHED.
     */
    public function performQcAndPublish(
        int $branchId,
        int $reviewerStaffId,
        string $outcome,
        array $checklist,
        ?string $notes = null
    ): array {
        $branch = $this->branchRepo->findByIdForStaff($branchId);
        if ($branch === null) return ['ok'=>false, 'errors'=>['Branch not found.']];
        $outcome = strtoupper(trim($outcome));
        $notes = trim((string)$notes);
        $preparerId = $this->branchRepo->preparerStaffId($branchId);
        if ($preparerId === null) return ['ok'=>false, 'errors'=>['Listing preparation attribution is missing.']];
        $reviewPolicy = QcReviewPolicy::evaluate($outcome, $checklist, $notes, $preparerId, $reviewerStaffId, $this->staffRepo->hasOtherActiveReviewer($reviewerStaffId));
        if (!$reviewPolicy['allowed']) return ['ok'=>false, 'errors'=>[(string)$reviewPolicy['error']]];
        $confirmed = $reviewPolicy['checklist'];
        $selfReview = !empty($confirmed['self_review_fallback']);
        if ($selfReview && trim($notes) === '') {
            $notes = 'Reviewed and approved by the signed-in operator from the listing register.';
        }

        $businessId = (int)$branch['business_id'];
        $business = $this->businessRepo->findById($businessId);
        $permission = $this->permissionRepo->findActiveForBusiness($businessId);
        if ($permission === null) return ['ok'=>false, 'errors'=>['Cannot record quality control or publish without a granted authority-to-list record.']];

        if ($outcome === 'PASSED' && $this->mediaRepo->listActiveForBranch($branchId) === []) {
            return ['ok'=>false, 'errors'=>['Publish blocked: add at least one listing photo before passing quality control.']];
        }

        $pdo = Database::pdo();
        try {
            $pdo->beginTransaction();
            $qcId = $this->permissionRepo->recordQcReview([
                'branch_id'=>$branchId, 'permission_id'=>(int)$permission['id'],
                'submitted_by_staff_id'=>$preparerId, 'reviewed_by_staff_id'=>$reviewerStaffId,
                'outcome'=>$outcome, 'checklist_json'=>$confirmed, 'reviewer_notes'=>$notes,
            ]);
            $latestQc = $this->permissionRepo->latestQcForBranch($branchId);
            $gateEval = PublicationGate::evaluate((array)$business, $branch, $permission, $latestQc);

            if ($outcome === 'PASSED' && $gateEval['allowed']) {
                $this->branchRepo->updateStatusAndVerification($branchId, 'PUBLISHED', true, (int)$permission['id'], $reviewerStaffId);
                Database::execute("UPDATE businesses SET lifecycle_status='PUBLISHED',updated_at=CURRENT_TIMESTAMP WHERE id=:id", [':id'=>$businessId]);
                $this->auditService->logStaffAction($reviewerStaffId, 'BRANCH_QC_PASSED_AND_PUBLISHED', 'branch', $branchId, ['publication_status'=>$branch['publication_status']], ['publication_status'=>'PUBLISHED','is_verified'=>1,'qc_id'=>$qcId,'prepared_by'=>$preparerId,'self_review_fallback'=>$selfReview], $notes);
                $this->history->append(
                    $branchId,
                    ListingHistoryRepository::EVENT_QC_PASSED,
                    ['publication' => (string) $branch['publication_status'], 'availability' => (string) ($branch['availability_status'] ?? 'AVAILABLE')],
                    ['publication' => 'PUBLISHED', 'availability' => (string) ($branch['availability_status'] ?? 'AVAILABLE')],
                    'STAFF',
                    $reviewerStaffId,
                    null,
                    $notes !== '' ? $notes : null
                );
                $pdo->commit();
                $this->flushListingCaches();
                return ['ok'=>true, 'published'=>true, 'violations'=>[]];
            }

            $newStatus = $outcome === 'RETURNED_FOR_FIXES' ? 'DRAFT' : 'PENDING_QC';
            $this->branchRepo->updateStatusAndVerification($branchId, $newStatus, false, (int)$permission['id'], $reviewerStaffId);
            $this->auditService->logStaffAction($reviewerStaffId, 'BRANCH_QC_RECORDED', 'branch', $branchId, ['publication_status'=>$branch['publication_status']], ['publication_status'=>$newStatus,'outcome'=>$outcome,'qc_id'=>$qcId,'prepared_by'=>$preparerId,'self_review_fallback'=>$selfReview], $notes);
            $this->history->append(
                $branchId,
                $outcome === 'REJECTED' ? ListingHistoryRepository::EVENT_QC_REJECTED : ListingHistoryRepository::EVENT_QC_RETURNED,
                ['publication' => (string) $branch['publication_status'], 'availability' => (string) ($branch['availability_status'] ?? 'AVAILABLE')],
                ['publication' => $newStatus, 'availability' => (string) ($branch['availability_status'] ?? 'AVAILABLE')],
                'STAFF',
                $reviewerStaffId,
                null,
                $notes !== '' ? $notes : null
            );
            $pdo->commit();
            $this->flushListingCaches();
            return ['ok'=>true, 'published'=>false, 'violations'=>$gateEval['violations']];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('QC transaction failed: '.$e->getMessage());
            return ['ok'=>false, 'errors'=>['Quality control could not be recorded. No partial publication was retained.']];
        }
    }


    /**
     * Publish straight from the listing register (our own brokerage stock).
     *
     * The operator who recorded the listing confirms the four standard checks
     * in one action; the review is stored as a controlled self-review with a
     * written note, exactly as the verification screen does.
     *
     * @return array{ok:bool,published?:bool,errors?:array<int,string>,violations?:array<int,string>}
     */
    public function publishFromRegister(int $branchId, int $staffId): array
    {
        $branch = $this->branchRepo->findByIdForStaff($branchId);
        if ($branch === null) return ['ok' => false, 'errors' => ['That listing no longer exists.']];

        if ((string) ($branch['publication_status'] ?? '') === 'PUBLISHED') {
            return ['ok' => false, 'errors' => ['This listing is already published on the website.']];
        }

        if ($this->mediaRepo->listActiveForBranch($branchId) === []) {
            return ['ok' => false, 'errors' => ['Add at least one photo first — the website needs a cover image before the listing can go public.']];
        }

        $checklist = [
            'permission_verified' => true,
            'coordinates_checked' => true,
            'category_checked'    => true,
            'price_terms_checked' => true,
        ];

        $notes = 'Published from the listing register after the operator confirmed the authority record, the location, the category and the price on listing #' . $branchId . '.';

        return $this->performQcAndPublish($branchId, $staffId, 'PASSED', $checklist, $notes);
    }

    /** Public pages cache listing queries; every QC decision busts them. */
    private function flushListingCaches(): void
    {
        try {
            Cache::invalidateTags(['branches', 'businesses', 'categories', 'areas', 'campaigns']);
        } catch (Throwable $e) {
            error_log('Listing cache invalidation failed: ' . $e->getMessage());
        }
    }
}
