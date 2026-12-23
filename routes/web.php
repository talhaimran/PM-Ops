<?php

use App\Http\Controllers\Auth\SocialSignInController;
use App\Http\Controllers\Auth\TwoFactorController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Web\AgentController;
use App\Http\Controllers\Web\AgentRoleController;
use App\Http\Controllers\Web\AgentRunController;
use App\Http\Controllers\Web\AiSettingsController;
use App\Http\Controllers\Web\ApprovalController;
use App\Http\Controllers\Web\AttachmentController;
use App\Http\Controllers\Web\AuditLogController;
use App\Http\Controllers\Web\BillingController;
use App\Http\Controllers\Web\BoardController;
use App\Http\Controllers\Web\BulkEditController;
use App\Http\Controllers\Web\CustomFieldController;
use App\Http\Controllers\Web\DashboardController;
use App\Http\Controllers\Web\GithubConnectionController;
use App\Http\Controllers\Web\GroupController;
use App\Http\Controllers\Web\ImportController;
use App\Http\Controllers\Web\InvitationController;
use App\Http\Controllers\Web\IssueController;
use App\Http\Controllers\Web\IssueExportController;
use App\Http\Controllers\Web\IssueListController;
use App\Http\Controllers\Web\IssueTypeController;
use App\Http\Controllers\Web\LabelController;
use App\Http\Controllers\Web\NotificationController;
use App\Http\Controllers\Web\PlainSearchController;
use App\Http\Controllers\Web\ProjectArchiveController;
use App\Http\Controllers\Web\ProjectCategoryController;
use App\Http\Controllers\Web\ProjectController;
use App\Http\Controllers\Web\ProjectExportController;
use App\Http\Controllers\Web\ProjectMemberController;
use App\Http\Controllers\Web\ReportController;
use App\Http\Controllers\Web\SavedFilterController;
use App\Http\Controllers\Web\SprintController;
use App\Http\Controllers\Web\StatusController;
use App\Http\Controllers\Web\SupportSessionController;
use App\Http\Controllers\Web\TimelineController;
use App\Http\Controllers\Web\UsageController;
use App\Http\Controllers\Web\VersionController;
use App\Http\Controllers\Web\WebhookController;
use App\Http\Controllers\Web\WorkspaceController;
use App\Http\Controllers\Web\WorkspaceInvitationController;
use App\Http\Controllers\Web\WorkspaceLogoController;
use App\Http\Controllers\Web\WorkspaceSettingsController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
});

// Before the /{workspace} routes, so a slug pattern never shadows them.
require __DIR__.'/auth.php';

// The emailed link: anyone can open it; accepting needs the invited address signed in.
Route::get('/invitations/{token}', [WorkspaceInvitationController::class, 'show'])->name('invitations.show')->where('token', '[A-Za-z0-9]{40}');
Route::post('/invitations/{token}', [WorkspaceInvitationController::class, 'join'])->name('invitations.join')->where('token', '[A-Za-z0-9]{40}')->middleware('auth');

// 3-R19: the one-time support-session URL from the internal admin API.
Route::get('/support/{token}', [SupportSessionController::class, 'consume'])->name('support-sessions.consume')->where('token', '[A-Za-z0-9]{64}')->middleware('throttle:30,1');

