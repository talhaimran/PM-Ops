<?php

use App\Enums\AgentLevel;
use App\Enums\AgentRunChangeStatus;
use App\Enums\AgentRunStatus;
use App\Enums\ApprovalStatus;
use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Exceptions\PlanLimitReached;
use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\GetProject;
use App\Mcp\Tools\ListProjects;
use App\Mcp\Tools\MyIssues;
use App\Mcp\Tools\SearchIssues;
use App\Mcp\Tools\UpdateIssue;
use App\Models\AgentRun;
use App\Models\AgentRunChange;
use App\Models\AuditLog;
use App\Models\IssueLink;
use App\Models\Project;
use App\Models\SystemEvent;
use App\Models\User;
use App\Models\WorkspaceInvitation;
use App\Policies\ProjectPolicy;
use App\Services\AgentRunService;
use App\Services\ApprovalService;
use App\Services\ChangeSetService;
use App\Services\CommentService;
use App\Services\Entitlements;
use App\Services\FilterService;
use App\Services\IssueService;
use App\Services\LinkService;
use App\Services\ProjectService;
use App\Services\StatusService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use JsonSchema\Validator;

// Spec 7.15, 5-R1 to 5-R5, 5-D3: archived projects are read-only, hidden from lists and pickers, and restorable.

beforeEach(function () {
    Queue::fake();
    $this->owner = User::factory()->create(['name' => 'Olive Owner']);
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
    $this->old = makeProject($this->owner, 'OLD', 'Old project');
    $this->member = addMember($this->old, User::factory()->create(), ProjectRole::Member);
    $this->viewer = addMember($this->old, User::factory()->create(), ProjectRole::Viewer);
});

/** Archives OLD as its Admin through the service (the web route is tested on its own). */
function archiveOld($t): void
{
    app(ProjectService::class)->archive($t->old, $t->owner);
    $t->old->refresh();
}

function refusedAs(Closure $run): string
{
    try {
        $run();
    } catch (AuthorizationException|ValidationException $e) {
        return $e instanceof ValidationException ? collect($e->errors())->flatten()->implode(' ') : $e->getMessage();
    }
    throw new RuntimeException('Not refused');
}

test('a project Admin archives and restores it from the web; Members and Viewers cannot', function () {
    foreach ([$this->member, $this->viewer] as $who) {
        $this->actingAs($who)->post(w('/projects/OLD/archive'))->assertForbidden();
    }
    expect($this->old->fresh()->archived_at)->toBeNull();

    $this->actingAs($this->owner)->post(w('/projects/OLD/archive'))->assertRedirect(w('/projects'));
    expect($this->old->fresh()->archived_at)->not->toBeNull()->and($this->old->fresh()->isWritable())->toBeFalse();

    $this->actingAs($this->member)->post(w('/projects/OLD/restore'))->assertForbidden();
    $this->actingAs($this->owner)->post(w('/projects/OLD/restore'))->assertRedirect();
    expect($this->old->fresh()->archived_at)->toBeNull();

    expect(AuditLog::where('action', 'project.archived')->sole()->target_label)->toBe('OLD')
        ->and(AuditLog::where('action', 'project.restored')->sole()->actor_user_id)->toBe($this->owner->id);
});

test('an Owner who has not joined the project must join before archiving; an agent token is refused', function () {
    $stranger = makeProject(User::factory()->create(), 'THEIRS');
    $this->actingAs($this->owner)->post(w('/projects/THEIRS/archive'))->assertForbidden();
    $this->actingAs($this->owner)->post(w('/projects/THEIRS/join'))->assertRedirect();
    $this->actingAs($this->owner)->post(w('/projects/THEIRS/archive'))->assertRedirect();
    expect($stranger->fresh()->archived_at)->not->toBeNull();

    $agentUser = apiAs($this->owner);
    $answer = Gate::forUser($agentUser)->inspect('archive', $this->old);
    expect($answer->denied())->toBeTrue()->and($answer->message())->toBe(ProjectPolicy::PEOPLE_ONLY);
});

