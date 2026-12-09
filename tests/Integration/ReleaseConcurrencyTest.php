<?php

use App\Enums\StatusCategory;
use App\Enums\VersionStatus;
use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\Issue;
use App\Models\Status;
use App\Models\User;
use App\Models\Version;
use App\Models\WebhookDelivery;
use App\Services\VersionService;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

/*
 * Review Focus 2 (step 8): a release racing another release, an archive of its target, an issue added to the version and
 * an issue moved to Done. Real processes release; the version, the target and the open issues are read only once the
 * project row is held, so one release wins, the other is told "1.0 is released", and no issue ends with both versions
 * or on an archived target.
 */

afterEach(function () {
    DB::connection('locker')->transactionLevel() && DB::connection('locker')->rollBack();
});

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $svc = app(VersionService::class);
    $this->v10 = $svc->create($this->web, $this->ann, ['name' => '1.0']);
    $this->v11 = $svc->create($this->web, $this->ann, ['name' => '1.1']);
    foreach (range(1, 6) as $i) {
        makeIssue($this->web, $this->ann, ['title' => "Open {$i}", 'fix_versions' => ['1.0']]);
    }
    config(['database.connections.locker' => config('database.connections.'.config('database.default'))]);
});

/** A real process releasing 1.0 into 1.1 (confirm: true) at unix time $at (0: now); it prints released:N or refused:message. */
function releaseProcess($t, float $at = 0): InvokedProcess
{
    $code = <<<'PHP'
        $at = (float) getenv('PM_AT');
        while ($at && microtime(true) < $at) { usleep(1000); }
        app(App\Services\CurrentWorkspace::class)->set(App\Models\Workspace::findOrFail((int) getenv('PM_WS')));
        try {
            $r = app(App\Services\VersionService::class)->release(App\Models\Version::findOrFail((int) getenv('PM_VERSION')), App\Models\User::findOrFail((int) getenv('PM_USER')), ['move_open_issues_to' => '1.1', 'confirm' => true]);
            echo 'released:'.$r['moved'];
        } catch (Illuminate\Validation\ValidationException $e) {
            echo 'refused:'.collect($e->errors())->flatten()->first();
        }
        PHP;

    return Process::path(base_path())->env([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => config('database.connections.mysql.database'),
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'QUEUE_CONNECTION' => 'database', 'MAIL_MAILER' => 'array',
        'PM_AT' => (string) $at, 'PM_WS' => (string) $t->ws->id, 'PM_VERSION' => (string) $t->v10->id, 'PM_USER' => (string) $t->ann->id,
    ])->timeout(120)->start([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code]);
}

/** Starts a release while another connection holds WEB's row, waits until the release is queued behind it, then runs $meanwhile there and commits. */
function releaseAfter($t, Closure $meanwhile): string
{
    $locker = DB::connection('locker');
    $locker->beginTransaction();
    $locker->table('projects')->where('id', $t->web->id)->lockForUpdate()->first();
    $process = releaseProcess($t);

    // Until the release waits on the project row (same account, so its thread is listed without PROCESS).
    $waiting = false;
    for ($i = 0; $i < 300 && ! $waiting && $process->running(); $i++) {
        $waiting = DB::table('information_schema.processlist')->whereRaw('id <> connection_id()')->where('db', config('database.connections.mysql.database'))
            ->where('info', 'like', '%`projects`%for update%')->exists();
        $waiting || usleep(100_000);
    }
    expect($waiting)->toBeTrue();
    $meanwhile($locker);
    $locker->commit();

    $result = $process->wait();
    expect($result->successful())->toBeTrue($result->output().$result->errorOutput());

    return trim($result->output());
}

/** @return array<string, list<string>> fix version names per issue title */
function fixVersionNames(): array
{
    return Issue::with('fixVersions')->orderBy('id')->get()->mapWithKeys(fn ($i) => [$i->title => $i->fixVersions->pluck('name')->sort()->values()->all()])->all();
}

test('two releases at once: one moves the issues, the other is told 1.0 is released', function () {
    makeWebhook($this->web, $this->ann, ['events' => ['version.released']]);
    $at = microtime(true) + 4;

    $outputs = collect([releaseProcess($this, $at), releaseProcess($this, $at)])->map(function (InvokedProcess $p) {
        $r = $p->wait();
        expect($r->successful())->toBeTrue($r->output().$r->errorOutput());

        return trim($r->output());
    })->sort()->values()->all();

    expect($outputs[0])->toStartWith('refused:1.0 is released')->and($outputs[1])->toBe('released:6')
        ->and(collect(fixVersionNames())->unique()->values()->all())->toBe([['1.1']])
        ->and(Version::find($this->v10->id)->status)->toBe(VersionStatus::Released)
        ->and(AuditLog::where('action', 'version.released')->count())->toBe(1)
        ->and(WebhookDelivery::where('event', 'version.released')->count())->toBe(1)
        // One move, one edit-counter bump per issue.
        ->and(Activity::where('action', 'updated')->count())->toBe(6)
        ->and(Issue::pluck('version')->unique()->values()->all())->toBe([2]);
});

test('a release that waited while another committed one re-reads the version under the lock and refuses', function () {
    $output = releaseAfter($this, fn ($db) => $db->table('versions')->where('id', $this->v10->id)->update(['status' => 'released', 'released_at' => now()]));

    expect($output)->toStartWith('refused:1.0 is released')
        ->and(collect(fixVersionNames())->unique()->values()->all())->toBe([['1.0']])
        ->and(AuditLog::where('action', 'version.released')->count())->toBe(0)
        ->and(Issue::pluck('version')->unique()->values()->all())->toBe([1]);
});

test('a target archived while the release waited is refused, and no issue lands on it', function () {
    $output = releaseAfter($this, fn ($db) => $db->table('versions')->where('id', $this->v11->id)->update(['status' => 'archived']));

    expect($output)->toStartWith('refused:"1.1" is not an unreleased version of WEB')
        ->and(collect(fixVersionNames())->unique()->values()->all())->toBe([['1.0']])
        ->and(Version::find($this->v10->id)->status)->toBe(VersionStatus::Unreleased);
});

test('the open set is read under the lock: an issue added meanwhile moves, one moved to Done meanwhile stays', function () {
    $added = makeIssue($this->web, $this->ann, ['title' => 'Added']);
    $done = Issue::where('title', 'Open 1')->sole();
    $doneStatus = Status::where('workspace_id', $this->ws->id)->where('category', StatusCategory::Done)->value('id');

    $output = releaseAfter($this, function ($db) use ($added, $done, $doneStatus) {
        $db->table('issue_fix_versions')->insert(['issue_id' => $added->id, 'version_id' => $this->v10->id]);
        $db->table('issues')->where('id', $done->id)->update(['status_id' => $doneStatus, 'resolution' => 'done', 'resolved_at' => now()]);
    });

    expect($output)->toBe('released:6')
        ->and(fixVersionNames())->toMatchArray(['Open 1' => ['1.0'], 'Open 2' => ['1.1'], 'Added' => ['1.1']])
        ->and(collect(fixVersionNames())->filter(fn ($names) => count($names) !== 1)->all())->toBe([]);
});
