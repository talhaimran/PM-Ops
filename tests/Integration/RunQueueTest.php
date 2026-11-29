<?php

use App\Enums\AgentLevel;
use App\Enums\AgentRunStatus;
use App\Jobs\RunAgent;
use App\Models\User;
use App\Services\AgentRunService;
use App\Services\IssueService;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

// PR 56 review: runs go through their own database queue, and only a worker on it takes them.

function artisanAs(array $args): ProcessResult
{
    return Process::path(base_path())->env([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => config('database.connections.mysql.database'),
        'QUEUE_CONNECTION' => 'database', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array',
    ])->timeout(60)->run([PHP_BINARY, 'artisan', ...$args]);
}

test('outside sync the runs queue is the database driver, and retry_after outlasts the longest run job', function () {
    $config = json_decode(artisanAs(['tinker', '--execute=echo json_encode(config("queue.connections.agent-runs"));'])->output(), true);

    // The longest run limit is 600 s (Settings → AI) and the job adds 30 s, so a running job is never handed out twice.
    expect($config['driver'])->toBe('database')
        ->and($config['queue'])->toBe('agent-runs')
        ->and($config['retry_after'])->toBeGreaterThan((new RunAgent(1, 600))->timeout);
});

test('a queued run waits for the runs worker; the default worker leaves it alone', function () {
    config(['queue.connections.agent-runs' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'agent-runs', 'retry_after' => 660, 'after_commit' => false]]);
    $owner = User::factory()->create();
    $ws = makeWorkspace($owner, 'acme');
    $project = makeProject($owner, 'WEB');
    aiReady($ws);
    [$agent] = makeAgent($owner, AgentLevel::Write);
    $issue = makeIssue($project, $owner);
    $run = app(AgentRunService::class)->start($owner, $agent, $issue, null, 'Triage this.');
    // Gone before the worker gets it, so the run ends without calling a provider.
    app(IssueService::class)->delete($issue, $owner);

    expect(DB::table('jobs')->where('queue', 'agent-runs')->count())->toBe(1);
    artisanAs(['queue:work', '--once', '--stop-when-empty'])->throw();
    expect($run->fresh()->status)->toBe(AgentRunStatus::Queued);

    artisanAs(['queue:work', 'agent-runs', '--queue=agent-runs', '--once', '--stop-when-empty'])->throw();
    expect([$run->fresh()->status, $run->fresh()->error])->toBe([AgentRunStatus::Failed, 'WEB-1 was deleted, or the agent can no longer see it.'])
        ->and(DB::table('jobs')->where('queue', 'agent-runs')->count())->toBe(0);
});
