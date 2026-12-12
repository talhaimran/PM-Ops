<?php

use App\Enums\ProjectRole;
use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\SearchIssues;
use App\Models\Issue;
use App\Models\Label;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\CommentService;
use App\Services\FilterService;
use App\Services\IssueService;
use App\Services\LinkService;
use App\Services\SprintService;
use App\Services\WatcherService;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;

// Spec 7.12, rulings 4-R1..R5, R9: one filter model for REST, MCP, the board and the web lists.

beforeEach(function () {
    $this->travelTo('2026-11-29 12:00:00');
    $this->admin = User::factory()->create(['email' => 'admin@example.com']);
    $this->web = makeProject($this->admin, 'WEB');
    $this->ops = makeProject($this->admin, 'OPS');
    // me sees WEB only (a plain workspace Member).
    $this->me = addMember($this->web, User::factory()->create(['email' => 'me@example.com']), ProjectRole::Member);
    $this->issue = fn (string $key) => Issue::whereHas('project', fn ($p) => $p->where('key', explode('-', $key)[0]))->where('number', explode('-', $key)[1])->with('project')->sole();
    // The keys me finds through REST GET /issues with $params, sorted.
    $this->find = function (array $params, string $path = '/api/v1/issues') {
        $this->me->currentAccessToken() || apiAs($this->me);

        return collect($this->getJson($path.'?'.http_build_query($params))->assertOk()->json('data'))->pluck('key')->sort()->values()->all();
    };
});

test('list fields: several values are OR, separate fields are AND; me and unassigned', function () {
    makeIssue($this->web, $this->admin, ['title' => 'Mine bug', 'type' => 'bug', 'assignee' => 'me@example.com']);
    makeIssue($this->web, $this->admin, ['title' => 'Nobody bug', 'type' => 'bug']);
    makeIssue($this->web, $this->admin, ['title' => 'Admin task', 'assignee' => 'admin@example.com']);
    makeIssue($this->web, $this->admin, ['title' => 'Nobody story', 'type' => 'story', 'priority' => 'high']);

    expect(($this->find)(['assignee' => ['me', 'unassigned']]))->toBe(['WEB-1', 'WEB-2', 'WEB-4'])
        ->and(($this->find)(['assignee' => ['me', 'unassigned'], 'type' => 'bug']))->toBe(['WEB-1', 'WEB-2'])
        ->and(($this->find)(['type' => ['bug', 'story'], 'priority' => ['high']]))->toBe(['WEB-4'])
        ->and(($this->find)(['assignee' => 'admin@example.com']))->toBe(['WEB-3'])
        ->and(($this->find)(['reporter' => 'me']))->toBe([])
        ->and(($this->find)(['reporter' => ['admin@example.com']]))->toHaveCount(4)
        ->and(($this->find)(['project' => ['WEB', 'OPS']]))->toHaveCount(4)
        ->and(($this->find)(['project' => ['OPS']]))->toBe([]);
});

test('status, category, resolution, label', function () {
    foreach (['frontend', 'backend'] as $name) {
        Label::create(['project_id' => $this->web->id, 'name' => $name, 'color' => '#000000']);
    }
    makeIssue($this->web, $this->admin, ['status' => 'In Progress', 'labels' => ['frontend']]);
    makeIssue($this->web, $this->admin, ['status' => 'Done', 'labels' => ['backend']]);
    makeIssue($this->web, $this->admin);

    expect(($this->find)(['status' => ['In Progress', 'Done']]))->toBe(['WEB-1', 'WEB-2'])
        ->and(($this->find)(['category' => ['to_do', 'in_progress']]))->toBe(['WEB-1', 'WEB-3'])
        ->and(($this->find)(['resolution' => 'done']))->toBe(['WEB-2'])
        ->and(($this->find)(['label' => ['frontend', 'backend']]))->toBe(['WEB-1', 'WEB-2'])
        // 4-R4: unknown names match nothing.
        ->and(($this->find)(['label' => 'nope']))->toBe([])
        ->and(($this->find)(['status' => 'Nope']))->toBe([]);
});

