<?php
declare(strict_types=1);

namespace Bulbula\Controllers\Staff;

use Bulbula\Core\Csrf;
use Bulbula\Core\Request;
use Bulbula\Core\Response;
use Bulbula\Core\Session;
use Bulbula\Core\View;
use Bulbula\Repositories\AreaRepository;
use Bulbula\Repositories\BranchRepository;
use Bulbula\Repositories\BusinessRepository;
use Bulbula\Repositories\ListingHistoryRepository;
use Bulbula\Repositories\MediaRepository;
use Bulbula\Repositories\TaxonomyRepository;
use Bulbula\Services\MediaLifecycleService;
use Bulbula\Services\MediaUploadService;
use Bulbula\Services\ListingLifecycleService;
use Bulbula\Services\ListingOpsService;
use Bulbula\Services\StaffAuthService;

/**
 * C-19, C-20, C-22 Staff Listing Creation, Editing & Media Management Controller.
 */
final class ListingController
{
    public function __construct(
        private readonly StaffAuthService $staffAuth = new StaffAuthService(),
        private readonly BranchRepository $branchRepo = new BranchRepository(),
        private readonly MediaRepository $mediaRepo = new MediaRepository(),
        private readonly TaxonomyRepository $taxonomyRepo = new TaxonomyRepository(),
        private readonly AreaRepository $areaRepo = new AreaRepository(),
        private readonly MediaLifecycleService $mediaLifecycle = new MediaLifecycleService(),
        private readonly ListingLifecycleService $lifecycle = new ListingLifecycleService(),
        private readonly ListingOpsService $listingOps = new ListingOpsService(),
        private readonly BusinessRepository $businessRepo = new BusinessRepository(),
        private readonly ListingHistoryRepository $historyRepo = new ListingHistoryRepository()
    ) {}

    public function index(Request $request): Response
    {
        $filters = [
            'availability' => (string) $request->query('availability', 'ACTIVE'),
            'offer_type'   => (string) $request->query('offer_type', ''),
            'publication'  => (string) $request->query('publication', ''),
            'q'            => (string) $request->query('q', ''),
        ];
        $branches = $this->branchRepo->listAllForStaffConsole(50, $filters);
        $branchIds = array_map(static fn(array $b): int => (int) $b['branch_id'], $branches);
        $timelines = $this->historyRepo->latestForListings($branchIds, 1);
        foreach ($branches as &$branch) {
            $branch['active_media'] = $this->mediaRepo->listActiveForBranch((int) $branch['branch_id']);
            $branch['latest_history'] = $timelines[(int) $branch['branch_id']][0] ?? null;
        }
        unset($branch);

        $archiveCount = $this->branchRepo->countByAvailabilityScope('ARCHIVED');
        $activeCount  = $this->branchRepo->countByAvailabilityScope('ACTIVE');

        // One-shot restore of a failed "Record a listing" submission.
        $oldListing = (array) Session::get('_old_listing_input', []);
        Session::forget('_old_listing_input');
        $listingError = (string) Session::get('_listing_form_error', '');
        Session::forget('_listing_form_error');

        $html = View::render('staff/listings', [
            'pageTitle'    => 'Listings & Inventory — Staff Console',
            'oldListing'   => $oldListing,
            'listingError' => $listingError,
            'activeNav'    => 'listings',
            'staff'        => $this->staffAuth->currentStaff(),
            'branches'     => $branches,
            'categories'   => $this->taxonomyRepo->getFullTree(false),
            'areas'        => $this->areaRepo->listAll(false),
            'brokers'      => $this->businessRepo->listForSelect(),
            'filters'      => $filters,
            'archive_total'=> $archiveCount,
            'active_total' => $activeCount,
        ], 'staff');

        return Response::html($html);
    }