test('an archived project refuses every change, with the archived message, and still reads', function () {
    $a = makeIssue($this->old, $this->owner, ['title' => 'Old issue']);
    archiveOld($this);
    $message = 'OLD is archived. Restore it to make changes.';

    foreach (['contribute', 'manage', 'update', 'remove', 'removeColumn'] as $ability) {
        $answer = Gate::forUser($this->owner)->inspect($ability, $this->old);
        expect($answer->denied())->toBeTrue($ability)->and($answer->message())->toBe($message);
    }
    // Deleting an archived project is still the Admin's right, and Members still can't.
    expect(Gate::forUser($this->owner)->allows('delete', $this->old))->toBeTrue()
        ->and(Gate::forUser($this->member)->allows('delete', $this->old))->toBeFalse();

    $this->actingAs($this->owner)->patch(w('/projects/OLD'), ['name' => 'New name'])->assertForbidden();
    $this->actingAs($this->owner)->post(w('/projects/OLD/issues'), ['title' => 'x'])->assertForbidden();
    expect($this->old->fresh()->name)->toBe('Old project');

    // Read access by URL and key is untouched.
    $this->actingAs($this->member)->get(w('/projects/OLD'))->assertOk();
    $this->actingAs($this->member)->get(w('/issues/OLD-1'))->assertOk();
    expect($a->fresh()->title)->toBe('Old issue');
});

test('side doors: nothing is written into an archived project', function () {
    $live = makeIssue($this->web, $this->owner, ['title' => 'Live']);
    $old1 = makeIssue($this->old, $this->owner, ['title' => 'Old one', 'due_date' => '2026-12-10', 'start_date' => '2026-12-08']);
    $old2 = makeIssue($this->old, $this->owner, ['title' => 'Old two']);
    $comment = app(CommentService::class)->add($old2, $this->owner, 'hello');
    // Made while active: a link from WEB-1 to OLD-1 that must delay it, and a request waiting on OLD-2.
    app(LinkService::class)->link($live, 'precedes', $old1, $this->owner);
    [$agent] = makeAgent($this->owner, AgentLevel::Write, name: 'Helper');
    $approval = app(ApprovalService::class)->requestDone($old2->setRelation('project', $this->old), $this->owner, $agent, app(StatusService::class)->resolveFor($this->old, 'Done'), 'done');
    aiReady($this->ws);
    $run = AgentRun::create(['workspace_id' => $this->ws->id, 'issue_id' => $old2->id, 'issue_key' => 'OLD-2', 'user_id' => $this->owner->id, 'agent_id' => $agent->id,
        'role_name' => 'Instruction', 'instruction' => 'x', 'status' => AgentRunStatus::Finished]);
    $change = AgentRunChange::create(['run_id' => $run->id, 'kind' => 'field', 'target' => 'title', 'before' => ['value' => 'Old two'], 'after' => ['value' => 'Renamed'],
        'issue_version' => $old2->fresh()->version, 'status' => AgentRunChangeStatus::Proposed]);
    $queued = AgentRun::create(['workspace_id' => $this->ws->id, 'issue_id' => $old2->id, 'issue_key' => 'OLD-2', 'user_id' => $this->owner->id, 'agent_id' => $agent->id,
        'role_name' => 'Instruction', 'instruction' => 'x', 'status' => AgentRunStatus::Queued]);

    archiveOld($this);
    $message = 'OLD is archived. Restore it to make changes.';
    $before = [IssueLink::count(), $old1->fresh()->due_date?->toDateString(), $old1->fresh()->version];

    // Linking either way round.
    expect(refusedAs(fn () => app(LinkService::class)->link($live, 'blocks', $old2, $this->owner)))->toContain($message);
    expect(refusedAs(fn () => app(LinkService::class)->link($old2, 'blocks', $live, $this->owner)))->toContain($message);
    expect(IssueLink::count())->toBe($before[0]);

    // Date shifting skips the archived successor, with the reason.
    $live->refresh()->setRelation('project', $this->web);
    app(IssueService::class)->update($live, $this->owner, ['due_date' => '2026-12-30', 'shift_successors' => true, 'version' => $live->version]);
    $shifts = app(LinkService::class)->proposedShifts($live->fresh()->setRelation('project', $this->web), $this->owner);
    expect($old1->fresh()->due_date->toDateString())->toBe($before[1])->and($old1->fresh()->version)->toBe($before[2])
        ->and($shifts[0]['note'])->toContain($message);

    // A pending Done request went Stale when it was archived (5-R4), and can't be approved.
    expect($approval->fresh()->status)->toBe(ApprovalStatus::Stale)->and($approval->fresh()->note)->toBe('OLD was archived');
    expect(fn () => app(ApprovalService::class)->approve($approval->fresh(), $this->owner))->toThrow(ValidationException::class);

    // An agent run's change set, a new run, a clone.
    expect(refusedAs(fn () => app(ChangeSetService::class)->apply($run, $this->owner)))->toContain($message);
    expect($old2->fresh()->title)->toBe('Old two')->and($change->fresh()->status)->toBe(AgentRunChangeStatus::Proposed);
    expect(refusedAs(fn () => app(AgentRunService::class)->start($this->owner, $agent, $old2, null, 'Tidy up')))->toContain($message);
    expect(refusedAs(fn () => app(IssueService::class)->clone($old2->setRelation('project', $this->old), $this->owner)))->toContain($message);

    // A running run on it stops at its next step with the reason (5-R4).
    runAgentNow($queued);
    expect($queued->fresh()->status)->toBe(AgentRunStatus::Failed)->and($queued->fresh()->error)->toContain('OLD-2 was archived');

    // Watching, reacting, commenting: web routes by key.
    $this->actingAs($this->owner)->post(w('/issues/OLD-2/watchers'))->assertForbidden();
    $this->actingAs($this->owner)->post(w("/comments/{$comment->id}/reactions"), ['emoji' => '👍'])->assertForbidden();
    $this->actingAs($this->owner)->post(w('/issues/OLD-2/comments'), ['body' => 'x'])->assertForbidden();
    $this->actingAs($this->owner)->post(w('/bulk-edit/preview'), ['keys' => ['OLD-2'], 'changes' => ['priority' => 'high']])
        ->assertSessionHas('bulk.preview.skipped.0.reason', $message);

    // MCP update_issue by key.
    apiAs($this->owner);
    PmServer::tool(UpdateIssue::class, ['issue' => 'OLD-2', 'title' => 'Hacked', 'version' => $old2->fresh()->version])->assertHasErrors([$message]);
    expect($old2->fresh()->title)->toBe('Old two');
});