test('watcher and mentioned', function () {
    makeIssue($this->web, $this->admin, ['title' => 'Watched']);
    makeIssue($this->web, $this->admin, ['title' => 'Mentioned']);
    makeIssue($this->web, $this->admin, ['title' => 'Mentioned in a deleted comment']);
    app(WatcherService::class)->watch(($this->issue)('WEB-1'), $this->me, $this->me);
    app(CommentService::class)->add(($this->issue)('WEB-2'), $this->admin, 'ping @me@example.com');
    app(CommentService::class)->delete(app(CommentService::class)->add(($this->issue)('WEB-3'), $this->admin, 'ping @me@example.com'));
    app(WatcherService::class)->unwatch(($this->issue)('WEB-2'), $this->me, $this->me);
    app(WatcherService::class)->unwatch(($this->issue)('WEB-3'), $this->me, $this->me);

    expect(($this->find)(['watcher' => 'me']))->toBe(['WEB-1'])
        ->and(($this->find)(['watcher' => ['admin@example.com']]))->toBe(['WEB-1', 'WEB-2', 'WEB-3'])
        ->and(($this->find)(['mentioned' => ['me']]))->toBe(['WEB-2'])
        ->and(($this->find)(['mentioned' => 'me@example.com', 'watcher' => 'me']))->toBe([]);
});

test('dates: absolute and relative ranges, overdue excludes done and undated', function () {
    $this->travelTo('2026-11-15 09:00:00');
    makeIssue($this->web, $this->admin, ['title' => 'Old', 'due_date' => '2026-11-20', 'start_date' => '2026-11-10']);
    $this->travelTo('2026-11-29 12:00:00');
    makeIssue($this->web, $this->admin, ['title' => 'New done late', 'due_date' => '2026-11-20', 'status' => 'Done']);
    makeIssue($this->web, $this->admin, ['title' => 'Undated']);
    makeIssue($this->web, $this->admin, ['title' => 'Due later', 'due_date' => '2026-12-05']);

    expect(($this->find)(['created' => ['from' => '-7d']]))->toBe(['WEB-2', 'WEB-3', 'WEB-4'])
        ->and(($this->find)(['created' => ['to' => '2026-11-15']]))->toBe(['WEB-1'])
        ->and(($this->find)(['created' => ['from' => '-2w', 'to' => 'today']]))->toHaveCount(4)
        ->and(($this->find)(['updated' => ['to' => '-1d']]))->toBe(['WEB-1'])
        ->and(($this->find)(['resolved' => ['from' => 'today']]))->toBe(['WEB-2'])
        ->and(($this->find)(['due' => ['from' => '2026-11-20', 'to' => '+3d']]))->toBe(['WEB-1', 'WEB-2'])
        ->and(($this->find)(['due' => ['from' => '+5d']]))->toBe(['WEB-4'])
        ->and(($this->find)(['start' => ['to' => '2026-11-10']]))->toBe(['WEB-1'])
        ->and(($this->find)(['overdue' => 'true']))->toBe(['WEB-1'])
        ->and(($this->find)(['overdue' => 0]))->toBe(['WEB-2', 'WEB-3', 'WEB-4']);
});

test('sprint: current, open, backlog, or a name', function () {
    $sprints = app(SprintService::class);
    $active = $sprints->create($this->web, ['name' => 'Sprint 1']);
    $sprints->start($active, []);
    $sprints->create($this->web, ['name' => 'Sprint 2']);
    makeIssue($this->web, $this->admin, ['sprint' => 'Sprint 1']);
    makeIssue($this->web, $this->admin, ['sprint' => 'Sprint 2']);
    makeIssue($this->web, $this->admin);

    expect(($this->find)(['sprint' => 'current']))->toBe(['WEB-1'])
        ->and(($this->find)(['sprint' => 'open']))->toBe(['WEB-1', 'WEB-2'])
        ->and(($this->find)(['sprint' => ['backlog', 'Sprint 2']]))->toBe(['WEB-2', 'WEB-3'])
        // 4-R3: the old keyword still works.
        ->and(($this->find)(['sprint' => 'active']))->toBe(['WEB-1']);
});

test('parent, epic and estimate', function () {
    makeIssue($this->web, $this->admin, ['type' => 'epic', 'title' => 'Epic']);
    makeIssue($this->web, $this->admin, ['epic' => 'WEB-1', 'story_points' => 3]);
    makeIssue($this->web, $this->admin, ['parent' => 'WEB-2', 'story_points' => 8]);
    makeIssue($this->web, $this->admin, ['story_points' => 1]);

    // PR 90: epic reaches the epic's issues and their sub-tasks; parent is direct.
    expect(($this->find)(['epic' => 'WEB-1']))->toBe(['WEB-2', 'WEB-3'])
        ->and(($this->find)(['parent' => ['web-2', 'WEB-99']]))->toBe(['WEB-3'])
        ->and(($this->find)(['estimate' => ['min' => 2, 'max' => 5]]))->toBe(['WEB-2'])
        ->and(($this->find)(['estimate' => ['min' => '3']]))->toBe(['WEB-2', 'WEB-3']);
});

