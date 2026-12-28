<?php

use App\Enums\AgentRunChangeStatus;
use App\Enums\AgentRunStatus;
use App\Enums\AgentStatus;
use App\Enums\ProjectRole;
use App\Enums\WorkspaceRole;
use App\Events\AgentRunChanged;
use App\Mcp\Servers\LocalPmServer;
use App\Mcp\Servers\PmServer;
use App\Mcp\Tools;
use App\Models\Agent;
use App\Models\AgentRole;
use App\Models\AgentRun;
use App\Models\AgentRunChange;
use App\Models\AiProvider;
use App\Models\Column;
use App\Models\Comment;
use App\Models\CustomField;
use App\Models\Dashboard;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Label;
use App\Models\Project;
use App\Models\ProjectCategory;
use App\Models\SavedFilter;
use App\Models\Sprint;
use App\Models\Status;
use App\Models\User;
use App\Models\Version;
use App\Models\Workspace;
use App\Services\AgentService;
use App\Services\ApprovalService;
use App\Services\AttachmentService;
use App\Services\ColumnService;
use App\Services\CommentService;
use App\Services\CurrentWorkspace;
use App\Services\DashboardService;
use App\Services\GroupService;
use App\Services\InvitationService;
use App\Services\IssueService;
use App\Services\LabelService;
use App\Services\NotificationService;
use App\Services\SprintService;
use App\Services\StatusService;
use App\Services\VersionService;
use App\Services\WorkspaceMemberService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Laravel\Passport\AuthCode;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\StreamedResponse;

/*
 * Spec 7.0a: acting in workspace A, nothing of workspace B is ever shown or changed, and B's ids and keys
 * get the same error as ids and keys that don't exist. ann is in A and B (and Admin of B's projects, with Delete-level
 * agents, so only the workspace boundary stops her); bob is only in B. B's text all carries the marker "B-SECRET".
 *
 * Every registered route and MCP tool needs a case below or a reasoned exemption; a new one fails
 * the coverage test until it gets one.
 */

const B_MARKER = 'B-SECRET';

