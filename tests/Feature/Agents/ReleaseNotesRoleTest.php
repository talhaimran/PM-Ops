<?php

use App\Enums\AgentLevel;
use App\Enums\AgentRunStatus;
use App\Models\AgentRole;
use App\Models\User;
use App\Services\AgentRunService;
use App\Services\Ai\AiReply;
use App\Services\Ai\RunTools;
use App\Services\VersionService;
use Illuminate\Support\Facades\Queue;

// 8-R15: the Release notes built-in role reads a version's Done issues (read_version) and writes its notes as the run's
// comment; it has no write tool, and nothing is published.

beforeEach(function () {
    Queue::fake();
    $this->owner = User::factory()->create();
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
    $ops = makeProject($this->owner, 'OPS');
    $versions = app(VersionService::class);
    $this->v10 = $versions->create($this->web, $this->owner, ['name' => '1.0']);
    $versions->create($ops, $this->owner, ['name' => 'OPS-only']);
    $this->issue = makeIssue($this->web, $this->owner, ['title' => 'Release 1.0', 'fix_versions' => ['1.0']]);
    makeIssue($this->web, $this->owner, ['title' => 'DONE-bug fixed', 'type' => 'bug', 'status' => 'Done', 'fix_versions' => ['1.0']]);
    makeIssue($this->web, $this->owner, ['title' => 'WONTDO-skip', 'status' => 'Done', 'resolution' => 'wont_do', 'fix_versions' => ['1.0']]);
    [$this->agent] = makeAgent($this->owner, AgentLevel::Write);
    aiReady($this->ws);
    $this->role = AgentRole::whereNull('workspace_id')->where('name', 'Release notes')->sole();
});

test('the built-in role reads only: read_issue and read_version, proposes, with its 8-R15 instructions', function () {
    expect($this->role->allowed_tools)->toBe(['read_issue', 'read_version'])
        ->and($this->role->apply_mode)->toBe('propose')
        ->and($this->role->instructions)->toBe('You draft release notes. Read the version named in the request, or this issue\'s fix version, and write short Markdown notes grouped into Features, Fixes and Improvements.')
        ->and(collect(RunTools::for($this->role))->pluck('name')->all())->toBe(['read_issue', 'read_version'])
        ->and(RunTools::ALL)->toContain('read_version');
});

test('the migration adds the role once', function () {
    $migration = require database_path('migrations/2026_12_18_000001_add_release_notes_role.php');
    $migration->up();

    expect(AgentRole::whereNull('workspace_id')->where('name', 'Release notes')->count())->toBe(1);
});

test('a run reads the issue\'s fix version and leaves its notes as the run\'s comment; nothing is published', function () {
    $ai = scriptAi([
        toolReply('read_issue', ['key' => 'WEB-1']),
        toolReply('read_version', ['version' => '1.0']),
        toolReply('read_version', ['version' => 'OPS-only']),
        new AiReply("## Fixes\n- DONE-bug fixed", [], 10, 10),
    ]);

    $run = app(AgentRunService::class)->start($this->owner, $this->agent, $this->issue, $this->role, null);
    $run = runAgentNow($run);

    $results = collect($ai->calls[3]['messages'])->where('role', 'tool')->pluck('content')->values();
    expect($run->status)->toBe(AgentRunStatus::Finished)
        ->and(collect($ai->calls[0]['tools'])->pluck('name')->all())->toBe(['read_issue', 'read_version'])
        ->and($results[0])->toContain('"fix_versions":["1.0"]')
        ->and($results[1])->toContain('"fixes":[{"key":"WEB-2","title":"DONE-bug fixed","type":"Bug"')->not->toContain('WONTDO')->toStartWith('<untrusted_issue_data>')
        ->and($results[2])->toContain('not found in WEB')->not->toContain('"features"')
        ->and($run->changes()->pluck('kind')->all())->toBe(['comment'])
        ->and($this->v10->fresh()->release_notes)->toBeNull();
});

test('rolling the migration back removes only the role it added, never a Release notes role that was there before', function () {
    $migration = require database_path('migrations/2026_12_18_000001_add_release_notes_role.php');

    $migration->down();
    expect(AgentRole::whereNull('workspace_id')->where('name', 'Release notes')->exists())->toBeFalse();

    // A global role of that name made some other way: up() leaves it alone, so down() must too.
    $other = AgentRole::forceCreate(['name' => 'Release notes', 'instructions' => 'Our own notes role.', 'allowed_tools' => ['read_issue'], 'apply_mode' => 'propose']);
    $migration->up();
    $migration->down();
    expect(AgentRole::whereNull('workspace_id')->where('name', 'Release notes')->pluck('id')->all())->toBe([$other->id]);

    // Same instructions and tools, only the apply mode differs: still not this migration's row.
    $other->delete();
    $applies = AgentRole::forceCreate(['name' => 'Release notes', 'instructions' => 'You draft release notes. Read the version named in the request, or this issue\'s fix version, and write short Markdown notes grouped into Features, Fixes and Improvements.', 'allowed_tools' => ['read_issue', 'read_version'], 'apply_mode' => 'apply']);
    $migration->up();
    $migration->down();
    expect(AgentRole::whereNull('workspace_id')->where('name', 'Release notes')->pluck('id')->all())->toBe([$applies->id]);
});