    /** Reserve, release, sell, rent or withdraw a listing (inventory axis). */
    public function changeInventory(Request $request): Response
    {
        if (!Csrf::verify((string) $request->input('_csrf', ''))) {
            Session::flash('error', 'Security token expired.');
            return Response::redirect('/staff/listings');
        }

        $staff = $this->staffAuth->currentStaff();
        $target = strtoupper(trim((string) $request->input('target_status', '')));
        $result = $this->lifecycle->changeAvailability(
            (int) $request->param('branch_id', 0),
            $target,
            [
                'reason_code'         => (string) $request->input('reason_code', ''),
                'notes'               => (string) $request->input('notes', ''),
                'final_price_amount'  => (string) $request->input('final_price_amount', ''),
                'final_price_currency'=> (string) $request->input('final_price_currency', 'ETB'),
            ],
            (int) ($staff['id'] ?? 0)
        );

        Session::flash($result['ok'] ? 'success' : 'error', $result['ok']
            ? (string) ($result['message'] ?? 'Listing inventory updated.')
            : (string) $result['error']);

        $returnTo = (string) $request->input('return_to', '/staff/listings');
        if (!str_starts_with($returnTo, '/staff/listings')) {
            $returnTo = '/staff/listings';
        }
        return Response::redirect($returnTo);
    }

    /** Full timeline for one listing (audit of everything that happened). */
    public function history(Request $request): Response
    {
        $branchId = (int) $request->param('branch_id', 0);
        $branch = $this->branchRepo->findByIdForStaff($branchId);
        if ($branch === null) {
            return Response::html(View::renderStandaloneError(404, 'Listing Not Found', 'That listing record does not exist.'), 404);
        }

        $html = View::render('staff/listing-history', [
            'pageTitle' => 'Listing record — ' . (string) $branch['branch_name_en'],
            'activeNav' => 'listings',
            'staff'     => $this->staffAuth->currentStaff(),
            'branch'    => $branch,
            'timeline'  => $this->historyRepo->forListing($branchId, 200),
        ], 'staff');

        return Response::html($html);
    }

    public function create(Request $request): Response
    {
        if (!Csrf::verify((string) $request->input('_csrf', ''))) {
            Session::flash('error', 'Security token expired.');
            return Response::redirect('/staff/listings');
        }

        // A body bigger than post_max_size arrives empty, which would otherwise
        // look like a failed save with every field blank.
        if ($this->postTooLarge()) {
            $limits = MediaUploadService::limits();
            Session::flash('error', 'That upload is larger than this server accepts (about ' . $this->mbLabel($limits['request']) . ' per upload). Record the listing without photos, then add them from the listing editor.');
            return Response::redirect('/staff/listings#record-listing');
        }

        $staff = $this->staffAuth->currentStaff();
        $staffId = (int) ($staff['id'] ?? 0);
        $input = (array) $request->input();
        $result = (new \Bulbula\Services\ListingOnboardingService())->onboard($input, $staffId);
        if (!$result['ok']) {
            // Never throw away what the operator typed: hand it back to the form.
            unset($input['_csrf']);
            Session::set('_old_listing_input', $input);
            Session::set('_listing_form_error', (string) $result['error']);
            Session::flash('error', (string) $result['error']);
            return Response::redirect('/staff/listings#record-listing');
        }

        $branchId = (int) ($result['branch_id'] ?? 0);
        $photoNote = $this->attachChosenPhotos($branchId, $request, $staffId);

        // "Save & publish now": the same operator who recorded the listing may
        // publish it straight away. publishFromRegister stores the four checks
        // as a controlled self-review under this operator's name, so no second
        // reviewer is ever required; a blocked publication still keeps the saved
        // record and explains exactly what is missing.
        if ((string) $request->input('publish_now', '') === '1') {
            $published = $this->listingOps->publishFromRegister($branchId, $staffId);
            if (!empty($published['ok']) && !empty($published['published'])) {
                Session::flash('success', 'Listing #' . $branchId . ' recorded and published — it is live on the website now.' . $photoNote);
                return Response::redirect('/staff/listings');
            }
            $reason = implode(' ', (array) ($published['violations'] ?? $published['errors'] ?? ['the listing does not meet the publication rules yet.']));
            Session::flash('error', 'Listing #' . $branchId . ' was saved, but publication is blocked: ' . $reason . ' Add the missing detail, then use Publish on the listing row.' . $photoNote);
            return Response::redirect('/staff/listings');
        }

        Session::flash('success', 'Listing recorded and queued for quality control.' . $photoNote);
        return Response::redirect('/staff/listings');
    }

