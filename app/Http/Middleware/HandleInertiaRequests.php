<?php

namespace App\Http\Middleware;

use App\Models\CustomField;
use App\Services\AiSettingsService;
use App\Services\BillingLink;
use App\Services\BulkEditService;
use App\Services\CurrentWorkspace;
use App\Services\FieldValueService;
use App\Services\IssueTypeService;
use App\Services\NotificationService;
use App\Services\ProjectService;
use App\Services\SavedFilterService;
use App\Services\WorkspaceUsage;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => [
                'user' => $request->user(),
            ],
            // Spec 7.0a: the workspace the page acts in and the switcher's list.
            'workspace' => function () use ($request) {
                $workspace = app(CurrentWorkspace::class)->id() ? app(CurrentWorkspace::class)->get() : null;

                return $workspace && $request->user() ? [
                    'id' => $workspace->id, 'name' => $workspace->name, 'slug' => $workspace->slug,
                    'role' => $request->user()->workspaceRole($workspace)?->value,
                    // 3-R16: WorkspaceBanners shows the suspended notice.
                    'state' => $workspace->state(),
                    'logo' => $workspace->logoUrl(),
                    // 11-R5: the settings header shows the Fields tab to whoever may create a field (project Admins too).
                    ...(self::inSettings($request) ? ['can_manage_fields' => $request->user()->can('view', [CustomField::class, $workspace])] : []),
                ] : null;
            },
            // 3-R19: "Support session: {staff} is viewing as {user}, ends at HH:MM" (server time).
            'support_session' => fn () => ($s = $request->attributes->get('support_session'))
                ? ['staff' => $s->staff_name, 'user' => $s->target->name, 'ends_at' => $s->ends_at->format('H:i')]
                : null,
            // 3-R24: the Billing link and banners (WorkspaceBanners).
            'billing' => fn () => ($workspace = app(CurrentWorkspace::class)->id() ? app(CurrentWorkspace::class)->get() : null) && $request->user()
                ? app(BillingLink::class)->banners($workspace, $request->user(), $request->attributes->has('support_session')) : null,
            // 6-R13: {percent, used_mb, allowed_mb} at 90% of storage_mb, for Owners and Admins (WorkspaceBanners).
            'storage' => fn () => app(CurrentWorkspace::class)->id() && $request->user()
                ? app(WorkspaceUsage::class)->storageWarning(app(CurrentWorkspace::class)->get(), $request->user()) : null,
            'workspaces' => fn () => $request->user()?->workspaces()
                ->when($request->attributes->get('support_session'), fn ($q, $s) => $q->whereKey($s->workspace_id))
                ->orderBy('name')->get(['name', 'slug', 'logo_path'])
                ->map(fn ($w) => ['name' => $w->name, 'slug' => $w->slug, 'logo' => $w->logoUrl()])->all() ?? [],
            // Spec 8 (A5): only whether a provider is set; plain-English search and Mode C hide their controls without one.
            'ai' => fn () => ['enabled' => app(CurrentWorkspace::class)->id() && app(AiSettingsService::class)->for(app(CurrentWorkspace::class)->get()) !== null],
            // 3-R25: the bell's count; one indexed query.
            'unread_notifications' => fn () => $request->user() && app(CurrentWorkspace::class)->id() ? app(NotificationService::class)->unreadCount($request->user(), app(CurrentWorkspace::class)->get()) : 0,
            // 4-R12: the sidebar's starred saved filters ({id, name, url}, at most 20).
            'starredFilters' => fn () => $request->user() && app(CurrentWorkspace::class)->id() ? app(SavedFilterService::class)->starred($request->user()) : [],
            // 5-R6: the sidebar's Projects section.
            'sidebarProjects' => fn () => $request->user() && app(CurrentWorkspace::class)->id() ? app(ProjectService::class)->sidebar($request->user()) : ['groups' => [], 'more' => false],
            // 9-R4: the workspace's types once, for IssueTypeIcon and the type pickers.
            'issue_types' => fn () => $request->user() && app(CurrentWorkspace::class)->id() ? app(IssueTypeService::class)->options(app(CurrentWorkspace::class)->get()) : [],
            // 11-R20: each type's template and live fields (definitions only, by type name) for the forms, the issue view and labels.
            // shortcut: skipped on the settings pages only (they never draw issue fields), not per page; make it lazy per page if the rest show in profiling.
            'field_defs' => fn () => $request->user() && app(CurrentWorkspace::class)->id() && ! self::inSettings($request)
                ? collect(app(FieldValueService::class)->definitions(app(CurrentWorkspace::class)->get()))->mapWithKeys(fn ($t) => [$t['name'] => ['template' => $t['template'], 'fields' => $t['fields']]])->all() : (object) [],
            'bulkLimit' => fn () => BulkEditService::limit(),
            'edition' => config('pm.edition'),
            'flash' => [
                'token' => fn () => $request->session()->get('token'),
                'tokenAgent' => fn () => $request->session()->get('token_agent'),
                // 7-R9: {value, url}: a webhook's signing secret, only in the response right after it is made or rotated.
                'secret' => fn () => $request->session()->get('secret'),
                // 7-R15: {value, url, repo}: a GitHub connection's webhook secret and payload URL, only right after it is made.
                'githubSecret' => fn () => $request->session()->get('githubSecret'),
                // 7-R11: {webhook, status, code, error, duration_ms} after "Send test event".
                'webhookTest' => fn () => $request->session()->get('webhookTest'),
                // Spec 7.0c: what the plan-limit dialog shows after a refused action.
                'planLimit' => fn () => $request->session()->get('planLimit'),
                // ConfirmAccess: {hasPassword, providers} after a refused action, for ConfirmAccessDialog.
                'confirmAccess' => fn () => $request->session()->get('confirmAccess'),
                // Spec 7.0e: shown once, right after they are made.
                'recoveryCodes' => fn () => $request->session()->get('recoveryCodes'),
                // {message, method, url, data}: what the toast sends back when the person picks Undo (UndoService).
                'undo' => fn () => $request->session()->get('undo'),
                // A notice the toast shows after a save that went through (e.g. no date shifts proposed: too many follow).
                'warning' => fn () => $request->session()->get('warning'),
                // 3-R9: {project, emails} after a save mentioned someone who isn't in the project, for a project admin's invite prompt.
                'mentionInvite' => fn () => $request->session()->get('mention_invite'),
                // Spec 7.5: {key, shifts: [{key, start_date, due_date, note}]} after a due date moved and "ask" shifted nothing, for the shift dialog.
                'dateShift' => fn () => $request->session()->get('dateShift'),
                // Spec 7.11: {key, version, url, yours, theirs, by, at} after a stale save, for the conflict dialog (EditConflict).
                'conflict' => fn () => $request->session()->get('conflict'),
                // 4-R16: {preview: {items, skipped, warned}} or {result: {applied, skipped}} for the bulk edit bar.
                'bulk' => fn () => $request->session()->get('bulk'),
            ],
        ];
    }

    /** Workspace settings pages: they carry their own field data and never draw an issue's fields. */
    private static function inSettings(Request $request): bool
    {
        return str_starts_with((string) $request->route()?->getName(), 'settings.') || in_array(strstr((string) $request->route()?->getName(), '.', true), ['statuses', 'issue-types', 'fields'], true);
    }
}