/** Placeholders: {P} project key, {I} issue key, {C} comment id, {COL}/{COLN} column id/name, {L}/{LN} label id/name, {S}/{SN} sprint id/name, {V}/{VN} version id/name, {T} token id, {INV} invitation id, {AR} approval request id, {N} notification id, {U} user id, {E} member email, {RUN}/{RCH} agent run/change id, {ROLE} custom agent role id, {SF} saved filter id, {CAT} project category id, {G}/{GH} group id/handle, {WH}/{WD} webhook id and delivery id, {GC} GitHub connection id, {AT}/{ATS} attachment id and its link's signed query (for A's prefix), {DB}/{DW} dashboard and widget id. */
function isolationRouteCases(): array
{
    $confirm = ['confirm' => true];

    return [
        // REST API, as ann with her workspace A token.
        'PATCH api/v1/comments/{comment}' => ['api/v1/comments/{C}', ['body' => 'x']],
        'DELETE api/v1/comments/{comment}' => ['api/v1/comments/{C}', $confirm],
        'GET api/v1/issues' => ['api/v1/issues?q=secret', []],
        // ann's own private filter in B, and a shared-with-OPS one's project key: neither shows or runs from A.
        'GET api/v1/saved-filters' => ['api/v1/saved-filters', []],
        'GET api/v1/saved-filters/{savedFilter}/issues' => ['api/v1/saved-filters/{SF}/issues', []],
        'PATCH api/v1/issues/bulk' => ['api/v1/issues/bulk', ['updates' => [['key' => '{I}', 'title' => 'x']]]],
        'GET api/v1/issues/{key}' => ['api/v1/issues/{I}', []],
        'PATCH api/v1/issues/{key}' => ['api/v1/issues/{I}', ['title' => 'x']],
        'DELETE api/v1/issues/{key}' => ['api/v1/issues/{I}', $confirm],
        'GET api/v1/issues/{key}/activity' => ['api/v1/issues/{I}/activity', []],
        'GET api/v1/issues/{key}/tree' => ['api/v1/issues/{I}/tree', []],
        'POST api/v1/issues/{key}/comments' => ['api/v1/issues/{I}/comments', ['body' => 'x']],
        // Spec 7.8 (6-R15): B's attachment by id. The upload needs a file, so it has its own case below (with the web's).
        'GET api/v1/attachments/{attachment}' => ['api/v1/attachments/{AT}', []],
        'POST api/v1/issues/{key}/attachments' => ['api/v1/issues/{I}/attachments', []],
        'POST api/v1/issues/{key}/move' => ['api/v1/issues/{I}/move', ['status' => '{COLN}']],
        'POST api/v1/issues/{key}/rank' => ['api/v1/issues/{I}/rank', ['sprint' => '{SN}']],
        // Links: B's issue as the target (from A's WEB-1), and as the issue in the URL.
        'POST api/v1/issues/{key}/clone' => ['api/v1/issues/{I}/clone', ['links' => true, 'attachments' => true]],
        'POST api/v1/issues/{key}/links' => ['api/v1/issues/WEB-1/links', ['type' => 'blocks', 'to' => '{I}']],
        'DELETE api/v1/issues/{key}/links' => ['api/v1/issues/{I}/links', ['type' => 'blocks', 'to' => 'WEB-1']],
        'POST api/v1/comments/{comment}/reactions' => ['api/v1/comments/{C}/reactions', ['emoji' => '👍']],
        'DELETE api/v1/comments/{comment}/reactions' => ['api/v1/comments/{C}/reactions', ['emoji' => '👍']],
        'POST api/v1/issues/{key}/watchers' => ['api/v1/issues/{I}/watchers', []],
        'DELETE api/v1/issues/{key}/watchers' => ['api/v1/issues/{I}/watchers', []],
        'GET api/v1/me/issues' => ['api/v1/me/issues', []],
        // Take no id: whoami names only the token's own workspace; updates are only the calling agent's, in A.
        // Not compared: the rate-limit counter it reports differs between any two calls.
        'GET api/v1/me' => ['api/v1/me', [], false],
        'GET api/v1/me/updates' => ['api/v1/me/updates', []],
        'GET api/v1/projects' => ['api/v1/projects', []],
        // B has OPS too: creating it in A must work (keys are unique per workspace) and reveal nothing.
        'POST api/v1/projects' => ['api/v1/projects', ['key' => '{P}', 'name' => 'x'], false],
        'GET api/v1/projects/{key}' => ['api/v1/projects/{P}', []],
        // 11-R18: B's custom type by name answers like a type that doesn't exist.
        'GET api/v1/issue-types/{type}' => ['api/v1/issue-types/{ITN}', []],
        'PATCH api/v1/projects/{key}' => ['api/v1/projects/{P}', ['name' => 'x']],
        'DELETE api/v1/projects/{key}' => ['api/v1/projects/{P}', $confirm],
        'GET api/v1/projects/{key}/backlog' => ['api/v1/projects/{P}/backlog', []],
        'GET api/v1/projects/{key}/board' => ['api/v1/projects/{P}/board', []],
        'GET api/v1/projects/{key}/columns' => ['api/v1/projects/{P}/columns', []],
        'POST api/v1/projects/{key}/columns' => ['api/v1/projects/{P}/columns', ['name' => 'x']],
        'PATCH api/v1/projects/{key}/columns/{name}' => ['api/v1/projects/{P}/columns/{COLN}', ['name' => 'x']],
        'DELETE api/v1/projects/{key}/columns/{name}' => ['api/v1/projects/{P}/columns/{COLN}', $confirm],
        'POST api/v1/projects/{key}/invitations' => ['api/v1/projects/{P}/invitations', ['email' => 'x@example.com', 'role' => 'member']],
        'GET api/v1/projects/{key}/issues' => ['api/v1/projects/{P}/issues', []],
        'POST api/v1/projects/{key}/issues' => ['api/v1/projects/{P}/issues', ['title' => 'x']],
        'POST api/v1/projects/{key}/issues/bulk' => ['api/v1/projects/{P}/issues/bulk', ['issues' => [['title' => 'x']]]],
        'GET api/v1/projects/{key}/labels' => ['api/v1/projects/{P}/labels', []],
        'POST api/v1/projects/{key}/labels' => ['api/v1/projects/{P}/labels', ['name' => 'x']],
        'PATCH api/v1/projects/{key}/labels/{name}' => ['api/v1/projects/{P}/labels/{LN}', ['name' => 'x']],
        'DELETE api/v1/projects/{key}/labels/{name}' => ['api/v1/projects/{P}/labels/{LN}', $confirm],
        'GET api/v1/projects/{key}/members' => ['api/v1/projects/{P}/members', []],
        'PATCH api/v1/projects/{key}/members/{email}' => ['api/v1/projects/{P}/members/{E}', ['role' => 'viewer']],
        'DELETE api/v1/projects/{key}/members/{email}' => ['api/v1/projects/{P}/members/{E}', $confirm],
        'GET api/v1/projects/{key}/sprints' => ['api/v1/projects/{P}/sprints', []],
        'POST api/v1/projects/{key}/sprints' => ['api/v1/projects/{P}/sprints', []],
        'GET api/v1/projects/{key}/sprints/{sprint}' => ['api/v1/projects/{P}/sprints/{SN}', []],
        'PATCH api/v1/projects/{key}/sprints/{sprint}' => ['api/v1/projects/{P}/sprints/{SN}', ['goal' => 'x']],
        'DELETE api/v1/projects/{key}/sprints/{sprint}' => ['api/v1/projects/{P}/sprints/{SN}', $confirm],
        'GET api/v1/projects/{key}/versions' => ['api/v1/projects/{P}/versions', []],
        'POST api/v1/projects/{key}/versions' => ['api/v1/projects/{P}/versions', ['name' => 'x']],
        'GET api/v1/projects/{key}/versions/{versionRef}' => ['api/v1/projects/{P}/versions/{VN}', []],
        'PATCH api/v1/projects/{key}/versions/{versionRef}' => ['api/v1/projects/{P}/versions/{VN}', ['name' => 'x']],
        'POST api/v1/projects/{key}/versions/{versionRef}/release' => ['api/v1/projects/{P}/versions/{VN}/release', ['move_open_issues_to' => 'none', ...$confirm]],
        'GET api/v1/projects/{key}/versions/{versionRef}/release-notes-sources' => ['api/v1/projects/{P}/versions/{VN}/release-notes-sources', []],
        'POST api/v1/projects/{key}/sprints/{sprint}/complete' => ['api/v1/projects/{P}/sprints/{SN}/complete', ['confirm' => true, 'move_open_issues_to' => 'backlog']],
        'POST api/v1/projects/{key}/sprints/{sprint}/start' => ['api/v1/projects/{P}/sprints/{SN}/start', []],
        'GET api/v1/projects/{key}/summary' => ['api/v1/projects/{P}/summary', []],
        // 10-R15: B's project and its version answer like missing ones.
        'GET api/v1/projects/{key}/reports/{report}' => ['api/v1/projects/{P}/reports/burnup?version={VN}', []],
        // 10-R12: B's project, and B's issue as an expand key, answer like missing ones.
        'GET api/v1/projects/{key}/timeline' => ['api/v1/projects/{P}/timeline?expand[]={I}', []],
        // 10-R15: ann's own private dashboard in B neither lists nor opens from A.
        'GET api/v1/dashboards' => ['api/v1/dashboards', []],
        'GET api/v1/dashboards/{dashboard}' => ['api/v1/dashboards/{DB}', []],

        // Web, as ann signed in, inside workspace A's URL prefix.
        'PATCH {workspace}/comments/{comment}' => ['alpha/comments/{C}', ['body' => 'x']],
        'DELETE {workspace}/comments/{comment}' => ['alpha/comments/{C}', []],
        'POST {workspace}/comments/{comment}/restore' => ['alpha/comments/{C}/restore', []],
        'GET {workspace}/dashboard' => ['alpha/dashboard', []],
        // Spec 7.8: a link signed for A's prefix naming B's attachment. The upload needs a file, so it has its own case below.
        'GET {workspace}/attachments/{attachment}' => ['alpha/attachments/{AT}?{ATS}', []],
        'POST {workspace}/issues/{key}/attachments' => ['alpha/issues/{I}/attachments', []],
        // 6-R12: B's attachment deleted, then restored with a made-up Undo, from A's prefix.
        'DELETE {workspace}/attachments/{attachment}' => ['alpha/attachments/{AT}', []],
        'POST {workspace}/attachments/{attachment}/restore' => ['alpha/attachments/{AT}/restore', ['undo_sig' => 'x']],
        'POST {workspace}/approvals/{approval}/approve' => ['alpha/approvals/{AR}/approve', ['confirm_changed' => true]],
        'POST {workspace}/approvals/{approval}/reject' => ['alpha/approvals/{AR}/reject', ['note' => 'x']],
        // Step B: B's issue and ann's B agent; then ann's own run in B, and (child in A) her run in A with B's change.
        'POST {workspace}/issues/{key}/runs' => ['alpha/issues/{I}/runs', ['agent' => '{T}', 'instruction' => 'x']],
        'POST {workspace}/runs' => ['alpha/runs', ['issues' => ['{I}'], 'agent' => '{T}', 'instruction' => 'x']],
        'POST {workspace}/runs/{run}/cancel' => ['alpha/runs/{RUN}/cancel', []],
        'POST {workspace}/runs/{run}/apply' => ['alpha/runs/{RUN}/apply', []],
        'POST {workspace}/runs/{run}/discard' => ['alpha/runs/{RUN}/discard', []],
        'POST {workspace}/runs/{run}/changes/{change}/apply' => ['alpha/runs/{RUN}/changes/{RCH}/apply', []],
        'POST {workspace}/runs/{run}/changes/{change}/discard' => ['alpha/runs/{RUN}/changes/{RCH}/discard', []],
        'GET {workspace}/notifications' => ['alpha/notifications', []],
        'POST {workspace}/notifications/read-all' => ['alpha/notifications/read-all', []],
        'POST {workspace}/notifications/{notification}/read' => ['alpha/notifications/{N}/read', []],
        'GET {workspace}/search' => ['alpha/search?q=secret', []],
        // 4-R20: A has no provider (B's is never borrowed), so B's names and a missing name answer alike; the options test is below.
        'POST {workspace}/search/ai' => ['alpha/search/ai', ['text' => 'issues in {P} labelled {LN} for {E} in {SN}']],
        'POST {workspace}/saved-filters' => ['alpha/saved-filters', ['name' => 'x', 'filter' => ['type' => ['bug']], 'visibility' => 'project', 'project' => '{P}']],
        'PATCH {workspace}/saved-filters/{savedFilter}' => ['alpha/saved-filters/{SF}', ['name' => 'x']],
        'DELETE {workspace}/saved-filters/{savedFilter}' => ['alpha/saved-filters/{SF}', []],
        'POST {workspace}/saved-filters/{savedFilter}/star' => ['alpha/saved-filters/{SF}/star', []],
        'DELETE {workspace}/saved-filters/{savedFilter}/star' => ['alpha/saved-filters/{SF}/star', []],
        'GET {workspace}/issues/export.csv' => ['alpha/issues/export.csv?project={P}', []],
        // 4-R16/17: B's key is dropped (preview) and not found (apply), as a missing key is; Undo takes only a token bound to the person and workspace (BulkEditTest).
        'POST {workspace}/bulk-edit/preview' => ['alpha/bulk-edit/preview', ['keys' => ['{I}'], 'changes' => ['priority' => 'high']]],
        'POST {workspace}/bulk-edit/apply' => ['alpha/bulk-edit/apply', ['items' => [['key' => '{I}', 'version' => 1]], 'changes' => ['delete' => true]]],
        'POST {workspace}/bulk-edit/undo' => ['alpha/bulk-edit/undo', ['token' => '{I}']],
        'GET {workspace}/issues/{key}' => ['alpha/issues/{I}', []],
        'GET {workspace}/issues/{key}/parent-options' => ['alpha/issues/{I}/parent-options?q=secret', []],
        'PATCH {workspace}/issues/{key}' => ['alpha/issues/{I}', ['title' => 'x']],
        'DELETE {workspace}/issues/{key}' => ['alpha/issues/{I}', []],
        'POST {workspace}/issues/{key}/comments' => ['alpha/issues/{I}/comments', ['body' => 'x']],
        'POST {workspace}/issues/{key}/move' => ['alpha/issues/{I}/move', ['status' => '{COLN}']],
        'POST {workspace}/issues/{key}/rank' => ['alpha/issues/{I}/rank', ['sprint' => '{SN}']],
        'POST {workspace}/issues/{key}/restore' => ['alpha/issues/{I}/restore', []],
        'POST {workspace}/issues/{key}/clone' => ['alpha/issues/{I}/clone', ['links' => true, 'attachments' => true]],
        'POST {workspace}/issues/{key}/links' => ['alpha/issues/WEB-1/links', ['type' => 'blocks', 'to' => '{I}']],
        'DELETE {workspace}/issues/{key}/links' => ['alpha/issues/{I}/links', ['type' => 'blocks', 'to' => 'WEB-1']],
        'POST {workspace}/comments/{comment}/reactions' => ['alpha/comments/{C}/reactions', ['emoji' => '👍']],
        'DELETE {workspace}/comments/{comment}/reactions' => ['alpha/comments/{C}/reactions', ['emoji' => '👍']],
        'GET {workspace}/projects/{project}/mentionable' => ['alpha/projects/{P}/mentionable', []],
        'POST {workspace}/issues/{key}/watchers' => ['alpha/issues/{I}/watchers', []],
        'DELETE {workspace}/issues/{key}/watchers' => ['alpha/issues/{I}/watchers', []],
        'GET {workspace}/projects' => ['alpha/projects', []],
        'POST {workspace}/projects' => ['alpha/projects', ['key' => '{P}', 'name' => 'x'], false],
        'GET {workspace}/projects/{project}' => ['alpha/projects/{P}', []],
        'PATCH {workspace}/projects/{project}' => ['alpha/projects/{P}', ['name' => 'x']],
        'DELETE {workspace}/projects/{project}' => ['alpha/projects/{P}', $confirm],
        // 8-R2: versions are found through the route's project only, so B's id and a missing one answer alike.
        'GET {workspace}/projects/{project}/versions' => ['alpha/projects/{P}/versions', []],
        'POST {workspace}/projects/{project}/versions' => ['alpha/projects/{P}/versions', ['name' => 'x']],
        'GET {workspace}/projects/{project}/versions/{version}' => ['alpha/projects/{P}/versions/{V}', []],
        'PATCH {workspace}/projects/{project}/versions/{version}' => ['alpha/projects/{P}/versions/{V}', ['name' => 'x']],
        'POST {workspace}/projects/{project}/versions/{version}/release' => ['alpha/projects/{P}/versions/{V}/release', ['move_open_issues_to' => 'none', ...$confirm]],
        'POST {workspace}/projects/{project}/versions/{version}/notes/draft' => ['alpha/projects/{P}/versions/{V}/notes/draft', []],
        'POST {workspace}/projects/{project}/versions/{version}/notes' => ['alpha/projects/{P}/versions/{V}/notes', ['notes' => 'x']],
        // 10-R6, 10-R16: reports read the route's project only.
        'GET {workspace}/projects/{project}/reports' => ['alpha/projects/{P}/reports', []],
        'GET {workspace}/projects/{project}/reports/{report?}' => ['alpha/projects/{P}/reports/cycle_time', []],
        'GET {workspace}/projects/{project}/reports/{report}.csv' => ['alpha/projects/{P}/reports/cycle_time.csv', []],
        'GET {workspace}/projects/{project}/timeline' => ['alpha/projects/{P}/timeline?expand[]={I}', []],
        // 10-R13: B's dashboard and widget (ann owns both) answer like missing ones; B's project can't be shared into or named by a widget.
        'GET {workspace}/dashboards/{dashboard}' => ['alpha/dashboards/{DB}', []],
        'POST {workspace}/dashboards' => ['alpha/dashboards', ['name' => 'x', 'visibility' => 'project', 'project' => '{P}']],
        'PATCH {workspace}/dashboards/{dashboard}' => ['alpha/dashboards/{DB}', ['name' => 'x']],
        'DELETE {workspace}/dashboards/{dashboard}' => ['alpha/dashboards/{DB}', []],
        'POST {workspace}/dashboards/{dashboard}/copy' => ['alpha/dashboards/{DB}/copy', []],
        'PUT {workspace}/dashboards/{dashboard}/layout' => ['alpha/dashboards/{DB}/layout', ['widgets' => [['id' => '{DW}', 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1]]]],
        'POST {workspace}/dashboards/{dashboard}/widgets' => ['alpha/dashboards/{DB}/widgets', ['type' => 'breakdown', 'settings' => ['project' => '{P}']]],
        'PATCH {workspace}/dashboards/{dashboard}/widgets/{widget}' => ['alpha/dashboards/{DB}/widgets/{DW}', ['settings' => []]],
        'DELETE {workspace}/dashboards/{dashboard}/widgets/{widget}' => ['alpha/dashboards/{DB}/widgets/{DW}', []],
        'GET {workspace}/projects/{project}/backlog' => ['alpha/projects/{P}/backlog', []],
        'POST {workspace}/projects/{project}/columns' => ['alpha/projects/{P}/columns', ['name' => 'x']],
        'POST {workspace}/projects/{project}/columns/{column}/statuses' => ['alpha/projects/{P}/columns/{COL}/statuses', ['status' => '{STN}']],
        'DELETE {workspace}/projects/{project}/columns/{column}/statuses/{status}' => ['alpha/projects/{P}/columns/{COL}/statuses/{ST}', []],
        'PATCH {workspace}/projects/{project}/columns/{column}' => ['alpha/projects/{P}/columns/{COL}', ['name' => 'x']],
        'DELETE {workspace}/projects/{project}/columns/{column}' => ['alpha/projects/{P}/columns/{COL}', []],
        // 10-R10, 10-R11: a column is found in the route's project only; preferences are the route project's.
        'PUT {workspace}/projects/{project}/columns/{column}/wip-limit' => ['alpha/projects/{P}/columns/{COL}/wip-limit', ['limit' => 3]],
        'PUT {workspace}/projects/{project}/board/preferences' => ['alpha/projects/{P}/board/preferences', ['swimlanes' => 'epic']],
        'POST {workspace}/projects/{project}/invitations' => ['alpha/projects/{P}/invitations', ['email' => 'x@example.com', 'role' => 'member']],
        'DELETE {workspace}/projects/{project}/invitations/{invitation}' => ['alpha/projects/{P}/invitations/{INV}', []],
        'GET {workspace}/projects/{project}/issues' => ['alpha/projects/{P}/issues', []],
        'POST {workspace}/projects/{project}/issues' => ['alpha/projects/{P}/issues', ['title' => 'x']],
        'POST {workspace}/projects/{project}/labels' => ['alpha/projects/{P}/labels', ['name' => 'x']],
        'PATCH {workspace}/projects/{project}/labels/{label}' => ['alpha/projects/{P}/labels/{L}', ['name' => 'x']],
        'DELETE {workspace}/projects/{project}/labels/{label}' => ['alpha/projects/{P}/labels/{L}', []],
        'PATCH {workspace}/projects/{project}/members/{user}' => ['alpha/projects/{P}/members/{U}', ['role' => 'viewer']],
        'DELETE {workspace}/projects/{project}/members/{user}' => ['alpha/projects/{P}/members/{U}', []],
        'GET {workspace}/projects/{project}/settings' => ['alpha/projects/{P}/settings', []],
        'PATCH {workspace}/projects/{project}/planning' => ['alpha/projects/{P}/planning', ['sprints_enabled' => false, 'estimate_unit' => 'hours']],
        'POST {workspace}/projects/{project}/join' => ['alpha/projects/{P}/join', []],
        'POST {workspace}/projects/{project}/sprints' => ['alpha/projects/{P}/sprints', []],
        'PATCH {workspace}/projects/{project}/sprints/{sprint}' => ['alpha/projects/{P}/sprints/{S}', ['goal' => 'x']],
        'DELETE {workspace}/projects/{project}/sprints/{sprint}' => ['alpha/projects/{P}/sprints/{S}', []],
        'POST {workspace}/projects/{project}/sprints/{sprint}/complete' => ['alpha/projects/{P}/sprints/{S}/complete', ['confirm' => true, 'move_open_issues_to' => 'backlog']],
        'POST {workspace}/projects/{project}/sprints/{sprint}/start' => ['alpha/projects/{P}/sprints/{S}/start', []],
        // The old tokens page only redirects.
        'GET {workspace}/settings/tokens' => ['alpha/settings/tokens', []],
        'GET {workspace}/settings/agents' => ['alpha/settings/agents', []],
        'POST {workspace}/settings/agents' => ['alpha/settings/agents', ['name' => 'x', 'level' => 'read', 'projects' => ['{P}']]],
        'PATCH {workspace}/settings/agents/{agent}' => ['alpha/settings/agents/{T}', ['name' => 'x', 'level' => 'read']],
        'POST {workspace}/settings/agents/{agent}/pause' => ['alpha/settings/agents/{T}/pause', []],
        'POST {workspace}/settings/agents/{agent}/resume' => ['alpha/settings/agents/{T}/resume', []],
        'POST {workspace}/settings/agents/{agent}/regenerate' => ['alpha/settings/agents/{T}/regenerate', []],
        'DELETE {workspace}/settings/agents/{agent}' => ['alpha/settings/agents/{T}', []],
        'GET {workspace}/settings/agents/roles' => ['alpha/settings/agents/roles', []],
        'POST {workspace}/settings/agents/roles' => ['alpha/settings/agents/roles', ['name' => 'x', 'instructions' => 'x', 'allowed_tools' => ['read_issue']], false],
        'PATCH {workspace}/settings/agents/roles/{role}' => ['alpha/settings/agents/roles/{ROLE}', ['name' => 'x', 'instructions' => 'x', 'allowed_tools' => ['read_issue']]],
        'DELETE {workspace}/settings/agents/roles/{role}' => ['alpha/settings/agents/roles/{ROLE}', []],
        'PATCH {workspace}/settings/agents/roles/{role}/apply' => ['alpha/settings/agents/roles/{ROLE}/apply', ['apply_mode' => 'apply']],
        'PATCH {workspace}/settings/agent-policy' => ['alpha/settings/agent-policy', ['agents_enabled' => true]],
        'GET {workspace}/settings/ai' => ['alpha/settings/ai', []],
        'PATCH {workspace}/settings/ai' => ['alpha/settings/ai', ['provider' => 'anthropic', 'model' => 'claude-x', 'api_key' => 'sk-alpha']],
        'DELETE {workspace}/settings/ai' => ['alpha/settings/ai', []],
        'PATCH {workspace}/settings/ai/cap' => ['alpha/settings/ai/cap', ['monthly_token_cap' => 5]],
        'PATCH {workspace}/settings/ai/run-limits' => ['alpha/settings/ai/run-limits', ['max_steps' => 5, 'token_budget' => 5000, 'timeout_seconds' => 60]],
        'PATCH {workspace}/settings/ai/mode-c' => ['alpha/settings/ai/mode-c', ['mode_c_enabled' => false]],
        'GET {workspace}/settings/general' => ['alpha/settings/general', []],
        // 6-D4: the logo takes no ids; A has none, so B's logo is unreachable from A's prefix and the answers match.
        'GET {workspace}/logo' => ['alpha/logo?{LGS}', []],
        'POST {workspace}/settings/logo' => ['alpha/settings/logo', []],
        'DELETE {workspace}/settings/logo' => ['alpha/settings/logo', []],
        'PATCH {workspace}/settings/general' => ['alpha/settings/general', ['name' => 'Alpha', 'slug' => 'alpha', 'members_can_create_projects' => true]],
        // A wrong confirmation: deleting A for real would end the remaining cases.
        'DELETE {workspace}/settings/general' => ['alpha/settings/general', ['confirm_slug' => '{P}']],
        'GET {workspace}/settings/members' => ['alpha/settings/members', []],
        // Filtering A's log by a user of B shows nothing of B.
        // Spec 7.15: archiving and categories. B's project and category answer like missing ones.
        'POST {workspace}/projects/{project}/archive' => ['alpha/projects/{P}/archive', []],
        'POST {workspace}/projects/{project}/restore' => ['alpha/projects/{P}/restore', []],
        // 5-R17: CSV import. B's project answers like a missing one before any upload is read or kept.
        'GET {workspace}/projects/{project}/import' => ['alpha/projects/{P}/import', []],
        'POST {workspace}/projects/{project}/import/upload' => ['alpha/projects/{P}/import/upload', []],
        'POST {workspace}/projects/{project}/import/preview' => ['alpha/projects/{P}/import/preview', ['mapping' => ['title' => 0]]],
        'POST {workspace}/projects/{project}/import' => ['alpha/projects/{P}/import', ['mapping' => ['title' => 0], 'upload' => str_repeat('0', 64)]],
        // Spec 7.14: GitHub connections. B's project and connection answer like missing ones, before GitHub is called.
        'GET {workspace}/projects/{project}/github' => ['alpha/projects/{P}/github', []],
        'POST {workspace}/projects/{project}/github' => ['alpha/projects/{P}/github', ['repo' => 'acme/web', 'token' => 'github_pat_11ABCDEFG0123456789_abcdefghijklmnop']],
        'PATCH {workspace}/projects/{project}/github/{connection}' => ['alpha/projects/{P}/github/{GC}', ['token' => 'github_pat_11ABCDEFG0123456789_abcdefghijklmnop']],
        'DELETE {workspace}/projects/{project}/github/{connection}' => ['alpha/projects/{P}/github/{GC}', []],
        // Spec 7.14: webhooks and their log. B's project, webhook and delivery answer like missing ones, before anything is sent.
        'GET {workspace}/projects/{project}/webhooks' => ['alpha/projects/{P}/webhooks', []],
        'POST {workspace}/projects/{project}/webhooks' => ['alpha/projects/{P}/webhooks', ['url' => 'https://hooks.example.com/x', 'events' => ['issue.created']]],
        'PATCH {workspace}/projects/{project}/webhooks/{webhook}' => ['alpha/projects/{P}/webhooks/{WH}', ['active' => false]],
        'DELETE {workspace}/projects/{project}/webhooks/{webhook}' => ['alpha/projects/{P}/webhooks/{WH}', []],
        'POST {workspace}/projects/{project}/webhooks/{webhook}/rotate' => ['alpha/projects/{P}/webhooks/{WH}/rotate', []],
        'POST {workspace}/projects/{project}/webhooks/{webhook}/test' => ['alpha/projects/{P}/webhooks/{WH}/test', []],
        'GET {workspace}/projects/{project}/webhooks/{webhook}/deliveries' => ['alpha/projects/{P}/webhooks/{WH}/deliveries', []],
        'POST {workspace}/projects/{project}/webhooks/{webhook}/deliveries/{delivery}/resend' => ['alpha/projects/{P}/webhooks/{WH}/deliveries/{WD}/resend', []],
        // 5-R18: the project export. B's project answers like a missing one.
        'GET {workspace}/projects/{project}/export.zip' => ['alpha/projects/{P}/export.zip', []],
        'GET {workspace}/settings/projects' => ['alpha/settings/projects', []],
        'POST {workspace}/settings/categories' => ['alpha/settings/categories', ['name' => 'x'], false],
        'PATCH {workspace}/settings/categories/{category}' => ['alpha/settings/categories/{CAT}', ['name' => 'x']],
        'POST {workspace}/settings/categories/{category}/move' => ['alpha/settings/categories/{CAT}/move', ['direction' => 'up']],
        'DELETE {workspace}/settings/categories/{category}' => ['alpha/settings/categories/{CAT}', []],
        'PATCH {workspace}/settings/projects/{project}/category' => ['alpha/settings/projects/{P}/category', ['category_id' => '{CAT}']],
        // Spec 7.15: groups. B's group, its handle and its people answer like missing ones.
        'GET {workspace}/settings/groups' => ['alpha/settings/groups', []],
        'POST {workspace}/settings/groups' => ['alpha/settings/groups', ['name' => 'x', 'handle' => 'new-group'], false],
        'PATCH {workspace}/settings/groups/{group}' => ['alpha/settings/groups/{G}', ['name' => 'x', 'handle' => 'x-team']],
        'DELETE {workspace}/settings/groups/{group}' => ['alpha/settings/groups/{G}', []],
        'POST {workspace}/settings/groups/{group}/members' => ['alpha/settings/groups/{G}/members', ['emails' => ['{E}']]],
        'DELETE {workspace}/settings/groups/{group}/members/{user}' => ['alpha/settings/groups/{G}/members/{U}', []],
        'POST {workspace}/projects/{project}/groups' => ['alpha/projects/{P}/groups', ['group' => '{GH}', 'role' => 'member']],
        'PATCH {workspace}/projects/{project}/groups/{group}' => ['alpha/projects/{P}/groups/{G}', ['role' => 'admin']],
        'DELETE {workspace}/projects/{project}/groups/{group}' => ['alpha/projects/{P}/groups/{G}', []],
        'GET {workspace}/settings/statuses' => ['alpha/settings/statuses', []],
        'PATCH {workspace}/settings/statuses/{status}' => ['alpha/settings/statuses/{ST}', ['name' => 'x']],
        'POST {workspace}/settings/statuses/{status}/merge' => ['alpha/settings/statuses/{ST}/merge', ['into' => '{STN}']],
        'DELETE {workspace}/settings/statuses/{status}' => ['alpha/settings/statuses/{ST}', []],
        // Spec 7.6: B's type (custom, named with the marker) answers like a missing one.
        'GET {workspace}/settings/issue-types' => ['alpha/settings/issue-types', []],
        'POST {workspace}/settings/issue-types' => ['alpha/settings/issue-types', ['name' => 'x', 'icon' => 'Star', 'color' => 'teal', 'level' => 0], false],
        'PATCH {workspace}/settings/issue-types/{type}' => ['alpha/settings/issue-types/{IT}', ['name' => 'x']],
        'DELETE {workspace}/settings/issue-types/{type}' => ['alpha/settings/issue-types/{IT}', []],
        // 11-R9, 11-R19, 11-R4: a type's fields and template (B's field named in the list is an unknown field in A), the presets.
        'PUT {workspace}/settings/issue-types/{type}/fields' => ['alpha/settings/issue-types/{IT}/fields', ['fields' => [['field' => '{FDN}']]]],
        'PUT {workspace}/settings/issue-types/{type}/template' => ['alpha/settings/issue-types/{IT}/template', ['description_template' => 'x']],
        'POST {workspace}/settings/issue-types/presets' => ['alpha/settings/issue-types/presets', ['preset' => 'spike'], false],
        // 11-R5: Settings → Fields; B's field (named with the marker) answers like a missing one.
        'GET {workspace}/settings/fields' => ['alpha/settings/fields', []],
        'POST {workspace}/settings/fields' => ['alpha/settings/fields', ['name' => 'Isolation score', 'type' => 'number'], false],
        'PATCH {workspace}/settings/fields/{field}' => ['alpha/settings/fields/{FD}', ['name' => 'x']],
        'POST {workspace}/settings/fields/{field}/archive' => ['alpha/settings/fields/{FD}/archive', []],
        'POST {workspace}/settings/fields/{field}/restore' => ['alpha/settings/fields/{FD}/restore', []],
        'DELETE {workspace}/settings/fields/{field}' => ['alpha/settings/fields/{FD}', []],
        'GET {workspace}/settings/audit-log' => ['alpha/settings/audit-log?actor={U}', []],
        'GET {workspace}/settings/audit-log/export' => ['alpha/settings/audit-log/export?actor={U}', []],
        // Takes no id: it must count only A's people and projects (B has more of both).
        'GET {workspace}/settings/usage' => ['alpha/settings/usage', []],
        // Takes no id: the redirect token (fresh nonce each time, so not compared) names A only; B's slug is the separate test below.
        'GET {workspace}/settings/billing' => ['alpha/settings/billing', [], false],
        'GET {workspace}/settings/security' => ['alpha/settings/security', []],
        'PATCH {workspace}/settings/security' => ['alpha/settings/security', ['require_2fa' => false]],
        'PATCH {workspace}/settings/sign-in-methods' => ['alpha/settings/sign-in-methods', ['sign_in_methods' => ['password']]],
        'POST {workspace}/settings/members/invitations' => ['alpha/settings/members/invitations', ['email' => 'x@example.com', 'role' => 'member', 'project' => '{P}']],
        'POST {workspace}/settings/members/invitations/{invitation}/resend' => ['alpha/settings/members/invitations/{INV}/resend', []],
        'DELETE {workspace}/settings/members/invitations/{invitation}' => ['alpha/settings/members/invitations/{INV}', []],
        'PATCH {workspace}/settings/members/{user}' => ['alpha/settings/members/{U}', ['role' => 'member']],
        'DELETE {workspace}/settings/members/{user}' => ['alpha/settings/members/{U}', []],
        // Spec 7.15 offboarding: B's person answers like a missing one, and B's issues are never moved (a deactivated one: below).
        'POST {workspace}/settings/members/{user}/deactivate' => ['alpha/settings/members/{U}/deactivate', []],
        'POST {workspace}/settings/members/{user}/reactivate' => ['alpha/settings/members/{U}/reactivate', []],
        'POST {workspace}/settings/members/{user}/reassign/preview' => ['alpha/settings/members/{U}/reassign/preview', ['to' => 'ann@example.com']],
        'POST {workspace}/settings/members/{user}/reassign' => ['alpha/settings/members/{U}/reassign', ['to' => 'ann@example.com', 'items' => [['key' => '{I}', 'version' => 1]]]],
    ];
}