Route::middleware('auth')->group(function () {
    // Profile and the account stay global (D10); everything else lives under /{workspace}.
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::post('/profile/two-factor', [TwoFactorController::class, 'store'])->name('two-factor.enable');
    Route::post('/profile/two-factor/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:6,1')->name('two-factor.confirm');
    Route::post('/profile/two-factor/recovery-codes', [TwoFactorController::class, 'recoveryCodes'])->name('two-factor.recovery-codes');
    Route::delete('/profile/two-factor', [TwoFactorController::class, 'destroy'])->name('two-factor.disable');
    Route::delete('/profile/social/{provider}', [SocialSignInController::class, 'destroy'])->whereIn('provider', ['google', 'github'])->name('social.unlink');
    Route::post('/invitations/{invitation}/accept', [InvitationController::class, 'accept'])->name('invitations.accept')->whereNumber('invitation');

    Route::get('/workspaces/create', [WorkspaceController::class, 'create'])->name('workspaces.create');
    Route::post('/workspaces', [WorkspaceController::class, 'store'])->name('workspaces.store');
    Route::get('/workspaces/no-access', [WorkspaceController::class, 'noAccess'])->name('workspaces.no-access');
    // Outside /{workspace}: a workspace scheduled for deletion locks everyone out of its own pages (D2).
    Route::post('/workspaces/{slug}/restore', [WorkspaceController::class, 'restore'])->name('workspaces.restore')->where('slug', '[a-z0-9-]{3,40}');

    // E3: the old unprefixed pages redirect into the current workspace.
    Route::get('/{legacy}', [WorkspaceController::class, 'legacy'])->where('legacy', '(dashboard|search|projects|issues/.+|projects/.+|settings/tokens)');
});

