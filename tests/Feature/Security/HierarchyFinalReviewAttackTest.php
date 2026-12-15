<?php

use App\Enums\AgentLevel;
use App\Enums\AgentRunChangeStatus;
use App\Enums\ProjectRole;
use App\Models\AgentRunChange;
use App\Models\Issue;
use App\Models\User;
use App\Services\AgentRunService;
use App\Services\Ai\AiReply;
use App\Services\ChangeSetService;
use App\Services\IssueService;
use Illuminate\Support\Facades\Queue;

/* Step 9 final review: scan finding F1 (a parent in a project the editor cannot see in Undo and conflict data), I1 (`epic: null`), I2. */

beforeEach(function () {
    Queue::fake();
    $this->ann = User::factory()->create();
    $this->acme = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS', 'Ops');
    makeIssue($this->ops, $this->ann, ['title' => 'SECRETGOAL', 'type' => 'initiative']);  // OPS-1
    makeIssue($this->web, $this->ann, ['title' => 'Grow', 'type' => 'initiative']);        // WEB-1
    makeIssue($this->web, $this->ann, ['title' => 'Checkout', 'parent' => 'OPS-1']);       // WEB-2 epic under the hidden Initiative
    $this->bob = addMember($this->web, User::factory()->create(), ProjectRole::Member);
    asWorkspaceMember($this->bob);
});

test('a stale save does not hand an editor the key of a parent in a project they cannot see', function () {
    app(IssueService::class)->update(Issue::where('project_id', $this->web->id)->where('number', 2)->first(), $this->ann, ['title' => 'Checkout v2']);

    $response = $this->actingAs($this->bob)->patch(w('/issues/WEB-2'), ['parent' => 'WEB-1', 'version' => 1]);

    $response->assertSessionHas('conflict');
    expect(json_encode(session('conflict')))->not->toContain('OPS');
});

test('the undo of a parent change does not carry the key of a parent the editor cannot see', function () {
    $this->actingAs($this->bob)->patch(w('/issues/WEB-2'), ['parent' => 'WEB-1', 'version' => 1])->assertSessionHasNoErrors();

    expect(session('undo'))->not->toBeNull()->and(json_encode(session('undo')))->not->toContain('OPS');
});

test('the undo of a parent in the editor\'s own project still restores it', function () {
    $this->actingAs($this->ann)->patch(w('/issues/WEB-2'), ['parent' => 'WEB-1', 'version' => 1])->assertSessionHasNoErrors();
    expect(session('undo.data.parent'))->toBe('OPS-1');
});

test('epic: null clears an Epic parent only; an Initiative or Story parent stays (I1)', function () {
    makeIssue($this->web, $this->ann, ['title' => 'Story', 'type' => 'story', 'parent' => 'WEB-2']);   // WEB-3 under the epic
    makeIssue($this->web, $this->ann, ['title' => 'Sub', 'type' => 'sub-task', 'parent' => 'WEB-3']);  // WEB-4 under the story
    $this->actingAs($this->ann);

    // An Epic under an Initiative: no-op.
    $this->patch(w('/issues/WEB-2'), ['epic' => null, 'version' => 1])->assertSessionHasNoErrors();
    expect(Issue::where('number', 2)->where('project_id', $this->web->id)->first()->parent->key)->toBe('OPS-1');
    // A Sub-task: no-op, parent kept.
    $this->patch(w('/issues/WEB-4'), ['epic' => null, 'version' => 1])->assertSessionHasNoErrors();
    expect(Issue::where('number', 4)->where('project_id', $this->web->id)->first()->parent->key)->toBe('WEB-3');
    // A Story under an Epic: cleared.
    $this->patch(w('/issues/WEB-3'), ['epic' => null, 'version' => 1])->assertSessionHasNoErrors();
    expect(Issue::where('number', 3)->where('project_id', $this->web->id)->first()->parent_id)->toBeNull();
});

test('epic: null still clears an Epic parent that is in the trash (PR 94 review)', function () {
    makeIssue($this->web, $this->ann, ['title' => 'Epic', 'type' => 'epic']);                    // WEB-3
    makeIssue($this->web, $this->ann, ['title' => 'Story', 'type' => 'story', 'parent' => 'WEB-3']); // WEB-4
    app(IssueService::class)->delete(Issue::where('project_id', $this->web->id)->where('number', 3)->first(), $this->ann);

    $this->actingAs($this->ann)->patch(w('/issues/WEB-4'), ['epic' => null, 'version' => 1])->assertSessionHasNoErrors();

    expect(Issue::where('number', 4)->where('project_id', $this->web->id)->first()->parent_id)->toBeNull();
});

test('applying a proposed child at the wrong level is a conflict and saves nothing (I2)', function () {
    makeIssue($this->web, $this->ann, ['title' => 'Story', 'type' => 'story', 'parent' => 'WEB-2']);   // WEB-3
    makeIssue($this->web, $this->ann, ['title' => 'Sub', 'type' => 'sub-task', 'parent' => 'WEB-3']);  // WEB-4
    [$agent] = makeAgent($this->ann, AgentLevel::Write, name: 'Helper');
    aiReady($this->acme);

    // A child under a Sub-task (nothing sits below level -1), and an Epic under a Story (an Epic's parent must be an Initiative).
    foreach (['WEB-4' => ['title' => 'Under a sub-task'], 'WEB-3' => ['title' => 'Epic under a story', 'type' => 'epic']] as $key => $child) {
        scriptAi([toolReply('propose_child_issue', $child), new AiReply('Proposed.', [], 10, 5)]);
        $run = runAgentNow(app(AgentRunService::class)->start($this->ann, $agent, app(IssueService::class)->resolve($this->ann, $key), null, 'Plan this.'));
        $before = Issue::count();

        $result = app(ChangeSetService::class)->apply($run, $this->ann);

        expect($result['conflicts'])->toHaveCount(1)
            ->and(AgentRunChange::where('run_id', $run->id)->where('kind', 'child_issue')->sole()->status)->toBe(AgentRunChangeStatus::Conflict)
            ->and(Issue::count())->toBe($before);
    }
});
