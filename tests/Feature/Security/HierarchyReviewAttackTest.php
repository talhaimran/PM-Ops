<?php

use App\Enums\ProjectRole;
use App\Models\Issue;
use App\Models\User;
use App\Services\IssueService;
use App\Services\ProjectExportService;
use App\Services\ProjectService;
use Illuminate\Support\Facades\Queue;

/* Step 9 PR 2 review: attacks on the one parent field. A failing test is a finding; production code is not changed here. */

beforeEach(function () {
    Queue::fake();
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    // OPS-1 Initiative (hidden from Bob), OPS-2 Epic; WEB-1 Epic under OPS-1.
    makeIssue($this->ops, $this->ann, ['title' => 'Secret initiative', 'type' => 'initiative']);
    makeIssue($this->ops, $this->ann, ['title' => 'Ops epic', 'parent' => 'OPS-1']);
    $this->webEpic = makeIssue($this->web, $this->ann, ['title' => 'Web epic', 'parent' => 'OPS-1']);
    $this->bob = addMember($this->web, User::factory()->create(), ProjectRole::Member);
    joinWorkspace($this->bob);
});

function reviewState(): array
{
    return Issue::withTrashed()->orderBy('id')->get(['id', 'issue_type_id', 'parent_id', 'version', 'deleted_at'])->toArray();
}

test('Focus 1: retyping an issue whose parent is hidden never names the hidden parent', function () {
    apiAs($this->bob);
    $before = reviewState();

    $response = $this->patchJson('/api/v1/issues/WEB-1', ['type' => 'story', 'version' => 1])->assertUnprocessable();

    expect($response->getContent())->not->toContain('OPS-')->and(reviewState())->toEqual($before);
});

test('Focus 1: a parent change naming a hidden issue is redacted from the activity a reader sees', function () {
    app(IssueService::class)->update($this->webEpic->fresh(), $this->ann, ['parent' => null]);
    apiAs($this->bob);

    $this->getJson('/api/v1/issues/WEB-1/activity')->assertOk()->assertDontSee('OPS-');
    apiAs($this->ann);
    $this->getJson('/api/v1/issues/WEB-1/activity')->assertOk()->assertSee('OPS-1');
});

test('Focus 1: the project export never names a parent in a project the exporter can\'t see', function () {
    $this->actingAs($this->bob);
    $json = implode('', iterator_to_array(app(ProjectExportService::class)->stream($this->web->fresh(), $this->bob), false));

    expect($json)->toContain('Web epic')->not->toContain('OPS-')->not->toContain('Secret initiative');
});

function twoBranches(object $t): void
{
    foreach ([1, 2] as $n) {
        $epic = makeIssue($t->web, $t->ann, ['title' => "Epic {$n}", 'type' => 'epic']);
        $story = makeIssue($t->web, $t->ann, ['title' => "Story {$n}", 'type' => 'story', 'parent' => $epic->key]);
        makeIssue($t->web, $t->ann, ['title' => "Sub {$n}", 'parent' => $story->key]);
    }
}

test('the issue list renders epic and parent for several branches at once (no lazy load of the grandparent\'s project)', function () {
    twoBranches($this);
    apiAs($this->ann);

    $rows = collect($this->getJson('/api/v1/projects/WEB/issues?per_page=50')->assertOk()->json('data'))->keyBy('title');
    expect($rows['Sub 1']['epic']['key'])->toBe('WEB-2')->and($rows['Sub 2']['epic']['key'])->toBe('WEB-5')
        ->and($rows['Story 2']['parent']['key'])->toBe('WEB-5');
});

test('the project export renders parents and epics for several branches at once (no lazy loads)', function () {
    twoBranches($this);
    $this->actingAs($this->ann);

    $json = implode('', iterator_to_array(app(ProjectExportService::class)->stream($this->web->fresh(), $this->ann), false));
    expect($json)->toContain('"Sub 2"');
});

test('9-D2: epic naming an Epic in another project is refused under epic; nothing saved', function () {
    apiAs($this->ann);
    $task = makeIssue($this->web, $this->ann, ['title' => 'Task']);
    $before = reviewState();

    $this->patchJson("/api/v1/issues/{$task->key}", ['epic' => 'OPS-2', 'version' => 1])->assertUnprocessable()
        ->assertJsonPath('errors.epic.0', 'OPS-2 is in another project. Only Initiatives can be parents across projects.');
    $this->patchJson("/api/v1/issues/{$task->key}", ['epic' => 'OPS-1', 'version' => 1])->assertUnprocessable()
        ->assertJsonPath('errors.epic.0', 'OPS-1 is an Initiative, not an epic.');

    expect(reviewState())->toEqual($before);
});

test('9-R6: a Sub-task sent parent null is refused; nothing saved', function () {
    $story = makeIssue($this->web, $this->ann, ['title' => 'Story', 'type' => 'story', 'parent' => 'WEB-1']);
    $sub = makeIssue($this->web, $this->ann, ['title' => 'Sub', 'parent' => $story->key]);
    apiAs($this->ann);
    $before = reviewState();

    $this->patchJson("/api/v1/issues/{$sub->key}", ['parent' => null, 'version' => 1])->assertUnprocessable()
        ->assertJsonPath('errors.parent.0', 'Sub-tasks need a parent. Send parent, or pick another type.');

    expect(reviewState())->toEqual($before);
});

test('an archived project refuses a re-parent; nothing saved', function () {
    $task = makeIssue($this->web, $this->ann, ['title' => 'Task']);
    app(ProjectService::class)->archive($this->web->fresh(), $this->ann);
    apiAs($this->ann);
    $before = reviewState();

    $this->patchJson("/api/v1/issues/{$task->key}", ['parent' => 'WEB-1', 'version' => 1])->assertStatus(403);

    expect(reviewState())->toEqual($before);
});
