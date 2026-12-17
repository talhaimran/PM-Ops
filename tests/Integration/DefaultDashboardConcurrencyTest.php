<?php

use App\Models\Dashboard;
use App\Models\User;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/*
 * 10-R13: two first visits at once (two tabs), from real processes. ensureDefault checks "owns none?" under the
 * workspace row lock, so the second waits, then sees the first one's dashboard: exactly one default.
 */

afterEach(function () {
    DB::connection('locker')->transactionLevel() && DB::connection('locker')->rollBack();
});

/** A real process making $t->ann's default dashboard; prints its id. */
function defaultDashboardProcess($t): InvokedProcess
{
    $code = <<<'PHP'
        $workspace = App\Models\Workspace::findOrFail((int) getenv('PM_WS'));
        app(App\Services\CurrentWorkspace::class)->set($workspace);
        echo app(App\Services\DashboardService::class)->ensureDefault(App\Models\User::findOrFail((int) getenv('PM_USER')), $workspace)->id;
        PHP;

    return Process::path(base_path())->env([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => config('database.connections.mysql.database'),
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'QUEUE_CONNECTION' => 'database', 'MAIL_MAILER' => 'array',
        'PM_WS' => (string) $t->ws->id, 'PM_USER' => (string) $t->ann->id,
    ])->timeout(120)->start([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code]);
}

test('two first visits at the same time make exactly one default dashboard', function () {
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    makeProject($this->ann, 'WEB');

    // Both processes queue behind a held workspace row, then run when it is released.
    config(['database.connections.locker' => config('database.connections.'.config('database.default'))]);
    $locker = DB::connection('locker');
    $locker->beginTransaction();
    $locker->table('workspaces')->where('id', $this->ws->id)->lockForUpdate()->first();
    $processes = [defaultDashboardProcess($this), defaultDashboardProcess($this)];

    $waiting = 0;
    for ($i = 0; $i < 300 && $waiting < 2; $i++) {
        $waiting = DB::table('information_schema.processlist')->whereRaw('id <> connection_id()')->where('db', config('database.connections.mysql.database'))
            ->where('info', 'like', '%`workspaces`%for update%')->count();
        $waiting < 2 && usleep(100_000);
    }
    expect($waiting)->toBe(2);
    $locker->commit();

    $ids = collect($processes)->map(function (InvokedProcess $p) {
        $r = $p->wait();
        expect($r->successful())->toBeTrue($r->output().$r->errorOutput());

        return trim($r->output());
    })->unique()->values()->all();

    expect(Dashboard::where('user_id', $this->ann->id)->count())->toBe(1)
        ->and($ids)->toBe([(string) Dashboard::where('user_id', $this->ann->id)->value('id')]);
});
