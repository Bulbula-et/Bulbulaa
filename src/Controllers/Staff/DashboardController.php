<?php
declare(strict_types=1);

namespace Bulbula\Controllers\Staff;

use Bulbula\Core\Cache;
use Bulbula\Core\Config;
use Bulbula\Core\Csrf;
use Bulbula\Core\LiveReload;
use Bulbula\Core\Logger;
use Bulbula\Core\Request;
use Bulbula\Core\Response;
use Bulbula\Core\Session;
use Bulbula\Core\View;
use Bulbula\Repositories\BranchRepository;
use Bulbula\Repositories\GateRepository;
use Bulbula\Services\AnalyticsService;
use Bulbula\Services\AuditService;
use Bulbula\Services\StaffAuthService;

/**
 * Staff Console Dashboard & Zero-Restart Cache Flush Controller (C-19..C-29).
 */
final class DashboardController
{
    public function __construct(
        private readonly StaffAuthService $staffAuth = new StaffAuthService(),
        private readonly AnalyticsService $analyticsService = new AnalyticsService(),
        private readonly BranchRepository $branchRepo = new BranchRepository(),
        private readonly GateRepository $gateRepo = new GateRepository(),
        private readonly AuditService $auditService = new AuditService()
    ) {}

    public function index(Request $request): Response
    {
        if ($request->query('switch_staff')) {
            $this->staffAuth->switchPreviewStaffProfile((int) $request->query('switch_staff'));
            return Response::redirect('/staff');
        }

        $staff = $this->staffAuth->currentStaff();

        // A console that refuses to open because an analytics table is missing
        // is worse than a console showing zeros and saying why. Only "schema is
        // behind" driver errors degrade here; anything else still surfaces.
        $summary = [];
        $gates = [];
        $branches = [];
        $inventory = ['active' => 0, 'sold' => 0, 'rented' => 0, 'closed' => 0];
        $schemaNotice = '';

        try {
            $summary   = $this->analyticsService->getOperationalDashboardSummary();
            $gates     = $this->gateRepo->allIndexed();
            $branches  = $this->branchRepo->listAllForStaffConsole(15);
            $inventory = [
                'active' => $this->branchRepo->countByAvailabilityScope('ACTIVE'),
                'sold'   => $this->branchRepo->countByAvailabilityScope('SOLD'),
                'rented' => $this->branchRepo->countByAvailabilityScope('RENTED'),
                'closed' => $this->branchRepo->countByAvailabilityScope('ARCHIVED'),
            ];
        } catch (\PDOException $e) {
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            if (!in_array($driverCode, [1054, 1146], true)) throw $e;
            Logger::exception($e, ['action' => 'dashboard.data', 'driver_code' => $driverCode]);
            $schemaNotice = $driverCode === 1146
                ? 'The dashboard could not read every table: part of the database schema is missing. The figures below are blank rather than wrong, and the rest of the console is unaffected.'
                : 'The dashboard could not read a column it needs: the database is older than this code. The figures below are blank rather than wrong, and the rest of the console is unaffected.';
        }

        $html = View::render('staff/dashboard', [
            'pageTitle' => 'Staff Operations Console — Bulbula Brokers V1',
            'activeNav' => 'dashboard',
            'staff'     => $staff,
            'summary'   => $summary,
            'gates'     => $gates,
            'branches'  => $branches,
            'inventory' => $inventory,
            'schemaNotice' => $schemaNotice,
        ], 'staff');

        return Response::html($html);
    }

    /**
     * One-click zero-restart File Cache & OPcache Refresh from Staff Console.
     */
    public function flushCache(Request $request): Response
    {
        if (!Csrf::verify((string) $request->input('_csrf', ''))) {
            Session::flash('error', 'Security token expired.');
            return Response::redirect('/staff');
        }

        $staff = $this->staffAuth->currentStaff();
        $stats = Cache::flushAll();
        $opcacheCount = LiveReload::forceFlushAll(BULBULA_ROOT);

        if ($staff !== null) {
            $this->auditService->logStaffAction(
                (int) $staff['id'],
                'SYSTEM_CACHE_AND_OPCACHE_FLUSHED',
                'system_cache',
                1,
                null,
                ['new_global_epoch' => $stats['new_global_epoch'], 'opcache_files_invalidated' => $opcacheCount]
            );
        }

        Session::flash(
            'success',
            sprintf(
                'Cache refreshed without server restart (Epoch #%d, %d cache files cleared, %d OPcache scripts invalidated).',
                $stats['new_global_epoch'],
                $stats['files_removed'],
                $opcacheCount
            )
        );
        return Response::redirect('/staff');
    }

    /**
     * D-31, D-39, D-40, D-45 One-click Readiness Gate toggle (Administrator role).
     */
    public function toggleGate(Request $request): Response
    {
        if (!Csrf::verify((string) $request->input('_csrf', ''))) {
            Session::flash('error', 'Security token expired.');
            return Response::redirect('/staff');
        }

        $role = $this->staffAuth->currentRole();
        if (!$role->canApproveCampaigns()) {
            Session::flash('error', 'Only an Administrator can toggle V1 Readiness & Decision Gates.');
            return Response::redirect('/staff');
        }

        $gateKey  = trim((string) $request->input('gate_key', ''));
        $newState = (string) $request->input('new_state', '0') === '1';
        $staff    = $this->staffAuth->currentStaff();
        $staffId  = (int) ($staff['id'] ?? 1);

        // Only the gates that exist in the register can be toggled; anything else
        // would be an UPDATE against no row, i.e. a silent no-op with an audit entry.
        $knownGates = ['D_31_OPERATIONAL_PILOT', 'D_39_PAID_CAMPAIGNS_ENABLED', 'D_40_LAUNCH_AREA_BOUNDARY', 'D_45_STAFF_2FA_REQUIRED'];
        if (!in_array($gateKey, $knownGates, true)) {
            Session::flash('error', 'Unknown Readiness Gate; nothing was changed.');
            return Response::redirect('/staff');
        }

        // Disabling this gate in production would make the deployment guard take
        // the public site offline on the next request, so it is refused here
        // rather than leaving the console unable to sign anyone in.
        if ($gateKey === 'D_45_STAFF_2FA_REQUIRED' && !$newState && (string) Config::get('app.env', 'development') === 'production') {
            Session::flash('error', 'Staff two-factor cannot be disabled while the site runs in production.');
            return Response::redirect('/staff');
        }

        if ($gateKey !== '') {
            $this->gateRepo->setGateState($gateKey, $newState, $staffId);
            $this->auditService->logStaffAction(
                $staffId,
                'SYSTEM_GATE_TOGGLED',
                'system_gate',
                1,
                null,
                ['gate_key' => $gateKey, 'is_enabled' => $newState ? 1 : 0]
            );
            Session::flash('success', 'Readiness Gate ' . $gateKey . ' set to ' . ($newState ? 'ENABLED' : 'GATED / PENDING') . '.');
        }

        return Response::redirect('/staff');
    }
}
