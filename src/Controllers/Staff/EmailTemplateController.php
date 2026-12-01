<?php
declare(strict_types=1);
namespace Bulbula\Controllers\Staff;

use Bulbula\Core\Csrf;
use Bulbula\Core\Request;
use Bulbula\Core\Response;
use Bulbula\Core\Session;
use Bulbula\Core\View;
use Bulbula\Services\AuditService;
use Bulbula\Services\EmailTemplateCatalog;
use Bulbula\Services\EmailTemplateService;
use Bulbula\Services\StaffAuthService;

/** Admin-only, draft-first transactional email designer. Never sends an email. */
final class EmailTemplateController
{
    public function __construct(
        private readonly StaffAuthService $auth = new StaffAuthService(),
        private readonly EmailTemplateService $templates = new EmailTemplateService(),
        private readonly AuditService $audit = new AuditService()
    ) {}

    public function index(Request $request): Response
    {
        $key = (string)$request->query('type', 'registration_code');
        if (!isset(EmailTemplateCatalog::LABELS[$key])) return Response::redirect('/staff/email-templates');
        $rows = $this->templates->revisions($key);
        $active = $this->templates->activeId($key);
        $selected = (int)$request->query('revision', 0);
        $revision = null;
        foreach ($rows as $row) {
            if (($selected > 0 && (int)$row['id'] === $selected) || ($selected === 0 && (int)$row['id'] === $active)) { $revision = $row; break; }
        }
        $initial = EmailTemplateCatalog::initial($key);
        // A rejected save leaves the operator's work here for exactly one render.
        $pending = Session::get('email_template_pending');
        if (!is_array($pending) || (string)($pending['key'] ?? '') !== $key) {
            $pending = null;
        } else {
            Session::forget('email_template_pending');
        }
        return Response::html(View::render('staff/email-templates', [
            'pageTitle'=>'Email designs — Staff Console', 'activeNav'=>'email-templates', 'staff'=>$this->auth->currentStaff(),
            'key'=>$key, 'catalog'=>$this->templates->list(), 'revisions'=>$rows, 'activeId'=>$active,
            'selectedRevision'=>$revision, 'initial'=>$initial, 'pendingInput'=>$pending,
            'requiredToken'=>'{{'.EmailTemplateCatalog::required($key).'}}',
        ], 'staff'));
    }

    public function save(Request $request): Response
    {
        $key = (string)$request->input('template_key', '');
        if (!$this->csrfOk($request)) {
            $this->rememberDraft($request, $key);
            Session::flash('error', 'Security session expired. Nothing was saved, and your design is still in the editor — save it again.');
            return Response::redirect($this->editorUrl($key));
        }
        if (!$this->isAdministrator()) {
            Session::flash('error', 'Only an Administrator can change email designs.');
            return Response::redirect($this->editorUrl($key));
        }
        if (!isset(EmailTemplateCatalog::LABELS[$key])) return Response::redirect('/staff/email-templates');
        $actor = (int)($this->auth->currentStaff()['id'] ?? 0);
        try {
            $id = $this->templates->saveDraft($key, (string)$request->input('subject', ''), (string)$request->input('html', ''), (string)$request->input('text', ''), (string)$request->input('project', ''), $actor);
            $this->audit->logStaffAction($actor, 'EMAIL_TEMPLATE_DRAFT_SAVED', 'email_template_revision', $id, null, ['type'=>$key]);
            Session::forget('email_template_pending');
            Session::flash('success', 'Draft saved. It will not affect outgoing emails until you publish it.');
            return Response::redirect('/staff/email-templates?type=' . rawurlencode($key) . '&revision=' . $id);
        } catch (\InvalidArgumentException $e) {
            $this->rememberDraft($request, $key);
            Session::flash('error', $e->getMessage());
        } catch (\Throwable) {
            $this->rememberDraft($request, $key);
            Session::flash('error', 'Could not safely save this design. No active email was changed.');
        }
        return Response::redirect('/staff/email-templates?type=' . rawurlencode($key));
    }

    public function publish(Request $request): Response
    {
        $key = (string)$request->input('template_key', '');
        $revision = (int)$request->input('revision_id', 0);
        if (!$this->csrfOk($request)) {
            Session::flash('error', 'Security session expired. Nothing was published.');
            return Response::redirect($this->editorUrl($key, $revision));
        }
        if (!$this->isAdministrator()) {
            Session::flash('error', 'Only an Administrator can publish email designs.');
            return Response::redirect($this->editorUrl($key, $revision));
        }
        if (!isset(EmailTemplateCatalog::LABELS[$key])) return Response::redirect('/staff/email-templates');
        $actor = (int)($this->auth->currentStaff()['id'] ?? 0);
        try {
            $this->templates->publish($key, $revision);
            $this->audit->logStaffAction($actor, 'EMAIL_TEMPLATE_PUBLISHED', 'email_template_revision', $revision, null, ['type'=>$key]);
            Session::flash('success', 'Published. Future emails of this type now use this design; earlier revisions remain available for rollback.');
        } catch (\Throwable) { Session::flash('error', 'Could not publish this revision; the currently active design remains unchanged.'); }
        return Response::redirect('/staff/email-templates?type=' . rawurlencode($key) . '&revision=' . $revision);
    }

    /** Token check and role check are reported separately: they are not the same failure. */
    private function csrfOk(Request $request): bool
    {
        return Csrf::verify((string)$request->input('_csrf', ''));
    }

    private function isAdministrator(): bool
    {
        return $this->auth->currentRole()->canApproveCampaigns();
    }

    /** Where a rejected or completed action should land, keeping the chosen design. */
    private function editorUrl(string $key, int $revision = 0): string
    {
        if (!isset(EmailTemplateCatalog::LABELS[$key])) return '/staff/email-templates';
        $url = '/staff/email-templates?type=' . rawurlencode($key);
        return $revision > 0 ? $url . '&revision=' . $revision : $url;
    }

    /** Keep a rejected submission for the next render instead of discarding typed work. */
    private function rememberDraft(Request $request, string $key): void
    {
        if (!isset(EmailTemplateCatalog::LABELS[$key])) return;
        $html = (string)$request->input('html', '');
        if (strlen($html) > 200000) return;
        Session::set('email_template_pending', [
            'key'     => $key,
            'subject' => (string)$request->input('subject', ''),
            'html'    => $html,
            'text'    => (string)$request->input('text', ''),
            'project' => (string)$request->input('project', ''),
        ]);
    }
}
