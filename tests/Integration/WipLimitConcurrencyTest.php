<?php

use App\Models\Column;
use App\Models\User;
use App\Services\BoardService;
use App\Services\IssueService;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/*
 * 10-R18: two moves into a column at limit − 1, from real processes over the API path (warn, don't block). The WIP count
 * is read under the project row lock IssueService takes, so the moves run one after the other and exactly one warns.
 */

afterEach(function () {
    DB::connection('locker')->transactionLevel() && DB::connection('locker')->rollBack();
});

/** A real process moving $key into In Review as the API would (via api); prints warned or ok. */
function wipMoveProcess($t, string $key): InvokedProcess
{
    $code = <<<'PHP'
        app(App\Services\CurrentWorkspace::class)->set(App\Models\Workspace::findOrFail((int) getenv('PM_WS')));
        app()->instance(App\Services\ActivityLogger::VIA_BINDING, 'api');
        $user = App\Models\User::findOrFail((int) getenv('PM_USER'));
        $issue = app(App\Services\IssueService::class)->resolve($user, getenv('PM_KEY'));
        $moved = app(App\Services\BoardService::class)->move($issue, $user, ['status' => 'In Review']);
        echo $moved->status->name === 'In Review' ? (collect($moved->warnings)->contains('code', 'wip_limit') ? 'warned' : 'ok') : 'not moved';
        PHP;

    return Process::path(base_path())->env([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => config('database.connections.mysql.database'),
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'QUEUE_CONNECTION' => 'database', 'MAIL_MAILER' => 'array',
        'PM_WS' => (string) $t->ws->id, 'PM_USER' => (string) $t->ann->id, 'PM_KEY' => $key,
    ])->timeout(120)->start([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code]);
}

test('two moves into a column one short of its limit: both move, exactly one warns', function () {
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $web = makeProject($this->ann, 'WEB');
    app(BoardService::class)->setWipLimit(Column::where('project_id', $web->id)->where('name', 'In Review')->sole(), $this->ann, 2);
    makeIssue($web, $this->ann, ['status' => 'In Review']);
    makeIssue($web, $this->ann);
    makeIssue($web, $this->ann);

    // Both processes queue behind a held project row, then run when it is released.
    config(['database.connections.locker' => config('database.connections.'.config('database.default'))]);
    $locker = DB::connection('locker');
    $locker->beginTransaction();
    $locker->table('projects')->where('id', $web->id)->lockForUpdate()->first();
    $processes = [wipMoveProcess($this, 'WEB-2'), wipMoveProcess($this, 'WEB-3')];

    $waiting = 0;
    for ($i = 0; $i < 300 && $waiting < 2; $i++) {
        $waiting = DB::table('information_schema.processlist')->whereRaw('id <> connection_id()')->where('db', config('database.connections.mysql.database'))
            ->where('info', 'like', '%`projects`%for update%')->count();
        $waiting < 2 && usleep(100_000);
    }
    expect($waiting)->toBe(2);
    $locker->commit();

    $outputs = collect($processes)->map(function (InvokedProcess $p) {
        $r = $p->wait();
        expect($r->successful())->toBeTrue($r->output().$r->errorOutput());

        return trim($r->output());
    })->sort()->values()->all();

    expect($outputs)->toBe(['ok', 'warned'])
        ->and(app(IssueService::class)->resolve($this->ann, 'WEB-2')->status->name)->toBe('In Review')
        ->and(app(IssueService::class)->resolve($this->ann, 'WEB-3')->status->name)->toBe('In Review');
});