Route::prefix('{workspace}')->where(['workspace' => '[a-z0-9-]{3,40}'])->middleware(['auth', 'workspace', 'require-2fa'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->middleware('verified')->name('dashboard');
    Route::post('/approvals/{approval}/approve', [ApprovalController::class, 'approve'])->name('approvals.approve')->whereNumber('approval');
    Route::post('/approvals/{approval}/reject', [ApprovalController::class, 'reject'])->name('approvals.reject')->whereNumber('approval');

    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])->name('notifications.read')->whereNumber('notification');

    Route::get('/settings/tokens', fn () => redirect(route('agents.index', [], false), 301));
    Route::get('/settings/agents', [AgentController::class, 'index'])->name('agents.index');
    Route::post('/settings/agents', [AgentController::class, 'store'])->name('agents.store')->middleware('confirm-access');
    Route::patch('/settings/agents/{agent}', [AgentController::class, 'update'])->name('agents.update')->middleware('confirm-access')->whereNumber('agent');
    Route::post('/settings/agents/{agent}/pause', [AgentController::class, 'pause'])->name('agents.pause')->whereNumber('agent');
    Route::post('/settings/agents/{agent}/resume', [AgentController::class, 'resume'])->name('agents.resume')->middleware('confirm-access')->whereNumber('agent');
    Route::post('/settings/agents/{agent}/regenerate', [AgentController::class, 'regenerate'])->name('agents.regenerate')->middleware('confirm-access')->whereNumber('agent');
    Route::delete('/settings/agents/{agent}', [AgentController::class, 'revoke'])->name('agents.revoke')->whereNumber('agent');
    Route::get('/settings/agents/roles', [AgentRoleController::class, 'index'])->name('agents.roles');
    Route::post('/settings/agents/roles', [AgentRoleController::class, 'store'])->name('agents.roles.store')->middleware('confirm-access');
    Route::patch('/settings/agents/roles/{role}', [AgentRoleController::class, 'update'])->name('agents.roles.update')->middleware('confirm-access')->whereNumber('role');
    Route::delete('/settings/agents/roles/{role}', [AgentRoleController::class, 'destroy'])->name('agents.roles.destroy')->whereNumber('role');
    Route::patch('/settings/agents/roles/{role}/apply', [AgentRoleController::class, 'apply'])->name('agents.roles.apply')->middleware('confirm-access')->whereNumber('role');

    Route::get('/settings/general', [WorkspaceSettingsController::class, 'general'])->name('settings.general');
    Route::patch('/settings/general', [WorkspaceSettingsController::class, 'update'])->name('settings.general.update');
    Route::delete('/settings/general', [WorkspaceSettingsController::class, 'destroy'])->name('settings.destroy');
    Route::get('/logo', [WorkspaceLogoController::class, 'show'])->name('workspace.logo')->middleware('signed:relative');
    Route::post('/settings/logo', [WorkspaceLogoController::class, 'store'])->name('settings.logo.store')->middleware('throttle:30,1,logo');
    Route::delete('/settings/logo', [WorkspaceLogoController::class, 'destroy'])->name('settings.logo.destroy');
    Route::get('/settings/members', [WorkspaceSettingsController::class, 'members'])->name('settings.members');
    Route::get('/settings/statuses', [StatusController::class, 'index'])->name('statuses.index');
    Route::patch('/settings/statuses/{status}', [StatusController::class, 'update'])->name('statuses.update')->whereNumber('status');
    Route::post('/settings/statuses/{status}/merge', [StatusController::class, 'merge'])->name('statuses.merge')->whereNumber('status');
    Route::delete('/settings/statuses/{status}', [StatusController::class, 'destroy'])->name('statuses.destroy')->whereNumber('status');
    Route::get('/settings/issue-types', [IssueTypeController::class, 'index'])->name('issue-types.index');
    Route::post('/settings/issue-types', [IssueTypeController::class, 'store'])->name('issue-types.store');
    Route::patch('/settings/issue-types/{type}', [IssueTypeController::class, 'update'])->name('issue-types.update')->whereNumber('type');
    Route::delete('/settings/issue-types/{type}', [IssueTypeController::class, 'destroy'])->name('issue-types.destroy')->whereNumber('type');
    Route::post('/settings/issue-types/presets', [IssueTypeController::class, 'preset'])->name('issue-types.presets');
    Route::put('/settings/issue-types/{type}/fields', [IssueTypeController::class, 'fields'])->name('issue-types.fields')->whereNumber('type');
    Route::put('/settings/issue-types/{type}/template', [IssueTypeController::class, 'template'])->name('issue-types.template')->whereNumber('type');
    Route::get('/settings/fields', [CustomFieldController::class, 'index'])->name('fields.index');
    Route::post('/settings/fields', [CustomFieldController::class, 'store'])->name('fields.store');
    Route::patch('/settings/fields/{field}', [CustomFieldController::class, 'update'])->name('fields.update')->whereNumber('field');
    Route::post('/settings/fields/{field}/archive', [CustomFieldController::class, 'archive'])->name('fields.archive')->whereNumber('field');
    Route::post('/settings/fields/{field}/restore', [CustomFieldController::class, 'restore'])->name('fields.restore')->whereNumber('field');
    Route::delete('/settings/fields/{field}', [CustomFieldController::class, 'destroy'])->name('fields.destroy')->whereNumber('field');
    Route::get('/settings/projects', [ProjectCategoryController::class, 'index'])->name('settings.projects');
    Route::post('/settings/categories', [ProjectCategoryController::class, 'store'])->name('categories.store');
    Route::patch('/settings/categories/{category}', [ProjectCategoryController::class, 'update'])->name('categories.update')->whereNumber('category');
    Route::post('/settings/categories/{category}/move', [ProjectCategoryController::class, 'move'])->name('categories.move')->whereNumber('category');
    Route::delete('/settings/categories/{category}', [ProjectCategoryController::class, 'destroy'])->name('categories.destroy')->whereNumber('category');
    Route::patch('/settings/projects/{project:key}/category', [ProjectCategoryController::class, 'assign'])->name('projects.category');
    Route::get('/settings/groups', [GroupController::class, 'index'])->name('settings.groups');
    Route::post('/settings/groups', [GroupController::class, 'store'])->name('groups.store');
    Route::patch('/settings/groups/{group}', [GroupController::class, 'update'])->name('groups.update')->whereNumber('group');
    Route::delete('/settings/groups/{group}', [GroupController::class, 'destroy'])->name('groups.destroy')->whereNumber('group');
    Route::post('/settings/groups/{group}/members', [GroupController::class, 'addMembers'])->name('groups.members.store')->middleware('confirm-access')->whereNumber('group');
    Route::delete('/settings/groups/{group}/members/{user}', [GroupController::class, 'removeMember'])->name('groups.members.destroy')->whereNumber(['group', 'user']);
    Route::get('/settings/audit-log', [AuditLogController::class, 'index'])->name('settings.audit-log');
    Route::get('/settings/usage', UsageController::class)->name('settings.usage');
    Route::get('/settings/billing', BillingController::class)->name('settings.billing');
    Route::get('/settings/security', [WorkspaceSettingsController::class, 'security'])->name('settings.security');
    Route::patch('/settings/security', [WorkspaceSettingsController::class, 'updateSecurity'])->name('settings.security.update');
    Route::patch('/settings/agent-policy', [WorkspaceSettingsController::class, 'updateAgentPolicy'])->name('settings.agent-policy.update')->middleware('confirm-access');
    Route::get('/settings/ai', [AiSettingsController::class, 'show'])->name('settings.ai');
    Route::patch('/settings/ai', [AiSettingsController::class, 'update'])->name('settings.ai.update')->middleware('confirm-access');
    Route::delete('/settings/ai', [AiSettingsController::class, 'destroy'])->name('settings.ai.destroy');
    Route::patch('/settings/ai/cap', [AiSettingsController::class, 'cap'])->name('settings.ai.cap');
    Route::patch('/settings/ai/run-limits', [AiSettingsController::class, 'runLimits'])->name('settings.ai.run-limits');
    Route::patch('/settings/ai/mode-c', [AiSettingsController::class, 'modeC'])->name('settings.ai.mode-c');
    Route::patch('/settings/sign-in-methods', [WorkspaceSettingsController::class, 'updateSignInMethods'])->name('settings.sign-in-methods.update');
    Route::get('/settings/audit-log/export', [AuditLogController::class, 'export'])->name('settings.audit-log.export');
    Route::post('/settings/members/invitations', [WorkspaceSettingsController::class, 'invite'])->name('settings.invitations.store')->middleware('confirm-access')->middleware('throttle:invites');
    Route::post('/settings/members/invitations/{invitation}/resend', [WorkspaceSettingsController::class, 'resend'])->name('settings.invitations.resend')->middleware('confirm-access')->whereNumber('invitation')->middleware('throttle:invites');
    Route::delete('/settings/members/invitations/{invitation}', [WorkspaceSettingsController::class, 'revoke'])->name('settings.invitations.destroy')->whereNumber('invitation');
    Route::patch('/settings/members/{user}', [WorkspaceSettingsController::class, 'updateMember'])->name('settings.members.update')->middleware('confirm-access')->whereNumber('user');
    Route::delete('/settings/members/{user}', [WorkspaceSettingsController::class, 'removeMember'])->name('settings.members.destroy')->whereNumber('user');
    // Spec 7.15 offboarding (5-R14..5-R16): web only, Owners and Admins.
    Route::post('/settings/members/{user}/deactivate', [WorkspaceSettingsController::class, 'deactivateMember'])->name('settings.members.deactivate')->whereNumber('user');
    Route::post('/settings/members/{user}/reactivate', [WorkspaceSettingsController::class, 'reactivateMember'])->name('settings.members.reactivate')->middleware('confirm-access')->whereNumber('user');
    Route::post('/settings/members/{user}/reassign/preview', [WorkspaceSettingsController::class, 'previewReassign'])->name('settings.members.reassign.preview')->whereNumber('user');
    Route::post('/settings/members/{user}/reassign', [WorkspaceSettingsController::class, 'reassign'])->name('settings.members.reassign')->whereNumber('user')->middleware('throttle:10,1,bulk');

    Route::get('/projects', [ProjectController::class, 'index'])->name('projects.index');
    Route::post('/projects', [ProjectController::class, 'store'])->name('projects.store');
    Route::get('/search', [IssueListController::class, 'search'])->name('search');
    // 4-R20: plain-English search, people only (session), one bucket per person.
    Route::post('/search/ai', PlainSearchController::class)->name('search.ai')->middleware('throttle:10,1,plain-search');
    Route::post('/saved-filters', [SavedFilterController::class, 'store'])->name('saved-filters.store');
    Route::patch('/saved-filters/{savedFilter}', [SavedFilterController::class, 'update'])->name('saved-filters.update')->whereNumber('savedFilter');
    Route::delete('/saved-filters/{savedFilter}', [SavedFilterController::class, 'destroy'])->name('saved-filters.destroy')->whereNumber('savedFilter');
    Route::post('/saved-filters/{savedFilter}/star', [SavedFilterController::class, 'star'])->name('saved-filters.star')->whereNumber('savedFilter');
    Route::delete('/saved-filters/{savedFilter}/star', [SavedFilterController::class, 'unstar'])->name('saved-filters.unstar')->whereNumber('savedFilter');
    // 10-R13: dashboards, people only.
    Route::get('/dashboards/{dashboard}', [DashboardController::class, 'show'])->middleware('verified')->name('dashboards.show')->whereNumber('dashboard');
    Route::post('/dashboards', [DashboardController::class, 'store'])->name('dashboards.store');
    Route::patch('/dashboards/{dashboard}', [DashboardController::class, 'update'])->name('dashboards.update')->whereNumber('dashboard');
    Route::delete('/dashboards/{dashboard}', [DashboardController::class, 'destroy'])->name('dashboards.destroy')->whereNumber('dashboard');
    Route::post('/dashboards/{dashboard}/copy', [DashboardController::class, 'copy'])->name('dashboards.copy')->whereNumber('dashboard');
    Route::put('/dashboards/{dashboard}/layout', [DashboardController::class, 'layout'])->name('dashboards.layout')->whereNumber('dashboard');
    Route::post('/dashboards/{dashboard}/widgets', [DashboardController::class, 'storeWidget'])->name('dashboards.widgets.store')->whereNumber('dashboard');
    Route::patch('/dashboards/{dashboard}/widgets/{widget}', [DashboardController::class, 'updateWidget'])->name('dashboards.widgets.update')->whereNumber(['dashboard', 'widget']);
    Route::delete('/dashboards/{dashboard}/widgets/{widget}', [DashboardController::class, 'destroyWidget'])->name('dashboards.widgets.destroy')->whereNumber(['dashboard', 'widget']);
    // 4-R16, 4-R17: web bulk edit (Search and the project list). Apply and Undo share one bucket (up to 500 updates each).
    Route::post('/bulk-edit/preview', [BulkEditController::class, 'preview'])->name('bulk-edit.preview');
    Route::post('/bulk-edit/apply', [BulkEditController::class, 'apply'])->name('bulk-edit.apply')->middleware('throttle:10,1,bulk');
    Route::post('/bulk-edit/undo', [BulkEditController::class, 'undo'])->name('bulk-edit.undo')->middleware('throttle:10,1,bulk');
    // Before /issues/{key}, which would take "export.csv" for a key.
    Route::get('/issues/export.csv', IssueExportController::class)->name('issues.export')->middleware('throttle:10,1');
    Route::get('/issues/{key}', [IssueController::class, 'show'])->name('issues.show');
    Route::get('/issues/{key}/parent-options', [IssueController::class, 'parentOptions'])->name('issues.parent-options')->middleware('throttle:60,1');
    Route::patch('/issues/{key}', [IssueController::class, 'update'])->name('issues.update');
    Route::delete('/issues/{key}', [IssueController::class, 'destroy'])->name('issues.destroy');
    Route::post('/issues/{key}/restore', [IssueController::class, 'restore'])->name('issues.restore');
    Route::post('/issues/{key}/clone', [IssueController::class, 'clone'])->name('issues.clone');
    Route::post('/issues/{key}/links', [IssueController::class, 'link'])->name('issues.links.store');
    Route::delete('/issues/{key}/links', [IssueController::class, 'unlink'])->name('issues.links.destroy');
    Route::post('/issues/{key}/watchers', [IssueController::class, 'watch'])->name('issues.watchers.store');
    Route::delete('/issues/{key}/watchers', [IssueController::class, 'unwatch'])->name('issues.watchers.destroy');
    Route::post('/comments/{comment}/restore', [IssueController::class, 'restoreComment'])->name('comments.restore');
    Route::post('/issues/{key}/move', [BoardController::class, 'move'])->name('issues.move');
    Route::post('/issues/{key}/rank', [SprintController::class, 'rank'])->name('issues.rank');
    Route::post('/issues/{key}/comments', [IssueController::class, 'comment'])->name('issues.comments.store');
    // Spec 7.8: uploads (one bucket per person) and signed downloads (6-R9: the signature and the session's access, both).
    Route::post('/issues/{key}/attachments', [AttachmentController::class, 'store'])->name('issues.attachments.store')->middleware('throttle:30,1,attachments');
    Route::get('/attachments/{attachment}', [AttachmentController::class, 'show'])->name('attachments.show')->whereNumber('attachment')->middleware('signed:relative');
    // 6-R12: soft delete with an Undo (signed undo_sig) that restores it.
    Route::delete('/attachments/{attachment}', [AttachmentController::class, 'destroy'])->name('attachments.destroy')->whereNumber('attachment');
    Route::post('/attachments/{attachment}/restore', [AttachmentController::class, 'restore'])->name('attachments.restore')->whereNumber('attachment');
    // Step B: in-app agent runs, only ever their starter's (B-D6).
    Route::post('/issues/{key}/runs', [AgentRunController::class, 'start'])->name('runs.store');
    Route::post('/runs', [AgentRunController::class, 'startMany'])->name('runs.many');
    Route::post('/runs/{run}/cancel', [AgentRunController::class, 'cancel'])->name('runs.cancel')->whereNumber('run');
    Route::post('/runs/{run}/apply', [AgentRunController::class, 'apply'])->name('runs.apply')->whereNumber('run');
    Route::post('/runs/{run}/discard', [AgentRunController::class, 'discard'])->name('runs.discard')->whereNumber('run');
    Route::post('/runs/{run}/changes/{change}/apply', [AgentRunController::class, 'apply'])->name('runs.changes.apply')->whereNumber(['run', 'change']);
    Route::post('/runs/{run}/changes/{change}/discard', [AgentRunController::class, 'discard'])->name('runs.changes.discard')->whereNumber(['run', 'change']);
    Route::patch('/comments/{comment}', [IssueController::class, 'updateComment'])->name('comments.update');
    Route::delete('/comments/{comment}', [IssueController::class, 'destroyComment'])->name('comments.destroy');
    Route::post('/comments/{comment}/reactions', [IssueController::class, 'react'])->name('comments.reactions.store')->whereNumber('comment');
    Route::delete('/comments/{comment}/reactions', [IssueController::class, 'unreact'])->name('comments.reactions.destroy')->whereNumber('comment');

    Route::prefix('/projects/{project:key}')->name('projects.')->group(function () {
        Route::get('/', [BoardController::class, 'show'])->name('show');
        Route::post('/columns', [BoardController::class, 'storeColumn'])->name('columns.store');
        Route::patch('/columns/{column}', [BoardController::class, 'updateColumn'])->name('columns.update')->scopeBindings();
        Route::delete('/columns/{column}', [BoardController::class, 'destroyColumn'])->name('columns.destroy')->scopeBindings();
        // 10-R10, 10-R11: WIP limits (project Admins) and each person's board view.
        Route::put('/columns/{column}/wip-limit', [BoardController::class, 'updateWipLimit'])->name('columns.wip-limit')->scopeBindings();
        Route::put('/board/preferences', [BoardController::class, 'savePreferences'])->name('board.preferences');
        Route::post('/columns/{column}/statuses', [StatusController::class, 'attach'])->name('columns.statuses.store')->scopeBindings();
        Route::delete('/columns/{column}/statuses/{status}', [StatusController::class, 'detach'])->name('columns.statuses.destroy')->scopeBindings()->whereNumber('status');
        Route::get('/backlog', [SprintController::class, 'backlog'])->name('backlog');
        Route::get('/issues', [IssueListController::class, 'index'])->name('issues.index');
        Route::post('/sprints', [SprintController::class, 'store'])->name('sprints.store');
        Route::patch('/sprints/{sprint}', [SprintController::class, 'update'])->name('sprints.update')->scopeBindings();
        Route::delete('/sprints/{sprint}', [SprintController::class, 'destroy'])->name('sprints.destroy')->scopeBindings();
        Route::post('/sprints/{sprint}/start', [SprintController::class, 'start'])->name('sprints.start')->scopeBindings();
        Route::post('/sprints/{sprint}/complete', [SprintController::class, 'complete'])->name('sprints.complete')->scopeBindings();
        // Spec 7.7: versions and the release page (anyone who may contribute writes, 8-R2).
        Route::get('/versions', [VersionController::class, 'index'])->name('versions.index');
        Route::post('/versions', [VersionController::class, 'store'])->name('versions.store');
        Route::get('/versions/{version}', [VersionController::class, 'show'])->name('versions.show')->scopeBindings()->whereNumber('version');
        Route::patch('/versions/{version}', [VersionController::class, 'update'])->name('versions.update')->scopeBindings()->whereNumber('version');
        Route::post('/versions/{version}/release', [VersionController::class, 'release'])->name('versions.release')->scopeBindings()->whereNumber('version');
        // 8-R13: release notes (web and people only); the draft calls the AI provider, so it is throttled per person.
        Route::post('/versions/{version}/notes/draft', [VersionController::class, 'draftNotes'])->name('versions.notes.draft')->scopeBindings()->whereNumber('version')->middleware('throttle:10,1,release-notes');
        Route::post('/versions/{version}/notes', [VersionController::class, 'publishNotes'])->name('versions.notes.publish')->scopeBindings()->whereNumber('version');
        // 10-R6, 10-R16: reports and their CSV (the .csv route first: report names have no dot).
        Route::get('/reports/{report}.csv', [ReportController::class, 'csv'])->name('reports.csv')->where('report', '[a-z_]+')->middleware('throttle:30,1,report-csv');
        Route::get('/reports/{report?}', [ReportController::class, 'show'])->name('reports.show')->where('report', '[a-z_]+');
        // 10-R12: the timeline (drags use issues.update).
        Route::get('/timeline', [TimelineController::class, 'show'])->name('timeline');
        Route::get('/settings', [ProjectController::class, 'settings'])->name('settings');
        // 10-R1: planning settings (web, people, project Admins).
        Route::patch('/planning', [ProjectController::class, 'updatePlanning'])->name('planning.update');
        Route::get('/mentionable', [ProjectController::class, 'mentionable'])->name('mentionable');
        Route::post('/join', [ProjectController::class, 'join'])->name('join');
        Route::post('/archive', [ProjectArchiveController::class, 'archive'])->name('archive');
        Route::post('/restore', [ProjectArchiveController::class, 'restore'])->name('restore');
        // 5-R18, 6-R17: the full export, a zip of JSON and files (ResolveWorkspace lets Owners and Admins of an archived workspace reach it).
        Route::get('/export.zip', ProjectExportController::class)->name('export')->middleware('throttle:10,1,project-export');
        Route::post('/issues', [IssueController::class, 'store'])->name('issues.store');
        // 5-R17: CSV import (web and people only); upload, preview and import share one bucket per person.
        Route::get('/import', [ImportController::class, 'show'])->name('import');
        Route::post('/import/upload', [ImportController::class, 'upload'])->name('import.upload')->middleware('throttle:10,1,import');
        Route::post('/import/preview', [ImportController::class, 'preview'])->name('import.preview')->middleware('throttle:10,1,import');
        Route::post('/import', [ImportController::class, 'store'])->name('import.store')->middleware('throttle:10,1,import');
        // 7-R15: GitHub repos (web and people only, project Admins). Connect and token update call GitHub, so they share a bucket.
        Route::get('/github', [GithubConnectionController::class, 'index'])->name('github.index');
        Route::post('/github', [GithubConnectionController::class, 'store'])->name('github.store')->middleware('throttle:10,1,github');
        Route::patch('/github/{connection}', [GithubConnectionController::class, 'update'])->name('github.update')->whereNumber('connection')->middleware('throttle:10,1,github');
        Route::delete('/github/{connection}', [GithubConnectionController::class, 'destroy'])->name('github.destroy')->whereNumber('connection');
        // Spec 7.14 (7-R20): webhooks (web and people only, project Admins). Test and Resend share one bucket per person.
        Route::get('/webhooks', [WebhookController::class, 'index'])->name('webhooks.index');
        Route::post('/webhooks', [WebhookController::class, 'store'])->name('webhooks.store')->middleware('confirm-access');
        Route::patch('/webhooks/{webhook}', [WebhookController::class, 'update'])->name('webhooks.update')->middleware('confirm-access')->whereNumber('webhook');
        Route::delete('/webhooks/{webhook}', [WebhookController::class, 'destroy'])->name('webhooks.destroy')->whereNumber('webhook');
        Route::post('/webhooks/{webhook}/rotate', [WebhookController::class, 'rotate'])->name('webhooks.rotate')->middleware('confirm-access')->whereNumber('webhook');
        Route::post('/webhooks/{webhook}/test', [WebhookController::class, 'test'])->name('webhooks.test')->whereNumber('webhook')->middleware('throttle:10,1,webhooks');
        Route::get('/webhooks/{webhook}/deliveries', [WebhookController::class, 'deliveries'])->name('webhooks.deliveries')->whereNumber('webhook');
        Route::post('/webhooks/{webhook}/deliveries/{delivery}/resend', [WebhookController::class, 'resend'])->name('webhooks.resend')->whereNumber('webhook')->middleware('throttle:10,1,webhooks');
        Route::post('/labels', [LabelController::class, 'store'])->name('labels.store');
        Route::patch('/labels/{label}', [LabelController::class, 'update'])->name('labels.update')->scopeBindings();
        Route::delete('/labels/{label}', [LabelController::class, 'destroy'])->name('labels.destroy')->scopeBindings();
        Route::patch('/', [ProjectController::class, 'update'])->name('update');
        Route::delete('/', [ProjectController::class, 'destroy'])->name('destroy');
        Route::post('/invitations', [ProjectMemberController::class, 'invite'])->name('invitations.store')->middleware('confirm-access')->middleware('throttle:invites');
        Route::delete('/invitations/{invitation}', [ProjectMemberController::class, 'revoke'])->name('invitations.destroy')->scopeBindings();
        Route::patch('/members/{user}', [ProjectMemberController::class, 'update'])->name('members.update')->middleware('confirm-access');
        Route::delete('/members/{user}', [ProjectMemberController::class, 'destroy'])->name('members.destroy');
        Route::post('/groups', [GroupController::class, 'attach'])->name('groups.store')->middleware('confirm-access');
        Route::patch('/groups/{group}', [GroupController::class, 'changeRole'])->name('groups.update')->middleware('confirm-access')->whereNumber('group');
        Route::delete('/groups/{group}', [GroupController::class, 'detach'])->name('groups.destroy')->whereNumber('group');
    });
});