    /**
     * Photos chosen in the record form ride the same lifecycle service the edit
     * screen uses, so the 12-photo cap, MIME checks and cover rule are identical.
     * A rejected photo never loses the saved listing; it is reported in the flash.
     */
    private function attachChosenPhotos(int $branchId, Request $request, int $staffId): string
    {
        $files = MediaUploadService::normaliseUploads('branch_images');
        if ($files === []) return '';

        $media = $this->mediaLifecycle->addPhotos($branchId, $files, '', $staffId);
        $added = (int) ($media['added'] ?? 0);
        $note = '';
        if ($added > 0) {
            $note = sprintf(' %d photo%s added.', $added, $added === 1 ? '' : 's');
        }
        $errors = array_values(array_filter((array) ($media['errors'] ?? []), static fn($m): bool => is_string($m) && $m !== ''));
        if ($errors !== []) {
            $note .= ' Skipped: ' . implode(' ', array_slice($errors, 0, 3));
        } elseif ($added === 0 && !empty($media['error'])) {
            $note .= ' ' . (string) $media['error'];
        }
        return $note;
    }

    /**
     * Make a recorded listing public in one action: the four standard QC checks
     * are confirmed together and stored as a controlled self-review.
     */
    public function publish(Request $request): Response
    {
        $branchId = (int) $request->param('branch_id', 0);
        if (!Csrf::verify((string) $request->input('_csrf', ''))) {
            Session::flash('error', 'Security token expired. Try publishing again.');
            return Response::redirect('/staff/listings');
        }

        $staff = $this->staffAuth->currentStaff();
        $result = $this->listingOps->publishFromRegister($branchId, (int) ($staff['id'] ?? 0));

        if (!$result['ok']) {
            $reason = implode(' ', (array) ($result['errors'] ?? ['The listing could not be published.']));
            Session::flash('error', $reason . ' Nothing was published.');
        } elseif (empty($result['published'])) {
            $violations = (array) ($result['violations'] ?? []);
            Session::flash('error', 'Publication is blocked: ' . implode(' ', $violations !== [] ? $violations : ['the listing does not yet meet the publication rules.']));
        } else {
            Session::flash('success', 'Listing #' . $branchId . ' is now published and visible on the website.');
        }

        return Response::redirect('/staff/listings');
    }

    /** The edit screen: every fact of one listing on a single page. */
    public function edit(Request $request): Response
    {
        $branchId = (int) $request->param('branch_id', 0);
        $branch = $this->branchRepo->findByIdForStaff($branchId);
        if ($branch === null) {
            return Response::html(View::renderStandaloneError(404, 'Listing Not Found', 'That listing record does not exist.'), 404);
        }

        // A rejected save is handed back with everything the operator typed.
        $oldEdit = (array) Session::get('_old_listing_edit', []);
        $oldBranch = (int) Session::get('_listing_edit_branch', 0);
        Session::forget('_old_listing_edit');
        Session::forget('_listing_edit_branch');
        if ($oldBranch !== $branchId) $oldEdit = [];
        $editError = (string) Session::get('_listing_edit_error', '');
        Session::forget('_listing_edit_error');

        $media = $this->mediaRepo->listActiveForBranch($branchId);

        $html = View::render('staff/listing-edit', [
            'pageTitle'    => 'Edit listing',
            'activeNav'    => 'listings',
            'staff'        => $this->staffAuth->currentStaff(),
            'branch'       => $branch,
            'categories'   => $this->taxonomyRepo->getFullTree(false),
            'areas'        => $this->areaRepo->listAll(false),
            'oldEdit'      => $oldEdit,
            'editError'    => $editError,
            'sharedBroker' => $this->branchRepo->countForBusiness((int) $branch['business_id']) > 1,
            'media'        => $media,
            'uploadLimits' => MediaUploadService::limits(),
            'hasPhoto'     => $media !== [],
        ], 'staff');

        return Response::html($html);
    }