/** Routes that never take a workspace object's id or key, with the reason. */
function isolationExemptRoutes(): array
{
    $auth = 'account sign-in flow, no workspace data';

    return [
        'GET /' => 'public welcome page',
        'GET _scramble/dev-tools/devtools.js' => 'API docs asset',
        'GET docs/api' => 'API docs', 'GET docs/api.json' => 'API docs',
        'GET up' => 'health check', 'GET sanctum/csrf-cookie' => 'CSRF cookie',
        'GET storage/{path}' => 'framework file route', 'PUT storage/{path}' => 'framework file route',
        'GET mcp' => 'MCP transport; every tool is covered below', 'POST mcp' => 'MCP transport; every tool is covered below', 'DELETE mcp' => 'MCP transport; every tool is covered below',
        'GET profile' => 'account page, global by D10', 'PATCH profile' => 'account page, global by D10', 'DELETE profile' => 'account page, global by D10',
        'PUT password' => $auth,
        'GET two-factor-challenge' => $auth, 'POST two-factor-challenge' => $auth,
        'GET auth/{provider}/redirect' => $auth, 'GET auth/{provider}/callback' => $auth,
        'DELETE profile/social/{provider}' => 'account sign-in methods, global by D10',
        'POST profile/two-factor' => 'account 2FA, global by D10', 'POST profile/two-factor/confirm' => 'account 2FA, global by D10',
        'POST profile/two-factor/recovery-codes' => 'account 2FA, global by D10', 'DELETE profile/two-factor' => 'account 2FA, global by D10',
        // Invitations belong to the invitee, who may accept one from any workspace (InvitationTest, HardeningTest).
        'POST invitations/{invitation}/accept' => 'addressed to the invitee across workspaces',
        'GET invitations/{token}' => 'addressed by the emailed token, not a workspace id; InvitationTest',
        'POST invitations/{token}' => 'addressed by the emailed token, not a workspace id; InvitationTest',
        'GET {legacy}' => 'redirects into the current workspace only; UrlPrefixTest',
        'GET workspaces/create' => 'creates a new workspace; EditionTest', 'POST workspaces' => 'creates a new workspace; EditionTest',
        'GET workspaces/no-access' => 'shown only with no workspace; WorkspaceSwitchTest',
        'POST workspaces/{slug}/restore' => "finds the slug among the user's own workspaces, Owner only; WorkspaceDeletionTest",
        'GET confirm-password' => $auth, 'POST confirm-password' => $auth, 'POST email/verification-notification' => $auth,
        'GET forgot-password' => $auth, 'POST forgot-password' => $auth, 'GET login' => $auth, 'POST login' => $auth,
        'POST logout' => $auth, 'GET register' => $auth, 'POST register' => $auth, 'POST reset-password' => $auth,
        'GET reset-password/{token}' => $auth, 'GET verify-email' => $auth, 'GET verify-email/{id}/{hash}' => $auth,
        // A-D3 OAuth: discovery and client registration hold no workspace data; the token works in its agent's
        // workspace and the consent screen lists only the current one's agents (cases below, McpOAuthSecurityTest).
        'GET .well-known/oauth-protected-resource' => 'OAuth discovery metadata', 'GET .well-known/oauth-protected-resource/{path}' => 'OAuth discovery metadata',
        'GET .well-known/oauth-authorization-server' => 'OAuth discovery metadata', 'GET .well-known/oauth-authorization-server/{path}' => 'OAuth discovery metadata',
        'POST oauth/register' => 'OAuth client registration, no workspace data', 'POST oauth/token' => 'OAuth code exchange; the agent was picked on consent',
        'GET oauth/authorize' => 'consent screen; lists only the current workspace\'s agents (below)',
        'POST oauth/authorize' => 'consent; takes only my agents in the current workspace (below)', 'DELETE oauth/authorize' => 'consent refused; changes nothing',
        // 3-R14: the channel names carry the ids; the channel cases below check them.
        'GET broadcasting/auth' => 'live channel auth; channels covered below', 'POST broadcasting/auth' => 'live channel auth; channels covered below',
        // 3-R18: the service API takes only PM_INTERNAL_API_TOKEN(_NEXT); a user's token or session is a 401 (below, AdminApiSecurityTest).
        ...collect([
            'GET internal/v1/workspaces', 'GET internal/v1/workspaces/{id}', 'GET internal/v1/workspaces/{id}/usage',
            'PUT internal/v1/workspaces/{id}/entitlements', 'PUT internal/v1/workspaces/{id}/entitlements/{key}', 'DELETE internal/v1/workspaces/{id}/entitlements/{key}',
            'POST internal/v1/workspaces/{id}/suspend', 'POST internal/v1/workspaces/{id}/unsuspend', 'POST internal/v1/workspaces/{id}/archive',
            'POST internal/v1/workspaces/{id}/restore', 'POST internal/v1/workspaces/{id}/support-sessions',
        ])->mapWithKeys(fn ($r) => [$r => 'internal admin API, service token only (below)'])->all(),
        // 3-R19: addressed by a one-time token; the session it opens stays in its own workspace (below, SupportSessionTest).
        'GET support/{token}' => 'one-time support-session URL; stays in its workspace (below)',
        // 7-R16: addressed by the connection's hook_id and signed with its secret; links only that project's issues (below, GithubInboundTest).
        'POST github/webhook/{hook_id}' => "GitHub inbound, the connection's hook_id and secret only (below)",
    ];
}

