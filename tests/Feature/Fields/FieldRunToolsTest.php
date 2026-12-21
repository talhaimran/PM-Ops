<?php

use App\Enums\AgentLevel;
use App\Enums\AgentRunChangeStatus;
use App\Enums\ProjectRole;
use App\Models\Activity;
use App\Models\AgentRole;
use App\Models\Issue;
use App\Models\User;
use App\Services\AgentRunService;
use App\Services\Ai\AiReply;
use App\Services\Ai\RunTools;
use App\Services\ChangeSetService;
use App\Services\FieldValueService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use Illuminate\Support\Facades\Queue;

// Step 11 PR 5 (11-R18, 11-R11): an agent run proposes custom fields, sees the type's schema, and a change set applies them
// through IssueService::update as before (via=web by the starter, naming the agent and the run).

beforeEach(function () {
    Queue::fake();
    $this->owner = User::factory()->create(['name' => 'Talha Imran']);
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
    $types = app(IssueTypeService::class);
    $types->setFields($this->ws->issueTypes()->where('key', 'bug')->sole(), $this->owner, [['field' => 'severity'], ['field' => 'environment'], ['field' => 'reviewer']]);
    // Required on create for Sub-task: a child proposed without it can't be applied.
    $types->setFields($this->ws->issueTypes()->where('key', 'subtask')->sole(), $this->owner, [['field' => 'business_value', 'required' => true]]);
    $this->bug = makeIssue($this->web, $this->owner, ['title' => 'Login fails', 'type' => 'bug']);
    [$this->agent] = makeAgent($this->owner, AgentLevel::Write, name: 'Helper');
    aiReady($this->ws);
    $this->runs = app(AgentRunService::class);
    $this->start = fn (?AgentRole $role = null) => $this->runs->start($this->owner, $this->agent, $this->bug, $role, $role ? null : 'Triage this bug.');
});

test('propose_fields takes custom_fields: one change per field, labelled and checked now; the run sees the type\'s schema', function () {
    $ai = scriptAi([toolReply('propose_fields', ['custom_fields' => ['Severity' => 'S1', 'environment' => 'Production']]), new AiReply('Set severity.', [], 10, 5)]);
    $run = runAgentNow(($this->start)());

    $changes = $run->changes()->where('kind', 'field')->orderBy('id')->get();
    expect($changes->pluck('target')->all())->toBe(['field:severity', 'field:environment'])
        ->and($changes[0]->before)->toBe(['value' => null])
        ->and($changes[0]->after)->toEqual(['value' => 'S1', 'field' => 'Severity'])
        ->and($changes->pluck('status')->unique()->all())->toEqual([AgentRunChangeStatus::Proposed]);

    $first = $ai->calls[0]['messages'][0]['content'];
    expect($first)->toContain('custom_fields_schema')->toContain('"enum":["S1","S2","S3","S4"]')
        ->and(collect($ai->calls[0]['tools'])->firstWhere('name', 'propose_fields')['parameters']['properties'])->toHaveKey('custom_fields');
});

test('a value the form would refuse is an error to the model and proposes nothing', function () {
    $run = ($this->start)();
    $tools = app(RunTools::class);

    expect($tools->call($run, 'propose_fields', ['custom_fields' => ['severity' => 'S9']])['error'])->toBe('Severity has no option "S9". Options: S1, S2, S3, S4.')
        ->and($tools->call($run, 'propose_fields', ['custom_fields' => ['approved' => true]])['error'])->toContain("Approved isn't a field of Bug. Bug's fields: severity, environment, reviewer.")
        ->and($tools->call($run, 'propose_fields', ['custom_fields' => ['nope' => 'x']])['error'])->toContain('Unknown field "nope"')
        ->and($run->changes()->count())->toBe(0);
});

test('the Triage role may propose custom_fields too', function () {
    $run = ($this->start)(AgentRole::whereNull('workspace_id')->where('name', 'Triage')->sole());

    expect(app(RunTools::class)->call($run, 'propose_fields', ['custom_fields' => ['severity' => 'S2']]))->toBe(['proposed' => ['field:severity']])
        ->and(app(RunTools::class)->call($run, 'propose_fields', ['title' => 'x'])['error'])->toContain('Triage can propose:')
        ->and($run->changes()->sole()->target)->toBe('field:severity');
});

