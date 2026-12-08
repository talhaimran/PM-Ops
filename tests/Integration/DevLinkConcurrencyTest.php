<?php

use App\Models\DevLink;
use App\Models\User;
use App\Services\DevLinkService;
use Illuminate\Support\Facades\Process;

/**
 * Final review I1: GitHub sends several deliveries for one PR within milliseconds. Real processes deliver pull_request
 * and check_run events for the same two-issue PR at once; a deadlock must be retried, not lost.
 */
test('concurrent deliveries for the same PR all succeed and end in the newest state', function () {
    $ann = User::factory()->create();
    $project = makeProject($ann, 'WEB');
    foreach ([1, 2] as $i) {
        makeIssue($project, $ann, ['title' => "Issue {$i}"]);
    }
    $connection = makeGithubConnection($project);
    $sha = sha1('head');
    $code = <<<'PHP'
        $c = App\Models\GithubConnection::findOrFail((int) getenv('PM_CONN'));
        $svc = app(App\Services\DevLinkService::class);
        $me = (int) getenv('PM_ME');
        for ($i = 1; $i <= 15; $i++) {
            $svc->handle($c, 'pull_request', ['action' => 'edited', 'pull_request' => ['number' => 12, 'title' => 'WEB-1 WEB-2 Login', 'state' => 'open',
                'head' => ['ref' => 'x', 'sha' => getenv('PM_SHA')], 'updated_at' => sprintf('2026-12-08T10:00:%02dZ', $i)]]);
            $svc->handle($c, 'check_run', ['check_run' => ['id' => $me * 100 + $i, 'name' => "job{$me}", 'status' => 'completed', 'conclusion' => 'success', 'head_sha' => getenv('PM_SHA'), 'app' => ['id' => 1]]]);
        }
        $svc->handle($c, 'pull_request', ['action' => 'closed', 'pull_request' => ['number' => 12, 'title' => 'WEB-1 WEB-2 Login', 'state' => 'closed', 'merged' => true,
            'head' => ['ref' => 'x', 'sha' => getenv('PM_SHA')], 'updated_at' => '2026-12-08T11:00:00Z']]);
        echo 'done';
        PHP;
    // The row exists first, so every delivery takes the duplicate-key path.
    app(DevLinkService::class)->handle($connection, 'pull_request', ['action' => 'opened', 'pull_request' => [
        'number' => 12, 'title' => 'WEB-1 WEB-2 Login', 'state' => 'open', 'head' => ['ref' => 'x', 'sha' => $sha], 'updated_at' => '2026-12-08T09:00:00Z',
    ]]);

    $procs = collect(range(1, 4))->map(fn ($n) => Process::path(base_path())->env([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => config('database.connections.mysql.database'),
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync',
        'PM_CONN' => (string) $connection->id, 'PM_ME' => (string) $n, 'PM_SHA' => $sha,
    ])->timeout(120)->start([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code]));

    foreach ($procs->map->wait() as $r) {
        expect($r->successful())->toBeTrue($r->output().$r->errorOutput())->and($r->output())->toContain('done');
    }
    $rows = DevLink::where('type', 'pr')->get();
    expect($rows)->toHaveCount(2)->and($rows->pluck('state')->unique()->all())->toBe(['merged']);
});