test('blocked, blocked_by, predecessors_open and linked_to (either direction, any type)', function () {
    foreach (range(1, 5) as $n) {
        makeIssue($this->web, $this->admin, ['title' => "Web {$n}"]);
    }
    $links = app(LinkService::class);
    $links->link(($this->issue)('WEB-1'), 'blocks', ($this->issue)('WEB-2'), $this->admin);
    $links->link(($this->issue)('WEB-3'), 'precedes', ($this->issue)('WEB-4'), $this->admin);
    $links->link(($this->issue)('WEB-5'), 'relates to', ($this->issue)('WEB-3'), $this->admin);

    expect(($this->find)(['blocked' => 'true']))->toBe(['WEB-2'])
        ->and(($this->find)(['blocked_by' => 'WEB-1']))->toBe(['WEB-2'])
        ->and(($this->find)(['blocked_by' => ['WEB-1', 'WEB-3']]))->toBe(['WEB-2'])
        ->and(($this->find)(['predecessors_open' => true]))->toBe(['WEB-4'])
        ->and(($this->find)(['linked_to' => 'WEB-3']))->toBe(['WEB-4', 'WEB-5'])
        ->and(($this->find)(['linked_to' => ['WEB-2']]))->toBe(['WEB-1']);

    app(IssueService::class)->update(($this->issue)('WEB-3'), $this->admin, ['status' => 'Done']);
    expect(($this->find)(['predecessors_open' => true]))->toBe([])
        ->and(($this->find)(['predecessors_open' => false]))->toHaveCount(5);
});

test('changed_by_agent, via and by_agent read the activity log', function () {
    foreach (range(1, 3) as $n) {
        makeIssue($this->web, $this->admin, ['title' => "Web {$n}"]);
    }
    [$agent] = makeAgent($this->admin, name: 'Triage bot');
    app(IssueService::class)->update(($this->issue)('WEB-1'), (clone $this->admin)->withAccessToken($agent->token()->sole()), ['priority' => 'high']);
    app()->instance(ActivityLogger::VIA_BINDING, 'mcp');
    app(IssueService::class)->update(($this->issue)('WEB-2'), $this->admin, ['priority' => 'low']);
    app()->forgetInstance(ActivityLogger::VIA_BINDING);

    expect(($this->find)(['changed_by_agent' => 1]))->toBe(['WEB-1'])
        ->and(($this->find)(['changed_by_agent' => 'false']))->toBe(['WEB-2', 'WEB-3'])
        ->and(($this->find)(['via' => ['mcp']]))->toBe(['WEB-2'])
        ->and(($this->find)(['via' => ['mcp', 'api']]))->toBe(['WEB-1', 'WEB-2'])
        ->and(($this->find)(['by_agent' => 'Triage bot']))->toBe(['WEB-1'])
        ->and(($this->find)(['by_agent' => 'Nobody']))->toBe([]);
});

test('4-R3: the old params give the same results as their new form', function () {
    Label::create(['project_id' => $this->web->id, 'name' => 'ui', 'color' => '#000000']);
    makeIssue($this->web, $this->admin, ['title' => 'Alpha bug', 'type' => 'bug', 'assignee' => 'me@example.com', 'labels' => ['ui']]);
    makeIssue($this->web, $this->admin, ['title' => 'Beta']);
    app(WatcherService::class)->watch(($this->issue)('WEB-2'), $this->me, $this->me);
    app(WatcherService::class)->unwatch(($this->issue)('WEB-1'), $this->me, $this->me); // the assignee auto-watches

    expect(($this->find)(['watching' => 'true']))->toBe(($this->find)(['watcher' => ['me']]))->toBe(['WEB-2'])
        ->and(($this->find)(['watching' => 'false']))->toBe(['WEB-1'])
        ->and(($this->find)(['assignee' => 'me@example.com']))->toBe(($this->find)(['assignee' => ['me']]))
        ->and(($this->find)(['label' => 'ui', 'type' => 'bug']))->toBe(($this->find)(['label' => ['ui'], 'type' => ['bug']]))->toBe(['WEB-1'])
        ->and(($this->find)(['q' => 'alpha']))->toBe(['WEB-1'])
        ->and(($this->find)(['q' => 'WEB-2']))->toBe(['WEB-2']);
});

