<?php

use App\Enums\AgentLevel;
use App\Enums\AgentRunChangeStatus;
use App\Enums\AgentRunStatus;
use App\Enums\Resolution;
use App\Enums\SprintState;
use App\Enums\WorkspaceRole;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\AiProvider;
use App\Models\ApprovalRequest;
use App\Models\Attachment;
use App\Models\Column;
use App\Models\ColumnWipLimit;
use App\Models\CommentReaction;
use App\Models\Dashboard;
use App\Models\DevLink;
use App\Models\GithubConnection;
use App\Models\Group;
use App\Models\InboxItem;
use App\Models\Issue;
use App\Models\IssueLink;
use App\Models\IssueWatcher;
use App\Models\Mention;
use App\Models\Project;
use App\Models\SavedFilter;
use App\Models\Status;
use App\Models\User;
use App\Models\Version;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\Workspace;
use App\Services\AgentRunService;
use App\Services\BoardService;
use App\Services\DashboardService;
use App\Services\ReportService;
use App\Services\SavedFilterService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;

beforeEach(fn () => Storage::fake('attachments'));

// OPS (step 10) shares the numbers, so the demo's WEB issues are asked for by project.
function webIssue(int $number): Issue
{
    return Issue::whereRelation('project', 'key', 'WEB')->where('number', $number)->sole();
}

test('demo seed builds a usable project and prints a working token', function () {
    $this->artisan('db:seed')
        ->expectsOutputToContain('demo@example.com')
        ->expectsOutputToContain('Demo API token')
        ->expectsOutputToContain('PM_MCP_TOKEN')
        ->expectsOutputToContain('/demo/settings/agents')
        ->assertSuccessful();

    $workspace = Workspace::sole();
    $role = fn (string $email) => User::firstWhere('email', $email)->workspaceRole($workspace);
    expect($workspace->only('name', 'slug'))->toBe(['name' => 'Demo', 'slug' => 'demo'])
        ->and($role('demo@example.com'))->toBe(WorkspaceRole::Owner)
        ->and($role('alex@example.com'))->toBe(WorkspaceRole::Admin)
        ->and($role('sam@example.com'))->toBe(WorkspaceRole::Member);

    $demo = User::where('email', 'demo@example.com')->sole();
    $project = Project::where('key', 'WEB')->sole();
    $active = $project->sprints()->where('state', SprintState::Active)->sole();

    expect($project->roleFor($demo)?->value)->toBe('admin')
        ->and($project->members()->count())->toBe(3)
        ->and($project->roleFor(User::firstWhere('email', 'sam@example.com'))?->value)->toBe('member')
        ->and(Group::where('handle', 'qa')->sole()->members()->pluck('email')->all())->toBe(['sam@example.com'])
        ->and($project->category()->value('name'))->toBe('Marketing')
        ->and($project->workspace_id)->toBe($workspace->id)
        ->and(Issue::count())->toBeGreaterThanOrEqual(28)->toBeLessThanOrEqual(50)
        ->and(Issue::whereRelation('issueType', 'key', 'epic')->count())->toBe(3)
        ->and(Issue::whereNotNull('parent_id')->count())->toBeGreaterThan(0)
        ->and(Issue::where('title', 'Spring launch')->whereRelation('issueType', 'key', 'initiative')->sole()->children()->whereRelation('issueType', 'key', 'epic')->count())->toBe(2)
        ->and($active->issues()->count())->toBeGreaterThanOrEqual(8)
        ->and($project->sprints()->where('state', SprintState::Planned)->count())->toBe(1)
        ->and(Issue::where('assignee_id', $demo->id)->count())->toBeGreaterThan(0)
        ->and(Agent::where('name', 'Demo token')->sole()->permission_level)->toBe(AgentLevel::Write)
        ->and(PersonalAccessToken::where('name', 'Demo token')->sole()->agent_id)->not->toBeNull()
        // The GitHub connect call was faked while seeding; the fake (which records requests) must be gone afterwards.
        ->and(Http::recorded()->count())->toBe(0);
});

test('demo seed has a Won\'t do issue and a status with a custom colour', function () {
    $this->artisan('db:seed')->assertSuccessful();

    $issue = Issue::where('title', 'Animated hero video')->sole();
    expect($issue->resolution)->toBe(Resolution::WontDo)->and($issue->resolved_at)->not->toBeNull()
        ->and(Status::where('name', 'In Review')->sole()->color)->toBe('cobalt');
});

test('demo seed leaves one pending approval that demo can decide', function () {
    $this->artisan('db:seed')->assertSuccessful();

    $approval = ApprovalRequest::open()->sole();
    $demo = User::where('email', 'demo@example.com')->sole();

    expect($approval->agent->name)->toBe('Demo token')
        ->and($approval->issue->key)->toBe('WEB-5')
        ->and($approval->action['to_status'])->toBe('Done')
        ->and($demo->can('decide', $approval))->toBeTrue();
});