test('archived projects stay out of lists and pickers but are read by key, named filters and archived: true', function () {
    makeIssue($this->web, $this->owner, ['title' => 'Live issue', 'assignee' => $this->owner->email]);
    makeIssue($this->old, $this->owner, ['title' => 'Archived issue', 'assignee' => $this->owner->email]);
    archiveOld($this);
    $keys = fn ($issues) => collect($issues)->pluck('key')->all();

    // Projects list and its Archived tab.
    $this->actingAs($this->owner)->get(w('/projects'))->assertInertia(fn (Assert $p) => $p->where('projects.0.key', 'WEB')->has('projects', 1)->where('archived.0.key', 'OLD'));
    expect(app(ProjectService::class)->listFor($this->owner)->pluck('key')->all())->toBe(['WEB'])
        ->and(app(ProjectService::class)->listFor($this->owner, archived: true)->pluck('key')->all())->toBe(['OLD']);

    // Cross-project lists leave it out by default; naming the project brings it back.
    $issues = app(IssueService::class);
    expect($issues->query($this->owner, null, [])->pluck('issues.id')->count())->toBe(1)
        ->and($issues->query($this->owner, null, ['project' => 'OLD'])->count())->toBe(1)
        ->and($issues->query($this->owner, $this->old, [])->count())->toBe(1);
    expect(app(FilterService::class)->options($this->owner)['projects'])->toBe(['WEB'])
        ->and(app(FilterService::class)->options($this->owner, $this->old)['projects'])->toBe([]);

    $this->actingAs($this->owner)->get(w('/dashboard'))->assertInertia(fn (Assert $p) => $p->has('widgets.1.data.issues', 1)->where('widgets.1.data.issues.0.key', 'WEB-1')->where('widgets.1.data.open', 1)
        ->where('widgets', fn ($widgets) => collect($widgets)->pluck('project')->filter()->values()->all() === ['WEB']));

    apiAsPerson($this->owner);
    $this->getJson('/api/v1/issues')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/issues?project=OLD')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/projects/OLD/issues')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/me/issues')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/projects')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.key', 'WEB');
    $this->getJson('/api/v1/projects?archived=true')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.key', 'OLD')->assertJsonPath('data.0.archived_at', fn ($v) => $v !== null);
    $this->getJson('/api/v1/projects/OLD')->assertOk()->assertJsonPath('data.archived_at', fn ($v) => $v !== null);
    $this->getJson('/api/v1/projects/WEB')->assertOk()->assertJsonPath('data.archived_at', null);

    PmServer::tool(ListProjects::class)->assertSee('WEB')->assertDontSee('OLD');
    PmServer::tool(ListProjects::class, ['archived' => true])->assertSee('OLD')->assertDontSee('"WEB"');
    PmServer::tool(GetProject::class, ['project' => 'OLD'])->assertSee('archived_at');
    PmServer::tool(SearchIssues::class, [])->assertDontSee('Archived issue');
    PmServer::tool(SearchIssues::class, ['project' => 'OLD'])->assertSee('Archived issue');
    PmServer::tool(MyIssues::class, [])->assertSee('Live issue')->assertDontSee('Archived issue');

    // Pickers: agent project scope and token pages.
    $this->actingAs($this->owner)->get(w('/settings/agents'))->assertInertia(fn (Assert $p) => $p->where('projects', fn ($projects) => collect($projects)->pluck('key')->all() === ['WEB']));
});