function isolationToolCases(): array
{
    $confirm = ['confirm' => true];

    return [
        Tools\ListProjects::class => [],
        Tools\GetProject::class => ['project' => '{P}'],
        Tools\GetReport::class => ['project' => '{P}', 'report' => 'burnup', 'version' => '{VN}'],
        Tools\GetTimeline::class => ['project' => '{P}', 'expand' => ['{I}']],
        Tools\GetDashboard::class => ['id' => '{DB}'],
        Tools\CreateProject::class => ['key' => '{P}', 'name' => 'x', '_compare' => false],
        Tools\UpdateProject::class => ['project' => '{P}', 'name' => 'x'],
        Tools\DeleteProject::class => ['project' => '{P}', ...$confirm],
        Tools\CreateIssue::class => ['project' => '{P}', 'title' => 'x'],
        Tools\GetIssue::class => ['issue' => '{I}'],
        Tools\DescribeIssueType::class => ['type' => '{ITN}'],
        Tools\UpdateIssue::class => ['issue' => '{I}', 'title' => 'x'],
        Tools\DeleteIssue::class => ['issue' => '{I}', ...$confirm],
        Tools\GetIssueActivity::class => ['issue' => '{I}'],
        Tools\GetIssueTree::class => ['issue' => '{I}'],
        Tools\CloneIssue::class => ['key' => '{I}', 'links' => true],
        Tools\LinkIssues::class => ['from' => 'WEB-1', 'type' => 'blocks', 'to' => '{I}'],
        Tools\UnlinkIssues::class => ['from' => '{I}', 'type' => 'blocks', 'to' => 'WEB-1'],
        Tools\WatchIssue::class => ['issue' => '{I}'],
        Tools\UnwatchIssue::class => ['issue' => '{I}'],
        Tools\AddComment::class => ['issue' => '{I}', 'body' => 'x'],
        Tools\UpdateComment::class => ['comment_id' => '{C}', 'body' => 'x'],
        Tools\AddReaction::class => ['comment_id' => '{C}', 'emoji' => '👍'],
        Tools\RemoveReaction::class => ['comment_id' => '{C}', 'emoji' => '👍'],
        Tools\DeleteComment::class => ['comment_id' => '{C}', ...$confirm],
        // B's issue (and B's comment inline), and B's attachment by id.
        Tools\AttachFile::class => ['issue' => '{I}', 'name' => 'x.txt', 'content_base64' => 'eA==', 'comment_id' => '{C}'],
        Tools\GetAttachment::class => ['id' => '{AT}'],
        Tools\ListLabels::class => ['project' => '{P}'],
        Tools\CreateLabel::class => ['project' => '{P}', 'name' => 'x'],
        Tools\UpdateLabel::class => ['project' => '{P}', 'label' => '{LN}', 'name' => 'x'],
        Tools\DeleteLabel::class => ['project' => '{P}', 'label' => '{LN}', ...$confirm],
        Tools\GetBoard::class => ['project' => '{P}'],
        Tools\MoveIssue::class => ['issue' => '{I}', 'status' => '{COLN}'],
        Tools\ListColumns::class => ['project' => '{P}'],
        // {COLN} is also the name of B's status for that column: it must not be found from A (Review Focus 4).
        Tools\CreateColumn::class => ['project' => '{P}', 'name' => 'x', 'status' => '{COLN}'],
        Tools\UpdateColumn::class => ['project' => '{P}', 'column' => '{COLN}', 'name' => 'x'],
        Tools\DeleteColumn::class => ['project' => '{P}', 'column' => '{COLN}', ...$confirm],
        Tools\ListSprints::class => ['project' => '{P}'],
        Tools\CreateSprint::class => ['project' => '{P}'],
        Tools\UpdateSprint::class => ['project' => '{P}', 'sprint' => '{SN}', 'goal' => 'x'],
        Tools\DeleteSprint::class => ['project' => '{P}', 'sprint' => '{SN}', ...$confirm],
        Tools\StartSprint::class => ['project' => '{P}', 'sprint' => '{SN}'],
        Tools\CompleteSprint::class => ['project' => '{P}', 'sprint' => '{SN}', 'move_open_issues_to' => 'backlog', ...$confirm],
        Tools\ListVersions::class => ['project' => '{P}'],
        Tools\CreateVersion::class => ['project' => '{P}', 'name' => 'x'],
        Tools\UpdateVersion::class => ['project' => '{P}', 'version' => '{VN}', 'name' => 'x'],
        Tools\ReleaseVersion::class => ['project' => '{P}', 'version' => '{VN}', ...$confirm],
        Tools\DraftReleaseNotes::class => ['project' => '{P}', 'version' => '{VN}'],
        Tools\GetBacklog::class => ['project' => '{P}'],
        Tools\RankBacklog::class => ['issue' => '{I}', 'sprint' => '{SN}'],
        Tools\SearchIssues::class => ['filter' => ['linked_to' => '{I}', 'watcher' => ['{E}']]],
        Tools\ListSavedFilters::class => [],
        Tools\RunSavedFilter::class => ['id' => '{SF}'],
        Tools\MyIssues::class => [],
        Tools\Whoami::class => [],
        Tools\GetUpdates::class => [],
        Tools\ProjectSummary::class => ['project' => '{P}'],
        Tools\BulkCreateIssues::class => ['project' => '{P}', 'issues' => [['title' => 'x']]],
        Tools\BulkUpdateIssues::class => ['updates' => [['key' => '{I}', 'title' => 'x']]],
    ];
}