test('demo seed has a blocks link, a dated precedes chain and a clone', function () {
    $this->artisan('db:seed')->assertSuccessful();
    $key = fn (IssueLink $l) => $l->source->key.' '.$l->type->value.' '.$l->target->key;
    $links = IssueLink::with(['source.project', 'target.project'])->get()->map($key)->all();

    expect($links)->toContain('WEB-7 blocks WEB-9', 'WEB-14 precedes WEB-15', 'WEB-15 precedes WEB-17')
        ->and($links)->toHaveCount(4)->and($links)->toContain('WEB-31 clones WEB-12')
        ->and(Issue::whereIn('number', [14, 15, 17])->whereNull('start_date')->exists())->toBeFalse();
});

test('the printed demo token works against the api', function () {
    Artisan::call('db:seed');
    preg_match('/Demo API token: (\S+)/', Artisan::output(), $m);

    $this->withToken($m[1])->getJson('/api/v1/projects/WEB/summary')
        ->assertOk()
        ->assertJsonPath('data.active_sprint.name', 'WEB Sprint 1');
});

test('seeding twice skips instead of failing', function () {
    $this->artisan('db:seed')->assertSuccessful();
    $this->artisan('db:seed')->expectsOutputToContain('already seeded')->assertSuccessful();

    expect(User::where('email', 'demo@example.com')->count())->toBe(1);
});

test('demo seed has watchers, a mention of demo, a reaction and an unread inbox', function () {
    $this->artisan('db:seed')->assertSuccessful();
    $demo = User::where('email', 'demo@example.com')->sole();
    $sam = User::where('email', 'sam@example.com')->sole();
    $web10 = webIssue(10);

    expect(IssueWatcher::where('user_id', $demo->id)->count())->toBeGreaterThan(2)
        ->and(IssueWatcher::where('user_id', $sam->id)->exists())->toBeTrue()
        ->and(Mention::where('mentioned_user_id', $demo->id)->where('by_user_id', User::firstWhere('email', 'alex@example.com')->id)->exists())->toBeTrue()
        ->and(CommentReaction::count())->toBeGreaterThan(0)
        ->and(InboxItem::where('user_id', $demo->id)->whereNull('read_at')->count())->toBeGreaterThan(1)
        ->and(InboxItem::where('user_id', $demo->id)->where('issue_id', $web10->id)->exists())->toBeTrue();
});

test('demo seed leaves one finished Triage run with a proposed change and no provider behind', function () {
    $this->artisan('db:seed')->assertSuccessful();

    $run = AgentRun::sole();
    expect($run->status)->toBe(AgentRunStatus::Finished)
        ->and($run->role_name)->toBe('Triage')
        ->and($run->issue_key)->toBe('WEB-19')
        ->and($run->user->email)->toBe('demo@example.com')
        ->and($run->agent->name)->toBe('Demo token')
        ->and($run->changes()->where('status', AgentRunChangeStatus::Proposed)->where('target', 'priority')->exists())->toBeTrue()
        ->and(AiProvider::count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'like', 'ai_provider.%')->count())->toBe(0)
        ->and(webIssue(19)->priority->value)->toBe('high');
});

test('PR 56 review: the seed removes its temporary provider even when the run fails partway', function () {
    app()->bind(AgentRunService::class, fn () => throw new RuntimeException('provider down'));

    expect(fn () => $this->artisan('db:seed'))->toThrow(RuntimeException::class, 'provider down')
        ->and(AiProvider::count())->toBe(0);
});

test('demo seed has one private and one shared saved filter, both starred by demo and runnable', function () {
    $this->artisan('db:seed')->assertSuccessful();
    $demo = User::where('email', 'demo@example.com')->sole();
    useWorkspace(Workspace::where('slug', 'demo')->sole());
    $saved = app(SavedFilterService::class);

    $filters = SavedFilter::with('project')->where('user_id', $demo->id)->orderBy('id')->get();
    expect($filters->pluck('visibility.value')->all())->toBe(['private', 'project'])
        ->and($filters[1]->project_id)->toBe(Project::where('key', 'WEB')->value('id'))
        ->and(DB::table('saved_filter_stars')->where('user_id', $demo->id)->orderBy('saved_filter_id')->pluck('saved_filter_id')->all())->toBe($filters->pluck('id')->all());
    foreach ($filters as $filter) {
        expect($saved->run($filter, $demo, [])->total())->toBeGreaterThan(0);
    }
});

test('demo seed attaches a PNG to WEB-1 and shows it in the description', function () {
    $this->artisan('db:seed')->assertSuccessful();

    $web1 = webIssue(1);
    $attachment = Attachment::sole();

    expect($attachment->issue_id)->toBe($web1->id)
        ->and($attachment->mime)->toBe('image/png')
        ->and($web1->description)->toContain("](attachment:{$attachment->id})");
    Storage::disk('attachments')->assertExists($attachment->path);
});

