<?php

use App\Enums\AgentLevel;
use App\Enums\AgentRunChangeStatus;
use App\Http\Resources\IssueResource;
use App\Models\EstimateHistory;
use App\Models\Issue;
use App\Models\IssueStatusHistory;
use App\Models\SprintScopeEvent;
use App\Models\User;
use App\Services\AgentRunService;
use App\Services\Ai\AiReply;
use App\Services\BulkEditService;
use App\Services\DashboardService;
use App\Services\IssueService;
use App\Services\IssueTreeService;
use App\Services\ProjectService;
use App\Services\SprintService;
use App\Services\VersionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

// Spec 7.13 estimation, 10-R2, 10-R3, 10-R4: one unit per project, both values kept, history records the unit.

beforeEach(function () {
    $this->owner = User::factory()->create(['email' => 'olive@example.com']);
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
    $this->issues = app(IssueService::class);
    $this->unit = fn (string $unit) => app(ProjectService::class)->updatePlanning($this->web->refresh(), $this->owner, ['estimate_unit' => $unit]);
    $this->fresh = fn (string $key = 'WEB-1') => $this->issues->resolve($this->owner, $key);
});

test('Review Focus 5: points to hours to points keeps every value and history row', function () {
    $issue = makeIssue($this->web, $this->owner, ['estimate' => 5]);
    expect($issue->story_points)->toBe(5)->and($issue->estimate_hours)->toBeNull()->and($issue->estimate())->toBe(5);

    ($this->unit)('hours');
    $issue = ($this->fresh)();
    expect($issue->estimate())->toBeNull();
    $this->issues->update($issue, $this->owner, ['estimate' => 2.5]);
    $issue = ($this->fresh)();
    expect($issue->story_points)->toBe(5)->and($issue->estimate_hours)->toBe(2.5)->and($issue->estimate())->toBe(2.5);

    ($this->unit)('points');
    $issue = ($this->fresh)();
    expect($issue->estimate())->toBe(5)->and($issue->estimate_hours)->toBe(2.5);
    $json = (new IssueResource($issue))->resolve();
    expect([$json['estimate'], $json['estimate_unit'], $json['story_points'], $json['estimate_hours']])->toBe([5, 'points', 5, 2.5]);

    expect(EstimateHistory::orderBy('id')->get()->map(fn ($r) => [$r->unit, $r->from_estimate, $r->to_estimate])->all())
        ->toBe([['points', null, 5.0], ['hours', null, 2.5]]);
});

test('10-R2: points take whole numbers, hours take halves; the messages say which', function () {
    $refused = function (array $data) {
        try {
            makeIssue($this->web, $this->owner, $data);
        } catch (ValidationException $e) {
            return $e->errors();
        }

        return null;
    };
    expect($refused(['estimate' => 2.5]))->toBe(['estimate' => ['WEB estimates in story points: send a whole number, e.g. 3.']]);
    ($this->unit)('hours');
    expect($refused(['estimate' => 0.75]))->toBe(['estimate' => ['Hours take halves: 2 or 2.5.']])
        ->and($refused(['estimate' => 1000]))->toBe(['estimate' => ['Hours go up to 999.5.']]);
    expect(makeIssue($this->web, $this->owner, ['estimate' => 999.5])->estimate_hours)->toBe(999.5);

    apiAs($this->owner);
    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'estimate_hours' => 0.75])->assertStatus(422)->assertJsonPath('errors.estimate_hours.0', 'Hours take halves: 2 or 2.5.');
    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'story_points' => 2.5])->assertStatus(422);
});

test('10-R2: estimate with the current unit\'s own key is refused; with the other unit\'s key both are written', function () {
    apiAs($this->owner);
    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'estimate' => 3, 'story_points' => 3])->assertStatus(422)->assertJsonPath('errors.estimate.0', 'Send estimate only.');
    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'x', 'estimate' => 3, 'estimate_hours' => 6.5])->assertCreated()
        ->assertJsonPath('data.estimate', 3)->assertJsonPath('data.estimate_unit', 'points')
        ->assertJsonPath('data.story_points', 3)->assertJsonPath('data.estimate_hours', 6.5);
});

test('REST and MCP: estimate writes the current unit on create, update and bulk', function () {
    ($this->unit)('hours');
    [, $token] = makeAgent($this->owner, AgentLevel::Write);
    $created = mcpJson($token, 'create_issue', ['project' => 'WEB', 'title' => 'x', 'estimate' => 1.5]);
    expect($created['estimate'])->toBe(1.5)->and($created['estimate_unit'])->toBe('hours')->and($created['story_points'])->toBeNull();
    $updated = mcpJson($token, 'update_issue', ['issue' => 'WEB-1', 'estimate' => 4, 'version' => $created['version']]);
    expect($updated['estimate_hours'])->toEqual(4);

    asToken($token)->patchJson('/api/v1/issues/bulk', ['updates' => [['key' => 'WEB-1', 'estimate' => 2.5, 'version' => $updated['version']]]])->assertOk();
    expect(($this->fresh)()->estimate_hours)->toBe(2.5);
    $board = mcpJson($token, 'get_project', ['project' => 'WEB']);
    expect($board['estimate_unit'])->toBe('hours')->and($board['sprints_enabled'])->toBeTrue()->and($board['done_clear_days'])->toBe(14);
});