test('apply writes the value through IssueService as the starter (via web, agent and run named); a field edited since is a conflict', function () {
    scriptAi([toolReply('propose_fields', ['custom_fields' => ['severity' => 'S1', 'environment' => 'Production']]), new AiReply('Done.', [], 1, 1)]);
    $run = runAgentNow(($this->start)());
    $sam = User::factory()->create(['name' => 'Sam Lee']);
    joinWorkspace($sam);
    addMember($this->web, $sam, ProjectRole::Member);
    app(IssueService::class)->update($this->bug->fresh(), $sam, ['custom_fields' => ['environment' => 'Staging']]);

    $result = app(ChangeSetService::class)->apply($run, $this->owner);

    // Applied: the severity and the reply's comment; the environment Sam changed is the conflict.
    expect($result['applied'])->toBe(2)->and($result['conflicts'])->toHaveCount(1)->and($result['conflicts'][0]['message'])->toContain('since this was proposed.')
        ->and(app(FieldValueService::class)->present($this->bug->fresh()))->toBe(['severity' => 'S1', 'environment' => 'Staging']);
    $row = Activity::where('agent_run_id', $run->id)->where('action', 'updated')->sole();
    expect($row->only(['user_id', 'agent_id', 'via']))->toEqual(['user_id' => $this->owner->id, 'agent_id' => $this->agent->id, 'via' => 'web'])
        ->and($row->changes)->toHaveKey('field:severity');
});

test('a proposed child issue keeps required-on-create: without the field it is a conflict, with custom_fields it applies', function () {
    scriptAi([
        toolReply('propose_child_issue', ['title' => 'No value']),
        toolReply('propose_child_issue', ['title' => 'With value', 'custom_fields' => ['business_value' => 3]]),
        new AiReply('Done.', [], 1, 1),
    ]);
    $run = runAgentNow(($this->start)());

    $result = app(ChangeSetService::class)->apply($run, $this->owner);

    // Applied: the second child and the reply's comment.
    expect($result['applied'])->toBe(2)
        ->and($result['conflicts'])->toHaveCount(1)->and($result['conflicts'][0]['message'])->toBe('Business value is required for Sub-task.')
        ->and(Issue::where('parent_id', $this->bug->id)->pluck('title')->all())->toBe(['With value'])
        ->and(app(FieldValueService::class)->present(Issue::where('parent_id', $this->bug->id)->sole()))->toBe(['business_value' => 3]);
});

test('cleanup A5: a proposed child\'s fields are checked against its type now; propose_fields checks against the type sent with them', function () {
    app(IssueTypeService::class)->setFields($this->ws->issueTypes()->where('key', 'task')->sole(), $this->owner, [['field' => 'business_value']]);
    $run = ($this->start)();
    $tools = app(RunTools::class);

    expect($tools->call($run, 'propose_child_issue', ['title' => 'x', 'custom_fields' => ['severity' => 'S1']])['error'])->toContain("Severity isn't a field of Sub-task.")
        ->and($tools->call($run, 'propose_child_issue', ['title' => 'x', 'custom_fields' => ['business_value' => 'lots']])['error'])->toContain('Business value')
        ->and($tools->call($run, 'propose_fields', ['type' => 'Task', 'custom_fields' => ['severity' => 'S1']])['error'])->toContain("Severity isn't a field of Task.")
        ->and($run->changes()->count())->toBe(0)
        ->and($tools->call($run, 'propose_child_issue', ['title' => 'ok', 'custom_fields' => ['business_value' => 3]]))->toBe(['proposed' => 'child_issue'])
        ->and($tools->call($run, 'propose_fields', ['type' => 'Task', 'custom_fields' => ['business_value' => 3]]))->toBe(['proposed' => ['type', 'field:business_value']]);
});