const CHILD_PLACEHOLDERS = ['{C}', '{COL}', '{COLN}', '{L}', '{LN}', '{S}', '{SN}', '{V}', '{VN}', '{T}', '{INV}', '{ST}', '{STN}', '{RCH}', '{CAT}', '{G}', '{GH}', '{WH}', '{WD}', '{GC}', '{IT}', '{DW}', '{FD}'];

/** @return array<string, array<string, string>> variant name => placeholder values; paired variants must answer alike. */
function isolationVariants($t): array
{
    $b = [
        '{P}' => 'OPS', '{I}' => 'OPS-1', '{C}' => (string) $t->bComment->id, '{COL}' => (string) $t->bColumn->id, '{COLN}' => 'B-SECRET col',
        '{L}' => (string) $t->bLabel->id, '{LN}' => 'b-secret', '{S}' => (string) $t->bSprint->id, '{SN}' => 'B-SECRET sprint', '{V}' => (string) $t->bVersion->id, '{VN}' => 'B-SECRET version',
        '{T}' => (string) $t->annB[0]->id, '{INV}' => (string) $t->bInvitation->id, '{U}' => (string) $t->bob->id, '{E}' => $t->bob->email,
        '{AR}' => (string) $t->bApproval->id, '{N}' => (string) $t->bNotification->id, '{ST}' => (string) $t->bStatus->id, '{STN}' => $t->bStatus->name, '{IT}' => (string) $t->bIssueType->id, '{ITN}' => 'B-SECRET type', '{FD}' => (string) $t->bField->id, '{FDN}' => 'B-SECRET field',
        '{RUN}' => (string) $t->bRun->id, '{RCH}' => (string) $t->bRunChange->id, '{ROLE}' => (string) $t->bRole->id, '{SF}' => (string) $t->bSavedFilter->id, '{CAT}' => (string) $t->bCategory->id,
        '{G}' => (string) $t->bGroup->id, '{GH}' => $t->bGroup->handle,
        '{AT}' => (string) $t->bAttachment->id, '{ATS}' => signedAttachmentQuery($t->bAttachment->id), '{LGS}' => signedLogoQuery(),
        '{WH}' => (string) $t->bWebhook->id, '{WD}' => $t->bDelivery->id, '{GC}' => (string) $t->bGithub->id,
        '{DB}' => (string) $t->bDashboard->id, '{DW}' => (string) $t->bWidget->id,
    ];
    $missing = [
        '{P}' => 'NOPE', '{I}' => 'NOPE-1', '{C}' => '999999', '{COL}' => '999998', '{COLN}' => 'No such col',
        '{L}' => '999997', '{LN}' => 'no-such', '{S}' => '999996', '{SN}' => 'No such sprint', '{V}' => '999980', '{VN}' => 'No such version',
        '{T}' => '999995', '{INV}' => '999994', '{U}' => '999993', '{E}' => 'nobody@example.com',
        '{AR}' => '999992', '{N}' => '999990', '{ST}' => '999991', '{STN}' => 'No such status', '{IT}' => '999979', '{ITN}' => 'No such type', '{FD}' => '999975', '{FDN}' => 'No such field',
        '{RUN}' => '999989', '{RCH}' => '999988', '{ROLE}' => '999987', '{SF}' => '999986', '{CAT}' => '999985', '{G}' => '999984', '{GH}' => 'nosuch',
        '{AT}' => '999983', '{ATS}' => signedAttachmentQuery(999983), '{LGS}' => signedLogoQuery(),
        '{WH}' => '999982', '{WD}' => '01ARZ3NDEKTSV4RRFFQ69G5FAV', '{GC}' => '999981',
        '{DB}' => '999978', '{DW}' => '999977',
    ];
    $inA = ['{P}' => 'WEB', '{I}' => 'WEB-1', '{RUN}' => (string) $t->aRun->id, '{DB}' => (string) $t->aDashboard->id];

    return [
        'b' => $b, 'missing' => $missing,
        'b child in A' => [...$b, ...$inA], 'missing child in A' => [...$missing, ...$inA],
    ];
}

/** The query of a valid download link for attachment $id under A's prefix: only the access check can refuse it. */
function signedAttachmentQuery(int $id): string
{
    return Str::after(URL::temporarySignedRoute('attachments.show', now()->addMinutes(10), ['workspace' => 'alpha', 'attachment' => $id], absolute: false), '?');
}

/** A valid logo link under A's prefix. */
function signedLogoQuery(): string
{
    return Str::after(URL::temporarySignedRoute('workspace.logo', now()->addMinutes(10), ['workspace' => 'alpha'], absolute: false), '?');
}

function fillPlaceholders(mixed $value, array $values): mixed
{
    return json_decode(strtr(json_encode($value), array_map(fn ($v) => trim(json_encode($v), '"'), $values)), true);
}

/** Replaces the variant's own values with "§" so B's answer and the missing answer can be compared. */
function normalizeAnswer(string $text, array $values): string
{
    uasort($values, fn ($a, $b) => strlen($b) <=> strlen($a));
    foreach ($values as $v) {
        $text = ctype_digit($v)
            // Not next to ':' (JSON values like "per_page":25, timestamp parts like 21:54:35): an id can collide with them.
            // Skipping them only makes the check stricter.
            ? preg_replace('/(?<![\w:-])'.$v.'(?![\w:-])/', '§', $text)
            : str_ireplace([$v, json_encode($v), rawurlencode($v)], '§', $text);
    }

    return $text;
}

function workspaceSnapshot(Workspace $w): string
{
    $projects = Project::where('workspace_id', $w->id)->orderBy('id')->pluck('id');
    $issues = Issue::withTrashed()->whereIn('project_id', $projects)->orderBy('id')->get();

    return md5(json_encode([
        Project::whereIn('id', $projects)->orderBy('id')->get(), $issues,
        Comment::withTrashed()->whereIn('issue_id', $issues->pluck('id'))->orderBy('id')->get(),
        DB::table('issue_links')->whereIn('source_issue_id', $issues->pluck('id'))->orWhereIn('target_issue_id', $issues->pluck('id'))->orderBy('id')->get(),
        Label::whereIn('project_id', $projects)->orderBy('id')->get(), Column::whereIn('project_id', $projects)->orderBy('id')->get(),
        Sprint::whereIn('project_id', $projects)->orderBy('id')->get(),
        Version::whereIn('project_id', $projects)->orderBy('id')->get(),
        DB::table('issue_fix_versions')->whereIn('issue_id', $issues->pluck('id'))->get(), DB::table('issue_affects_versions')->whereIn('issue_id', $issues->pluck('id'))->get(),
        DB::table('project_user')->whereIn('project_id', $projects)->orderBy('id')->get(),
        DB::table('workspace_user')->where('workspace_id', $w->id)->orderBy('user_id')->get(),
        DB::table('workspace_invitations')->where('workspace_id', $w->id)->orderBy('id')->get(),
        DB::table('personal_access_tokens')->where('workspace_id', $w->id)->orderBy('id')->get(['id', 'name', 'abilities']),
        DB::table('agents')->where('workspace_id', $w->id)->orderBy('id')->get(),
        DB::table('approval_requests')->where('workspace_id', $w->id)->orderBy('id')->get(),
        DB::table('notifications')->where('workspace_id', $w->id)->orderBy('id')->get(),
        DB::table('ai_providers')->where('workspace_id', $w->id)->orderBy('id')->get(),
        DB::table('statuses')->where('workspace_id', $w->id)->orderBy('id')->get(),
        DB::table('column_statuses')->whereIn('column_id', Column::whereIn('project_id', $projects)->select('id'))->orderBy('column_id')->get(),
        DB::table('agent_runs')->where('workspace_id', $w->id)->orderBy('id')->get(),
        DB::table('agent_roles')->where('workspace_id', $w->id)->orderBy('id')->get(),
        DB::table('agent_run_changes')->whereIn('run_id', DB::table('agent_runs')->where('workspace_id', $w->id)->select('id'))->orderBy('id')->get(),
        DB::table('saved_filters')->where('workspace_id', $w->id)->orderBy('id')->get(),
        DB::table('project_categories')->where('workspace_id', $w->id)->orderBy('id')->get(),
        DB::table('groups')->where('workspace_id', $w->id)->orderBy('id')->get(),
        DB::table('group_user')->whereIn('group_id', DB::table('groups')->where('workspace_id', $w->id)->select('id'))->orderBy('id')->get(),
        DB::table('group_project')->whereIn('group_id', DB::table('groups')->where('workspace_id', $w->id)->select('id'))->orderBy('id')->get(),
        DB::table('attachments')->where('workspace_id', $w->id)->orderBy('id')->get(),
        DB::table('webhooks')->whereIn('project_id', $projects)->orderBy('id')->get(),
        DB::table('webhook_deliveries')->whereIn('webhook_id', DB::table('webhooks')->whereIn('project_id', $projects)->select('id'))->orderBy('id')->get(),
        DB::table('saved_filter_stars')->whereIn('saved_filter_id', DB::table('saved_filters')->where('workspace_id', $w->id)->select('id'))->orderBy('id')->get(),
        DB::table('dashboards')->where('workspace_id', $w->id)->orderBy('id')->get(),
        DB::table('dashboard_widgets')->whereIn('dashboard_id', DB::table('dashboards')->where('workspace_id', $w->id)->select('id'))->orderBy('id')->get(),
    ]));
}