test('demo seed has an off webhook and a GitHub connection with WEB-3 linked', function () {
    // The seeder fakes GitHub's one request and DNS only while it runs, so seeding needs no network.
    $this->artisan('db:seed')->assertSuccessful();

    $web3 = webIssue(3);
    $webhook = Webhook::sole();
    $links = DevLink::where('issue_id', $web3->id)->get()->groupBy('type');
    $pr = $links['pr']->sole();

    expect($webhook->url)->toBe('https://example.com/hooks/pm')->and($webhook->active)->toBeFalse()
        ->and(GithubConnection::sole()->repo)->toBe('acme/website')
        ->and($links['branch'])->toHaveCount(1)->and($links['commit'])->toHaveCount(2)
        ->and([$pr->state, $pr->check_status])->toBe(['merged', 'passing'])
        ->and(WebhookDelivery::count())->toBe(0);
});

test('demo seed has a released 1.0 with notes, an unreleased 1.1 and an archived 0.9', function () {
    $this->artisan('db:seed')->assertSuccessful();

    $versions = Version::withCount('fixIssues')->get()->keyBy('name');

    expect($versions->keys()->all())->toEqualCanonicalizing(['0.9', '1.0', '1.1'])
        ->and($versions['1.0']->status->value)->toBe('released')->and($versions['1.0']->release_notes)->not->toBeEmpty()
        ->and($versions['1.0']->fix_issues_count)->toBe(3)
        ->and($versions['1.1']->status->value)->toBe('unreleased')->and($versions['1.1']->fix_issues_count)->toBe(4)
        ->and($versions['0.9']->status->value)->toBe('archived');
});

test('demo seed has a completed sprint and the active one with dated history, and non-empty reports', function () {
    $this->artisan('db:seed')->assertSuccessful();
    $demo = User::where('email', 'demo@example.com')->sole();
    useWorkspace(Workspace::where('slug', 'demo')->sole());
    $web = Project::where('key', 'WEB')->sole();
    $done = $web->sprints()->where('state', SprintState::Completed)->sole();
    $active = $web->sprints()->where('state', SprintState::Active)->sole();
    $reports = app(ReportService::class);

    expect($done->started_at->lt($done->completed_at))->toBeTrue()
        ->and($done->completed_at->lt($active->started_at))->toBeTrue()
        ->and($active->started_at->isPast())->toBeTrue()
        ->and(Carbon\Carbon::hasTestNow())->toBeFalse(); // the clock was put back
    foreach ([$done, $active] as $sprint) {
        $burndown = $reports->report($web, $demo, 'burndown', ['sprint' => $sprint->name]);
        expect(collect($burndown['series'])->firstWhere('key', 'remaining')['points'])->not->toBeEmpty()
            ->and(collect($burndown['series'])->firstWhere('key', 'remaining')['points'][0]['y'])->toBeGreaterThan(0);
    }
    expect($reports->report($web, $demo, 'velocity', [])['rows'])->not->toBeEmpty()
        ->and($reports->report($web, $demo, 'cycle_time', [])['rows'])->not->toBeEmpty();
});

test('demo seed has an OPS Kanban project in hours with a WIP limit', function () {
    $this->artisan('db:seed')->assertSuccessful();

    $ops = Project::where('key', 'OPS')->sole();
    $limit = ColumnWipLimit::sole();

    expect($ops->estimate_unit)->toBe('hours')->and($ops->sprints_enabled)->toBeFalse()
        ->and($limit->limit)->toBe(3)->and(Column::find($limit->column_id)->only('name', 'project_id'))->toBe(['name' => 'In Progress', 'project_id' => $ops->id])
        ->and($ops->issues()->whereNotNull('estimate_hours')->count())->toBeGreaterThan(3);
});

test('demo seed has the default dashboard and one shared dashboard that demo and alex can open', function () {
    $this->artisan('db:seed')->assertSuccessful();
    $workspace = Workspace::where('slug', 'demo')->sole();
    useWorkspace($workspace);
    $demo = User::where('email', 'demo@example.com')->sole();
    $alex = User::where('email', 'alex@example.com')->sole();

    $own = app(DashboardService::class)->own($demo, $workspace);
    $shared = Dashboard::where('visibility', 'project')->sole();

    expect($own->widgets()->count())->toBeGreaterThan(3)->and($own->visibility->value)->toBe('private')
        ->and(Dashboard::count())->toBe(2)->and($shared->project->key)->toBe('WEB')
        ->and(Dashboard::visibleTo($alex)->whereKey($shared->id)->exists())->toBeTrue();
    $widgets = app(DashboardService::class)->widgets($shared, $alex);
    expect($widgets)->not->toBeEmpty();
});

test('review: the OPS board clears the two old Done issues, keeps the recent one and sits at its WIP limit', function () {
    $this->artisan('db:seed')->assertSuccessful();
    useWorkspace(Workspace::where('slug', 'demo')->sole());
    $demo = User::where('email', 'demo@example.com')->sole();
    $ops = Project::where('key', 'OPS')->sole();

    $columns = collect(app(BoardService::class)->board($ops, [], $demo)['columns'])->keyBy('name');
    $done = $columns->first(fn ($c) => $c->statuses->contains(fn ($s) => $s->isDone()));

    expect($done->cleared)->toBe(2)
        ->and($done->issues->pluck('title')->all())->toBe(['Move cron jobs to the queue'])
        ->and($columns['In Progress']->issues)->toHaveCount(3)
        ->and($columns['In Progress']->wip_count)->toBe(3);
});