test('hidden issues never match through blocked_by or linked_to; deleted issues never appear', function () {
    makeIssue($this->ops, $this->admin, ['title' => 'Hidden']);
    makeIssue($this->web, $this->admin, ['title' => 'Visible']);
    makeIssue($this->web, $this->admin, ['title' => 'Deleted']);
    $links = app(LinkService::class);
    $links->link(($this->issue)('OPS-1'), 'blocks', ($this->issue)('WEB-1'), $this->admin);
    $links->link(($this->issue)('WEB-2'), 'relates to', ($this->issue)('WEB-1'), $this->admin);
    app(IssueService::class)->delete(($this->issue)('WEB-2'), $this->admin);

    expect(($this->find)(['blocked_by' => 'OPS-1']))->toBe([])
        ->and(($this->find)(['blocked' => true]))->toBe([])
        ->and(($this->find)(['linked_to' => 'OPS-1']))->toBe([])
        ->and(($this->find)(['linked_to' => 'WEB-2']))->toBe([])
        ->and(($this->find)(['linked_to' => 'WEB-1']))->toBe([])
        ->and(($this->find)(['q' => 'Deleted']))->toBe([])
        ->and(($this->find)([]))->toBe(['WEB-1']);

    // The admin sees OPS: the same filters do match for them.
    expect(app(IssueService::class)->list($this->admin, null, ['blocked_by' => 'OPS-1'])->total())->toBe(1);
});

test('parent and epic naming an issue in a project the viewer can\'t see match nothing', function () {
    makeIssue($this->ops, $this->admin, ['title' => 'Hidden epic', 'type' => 'epic']);
    makeIssue($this->ops, $this->admin, ['title' => 'Hidden parent']);
    makeIssue($this->web, $this->admin, ['title' => 'Child']);
    // The services keep an epic's children in its own project; set them directly to prove the filter checks visibility itself.
    // 9-R13: epic is read as parent.
    ($this->issue)('WEB-1')->forceFill(['parent_id' => ($this->issue)('OPS-1')->id])->saveQuietly();

    expect(($this->find)(['epic' => 'OPS-1']))->toBe([])
        ->and(($this->find)(['parent' => ['OPS-1']]))->toBe([])
        ->and(app(IssueService::class)->list($this->admin, null, ['epic' => 'OPS-1'])->total())->toBe(1)
        ->and(app(IssueService::class)->list($this->admin, null, ['parent' => 'OPS-1'])->total())->toBe(1);
});

test('Review Focus 3: bad filters are a 422 naming the field and the accepted forms', function () {
    apiAs($this->me);
    $error = fn (string $query, string $field) => $this->getJson('/api/v1/issues?'.$query)->assertUnprocessable()->json("errors.{$field}.0");

    expect($error('created[from]=banana', 'created'))->toBe('The created filter takes {from, to} with dates as YYYY-MM-DD or relative days like today, -7d, +3d or -2w.')
        ->and($error('due=2026-11-01', 'due'))->toContain('{from, to}')
        ->and($error(str_repeat('assignee[]=&', 50), 'assignee'))->toBe('The assignee filter takes an email, me or unassigned, or a list of up to 20 of them.')
        ->and($error(http_build_query(['label' => array_fill(0, 21, 'x')]), 'label'))->toContain('up to 20')
        ->and($error('estimate[min]=x', 'estimate'))->toBe('The estimate filter takes {min, max} with numbers of 0 or more.')
        ->and($error('priority[]=high&priority[]=nope', 'priority'))->toBe('The priority filter must be one of: lowest, low, medium, high, highest.')
        ->and($error('via=email', 'via'))->toBe('The via filter must be one of: web, api, mcp, agent_run.')
        ->and($error('overdue=maybe', 'overdue'))->toBe('The overdue filter must be true or false.')
        ->and($error('created[from]=2026-02-30', 'created'))->toContain('YYYY-MM-DD');

    // The web list shows the error too (a redirect with errors), never a 500.
    $this->actingAs($this->me)->get(w('/search?created[from]=banana'))->assertSessionHasErrors('created');
});