beforeEach(function () {
    // On, so the billing route's 404 for B means "not yours", not "billing is off".
    config(['pm.billing_url' => 'https://billing.example.test', 'pm.billing_link_secret' => 'billing-secret']);
    // A fixed name: a random one like "Konopelski" holds the made-up key NOPE, which normalizeAnswer replaces.
    $this->ann = User::factory()->create(['name' => 'Ann', 'email' => 'ann@example.com']);
    $this->bob = User::factory()->create(['email' => 'bob@example.com']);

    // Workspace B, built first so A is current afterwards.
    $this->b = makeWorkspace($this->bob, 'bravo');
    $bWeb = makeProject($this->bob, 'WEB', 'B-SECRET web');
    makeIssue($bWeb, $this->bob, ['title' => 'B-SECRET web issue']);
    $ops = makeProject($this->bob, 'OPS', 'B-SECRET ops');
    addMember($bWeb, $this->ann, ProjectRole::Admin);
    addMember($ops, $this->ann, ProjectRole::Admin);
    $opsIssue = makeIssue($ops, $this->bob, ['title' => 'B-SECRET ops issue']);
    $this->bComment = app(CommentService::class)->add($opsIssue, $this->bob, 'B-SECRET comment');
    $this->bLabel = app(LabelService::class)->create($ops, ['name' => 'b-secret']);
    $this->bColumn = app(ColumnService::class)->create($ops, $this->bob, ['name' => 'B-SECRET col']);
    $this->bStatus = Status::where('workspace_id', $this->b->id)->where('name', 'B-SECRET col')->sole();
    $this->bField = CustomField::forceCreate(['workspace_id' => $this->b->id, 'key' => 'b_secret_field', 'name' => 'B-SECRET field', 'type' => 'short_text', 'catalog' => false]);
    $this->bIssueType = IssueType::forceCreate(['workspace_id' => $this->b->id, 'name' => 'B-SECRET type', 'icon' => 'Star', 'color' => 'teal', 'level' => 0]);
    $this->bSprint = app(SprintService::class)->create($ops, ['name' => 'B-SECRET sprint']);
    $this->bVersion = app(VersionService::class)->create($ops, $this->bob, ['name' => 'B-SECRET version']);
    $this->bInvitation = app(InvitationService::class)->invite($this->b, $this->bob, 'carol@example.com', WorkspaceRole::Member, $ops, ProjectRole::Member);
    $this->bNotification = app(NotificationService::class)->notify($this->ann, $opsIssue, 'commented', ['action' => 'commented', 'from' => null, 'to' => null], $this->bob, null, 'web');
    $this->annB = app(AgentService::class)->create($this->ann, ['name' => 'B-SECRET token', 'level' => 'delete']);
    AiProvider::create(['workspace_id' => $this->b->id, 'provider' => 'anthropic', 'model' => 'B-SECRET model', 'key' => 'B-SECRET-key', 'monthly_token_cap' => 7]);
    $this->bRole = AgentRole::create(['workspace_id' => $this->b->id, 'name' => 'B-SECRET role', 'instructions' => 'B-SECRET instructions', 'allowed_tools' => ['read_issue']]);
    // ann's own run in B, with a proposed change: only the workspace boundary stops her.
    $this->bRun = AgentRun::create(['workspace_id' => $this->b->id, 'issue_id' => $opsIssue->id, 'issue_key' => 'OPS-1', 'user_id' => $this->ann->id, 'agent_id' => $this->annB[0]->id,
        'role_name' => 'Instruction', 'instruction' => 'B-SECRET instruction', 'status' => AgentRunStatus::Finished]);
    $this->bRunChange = AgentRunChange::create(['run_id' => $this->bRun->id, 'kind' => 'field', 'target' => 'title', 'before' => ['value' => 'B-SECRET ops issue'],
        'after' => ['value' => 'B-SECRET new title'], 'issue_version' => $opsIssue->fresh()->version, 'status' => AgentRunChangeStatus::Proposed]);
    $this->bCategory = ProjectCategory::forceCreate(['workspace_id' => $this->b->id, 'name' => 'B-SECRET category', 'position' => 1]);
    // ann is in B's group, and it gives her and bob a role on OPS: only the workspace boundary stops her.
    $this->bGroup = app(GroupService::class)->create($this->b, $this->bob, ['name' => 'B-SECRET group', 'handle' => 'bsecret']);
    app(GroupService::class)->addMembers($this->bGroup, $this->bob, [$this->bob->email, $this->ann->email]);
    app(GroupService::class)->attach($ops, $this->bGroup, ProjectRole::Member, $this->bob);
    // ann's own private saved filter in B: only the workspace boundary hides it from A.
    $this->bSavedFilter = SavedFilter::create(['workspace_id' => $this->b->id, 'user_id' => $this->ann->id, 'name' => 'B-SECRET filter', 'filter' => ['type' => ['bug']], 'visibility' => 'private']);
    // 10-R13: ann's own private dashboard in B, with a widget on OPS.
    $this->bDashboard = Dashboard::create(['workspace_id' => $this->b->id, 'user_id' => $this->ann->id, 'name' => 'B-SECRET dashboard']);
    $this->bWidget = $this->bDashboard->widgets()->create(['type' => 'breakdown', 'settings' => ['project_id' => $ops->id, 'by' => 'status', 'chart' => 'pie']]);
    Storage::fake('attachments');
    $this->bAttachment = app(AttachmentService::class)->store($opsIssue->setRelation('project', $ops), $this->bob, UploadedFile::fake()->createWithContent('b.txt', 'B-SECRET file'), 'B-SECRET.txt');
    // Spec 7.14: ann is Admin of OPS in B, so only the workspace boundary stops her.
    $this->bWebhook = makeWebhook($ops, $this->bob, ['url' => 'https://hooks.example.com/B-SECRET'])['webhook'];
    $this->bGithub = makeGithubConnection($ops, 'b-secret/repo');
    $this->bDelivery = $this->bWebhook->deliveries()->create(['event' => 'issue.created', 'payload' => ['title' => 'B-SECRET payload'], 'status' => 'failed']);
    $this->bApproval = app(ApprovalService::class)->requestDone($opsIssue->setRelation('project', $ops), $this->ann, $this->annB[0], app(StatusService::class)->resolveFor($ops, 'Done'), 'B-SECRET reason');

    // Workspace A: ann's current workspace.
    $this->a = makeWorkspace($this->ann, 'alpha');
    $web = makeProject($this->ann, 'WEB', 'Alpha web');
    $issue = makeIssue($web, $this->ann, ['title' => 'Alpha issue']);
    app(CommentService::class)->add($issue, $this->ann, 'Alpha comment');
    app(LabelService::class)->create($web, ['name' => 'alpha']);
    app(SprintService::class)->create($web, ['name' => 'Alpha sprint']);
    app(VersionService::class)->create($web, $this->ann, ['name' => 'Alpha version']);
    $this->annA = app(AgentService::class)->create($this->ann, ['name' => 'ann in A', 'level' => 'delete']);
    // Empty, so a widget-not-found message lists no ids; a high id, so normalizing never mistakes it for one of B's small ids.
    $this->aDashboard = Dashboard::forceCreate(['id' => 7000001, 'workspace_id' => $this->a->id, 'user_id' => $this->ann->id, 'name' => 'Alpha dashboard']);
    $this->aRun = AgentRun::create(['workspace_id' => $this->a->id, 'issue_id' => $issue->id, 'issue_key' => 'WEB-1', 'user_id' => $this->ann->id, 'agent_id' => $this->annA[0]->id,
        'role_name' => 'Instruction', 'status' => AgentRunStatus::Finished]);

    $this->bBefore = workspaceSnapshot($this->b);
});

function answerRoute($t, string $route, array $values): string
{
    [$path, $payload] = isolationRouteCases()[$route];
    $method = explode(' ', $route)[0];
    $uri = '/'.fillPlaceholders($path, $values);
    $payload = fillPlaceholders($payload, $values);

    if (str_starts_with($path, 'api/')) {
        $response = $t->withToken($t->annA[1])->json($method, $uri, $payload);
        // Debug traces carry line numbers, which can collide with ids during normalizing.
        $json = json_decode($response->getContent(), true);
        $answer = is_array($json) ? json_encode(Arr::except($json, ['exception', 'file', 'line', 'trace'])) : $response->getContent();
    } else {
        $response = $t->actingAs($t->ann)->from('/dashboard')->call($method, $uri, $payload);
        $errors = session('errors');
        $errors = $errors instanceof ViewErrorBag ? $errors->getBag('default')->toArray() : $errors;
        // Web errors are a status page or a redirect with session errors; the 404 page itself is static HTML.
        $answer = $response->headers->get('Location').' '.json_encode($errors);
        // The CSV export streams its body.
        $content = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : $response->getContent();
        expect($content)->not->toContain(B_MARKER);
        $t->flushSession();
    }

    // The status stays out of normalizing: an id can be 404 too.
    return $response->getStatusCode().' '.normalizeAnswer($answer, $values);
}

function answerTool($t, string $tool, array $values): string
{
    $args = fillPlaceholders(collect(isolationToolCases()[$tool])->except('_compare')->all(), $values);
    Auth::setUser($t->ann->fresh()->withAccessToken($t->annA[0]->token()->sole()));
    app(CurrentWorkspace::class)->set($t->a);
    $response = PmServer::tool($tool, $args);
    $text = (fn () => json_encode([...$this->content(), ...$this->errors()]))->call($response);

    return normalizeAnswer($text, $values);
}

test('every route and MCP tool has an isolation case or a reasoned exemption', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->flatMap(fn ($r) => collect($r->methods())->reject(fn ($m) => $m === 'HEAD')->map(fn ($m) => "{$m} {$r->uri()}"))
        ->unique();
    $tools = (new ReflectionClass(PmServer::class))->getProperty('tools')->getDefaultValue();

    expect($routes->diff([...array_keys(isolationRouteCases()), ...array_keys(isolationExemptRoutes())])->values()->all())->toBe([])
        ->and(collect($tools)->diff(array_keys(isolationToolCases()))->values()->all())->toBe([]);
});

test('acting in A, a route never shows or changes B and answers B like something missing', function (string $route) {
    $case = isolationRouteCases()[$route];
    $hasChild = collect(CHILD_PLACEHOLDERS)->contains(fn ($p) => str_contains(json_encode($case), $p));
    $answers = collect(isolationVariants($this))
        ->filter(fn ($v, $name) => $hasChild || ! str_contains($name, 'child'))
        ->map(fn ($values) => answerRoute($this, $route, $values));

    foreach ($answers as $answer) {
        expect($answer)->not->toContain(B_MARKER);
    }
    if ($case[2] ?? true) {
        expect($answers['b'])->toBe($answers['missing']);
        if ($hasChild) {
            expect($answers['b child in A'])->toBe($answers['missing child in A']);
        }
    }
    expect(workspaceSnapshot($this->b))->toBe($this->bBefore);
})->with(fn () => array_keys(isolationRouteCases()));

test('acting in A, an MCP tool never shows or changes B and answers B like something missing', function (string $tool) {
    $case = isolationToolCases()[$tool];
    $hasChild = collect(CHILD_PLACEHOLDERS)->contains(fn ($p) => str_contains(json_encode($case), $p));
    $answers = collect(isolationVariants($this))
        ->filter(fn ($v, $name) => $hasChild || ! str_contains($name, 'child'))
        ->map(fn ($values) => answerTool($this, $tool, $values));

    foreach ($answers as $answer) {
        expect($answer)->not->toContain(B_MARKER);
    }
    if ($case['_compare'] ?? true) {
        expect($answers['b'])->toBe($answers['missing']);
        if ($hasChild) {
            expect($answers['b child in A'])->toBe($answers['missing child in A']);
        }
    }
    expect(workspaceSnapshot($this->b))->toBe($this->bBefore);
})->with(fn () => array_keys(isolationToolCases()));

