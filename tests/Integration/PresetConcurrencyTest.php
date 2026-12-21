<?php

use App\Models\User;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/*
 * Step 11 cleanup A1 (M1): two presets added at once from real processes run in turn: both finish, or one gets the
 * name error, never a deadlock. addPreset takes the workspace row before it inserts the type.
 */

afterEach(function () {
    DB::connection('locker')->transactionLevel() && DB::connection('locker')->rollBack();
});

/** A real process running IssueTypeService::addPreset as $user. Prints saved, refused: <message> or db: <error>. */
function presetProcess(int $workspace, int $user, string $preset): InvokedProcess
{
    $code = <<<'PHP'
        $ws = App\Models\Workspace::findOrFail((int) getenv('PM_WS'));
        app(App\Services\CurrentWorkspace::class)->set($ws);
        try {
            app(App\Services\IssueTypeService::class)->addPreset($ws, App\Models\User::findOrFail((int) getenv('PM_USER')), getenv('PM_PRESET'));
            echo 'saved';
        } catch (Illuminate\Validation\ValidationException $e) {
            echo 'refused: '.collect($e->errors())->flatten()->first();
        } catch (Illuminate\Database\QueryException $e) {
            echo 'db: '.$e->getMessage();
        }
        PHP;

    return Process::path(base_path())->env([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => config('database.connections.mysql.database'),
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
        'PM_WS' => (string) $workspace, 'PM_USER' => (string) $user, 'PM_PRESET' => $preset,
    ])->timeout(120)->start([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code]);
}

test('two presets added at once: both finish or one gets the name error, never a deadlock', function (string $first, string $second, array $expected) {
    $ann = User::factory()->create(['email' => 'ann@example.com']);
    $ws = makeWorkspace($ann, 'acme');
    config(['database.connections.locker' => config('database.connections.'.config('database.default'))]);
    $locker = DB::connection('locker');
    $locker->beginTransaction();
    // Both processes queue behind the held workspace row (the type insert's FK check, or locked()), then race for it.
    $locker->table('workspaces')->where('id', $ws->id)->lockForUpdate()->first();
    $processes = [presetProcess($ws->id, $ann->id, $first), presetProcess($ws->id, $ann->id, $second)];
    $waiting = 0;
    for ($i = 0; $i < 300 && $waiting < 2; $i++) {
        $waiting = DB::table('information_schema.processlist')->whereRaw('id <> connection_id()')->where('db', config('database.connections.mysql.database'))
            ->where(fn ($q) => $q->where('info', 'like', '%insert into `issue_types`%')->orWhere('info', 'like', '%`workspaces`%for update%'))->count();
        $waiting < 2 && usleep(100_000);
    }
    expect($waiting)->toBe(2);
    $locker->commit();

    $out = array_map(function (InvokedProcess $p) {
        $r = $p->wait();
        expect($r->successful())->toBeTrue($r->output().$r->errorOutput());

        return trim($r->output());
    }, $processes);
    sort($out);
    expect($out)->toBe($expected)
        ->and($ws->issueTypes()->whereIn('name', ['Spike', 'Incident'])->count())->toBe(count(array_keys($out, 'saved')));
})->with([
    'different names' => ['spike', 'incident', ['saved', 'saved']],
    'the same name' => ['incident', 'incident', ['refused: A type named "Incident" already exists. Types in this workspace: Initiative, Epic, Story, Task, Bug, Incident, Sub-task.', 'saved']],
]);