test('archiving frees a Free workspace project slot; Restore needs room (5-D3)', function () {
    app(Entitlements::class)->set($this->ws, Entitlement::Projects, 2, 'override');
    archiveOld($this);

    // 1 active of 2: room for another, and then Restore has none.
    app(ProjectService::class)->create($this->owner, ['key' => 'NEW', 'name' => 'New']);
    expect(fn () => app(ProjectService::class)->restore($this->old, $this->owner))->toThrow(PlanLimitReached::class);
    expect($this->old->fresh()->archived_at)->not->toBeNull();

    $this->actingAs($this->owner)->postJson(w('/projects/OLD/restore'))->assertForbidden()->assertJsonPath('error', 'plan_limit');

    app(ProjectService::class)->delete(Project::where('key', 'NEW')->sole());
    app(ProjectService::class)->restore($this->old, $this->owner);
    expect($this->old->fresh()->archived_at)->toBeNull();
});

test('archive sends project.archived and restore workspace.updated, both valid against the contract', function () {
    config(['pm.system_events_url' => 'https://platform.example.test/events', 'pm.system_events_secret' => 'events-secret']);
    archiveOld($this);
    app(ProjectService::class)->restore($this->old, $this->owner);

    $archived = SystemEvent::where('type', 'project.archived')->sole();
    $restored = SystemEvent::where('type', 'workspace.updated')->latest('id')->first();
    expect($archived->payload['project'])->toBe(['id' => $this->old->id, 'key' => 'OLD', 'name' => 'Old project'])
        ->and($archived->payload['usage']['projects'])->toBe(1)
        ->and($restored->payload['usage']['projects'])->toBe(2);

    foreach ([[$archived, 'project.json'], [$restored, 'workspace.json']] as [$event, $schema]) {
        $validator = new Validator;
        $payload = json_decode(json_encode($event->payload));
        $validator->validate($payload, (object) ['$ref' => 'file://'.base_path("docs/contract/events/{$schema}")]);
        expect($validator->getErrors())->toBe([]);
    }
});

test('the Archived read-only state shows on the project page and the web edit paths', function () {
    archiveOld($this);

    $this->actingAs($this->owner)->get(w('/projects/OLD'))->assertInertia(fn (Assert $p) => $p->where('project.archived_at', fn ($v) => $v !== null)->where('project.can_archive', true));
    $this->actingAs($this->member)->get(w('/projects/OLD'))->assertInertia(fn (Assert $p) => $p->where('project.can_archive', false));
});

test('the workspace invite picker and invite() leave archived projects out', function () {
    archiveOld($this);

    $this->actingAs($this->owner)->get(w('/settings/members'))->assertInertia(fn (Assert $p) => $p
        ->where('projects', ['WEB'])
        ->where('soleAdminOf', fn ($sole) => collect($sole)->flatten()->contains('OLD')));

    $this->actingAs($this->owner)->post(w('/settings/members/invitations'), ['email' => 'new@example.com', 'role' => 'member', 'project' => 'OLD', 'project_role' => 'member'])
        ->assertSessionHasErrors(['project' => 'OLD is archived. Restore it to make changes.']);
    expect(WorkspaceInvitation::where('email', 'new@example.com')->count())->toBe(0);
});