test('spec 7.15: someone deactivated in B is not listed, reactivated or reassigned from A', function () {
    $carol = User::factory()->create(['email' => 'carol-b@example.com']);
    $this->b->addMember($carol, WorkspaceRole::Member);
    app(WorkspaceMemberService::class)->deactivate($this->b, $this->bob, $carol);
    $before = workspaceSnapshot($this->b);

    $this->actingAs($this->ann)->get('/alpha/settings/members')->assertOk()->assertDontSee('carol-b@example.com');
    $this->actingAs($this->ann)->post("/alpha/settings/members/{$carol->id}/reactivate")->assertNotFound();
    $this->actingAs($this->ann)->post("/alpha/settings/members/{$carol->id}/reassign/preview", ['to' => 'ann@example.com'])->assertNotFound();
    $this->actingAs($this->ann)->post("/alpha/settings/members/{$carol->id}/reassign", ['to' => 'ann@example.com', 'items' => [['key' => 'OPS-1', 'version' => 1]]])->assertNotFound();
    expect(workspaceSnapshot($this->b))->toBe($before);
});

test('plain-English search in A sends nothing of B to the provider', function () {
    aiReady($this->a);
    $ai = scriptAi([toolReply('set_filter', ['project' => ['OPS', 'WEB'], 'label' => 'b-secret', 'sprint' => 'B-SECRET sprint', 'assignee' => 'bob'])]);

    $json = $this->actingAs($this->ann)->postJson('/alpha/search/ai', ['text' => 'ops issues'])->assertOk()->json();

    expect(json_encode($ai->calls))->not->toContain(B_MARKER)->not->toContain('b-secret')->not->toContain('OPS')->not->toContain('bob')
        ->and($json['filter'])->toEqual(['project' => ['WEB']])
        ->and(collect($json['dropped'])->pluck('field')->all())->toEqual(['project', 'label', 'assignee', 'sprint']);
    expect(workspaceSnapshot($this->b))->toBe($this->bBefore);
});

test('step 11 PR 4: a field of B is unknown in A: filters match nothing; sorts, columns, options and breakdowns never name it', function () {
    // A select of B on one of B's types, holding a value on B's issue: only the workspace boundary keeps it out of A.
    $bSelect = CustomField::forceCreate(['workspace_id' => $this->b->id, 'key' => 'b_secret_select', 'name' => 'B-SECRET select', 'type' => 'select', 'catalog' => false, 'options' => [['id' => 1, 'name' => 'B-SECRET option']]]);
    DB::table('issue_type_fields')->insert(['issue_type_id' => $this->bIssueType->id, 'custom_field_id' => $bSelect->id, 'position' => 0, 'required' => false, 'on_card' => true]);
    fieldValue(Issue::where('title', 'B-SECRET ops issue')->sole(), $bSelect, ['value_number' => 1]);
    $before = workspaceSnapshot($this->b);
    $api = fn () => test()->flushHeaders()->withToken($this->annA[1]);

    foreach (['b_secret_select', 'B-SECRET select'] as $ref) {
        expect($api()->getJson('/api/v1/issues?'.http_build_query(['custom_fields' => [$ref => 'B-SECRET option']]))->assertOk()->json('data'))->toBe([]);
    }
    $answers = collect(['b_secret_select', 'no_such_field'])->map(fn ($k) => str_replace($k, '§', $api()->getJson("/api/v1/issues?sort=field.{$k}")->assertUnprocessable()->getContent()));
    expect($answers[0])->toBe($answers[1])->not->toContain(B_MARKER);

    $page = $this->actingAs($this->ann)->get('/alpha/search?columns=b_secret_select')->assertOk();
    expect($page->viewData('page')['props']['columns'])->toBe([])
        ->and(json_encode($page->viewData('page')['props']['filter_options']))->not->toContain(B_MARKER);
    $board = $this->actingAs($this->ann)->get('/alpha/projects/WEB')->assertOk();
    expect($board->getContent())->not->toContain(B_MARKER);

    app(CurrentWorkspace::class)->set($this->a);
    $person = (clone $this->ann)->withAccessToken(null);
    $dashboard = app(DashboardService::class)->create($person, ['name' => 'Mine']);
    $refusal = fn (string $ref) => str_replace($ref, '§', rescue(fn () => app(DashboardService::class)->addWidget($dashboard, $person, 'breakdown', ['project' => 'WEB', 'by' => "field:{$ref}"]), fn ($e) => $e->getMessage(), false));
    expect($refusal('b_secret_select'))->toBe($refusal('no_such_field'))->toContain('Unknown field')->not->toContain(B_MARKER);
    expect(workspaceSnapshot($this->b))->toBe($before);
});

test('the same issue key means the current workspace\'s issue', function () {
    $this->withToken($this->annA[1])->getJson('/api/v1/issues/WEB-1')->assertOk()->assertJsonPath('data.title', 'Alpha issue');
    $this->flushHeaders();
    app('auth')->forgetGuards();
    $this->withToken($this->annB[1])->getJson('/api/v1/issues/WEB-1')->assertOk()->assertJsonPath('data.title', 'B-SECRET web issue');
});

test('an agent cannot be scoped to another workspace\'s project', function () {
    useWorkspace($this->a, $this->ann);

    expect(fn () => app(AgentService::class)->create($this->ann, ['name' => 'x', 'level' => 'write', 'projects' => ['OPS']]))
        ->toThrow(ValidationException::class, 'You are not a member of: OPS. Your projects: WEB.');
});

test('an agent whose owner left its workspace is revoked and its token gets 401, on the API, MCP over HTTP and stdio', function () {
    [$mcp, $mcpPlain] = app(AgentService::class)->create($this->ann, ['name' => 'mcp', 'level' => 'write']);  // workspace A
    [$stdio, $stdioPlain] = app(AgentService::class)->create($this->ann, ['name' => 'stdio', 'level' => 'write']);
    $this->a->members()->detach($this->ann);

    $this->withToken($this->annA[1])->getJson('/api/v1/projects')->assertUnauthorized();
    $this->flushHeaders();
    app('auth')->forgetGuards();
    $this->withToken($mcpPlain)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
    expect(fn () => LocalPmServer::authenticate($stdioPlain))->toThrow(RuntimeException::class);

    expect(PersonalAccessToken::whereIn('agent_id', [$this->annA[0]->id, $mcp->id, $stdio->id])->count())->toBe(0)
        ->and(Agent::whereKey([$this->annA[0]->id, $mcp->id, $stdio->id])->pluck('status')->unique()->all())->toBe([AgentStatus::Revoked])
        ->and(PersonalAccessToken::where('agent_id', $this->annB[0]->id)->exists())->toBeTrue()
        ->and($this->annB[0]->fresh()->status)->toBe(AgentStatus::Active);
});

test('the agent list of a workspace never shows another workspace\'s agents, even to its Owner', function () {
    expect(collect(app(AgentService::class)->listFor($this->ann, $this->a))->pluck('name')->all())->toBe(['ann in A'])
        ->and(collect(app(AgentService::class)->listFor($this->bob, $this->b))->pluck('name')->all())->toBe(['B-SECRET token']);
});

test('OAuth: the consent screen in A offers only A\'s agents, refuses B\'s, and the token never sees B', function () {
    useWorkspace($this->a, $this->ann);
    $clientId = oauthClient();
    $url = oauthAuthorizeUrl($clientId, pkce()[1]);
    $page = $this->actingAs($this->ann)->get($url)->assertOk()->viewData('page')['props'];

    expect(collect($page['agents'])->pluck('name')->all())->toBe(['ann in A'])->and(json_encode($page))->not->toContain(B_MARKER);
    $this->from($url)->post('/oauth/authorize', ['auth_token' => $page['authToken'], 'agent' => $this->annB[0]->id])->assertSessionHasErrors('agent');

    $tokens = oauthConnect($this->ann, $this->annA[0]->id);
    $this->ann->forceFill(['current_workspace_id' => $this->b->id])->save();
    expect(json_encode(mcpJson($tokens['access_token'], 'list_projects')))->not->toContain(B_MARKER)->toContain('Alpha web')
        ->and(json_encode(mcpJson($tokens['access_token'], 'search_issues', ['q' => 'secret'])))->not->toContain(B_MARKER);
    asToken($tokens['access_token'])->getJson('/api/v1/projects')->assertUnauthorized();
    expect(workspaceSnapshot($this->b))->toBe($this->bBefore);
});

test('OAuth: a consent screen shown in A is never approved in B, even after switching to B', function () {
    useWorkspace($this->a, $this->ann);
    $url = oauthAuthorizeUrl(oauthClient(), pkce()[1]);
    $authToken = $this->actingAs($this->ann)->get($url)->viewData('page')['props']['authToken'];
    $this->ann->forceFill(['current_workspace_id' => $this->b->id])->save();

    $this->from($url)->post('/oauth/authorize', ['auth_token' => $authToken, 'agent' => $this->annB[0]->id])
        ->assertSessionHasErrors(['agent' => 'You switched to Bravo after this screen opened. Choose an agent again.']);
    expect(AuthCode::count())->toBe(0)->and(workspaceSnapshot($this->b))->toBe($this->bBefore);
});

test('live channels: acting in A never subscribes to B\'s projects, and a user channel is only its user\'s', function () {
    useReverbForChannelAuth();
    $ops = Project::where('workspace_id', $this->b->id)->where('key', 'OPS')->sole();
    $web = Project::where('workspace_id', $this->a->id)->sole();

    // B's project named under A (ann is in both, and Admin of OPS): refused like a project that doesn't exist.
    channelAuth($this->ann, "workspace.{$this->a->id}.project.{$ops->id}")->assertForbidden();
    channelAuth($this->ann, "workspace.{$this->a->id}.project.999999")->assertForbidden();
    // bob is only in B.
    channelAuth($this->bob, "workspace.{$this->a->id}.project.{$web->id}")->assertForbidden();
    channelAuth($this->bob, "workspace.{$this->b->id}.project.{$web->id}")->assertForbidden();
    channelAuth($this->ann, "user.{$this->bob->id}")->assertForbidden();
    // The legitimate ones still work.
    channelAuth($this->ann, "workspace.{$this->a->id}.project.{$web->id}")->assertOk();
    channelAuth($this->bob, "workspace.{$this->b->id}.project.{$ops->id}")->assertOk();
});

test('agent runs: a run of another workspace or another person is never listed, and its live event goes to its starter only', function () {
    useReverbForChannelAuth();
    $run = fn (Workspace $ws, User $user) => AgentRun::create(['workspace_id' => $ws->id, 'issue_key' => 'WEB-1', 'user_id' => $user->id, 'role_name' => 'Triage', 'status' => AgentRunStatus::Finished]);
    $bRun = $run($this->b, $this->ann);
    $carol = User::factory()->create();
    $this->a->addMember($carol, WorkspaceRole::Admin);
    $carolsRun = $run($this->a, $carol);
    $annsRun = $run($this->a, $this->ann);

    expect(AgentRun::visibleTo($this->ann)->orderBy('id')->pluck('id')->all())->toBe([$this->aRun->id, $annsRun->id])
        ->and(AgentRun::visibleTo($carol)->pluck('id')->all())->toBe([$carolsRun->id])
        ->and(AgentRun::visibleTo($this->ann)->whereKey($bRun->id)->exists())->toBeFalse()
        ->and((new AgentRunChanged($this->ann->id, $annsRun->id, 'finished'))->broadcastOn()->name)->toBe("private-user.{$this->ann->id}");
    channelAuth($carol, "user.{$this->ann->id}")->assertForbidden();
    channelAuth($this->bob, "user.{$this->ann->id}")->assertForbidden();
});

