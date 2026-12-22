<?php

use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\RankBacklog;
use App\Mcp\Tools\UpdateIssue;
use App\Models\Issue;
use App\Models\User;
use App\Services\BulkEditService;
use App\Services\SprintService;
use Illuminate\Validation\ValidationException;

// CR4 (step 11 cleanup): with sprints off, no channel moves an issue into a sprint. null and the issue's own sprint pass.

const SPRINTS_OFF = 'WEB has sprints turned off. Turn them on in project settings, or leave sprint out.';

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->web = makeProject($this->ann, 'WEB');
    $this->sprints = app(SprintService::class);
    $this->alpha = $this->sprints->create($this->web, ['name' => 'Alpha']);
    $this->sprints->create($this->web, ['name' => 'Beta']);
    $this->in = makeIssue($this->web, $this->ann, ['sprint' => 'Alpha']);  // WEB-1
    $this->out = makeIssue($this->web, $this->ann);                        // WEB-2
    $this->web->forceFill(['sprints_enabled' => false])->save();
    $this->sprintOf = fn (Issue $i) => $i->fresh()->sprint?->name;
});

test('rest refuses a sprint on create and update, and allows null and the current one', function () {
    apiAs($this->ann);

    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'New', 'sprint' => 'Alpha'])
        ->assertStatus(422)->assertJsonPath('errors.sprint.0', SPRINTS_OFF);
    foreach ([['WEB-2', 'Alpha'], ['WEB-1', 'Beta'], ['WEB-2', 'Nope']] as [$key, $sprint]) {
        $this->patchJson("/api/v1/issues/{$key}", ['version' => 1, 'sprint' => $sprint])
            ->assertStatus(422)->assertJsonPath('errors.sprint.0', SPRINTS_OFF);
    }
    $this->postJson('/api/v1/projects/WEB/issues', ['title' => 'Backlog', 'sprint' => null])->assertCreated();
    foreach (['alpha', (string) $this->alpha->id] as $same) {
        $this->patchJson('/api/v1/issues/WEB-1', ['version' => 1, 'sprint' => $same])->assertOk();
    }
    expect($this->in->fresh()->version)->toBe(1)->and(($this->sprintOf)($this->in))->toBe('Alpha');
    $this->patchJson('/api/v1/issues/WEB-1', ['version' => 1, 'sprint' => null])->assertOk();
    expect(($this->sprintOf)($this->in))->toBeNull();
});

test('mcp update_issue and rank_backlog refuse a sprint', function () {
    apiAs($this->ann);

    PmServer::tool(UpdateIssue::class, ['issue' => 'WEB-2', 'version' => 1, 'sprint' => 'Alpha'])->assertHasErrors([SPRINTS_OFF]);
    PmServer::tool(RankBacklog::class, ['issue' => 'WEB-2', 'sprint' => 'Alpha'])->assertHasErrors([SPRINTS_OFF]);
    PmServer::tool(RankBacklog::class, ['issue' => 'WEB-1', 'sprint' => 'Alpha', 'position' => 0])->assertOk();
    PmServer::tool(RankBacklog::class, ['issue' => 'WEB-1', 'sprint' => 'backlog'])->assertOk();
    expect(($this->sprintOf)($this->out))->toBeNull()->and(($this->sprintOf)($this->in))->toBeNull();
});

test('web edit and backlog rank refuse a sprint', function () {
    $this->actingAs($this->ann);

    $this->patch(w('/issues/WEB-2'), ['version' => 1, 'sprint' => 'Alpha'])->assertSessionHasErrors(['sprint' => SPRINTS_OFF]);
    $this->patch(w('/issues/WEB-2/rank'), ['sprint' => 'Alpha'])->assertSessionHasErrors(['sprint' => SPRINTS_OFF]);
    $this->patch(w('/issues/WEB-1'), ['version' => 1, 'sprint' => 'Alpha', 'title' => 'Renamed'])->assertSessionHasNoErrors();
    expect(($this->sprintOf)($this->out))->toBeNull()->and($this->in->fresh()->title)->toBe('Renamed');
});

test('bulk names every refused issue and leaves the one already in the sprint as unchanged', function () {
    $this->actingAs($this->ann);
    $third = makeIssue($this->web, $this->ann);
    $keys = ['WEB-1', 'WEB-2', 'WEB-3'];
    $changes = ['sprint' => 'Alpha'];
    $refused = [['key' => 'WEB-2', 'reason' => SPRINTS_OFF], ['key' => 'WEB-3', 'reason' => SPRINTS_OFF]];

    $this->post(w('/bulk-edit/preview'), ['keys' => $keys, 'changes' => $changes])->assertSessionHasNoErrors();
    expect(session('bulk.preview.skipped'))->toEqualCanonicalizing($refused)->and(session('bulk.preview.unchanged'))->toBe(['WEB-1']);

    // Applied with versions from before sprints were turned off (or a hand-made request).
    $result = app(BulkEditService::class)->apply($this->ann, array_map(fn ($k) => ['key' => $k, 'version' => 1], $keys), $changes, false);
    expect($result['skipped'])->toEqualCanonicalizing($refused)->and($result['unchanged'])->toBe(['WEB-1'])
        ->and($result['applied'])->toBe([])->and(($this->sprintOf)($third))->toBeNull();

    expect(app(BulkEditService::class)->apply($this->ann, [['key' => 'WEB-1', 'version' => 1]], ['sprint' => null], false)['applied'])->toBe(['WEB-1']);
});

test('PR C fix round 1 (CR4): completing the active sprint with sprints off sends its open issues to the backlog, never to another sprint', function () {
    $this->web->forceFill(['sprints_enabled' => true])->save();
    $this->sprints->start($this->alpha, [], $this->ann);
    // Turned off underneath it (updatePlanning refuses while a sprint is active, so only a race or old data gets here).
    $this->web->forceFill(['sprints_enabled' => false])->save();
    $alpha = $this->alpha->fresh()->setRelation('project', $this->web->fresh());

    expect(fn () => $this->sprints->complete($alpha, $this->ann, 'Beta'))->toThrow(
        ValidationException::class,
        'WEB has sprints turned off, so unfinished issues go to the backlog. Valid targets: backlog.',
    );
    expect(($this->sprintOf)($this->in))->toBe('Alpha');

    expect($this->sprints->complete($alpha, $this->ann, 'backlog'))->toBe(1)
        ->and(($this->sprintOf)($this->in))->toBeNull();
});
