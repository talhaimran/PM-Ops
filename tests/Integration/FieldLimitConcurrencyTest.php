<?php

use App\Enums\Entitlement;
use App\Models\CustomField;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\Entitlements;
use App\Services\IssueTypeService;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;

/*
 * Step 11 PR 1, Review Focus 1 and 4: limit checks run under the workspace row lock, so two settings writes at the
 * limit from real processes run in turn and exactly one passes; a delete waits for a value written under the field's
 * share lock (PR 2's save, stood in for here by a raw insert) and is then refused.
 */

afterEach(function () {
    DB::connection('locker')->transactionLevel() && DB::connection('locker')->rollBack();
});

function fieldLocker()
{
    config(['database.connections.locker' => config('database.connections.'.config('database.default'))]);

    return DB::connection('locker');
}

/** A real process running $op ('create:<name>' or 'enable:<type key>:<field key>') as $user; prints saved, limit or refused. */
function fieldSettingsProcess(int $workspace, int $user, string $op): InvokedProcess
{
    $code = <<<'PHP'
        $ws = App\Models\Workspace::findOrFail((int) getenv('PM_WS'));
        app(App\Services\CurrentWorkspace::class)->set($ws);
        $user = App\Models\User::findOrFail((int) getenv('PM_USER'));
        $op = explode(':', getenv('PM_OP'));
        try {
            $op[0] === 'create'
                ? app(App\Services\CustomFieldService::class)->create($ws, $user, ['name' => $op[1], 'type' => 'number', 'confirm' => true])
                : app(App\Services\IssueTypeService::class)->setFields($ws->issueTypes()->where('key', $op[1])->sole(), $user, [['field' => $op[2]]]);
            echo 'saved';
        } catch (App\Exceptions\PlanLimitReached $e) {
            echo 'limit';
        } catch (Illuminate\Validation\ValidationException $e) {
            echo 'refused';
        }
        PHP;

    return Process::path(base_path())->env([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => config('database.connections.mysql.database'),
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
        'PM_WS' => (string) $workspace, 'PM_USER' => (string) $user, 'PM_OP' => $op,
    ])->timeout(120)->start([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code]);
}

/** Holds the workspace row, starts both processes, releases it once both wait on it; returns their sorted outputs. */
function raceOnWorkspaceRow(int $workspace, int $user, array $ops): array
{
    $locker = fieldLocker();
    $locker->beginTransaction();
    $locker->table('workspaces')->where('id', $workspace)->lockForUpdate()->first();
    $processes = array_map(fn ($op) => fieldSettingsProcess($workspace, $user, $op), $ops);

    $waiting = 0;
    for ($i = 0; $i < 300 && $waiting < 2; $i++) {
        $waiting = DB::table('information_schema.processlist')->whereRaw('id <> connection_id()')->where('db', config('database.connections.mysql.database'))
            ->where('info', 'like', '%`workspaces`%for update%')->count();
        $waiting < 2 && usleep(100_000);
    }
    expect($waiting)->toBe(2);
    $locker->commit();

    return collect($processes)->map(function (InvokedProcess $p) {
        $r = $p->wait();
        expect($r->successful())->toBeTrue($r->output().$r->errorOutput());

        return trim($r->output());
    })->sort()->values()->all();
}

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->fields = app(CustomFieldService::class);
});

test('two own-field creates at 24 of 25: exactly one passes', function () {
    foreach (range(1, 24) as $n) {
        $this->fields->create($this->ws, $this->ann, ['name' => "Metric {$n}", 'type' => 'number', 'confirm' => true]);
    }

    expect(raceOnWorkspaceRow($this->ws->id, $this->ann->id, ['create:Alpha', 'create:Beta']))->toBe(['refused', 'saved'])
        ->and(CustomField::where('workspace_id', $this->ws->id)->where('catalog', false)->count())->toBe(25);
});

test('two catalog enables at 2 of 3 enabled: exactly one passes', function () {
    app(Entitlements::class)->set($this->ws, Entitlement::CustomFieldsEnabledMax, 3, 'plan');
    app(IssueTypeService::class)->setFields($this->ws->issueTypes()->where('key', 'story')->sole(), $this->ann, []);
    expect($this->fields->enabledCatalogCount($this->ws))->toBe(2);

    expect(raceOnWorkspaceRow($this->ws->id, $this->ann->id, ['enable:task:risk', 'enable:story:effort']))->toBe(['limit', 'saved'])
        ->and($this->fields->enabledCatalogCount($this->ws))->toBe(3);
});

test('a delete waits for a value written under the field\'s share lock, then is refused; no orphan, no FK error', function () {
    $score = $this->fields->create($this->ws, $this->ann, ['name' => 'Score', 'type' => 'number']);
    $web = makeProject($this->ann, 'WEB');
    $issue = makeIssue($web, $this->ann);

    $locker = fieldLocker();
    $locker->beginTransaction();
    // PR 2's save: the field read under a share lock (CustomFieldService::resolve in a transaction), then the value.
    $locker->table('custom_fields')->where('id', $score->id)->sharedLock()->first();
    $locker->table('issue_field_values')->insert(['issue_id' => $issue->id, 'custom_field_id' => $score->id, 'seq' => 0, 'value_number' => 5]);
    DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

    expect(fn () => $this->fields->delete($score->fresh(), $this->ann))->toThrow(QueryException::class, 'Lock wait timeout');
    $locker->commit();

    expect(fn () => $this->fields->delete($score->fresh(), $this->ann))->toThrow(ValidationException::class, 'Score is used by 1 issue. Archive it instead.')
        ->and(CustomField::whereKey($score->id)->exists())->toBeTrue()
        ->and(DB::table('issue_field_values')->where('custom_field_id', $score->id)->count())->toBe(1);
});

test('a value written right after a delete committed fails its foreign key and leaves nothing behind', function () {
    $score = $this->fields->create($this->ws, $this->ann, ['name' => 'Score', 'type' => 'number']);
    $issue = makeIssue(makeProject($this->ann, 'WEB'), $this->ann);

    $this->fields->delete($score, $this->ann);

    expect(fn () => fieldLocker()->table('issue_field_values')->insert(['issue_id' => $issue->id, 'custom_field_id' => $score->id, 'seq' => 0, 'value_number' => 5]))
        ->toThrow(QueryException::class, 'foreign key constraint fails')
        ->and(DB::table('issue_field_values')->count())->toBe(0);
});