test('the internal admin API answers a user\'s Sanctum or OAuth token, from either workspace, with a bare 401', function () {
    config(['pm.internal_api_token' => INTERNAL_TOKEN]);
    $tokens = oauthConnect($this->ann, $this->annA[0]->id);

    foreach ([$this->annA[1], $this->annB[1], $tokens['access_token']] as $token) {
        internalApi('GET', "workspaces/{$this->b->id}", token: $token)->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
        internalApi('POST', "workspaces/{$this->b->id}/suspend", ['reason' => 'x'], token: $token)->assertUnauthorized();
    }
    expect($this->b->fresh()->suspended_at)->toBeNull()->and(workspaceSnapshot($this->b))->toBe($this->bBefore);
});

test('the web restore of an archived workspace never reaches one you don\'t own or aren\'t in', function () {
    $this->b->forceFill(['archived_at' => now()])->save();
    $carol = User::factory()->create();
    makeWorkspace($carol, 'carol');

    // ann is a plain member of B; carol isn't in B at all.
    $this->actingAs($this->ann)->post('/workspaces/bravo/restore')->assertForbidden();
    $this->actingAs($carol)->post('/workspaces/bravo/restore')->assertNotFound();
    expect($this->b->fresh()->archived_at)->not->toBeNull();
});

test('the Billing link never reaches a workspace you are not an Owner of', function () {
    $carol = User::factory()->create();
    makeWorkspace($carol, 'carol');

    $this->actingAs($carol)->get('/bravo/settings/billing')->assertNotFound();
    // ann is a plain member of B.
    $this->actingAs($this->ann)->get('/bravo/settings/billing')->assertForbidden();
    $this->actingAs($this->bob)->get('/bravo/settings/billing')->assertRedirectContains('https://billing.example.test/session?token=');
});

test('a support session opened in A never shows B, even though its user is in B', function () {
    config(['pm.internal_api_token' => INTERNAL_TOKEN]);
    $url = internalApi('POST', "workspaces/{$this->a->id}/support-sessions", [
        'staff' => ['name' => 'Sue', 'email' => 'sue@pmops.test'], 'target_user_id' => $this->ann->id, 'reason' => 'x', 'minutes' => 5,
    ])->assertCreated()->json('data.url');
    $this->flushHeaders();

    $this->get(parse_url($url, PHP_URL_PATH))->assertRedirect('/alpha/dashboard');
    expect($this->get('/bravo/dashboard')->assertNotFound()->getContent())->not->toContain(B_MARKER);
    expect($this->get('/bravo/projects/OPS')->assertNotFound()->getContent())->not->toContain(B_MARKER);

    // A session started for B's workspace can't be started for a user who isn't in it.
    internalApi('POST', "workspaces/{$this->b->id}/support-sessions", [
        'staff' => ['name' => 'Sue', 'email' => 'sue@pmops.test'], 'target_user_id' => User::factory()->create()->id, 'reason' => 'x', 'minutes' => 5,
    ])->assertUnprocessable();
});

test('a filter shared with a project of B is never listed or run from A', function () {
    $ops = Project::where('workspace_id', $this->b->id)->where('key', 'OPS')->sole();
    $shared = SavedFilter::create(['workspace_id' => $this->b->id, 'user_id' => $this->bob->id, 'project_id' => $ops->id, 'name' => 'B-SECRET shared', 'filter' => ['type' => ['bug']], 'visibility' => 'project']);
    $before = workspaceSnapshot($this->b);

    $list = $this->withToken($this->annA[1])->getJson('/api/v1/saved-filters')->assertOk();
    $run = $this->withToken($this->annA[1])->getJson("/api/v1/saved-filters/{$shared->id}/issues")->assertNotFound();

    expect($list->getContent().$run->getContent())->not->toContain(B_MARKER)->and($list->json('data'))->toBe([]);
    expect(workspaceSnapshot($this->b))->toBe($before);
});

test('a group of B never resolves from A: not as an @handle, a Team, a group filter, an issue option or in get_project', function () {
    // bob is in B's group and on A's WEB too: only the workspace boundary keeps @bsecret from reaching him.
    joinWorkspace($this->bob);
    $web = Project::where('workspace_id', $this->a->id)->where('key', 'WEB')->sole();
    addMember($web, $this->bob, ProjectRole::Member);
    // ann (in B's group) is WEB-1's assignee, so a filter that resolved B's group would match it.
    app(IssueService::class)->update(Issue::where('project_id', $web->id)->sole(), $this->ann, ['assignee' => $this->ann->email]);
    $before = workspaceSnapshot($this->b);
    $api = fn () => test()->flushHeaders()->withToken($this->annA[1]);

    $api()->postJson('/api/v1/issues/WEB-1/comments', ['body' => 'cc @bsecret'])->assertCreated()->assertJsonMissingPath('data.warnings');
    expect(DB::table('mentions')->count())->toBe(0)->and(DB::table('notifications')->where('user_id', $this->bob->id)->where('workspace_id', $this->a->id)->count())->toBe(0);

    // A Team named by B's group answers like a group that doesn't exist.
    foreach (['B-SECRET group', 'bsecret'] as $name) {
        $answers = collect([$name, 'No such group'])->map(fn ($n) => str_replace($n, '§', $api()->patchJson('/api/v1/issues/WEB-1', ['group' => $n, 'version' => Issue::where('project_id', $web->id)->sole()->version])->assertUnprocessable()->getContent()));
        expect($answers[0])->toBe($answers[1])->not->toContain(B_MARKER);
    }
    expect($api()->getJson('/api/v1/issues?group=B-SECRET%20group')->assertOk()->json('data'))->toBe([])
        ->and($api()->getJson('/api/v1/issues?group=bsecret')->assertOk()->json('data'))->toBe([]);

    $project = $api()->getJson('/api/v1/projects/WEB')->assertOk();
    // The issue page's @ list and Team picker; its comment above says @bsecret, so only the options are checked for the handle.
    $page = $this->actingAs($this->ann)->get('/alpha/issues/WEB-1')->assertOk()->assertInertia(fn ($p) => $p->where('options.groups', [])->etc());
    expect($project->getContent().$page->getContent())->not->toContain(B_MARKER)->and($project->json('data.groups'))->toBe([]);
    Auth::setUser($this->ann->fresh()->withAccessToken($this->annA[0]->token()->sole()));
    app(CurrentWorkspace::class)->set($this->a);
    $text = (fn () => json_encode($this->content()))->call(PmServer::tool(Tools\GetProject::class, ['project' => 'WEB']));
    expect($text)->not->toContain(B_MARKER)->not->toContain('bsecret');
    expect(workspaceSnapshot($this->b))->toBe($before);
});

test('MCP create_issue and update_issue and web bulk Team refuse a group of B like a missing one, and save nothing', function () {
    $web = Project::where('workspace_id', $this->a->id)->where('key', 'WEB')->sole();
    $before = [workspaceSnapshot($this->b), Issue::where('project_id', $web->id)->get()->toJson()];
    $mcp = fn (string $tool, array $args) => asToken($this->annA[1], ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]])
        ->assertOk()->assertJsonPath('result.isError', true)->json('result.content.0.text');
    $bulk = function (string $group) use ($web) {
        $this->flushSession();
        $this->actingAs($this->ann)->from('/alpha/search')->post('/alpha/bulk-edit/preview', ['keys' => ['WEB-1'], 'changes' => ['group' => $group]])->assertSessionHasNoErrors();
        $preview = session('bulk')['preview'];
        $this->flushSession();
        $this->actingAs($this->ann)->from('/alpha/search')->post('/alpha/bulk-edit/apply', ['items' => [['key' => 'WEB-1', 'version' => Issue::where('project_id', $web->id)->sole()->version]], 'changes' => ['group' => $group]]);

        return json_encode([$preview, session('bulk')]);
    };

    foreach (['B-SECRET group', 'bsecret'] as $name) {
        $answers = collect([$name, 'No such group'])->map(fn ($n) => str_replace($n, '§', implode(' ', [
            $mcp('create_issue', ['project' => 'WEB', 'title' => 'x', 'group' => $n]),
            $mcp('update_issue', ['issue' => 'WEB-1', 'version' => Issue::where('project_id', $web->id)->sole()->version, 'group' => $n]),
            $bulk($n),
        ])));
        expect($answers[0])->toBe($answers[1])->toContain('is not a team on WEB')->not->toContain(B_MARKER);
    }
    expect([workspaceSnapshot($this->b), Issue::where('project_id', $web->id)->get()->toJson()])->toBe($before);
});

test('spec 7.8: an upload from A to B\'s issue answers like a missing issue and stores nothing; B\'s files never render in A', function () {
    $files = Storage::disk('attachments')->allFiles();
    $upload = fn (string $key) => $this->actingAs($this->ann)->postJson("/alpha/issues/{$key}/attachments", ['file' => UploadedFile::fake()->createWithContent('x.txt', 'x')]);

    $answers = collect(['OPS-1', 'NOPE-1'])->map(function (string $key) use ($upload) {
        $response = $upload($key);

        return [$response->getStatusCode(), str_replace(Str::before($key, '-'), '§', $response->getContent())];
    });
    expect($answers[0])->toBe($answers[1])->and($answers[0][0])->toBe(404)
        ->and(Storage::disk('attachments')->allFiles())->toBe($files);

    // The same over REST (attach_file is in the tool cases).
    $answers = collect(['OPS-1', 'NOPE-1'])->map(function (string $key) {
        $response = asToken($this->annA[1])->post("/api/v1/issues/{$key}/attachments", ['file' => UploadedFile::fake()->createWithContent('x.txt', 'x')], ['Accept' => 'application/json']);

        return [$response->getStatusCode(), str_replace(Str::before($key, '-'), '§', $response->getContent())];
    });
    expect($answers[0])->toBe($answers[1])->and($answers[0][0])->toBe(404)
        ->and(Storage::disk('attachments')->allFiles())->toBe($files);
    $this->flushHeaders();
    app('auth')->forgetGuards();

    // A's issue naming B's attachment id inline.
    app(IssueService::class)->update(Issue::whereHas('project', fn ($q) => $q->where('workspace_id', $this->a->id))->sole(), $this->ann, ['description' => "![x](attachment:{$this->bAttachment->id})"]);
    $html = $this->actingAs($this->ann)->get('/alpha/issues/WEB-1')->assertOk()->viewData('page')['props']['issue']['description_html'];
    expect($html)->toContain('Attachment unavailable')->not->toContain('signature=');
    expect(workspaceSnapshot($this->b))->toBe($this->bBefore);
});

test('spec 7.14: B\'s GitHub hook_id and secret never link A\'s issues, even naming A\'s project key', function () {
    $bWeb = Project::where('workspace_id', $this->b->id)->where('key', 'WEB')->sole();
    $bHook = makeGithubConnection($bWeb, 'acme/web');
    $aWeb = Project::where('workspace_id', $this->a->id)->where('key', 'WEB')->sole();
    $aHook = makeGithubConnection($aWeb, 'acme/web');
    $push = ['ref' => 'refs/heads/main', 'commits' => [['id' => sha1('x'), 'message' => 'WEB-1', 'timestamp' => '2026-12-08T10:00:00Z']]];

    // A's URL signed with B's secret, and B's URL with B's secret: neither reaches A's WEB-1.
    githubPost($aHook, 'push', $push, secret: $bHook->webhook_secret)->assertStatus(401);
    githubPost($bHook, 'push', $push)->assertOk();
    expect(DB::table('dev_links')->whereIn('issue_id', Issue::where('project_id', $aWeb->id)->select('id'))->count())->toBe(0)
        ->and(DB::table('dev_links')->pluck('issue_id')->all())->toBe(Issue::where('project_id', $bWeb->id)->pluck('id')->all());
});