test('history: status rows carry the resolution, a resolution-only change writes a row, sprint events carry both values', function () {
    $sprint = app(SprintService::class)->create($this->web, ['name' => 'S1']);
    $issue = makeIssue($this->web, $this->owner, ['estimate' => 3, 'estimate_hours' => 4.5, 'sprint' => 'S1']);
    $this->issues->update($issue, $this->owner, ['status' => 'Done']);
    $this->issues->update(($this->fresh)(), $this->owner, ['resolution' => 'wont_do']);
    $this->issues->update(($this->fresh)(), $this->owner, ['sprint' => null]);

    expect(IssueStatusHistory::orderBy('id')->get()->map(fn ($r) => [$r->to_category, $r->resolution])->all())
        ->toBe([['to_do', null], ['done', 'done'], ['done', 'wont_do']]);
    expect(SprintScopeEvent::orderBy('id')->get()->map(fn ($r) => [$r->sprint_id, $r->event, $r->estimate, $r->estimate_hours])->all())
        ->toBe([[$sprint->id, 'joined', 3, 4.5], [$sprint->id, 'left', 3, 4.5]]);
    expect(EstimateHistory::orderBy('id')->get()->map(fn ($r) => [$r->unit, $r->to_estimate])->all())->toBe([['points', 3.0], ['hours', 4.5]]);
});

test('sprint completion records both values on the left row', function () {
    $sprints = app(SprintService::class);
    $sprint = $sprints->create($this->web, ['name' => 'S1']);
    makeIssue($this->web, $this->owner, ['estimate' => 2, 'estimate_hours' => 1.5, 'sprint' => 'S1']);
    $sprints->start($sprint, []);
    $sprints->complete($sprint->refresh(), $this->owner, 'backlog');

    $left = SprintScopeEvent::where('event', 'left')->sole();
    expect([$left->estimate, $left->estimate_hours])->toBe([2, 1.5]);
});

test('web bulk estimate, clone and Undo follow the unit', function () {
    ($this->unit)('hours');
    makeIssue($this->web, $this->owner, ['title' => 'One', 'estimate_hours' => 1, 'story_points' => 8]);
    $service = app(BulkEditService::class);
    $changes = ['estimate' => 2.5];
    $result = $service->apply($this->owner, $service->preview($this->owner, ['keys' => ['WEB-1']], $changes)['items'], $changes, true);
    expect($result['applied'])->toBe(['WEB-1'])->and(($this->fresh)()->estimate_hours)->toBe(2.5)->and(($this->fresh)()->story_points)->toBe(8);
    expect($service->preview($this->owner, ['keys' => ['WEB-1']], $changes)['unchanged'])->toBe(['WEB-1']);
    $service->undo($this->owner, $result['undo']);
    expect(($this->fresh)()->estimate_hours)->toEqual(1.0)->and(($this->fresh)()->story_points)->toBe(8);

    $clone = $this->issues->clone(($this->fresh)(), $this->owner);
    expect([$clone->story_points, $clone->estimate_hours])->toEqual([8, 1.0]);

    // The issue page's Undo of an estimate edit puts the hour value back.
    $issue = ($this->fresh)();
    $this->actingAs($this->owner)->patch(w('/issues/WEB-1'), ['estimate' => 3, 'version' => $issue->version])->assertSessionHasNoErrors();
    $undo = session('undo');
    expect(($this->fresh)()->estimate_hours)->toEqual(3.0);
    $this->actingAs($this->owner)->patch(w('/issues/WEB-1'), $undo['data'])->assertSessionHasNoErrors();
    expect(($this->fresh)()->estimate_hours)->toEqual(1.0)->and(($this->fresh)()->story_points)->toBe(8);
});

test('CSV import: the Estimate column is in the unit, Story points still read', function () {
    ($this->unit)('hours');
    $this->actingAs($this->owner)->from(w('/projects/WEB/import'))
        ->post(w('/projects/WEB/import/upload'), ['file' => UploadedFile::fake()->createWithContent('i.csv', "Title,Estimate,Story points\nA,2.5,3\nB,0.75,\n")])
        ->assertSessionHasNoErrors();
    $mapping = ['title' => 0, 'estimate' => 1, 'story_points' => 2];
    $this->actingAs($this->owner)->from(w('/projects/WEB/import'))->post(w('/projects/WEB/import/preview'), ['mapping' => $mapping]);
    expect(session('import_preview')['errors'] ?? null)->toBe([['row' => 3, 'message' => 'Hours take halves: 2 or 2.5.']]);

    $this->actingAs($this->owner)->from(w('/projects/WEB/import'))
        ->post(w('/projects/WEB/import/upload'), ['file' => UploadedFile::fake()->createWithContent('i.csv', "Title,Estimate,Story points\nA,2.5,3\n")]);
    $this->actingAs($this->owner)->from(w('/projects/WEB/import'))->post(w('/projects/WEB/import/preview'), ['mapping' => $mapping]);
    $this->actingAs($this->owner)->from(w('/projects/WEB/import'))->post(w('/projects/WEB/import'), ['mapping' => $mapping, 'upload' => session('import_preview')['upload']])->assertSessionHasNoErrors();
    expect(Issue::sole()->only(['estimate_hours', 'story_points']))->toBe(['estimate_hours' => 2.5, 'story_points' => 3]);
});