    public function update(Request $request): Response
    {
        $branchId = (int) $request->param('branch_id', 0);
        $editUrl = '/staff/listings/' . $branchId . '/edit';
        if (!Csrf::verify((string) $request->input('_csrf', ''))) {
            Session::flash('error', 'Security token expired. Try the save again.');
            return Response::redirect($branchId > 0 ? $editUrl : '/staff/listings');
        }

        $staff = $this->staffAuth->currentStaff();
        $input = (array) $request->input();
        $result = $this->lifecycle->updateListingDetails($branchId, $input, (int) ($staff['id'] ?? 0));

        if (!$result['ok']) {
            // Never throw away an edit: send it back to the form it came from.
            unset($input['_csrf']);
            Session::set('_old_listing_edit', $input);
            Session::set('_listing_edit_branch', $branchId);
            Session::set('_listing_edit_error', (string) $result['error']);
            Session::flash('error', (string) $result['error']);
            return Response::redirect($editUrl);
        }

        if (empty($result['changed'])) {
            Session::flash('success', 'Nothing to save — the details are unchanged.');
        } elseif (!empty($result['reverification_required'])) {
            Session::flash('success', 'Changes saved. The listing was removed from public discovery and returned to quality control.');
        } else {
            Session::flash('success', 'Listing details saved.');
        }
        return Response::redirect($editUrl);
    }

    public function lifecycle(Request $request): Response
    {
        if (!Csrf::verify((string)$request->input('_csrf', ''))) {
            Session::flash('error', 'Security token expired.');
            return Response::redirect('/staff/listings');
        }
        $staff = $this->staffAuth->currentStaff();
        $result = $this->lifecycle->transition((int)$request->param('branch_id', 0), (string)$request->input('target_status', ''), (string)$request->input('reason', ''), (int)($staff['id'] ?? 0));
        if (!$result['ok']) Session::flash('error', (string)$result['error']);
        else Session::flash('success', 'Listing lifecycle updated. Reopening and republishing require quality-control approval.');
        return Response::redirect('/staff/listings');
    }

