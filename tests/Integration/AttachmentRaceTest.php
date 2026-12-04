<?php

use App\Enums\Entitlement;
use App\Models\Attachment;
use App\Models\User;
use App\Services\Entitlements;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/*
 * Review Focus 3 (6-R4, 6-R8): two uploads that each fit but not together. The first holds the project and workspace rows
 * (as AttachmentService::store does) with its row inserted; the second, a real second process, waits on them, then sees
 * the first's committed row in its sum and is refused with plan_limit, its file deleted.
 */

afterEach(function () {
    DB::connection('locker')->transactionLevel() && DB::connection('locker')->rollBack();
    File::deleteDirectory($this->root);
});

test('the second of two racing uploads waits for the first, is refused with plan_limit, and leaves no file', function () {
    // Its own disk root, so nothing here touches files of the dev install.
    $this->root = sys_get_temp_dir().'/pm-attachment-race-'.Str::random(8);
    config(['filesystems.disks.attachments.root' => $this->root]);
    $owner = User::factory()->create();
    $ws = makeWorkspace($owner, 'acme');
    $project = makeProject($owner, 'WEB');
    $issue = makeIssue($project, $owner);
    app(Entitlements::class)->set($ws, Entitlement::StorageMb, '1', 'override');

    config(['database.connections.locker' => config('database.connections.'.config('database.default'))]);
    $locker = DB::connection('locker');
    $locker->beginTransaction();
    $locker->table('projects')->where('id', $project->id)->lockForUpdate()->first();
    $locker->table('workspaces')->where('id', $ws->id)->lockForUpdate()->first();
    $locker->table('attachments')->insert([
        'workspace_id' => $ws->id, 'issue_id' => $issue->id, 'user_id' => $owner->id, 'via' => 'web', 'name' => 'first.bin',
        'mime' => 'application/octet-stream', 'size' => 600_000, 'path' => "{$ws->id}/{$project->id}/first", 'created_at' => now(), 'updated_at' => now(),
    ]);

    $code = 'config(["filesystems.disks.attachments.root" => '.var_export($this->root, true).']);'
        .'$path = tempnam(sys_get_temp_dir(), "race"); file_put_contents($path, random_bytes(600000));'
        .'try { app(App\Services\AttachmentService::class)->store(App\Models\Issue::with("project")->findOrFail('.$issue->id.'), App\Models\User::findOrFail('.$owner->id.'), $path, "second.bin"); echo "stored"; }'
        .' catch (App\Exceptions\PlanLimitReached $e) { echo json_encode($e->toArray()); } finally { @unlink($path); }';
    $second = Process::path(base_path())->env([
        'APP_ENV' => 'testing', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => config('database.connections.mysql.database'),
        'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
    ])->timeout(60)->start([PHP_BINARY, 'artisan', 'tinker', '--execute='.$code]);

    // Until the second process is waiting on the project row (same account, so its thread is listed without PROCESS).
    $waiting = false;
    for ($i = 0; $i < 200 && ! $waiting && $second->running(); $i++) {
        $waiting = DB::table('information_schema.processlist')->whereRaw('id <> connection_id()')->where('db', config('database.connections.mysql.database'))
            ->where('info', 'like', '%`projects`%for update%')->exists();
        $waiting || usleep(100_000);
    }
    expect($waiting)->toBeTrue();
    $locker->commit();

    $result = $second->wait();
    expect(json_decode($result->output(), true))->toMatchArray(['error' => 'plan_limit', 'limit' => 'storage_mb', 'allowed' => 1, 'current' => 1])
        ->and(Attachment::pluck('name')->all())->toBe(['first.bin'])
        ->and(File::allFiles($this->root))->toBe([]);
});