test('agent runs propose a child issue with estimate in the unit, applied through IssueService', function () {
    Queue::fake();
    ($this->unit)('hours');
    $issue = makeIssue($this->web, $this->owner, ['title' => 'Login fails']);
    [$agent] = makeAgent($this->owner, AgentLevel::Write);
    aiReady($this->ws);
    scriptAi([toolReply('propose_child_issue', ['title' => 'Test it', 'estimate' => 1.5]), new AiReply('Done.', [], 10, 5)]);
    $run = runAgentNow(app(AgentRunService::class)->start($this->owner, $agent, $issue, null, 'Split it.'));

    $this->actingAs($this->owner)->post(w("/runs/{$run->id}/apply"))->assertSessionHasNoErrors();
    expect($run->changes()->where('kind', 'child_issue')->sole()->status)->toBe(AgentRunChangeStatus::Applied)
        ->and(Issue::where('parent_id', $issue->id)->sole()->estimate_hours)->toBe(1.5);
});

test('rollups, release summaries and dashboard sprint progress sum the current unit', function () {
    ($this->unit)('hours');
    $epic = makeIssue($this->web, $this->owner, ['type' => 'epic']);
    app(VersionService::class)->create($this->web, $this->owner, ['name' => '1.0']);
    makeIssue($this->web, $this->owner, ['parent' => 'WEB-1', 'estimate' => 2.5, 'story_points' => 5, 'fix_versions' => ['1.0'], 'status' => 'Done']);
    makeIssue($this->web, $this->owner, ['parent' => 'WEB-1', 'estimate' => 1, 'fix_versions' => ['1.0']]);

    expect(app(IssueTreeService::class)->rollup($epic, $this->owner)['estimate'])->toBe(['unit' => 'hours', 'total' => 3.5, 'done' => 2.5]);
    $version = $this->web->versions()->sole();
    expect(app(VersionService::class)->summary($version, $this->owner)['estimate'])->toBe(['unit' => 'hours', 'total' => 3.5, 'done' => 2.5]);

    $sprints = app(SprintService::class);
    $sprint = $sprints->create($this->web, ['name' => 'S1']);
    $this->issues->update(($this->fresh)('WEB-2'), $this->owner, ['sprint' => 'S1']);
    $this->issues->update(($this->fresh)('WEB-3'), $this->owner, ['sprint' => 'S1']);
    $sprints->start($sprint, []);
    $active = app(DashboardService::class)->summaries(collect([$this->web->refresh()]))[$this->web->id]['active_sprint'];
    expect([$active['unit'], $active['points_total'], $active['points_done']])->toBe(['hours', 3.5, 2.5])
        ->and($sprints->active($this->web)->points_total)->toEqual(3.5);
});

test('the app\'s own issue export re-imports with the suggested mapping, in a points and an hours project', function (string $unit, string $column, int|float $value) {
    ($this->unit)($unit);
    $csv = "Key,Title,Type,Status,Priority,Assignee,Team,Estimate,Unit,Story points,Hours,Due,Created,Updated\n"
        ."WEB-9,Exported,Task,To Do,medium,,,{$value},{$unit},5,2.5,,2026-12-01T00:00:00+00:00,2026-12-01T00:00:00+00:00\n";
    $from = fn () => $this->actingAs($this->owner)->from(w('/projects/WEB/import'));
    $from()->post(w('/projects/WEB/import/upload'), ['file' => UploadedFile::fake()->createWithContent('export.csv', $csv)])->assertSessionHasNoErrors();
    $mapping = null;
    $this->actingAs($this->owner)->get(w('/projects/WEB/import'))->assertInertia(function ($page) use (&$mapping) {
        $mapping = $page->toArray()['props']['upload']['mapping'];
    });
    expect($mapping['estimate'])->toBe(7);

    $from()->post(w('/projects/WEB/import/preview'), ['mapping' => $mapping])->assertSessionHasNoErrors();
    expect(session('import_preview')['errors'])->toBe([]);
    $from()->post(w('/projects/WEB/import'), ['mapping' => $mapping, 'upload' => session('import_preview')['upload']])->assertSessionHasNoErrors();
    expect(Issue::where('title', 'Exported')->sole()->{$column})->toEqual($value);
})->with([['points', 'story_points', 3], ['hours', 'estimate_hours', 1.5]]);