    /** Add one or several cover/library photos to a listing. */
    public function uploadMedia(Request $request): Response
    {
        $returnTo = $this->returnTo($request);
        $branchId = (int) $request->param('branch_id', 0);
        $wantsJson = str_contains(strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');

        // A body bigger than post_max_size arrives empty, which would otherwise
        // look like an expired security token.
        if ($this->postTooLarge()) {
            $limits = MediaUploadService::limits();
            $message = 'That upload is larger than this server accepts. The request limit is about '
                . $this->mbLabel($limits['request']) . '; try fewer photos at a time.';
            if ($wantsJson) return Response::json(['ok' => false, 'error' => $message], 413);
            Session::flash('error', $message);
            return Response::redirect($returnTo);
        }

        if (!Csrf::verify((string) $request->input('_csrf', ''))) {
            $message = 'Security token expired. Reload the page and try the upload again.';
            if ($wantsJson) return Response::json(['ok' => false, 'error' => $message], 419);
            Session::flash('error', $message);
            return Response::redirect($returnTo);
        }

        $files = MediaUploadService::normaliseUploads('branch_images');

        if ($files === []) {
            $single = $request->file('branch_image');
            if (is_array($single) && (int) ($single['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $files = [$single];
            }
        }

        if ($files === []) {
            $message = 'Choose at least one photo to upload (JPEG, PNG or WebP).';
            if ($wantsJson) return Response::json(['ok' => false, 'error' => $message], 422);
            Session::flash('error', $message);
            return Response::redirect($returnTo);
        }

        $staff = $this->staffAuth->currentStaff();
        $result = $this->mediaLifecycle->addPhotos(
            $branchId,
            $files,
            (string) $request->input('alt_text_en', ''),
            (int) ($staff['id'] ?? 0)
        );

        $added = (int) ($result['added'] ?? 0);
        $errors = array_values(array_filter((array) ($result['errors'] ?? []), static fn($e): bool => is_string($e) && $e !== ''));

        if ($added === 0) {
            $message = (string) ($result['error'] ?? 'The photo could not be uploaded.');
            if ($wantsJson) return Response::json(['ok' => false, 'error' => $message, 'errors' => $errors], 422);
            Session::flash('error', 'Photo upload rejected: ' . $message);
            return Response::redirect($returnTo);
        }

        $message = $added . ' photo' . ($added === 1 ? '' : 's') . ' added. The listing now has '
            . (int) ($result['total'] ?? $added) . ' photo' . (((int) ($result['total'] ?? $added)) === 1 ? '' : 's') . '.';
        if ($errors !== []) {
            $message .= ' Skipped: ' . implode(' ', array_slice($errors, 0, 3));
        }

        if ($wantsJson) {
            // The uploader reloads the page, so the summary must survive it.
            Session::flash('success', $message);
            return Response::json(['ok' => true, 'added' => $added, 'message' => $message, 'errors' => $errors]);
        }
        Session::flash('success', $message);
        return Response::redirect($returnTo);
    }

    /** Normalise PHP's own size strings to megabytes for a friendly message. */
    private function mbLabel(int $bytes): string
    {
        if ($bytes <= 0) return 'this server\'s configured limit';
        return rtrim(rtrim(number_format($bytes / 1048576, 1, '.', ''), '0'), '.') . ' MB';
    }

    private function postTooLarge(): bool
    {
        $length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
        if ($length <= 0) return false;
        $limits = MediaUploadService::limits();
        return $limits['request'] > 0 && $length > $limits['request'];
    }

    /** Where a media action should land: the listing register or the editor. */
    private function returnTo(Request $request): string
    {
        $returnTo = (string) $request->input('return_to', '/staff/listings');
        return str_starts_with($returnTo, '/staff/listings') ? $returnTo : '/staff/listings';
    }

    public function removeMedia(Request $request): Response
    {
        $returnTo = $this->returnTo($request);
        if (!Csrf::verify((string)$request->input('_csrf',''))) { Session::flash('error','Security token expired.'); return Response::redirect($returnTo); }
        $staff=$this->staffAuth->currentStaff();
        $result=$this->mediaLifecycle->remove((int)$request->param('branch_id',0),(int)$request->param('media_id',0),(string)$request->input('reason',''),(int)($staff['id']??0));
        Session::flash($result['ok']?'success':'error',$result['ok']?'Media removed safely.':(string)$result['error']);
        return Response::redirect($returnTo);
    }

    public function setCoverMedia(Request $request): Response
    {
        $returnTo = $this->returnTo($request);
        if (!Csrf::verify((string) $request->input('_csrf', ''))) { Session::flash('error', 'Security token expired.'); return Response::redirect($returnTo); }
        $staff = $this->staffAuth->currentStaff();
        $result = $this->mediaLifecycle->setCover((int) $request->param('branch_id', 0), (int) $request->param('media_id', 0), (int) ($staff['id'] ?? 0));
        Session::flash($result['ok'] ? 'success' : 'error', $result['ok'] ? 'Cover photo updated.' : (string) $result['error']);
        return Response::redirect($returnTo);
    }

    public function moveMedia(Request $request): Response
    {
        $returnTo = $this->returnTo($request);
        if (!Csrf::verify((string) $request->input('_csrf', ''))) { Session::flash('error', 'Security token expired.'); return Response::redirect($returnTo); }
        $staff = $this->staffAuth->currentStaff();
        $result = $this->mediaLifecycle->movePhoto((int) $request->param('branch_id', 0), (int) $request->param('media_id', 0), (string) $request->input('direction', ''), (int) ($staff['id'] ?? 0));
        if (!$result['ok']) { Session::flash('error', (string) $result['error']); return Response::redirect($returnTo); }
        Session::flash('success', isset($result['at_edge']) ? 'That photo is already at that end of the gallery.' : 'Photo order updated.');
        return Response::redirect($returnTo);
    }

    public function updateMediaAlt(Request $request): Response
    {
        $returnTo = $this->returnTo($request);
        if (!Csrf::verify((string) $request->input('_csrf', ''))) { Session::flash('error', 'Security token expired.'); return Response::redirect($returnTo); }
        $staff = $this->staffAuth->currentStaff();
        $result = $this->mediaLifecycle->updateAltText((int) $request->param('branch_id', 0), (int) $request->param('media_id', 0), (string) $request->input('alt_text_en', ''), (int) ($staff['id'] ?? 0));
        Session::flash($result['ok'] ? 'success' : 'error', $result['ok'] ? 'Photo description saved.' : (string) $result['error']);
        return Response::redirect($returnTo);
    }

    public function revokePermission(Request $request): Response
    {
        if (!Csrf::verify((string)$request->input('_csrf',''))) { Session::flash('error','Security token expired.'); return Response::redirect('/staff/listings'); }
        $staff=$this->staffAuth->currentStaff();
        $result=$this->mediaLifecycle->revokePermission((int)$request->param('branch_id',0),(string)$request->input('reason',''),(int)($staff['id']??0));
        Session::flash($result['ok']?'success':'error',$result['ok']?'Permission withdrawn; affected listings and media were removed from public use.':(string)$result['error']);
        return Response::redirect('/staff/listings');
    }

}