test('normalize: canonical shape, relative tokens kept, unknown names kept (4-R4)', function () {
    $filters = app(FilterService::class);

    expect($filters->normalize([
        'assignee' => 'me', 'label' => ['ui', '', 'ui', 'Nope'], 'created' => ['from' => ' -7D '], 'blocked' => '1', 'watching' => 'true',
        'estimate' => ['max' => '5'], 'sprint' => 'Active', 'q' => '  login ', 'sort' => 'title', 'page' => 2,
    ], $this->me))->toBe([
        'label' => ['ui', 'Nope'], 'assignee' => ['me'], 'watcher' => ['me'], 'created' => ['from' => '-7d'], 'sprint' => ['current'],
        'estimate' => ['max' => 5], 'blocked' => true, 'q' => 'login',
    ]);

    expect(fn () => $filters->normalize(['priority' => 'urgent'], $this->me))->toThrow(ValidationException::class, 'The priority filter must be one of');
    expect(FilterService::FIELDS)->toContain('project', 'mentioned', 'predecessors_open', 'linked_to', 'by_agent', 'q');
    // The schema is a JSON Schema laravel/mcp can load.
    expect(JsonSchema::fromArray(FilterService::schema())->toArray()['properties'])->toHaveKeys(FilterService::FIELDS);
});

test('MCP search_issues takes a filter object (it wins on a clash) and returns the filter used; flat params still work', function () {
    makeIssue($this->web, $this->admin, ['title' => 'Mine bug', 'type' => 'bug', 'assignee' => 'me@example.com']);
    makeIssue($this->web, $this->admin, ['title' => 'Nobody task']);
    apiAs($this->me);

    PmServer::tool(SearchIssues::class, ['type' => 'task', 'filter' => ['type' => ['bug'], 'assignee' => 'me']])
        ->assertOk()->assertSee(['WEB-1', '"filter":{"type":["bug"],"assignee":["me"]}'])->assertDontSee('WEB-2');
    PmServer::tool(SearchIssues::class, ['type' => 'task'])->assertOk()->assertSee(['WEB-2', '"filter":{"type":["task"]}'])->assertDontSee('WEB-1');
    PmServer::tool(SearchIssues::class, ['filter' => ['created' => ['from' => 'banana']]])->assertHasErrors(['The created filter takes']);
    PmServer::tool(SearchIssues::class, ['filter' => ['colour' => 'red']])->assertHasErrors(['The filter takes only these fields: project, type']);
});

test('REST returns meta.filter on both list endpoints', function () {
    makeIssue($this->web, $this->admin, ['type' => 'bug']);
    apiAs($this->me);

    $this->getJson('/api/v1/issues?type=bug&watching=1&sort=title')->assertOk()
        ->assertJsonPath('meta.filter', ['type' => ['bug'], 'watcher' => ['me']]);
    $this->getJson('/api/v1/projects/WEB/issues?created[from]=-7d')->assertOk()
        ->assertJsonPath('meta.filter', ['created' => ['from' => '-7d']])->assertJsonPath('meta.total', 1);
    expect($this->getJson('/api/v1/issues')->json('meta.filter'))->toBe([]);
});

test('final review: project takes several keys; an unknown key is a 404 with options; a hidden project is just empty', function () {
    addMember($this->ops, $this->me, ProjectRole::Member);
    $hid = makeProject($this->admin, 'HID');
    makeIssue($this->web, $this->admin, ['title' => 'Web one']);
    makeIssue($this->ops, $this->admin, ['title' => 'Ops one']);
    makeIssue($hid, $this->admin, ['title' => 'Hidden one']);
    apiAs($this->me);

    $both = $this->getJson('/api/v1/issues?'.http_build_query(['project' => ['WEB', 'OPS']]))->assertOk();
    expect(collect($both->json('data'))->pluck('key')->sort()->values()->all())->toBe(['OPS-1', 'WEB-1'])
        ->and($both->json('meta.filter.project'))->toBe(['WEB', 'OPS']);
    $this->getJson('/api/v1/issues?project=NOPE')->assertNotFound()->assertSee(['WEB', 'OPS']);
    $this->getJson('/api/v1/issues?'.http_build_query(['project' => ['HID']]))->assertOk()->assertJsonCount(0, 'data');
});

test('final review: an issue whose description mentions @me matches mentioned=me', function () {
    makeIssue($this->web, $this->admin, ['title' => 'Plain']);
    makeIssue($this->web, $this->admin, ['title' => 'Ping', 'description' => 'Please look, @me@example.com']);

    expect(($this->find)(['mentioned' => 'me']))->toBe(['WEB-2']);
});
