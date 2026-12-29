<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Models\Activity;
use App\Models\Attachment;
use App\Models\InboxItem;
use App\Models\Issue;
use App\Models\User;
use App\Services\AttachmentService;
use App\Services\IssueService;
use App\Services\ProjectService;
use App\Services\WatcherService;
use App\Services\WorkspaceService;
use App\Services\WorkspaceUsage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

// Spec 7.8 (6-R3, 6-R11, 6-R12): delete and its Undo on the web, and the purges that take rows and files for good.

beforeEach(function () {
    Storage::fake('attachments');
    $this->ann = User::factory()->create(['name' => 'Ann Admin']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->project = makeProject($this->ann, 'WEB');
    $this->bob = addMember($this->project, User::factory()->create(['name' => 'Bob Builder']), ProjectRole::Member);
    $this->carol = addMember($this->project, User::factory()->create(), ProjectRole::Member);
    $this->vic = addMember($this->project, User::factory()->create(), ProjectRole::Viewer);
    $this->issue = makeIssue($this->project, $this->ann);
    $this->store = fn (Issue $issue, string $name = 'a.txt', string $bytes = 'hello') => app(AttachmentService::class)
        ->store($issue, $this->bob, UploadedFile::fake()->createWithContent($name, $bytes), $name);
    $this->files = fn () => Storage::disk('attachments')->allFiles();
});

test('the uploader and a project admin delete with an Undo; another member and a viewer get 403; delete and restore notify nobody', function () {
    app(WatcherService::class)->watch($this->issue, $this->ann, $this->ann);
    $mine = ($this->store)($this->issue);
    $other = ($this->store)($this->issue, 'b.txt');
    InboxItem::query()->delete();

    $this->actingAs($this->carol)->delete(w("/attachments/{$mine->id}"))->assertForbidden();
    $this->actingAs($this->vic)->delete(w("/attachments/{$mine->id}"))->assertForbidden();
    expect($mine->fresh()->trashed())->toBeFalse();

    $undo = $this->actingAs($this->bob)->delete(w("/attachments/{$mine->id}"))->assertRedirect()->assertSessionHas('undo')->getSession()->get('undo');
    expect($undo)->toMatchArray(['message' => 'a.txt deleted from WEB-1', 'method' => 'post', 'url' => route('attachments.restore', $mine->id)])
        ->and($undo['data'])->toHaveKey('undo_sig')
        ->and($mine->fresh()->trashed())->toBeTrue()
        // Soft: the file stays until the purge.
        ->and(Storage::disk('attachments')->exists($mine->path))->toBeTrue();
    $this->actingAs($this->ann)->delete(w("/attachments/{$other->id}"))->assertRedirect();
    expect($other->fresh()->trashed())->toBeTrue();

    $deleted = Activity::where('action', 'attachment_deleted')->orderBy('id')->get();
    expect($deleted)->toHaveCount(2)
        ->and($deleted[0]->changes)->toEqual(['attachment' => ['from' => 'a.txt', 'to' => null, 'id' => $mine->id]])
        ->and($deleted[0]->user_id)->toBe($this->bob->id)->and($deleted[0]->via)->toBe('web');

    $this->actingAs($this->bob)->post(w("/attachments/{$mine->id}/restore"), $undo['data'])->assertRedirect()->assertSessionHasNoErrors();
    expect($mine->fresh()->trashed())->toBeFalse()
        ->and(Activity::where('action', 'attachment_restored')->sole()->changes)->toEqual(['attachment' => ['from' => null, 'to' => 'a.txt', 'id' => $mine->id]])
        // ann watches; bob's delete and restore didn't reach her, and the issue's version never moved.
        ->and(InboxItem::count())->toBe(0)
        ->and($this->issue->fresh()->version)->toBe($this->issue->version);
});

test('Undo needs its signature: none, another person\'s, or one from an earlier delete is refused', function () {
    $a = ($this->store)($this->issue);
    $first = $this->actingAs($this->bob)->delete(w("/attachments/{$a->id}"))->getSession()->get('undo')['data'];

    $this->actingAs($this->bob)->post(w("/attachments/{$a->id}/restore"))->assertSessionHasErrors(['undo' => 'This undo is no longer valid. Delete it again and pick Undo.']);
    // ann may delete it too, but bob's toast isn't hers.
    $this->actingAs($this->ann)->post(w("/attachments/{$a->id}/restore"), $first)->assertSessionHasErrors('undo');
    expect($a->fresh()->trashed())->toBeTrue();

    $this->actingAs($this->bob)->post(w("/attachments/{$a->id}/restore"), $first)->assertSessionHasNoErrors();
    $this->travel(2)->seconds();
    $this->actingAs($this->bob)->delete(w("/attachments/{$a->id}"));
    // The first toast's data doesn't undo the second delete.
    $this->actingAs($this->bob)->post(w("/attachments/{$a->id}/restore"), $first)->assertSessionHasErrors('undo');
    expect($a->fresh()->trashed())->toBeTrue();
});

test('a delete, Undo and delete again in one second: the first toast also undoes the second, for the same person only (shortcut)', function () {
    $this->freezeTime();
    $a = ($this->store)($this->issue);
    $first = $this->actingAs($this->bob)->delete(w("/attachments/{$a->id}"))->getSession()->get('undo')['data'];
    $this->actingAs($this->bob)->post(w("/attachments/{$a->id}/restore"), $first)->assertSessionHasNoErrors();
    $this->actingAs($this->bob)->delete(w("/attachments/{$a->id}"));

    // deleted_at has whole seconds, so both deletes carry the same signature; it still binds bob.
    $this->actingAs($this->ann)->post(w("/attachments/{$a->id}/restore"), $first)->assertSessionHasErrors('undo');
    expect($a->fresh()->trashed())->toBeTrue();
    $this->actingAs($this->bob)->post(w("/attachments/{$a->id}/restore"), $first)->assertSessionHasNoErrors();
    expect($a->fresh()->trashed())->toBeFalse();
});

test('a failed file delete after commit is logged with ids and paths only, and nothing throws', function () {
    $a = ($this->store)($this->issue);
    $failing = Mockery::mock(Storage::disk('attachments'))->makePartial();
    $failing->shouldReceive('delete')->andReturn(false);
    $failing->shouldReceive('deleteDirectory')->andReturn(false);
    Storage::set('attachments', $failing);
    Log::spy();

    app(AttachmentService::class)->forget([$a]);
    app(AttachmentService::class)->forgetFolder($this->project);

    expect(Attachment::withTrashed()->find($a->id))->toBeNull();
    Log::shouldHaveReceived('warning')->with('Attachment files were not deleted.', ['attachments' => [$a->id], 'paths' => [$a->path]])->once();
    Log::shouldHaveReceived('warning')->with('Attachment folder was not deleted.', ['folder' => "{$this->ws->id}/{$this->project->id}"])->once();
});

test('a file or folder delete that throws after commit logs the same warning with the exception, and nothing throws', function () {
    $a = ($this->store)($this->issue);
    $failing = Mockery::mock(Storage::disk('attachments'))->makePartial();
    $failing->shouldReceive('delete')->andThrow(new RuntimeException('disk down'));
    $failing->shouldReceive('deleteDirectory')->andThrow(new RuntimeException('disk down'));
    Storage::set('attachments', $failing);
    Log::spy();

    app(AttachmentService::class)->forget([$a]);
    app(AttachmentService::class)->forgetFolder($this->project);

    expect(Attachment::withTrashed()->find($a->id))->toBeNull();
    Log::shouldHaveReceived('warning')->with('Attachment files were not deleted.', ['attachments' => [$a->id], 'paths' => [$a->path], 'exception' => 'RuntimeException: disk down'])->once();
    Log::shouldHaveReceived('warning')->with('Attachment folder was not deleted.', ['folder' => "{$this->ws->id}/{$this->project->id}", 'exception' => 'RuntimeException: disk down'])->once();
});

test('issues:purge carries on when one issue\'s file delete throws: the next issue and its attachment are still purged', function () {
    $first = makeIssue($this->project, $this->ann, ['title' => 'First']);
    $second = makeIssue($this->project, $this->ann, ['title' => 'Second']);
    $firstFile = ($this->store)($first, 'first.txt');
    $secondFile = ($this->store)($second, 'second.txt');
    app(IssueService::class)->delete($first, $this->ann);
    app(IssueService::class)->delete($second, $this->ann);
    $disk = Storage::disk('attachments');
    $calls = 0;
    $failing = Mockery::mock($disk)->makePartial();
    $failing->shouldReceive('delete')->andReturnUsing(function ($paths) use (&$calls, $disk) {
        return ++$calls === 1 ? throw new RuntimeException('disk down') : $disk->delete($paths);
    });
    Storage::set('attachments', $failing);
    Log::spy();
    $this->travel(31)->days();

    $this->artisan('issues:purge')->assertSuccessful();

    expect(Issue::withTrashed()->whereKey([$first->id, $second->id])->exists())->toBeFalse()
        ->and(Attachment::withTrashed()->whereKey([$firstFile->id, $secondFile->id])->exists())->toBeFalse()
        // The first file stays (logged); the second went.
        ->and($disk->exists($firstFile->path))->toBeTrue()
        ->and($disk->exists($secondFile->path))->toBeFalse();
    Log::shouldHaveReceived('warning')->with('Attachment files were not deleted.', ['attachments' => [$firstFile->id], 'paths' => [$firstFile->path], 'exception' => 'RuntimeException: disk down'])->once();
});

test('the purge cutoff: deleted exactly 30 days ago stays, a second earlier goes (issues and lone attachments)', function () {
    $this->freezeTime();
    $edge = makeIssue($this->project, $this->ann, ['title' => 'Edge']);
    $past = makeIssue($this->project, $this->ann, ['title' => 'Past']);
    $edgeFile = ($this->store)($edge, 'edge.txt');
    $pastFile = ($this->store)($past, 'past.txt');
    $loneEdge = ($this->store)($this->issue, 'lone-edge.txt');
    $lonePast = ($this->store)($this->issue, 'lone-past.txt');
    Issue::withTrashed()->whereKey($edge->id)->update(['deleted_at' => now()->subDays(30)]);
    Issue::withTrashed()->whereKey($past->id)->update(['deleted_at' => now()->subDays(30)->subSecond()]);
    Attachment::whereKey($loneEdge->id)->update(['deleted_at' => now()->subDays(30)]);
    Attachment::whereKey($lonePast->id)->update(['deleted_at' => now()->subDays(30)->subSecond()]);

    $this->artisan('issues:purge')->assertSuccessful();

    expect(Attachment::withTrashed()->orderBy('id')->pluck('name')->all())->toBe(['edge.txt', 'lone-edge.txt'])
        ->and(Issue::withTrashed()->whereKey($past->id)->exists())->toBeFalse()
        ->and(Issue::withTrashed()->whereKey($edge->id)->exists())->toBeTrue()
        ->and(($this->files)())->toEqualCanonicalizing([$edgeFile->path, $loneEdge->path]);
});

test('agents can\'t reach the web delete; a deleted or archived issue\'s attachment can\'t be deleted or restored', function () {
    $a = ($this->store)($this->issue);
    [, $token] = makeAgent($this->bob, AgentLevel::Delete);
    asToken($token)->deleteJson(w("/attachments/{$a->id}"))->assertUnauthorized();
    expect($a->fresh()->trashed())->toBeFalse();
    $this->flushHeaders();
    app('auth')->forgetGuards();

    $undo = $this->actingAs($this->bob)->delete(w("/attachments/{$a->id}"))->getSession()->get('undo')['data'];
    app(IssueService::class)->delete($this->issue, $this->ann);
    $this->actingAs($this->bob)->post(w("/attachments/{$a->id}/restore"), $undo)->assertSessionHasErrors('attachment');
    expect(Attachment::onlyTrashed()->find($a->id))->not->toBeNull();

    $b = ($this->store)(makeIssue($this->project, $this->ann, ['title' => 'Live']));
    app(ProjectService::class)->archive($this->project->fresh(), $this->ann);
    $this->actingAs($this->ann)->delete(w("/attachments/{$b->id}"))->assertForbidden();
    expect($b->fresh()->trashed())->toBeFalse();
});

test('issues:purge takes rows and files at 30 days: a purged issue\'s and its sub-tasks\', and lone deleted attachments; the sum drops', function () {
    $usage = app(WorkspaceUsage::class);
    $parent = makeIssue($this->project, $this->ann, ['title' => 'Parent']);
    $sub = makeIssue($this->project, $this->ann, ['title' => 'Sub', 'parent' => $parent->key]);
    ($this->store)($parent, 'p.png', imageBytes('png'));
    ($this->store)($sub, 's.txt', str_repeat('s', 100));
    $lone = ($this->store)($this->issue, 'lone.txt', str_repeat('l', 10));
    $recent = ($this->store)($this->issue, 'recent.txt', str_repeat('r', 20));
    $kept = ($this->store)($this->issue, 'kept.txt', str_repeat('k', 30));
    expect(($this->files)())->toHaveCount(6); // the PNG has a thumbnail

    app(IssueService::class)->delete($parent, $this->ann);
    $lone->delete();
    $this->travel(31)->days();
    $recent->delete();
    $this->artisan('issues:purge')->assertSuccessful();

    expect(Attachment::withTrashed()->orderBy('id')->pluck('name')->all())->toBe(['recent.txt', 'kept.txt'])
        ->and(($this->files)())->toEqualCanonicalizing([$recent->path, $kept->path])
        ->and($usage->storageBytes($this->ws))->toBe(50);
});

test('a project delete and a workspace purge remove their folders after commit; a rolled-back delete keeps every file', function () {
    $a = ($this->store)($this->issue);
    $ops = makeProject($this->ann, 'OPS');
    $b = app(AttachmentService::class)->store(makeIssue($ops, $this->ann), $this->ann, UploadedFile::fake()->createWithContent('b.txt', 'b'), 'b.txt');

    try {
        DB::transaction(function () {
            app(ProjectService::class)->delete($this->project->fresh());
            throw new RuntimeException('rolled back');
        });
    } catch (RuntimeException) {
    }
    expect(Storage::disk('attachments')->exists($a->path))->toBeTrue()->and(Attachment::find($a->id))->not->toBeNull();

    app(ProjectService::class)->delete($this->project->fresh());
    expect(($this->files)())->toBe([$b->path])
        ->and(Storage::disk('attachments')->directories((string) $this->ws->id))->toBe(["{$this->ws->id}/{$ops->id}"]);

    // An orphan under the workspace's folder (6-R8's shortcut) goes with it too.
    Storage::disk('attachments')->put("{$this->ws->id}/999/orphan", 'x');
    Storage::disk('attachments')->put('99999/other-workspace', 'x');
    app(WorkspaceService::class)->purge($this->ws->fresh());
    expect(($this->files)())->toBe(['99999/other-workspace'])->and(Attachment::count())->toBe(0);
});

test('PR 119 review: a storage write that fails without an exception saves no attachment and leaves no file', function (int $fails) {
    $real = Storage::disk('attachments');
    $calls = 0;
    $failing = Mockery::mock($real)->makePartial();
    $failing->shouldReceive('putFileAs')->andReturnUsing(function (...$args) use ($real, $fails, &$calls) {
        return ++$calls === $fails ? false : $real->putFileAs(...$args); // a disk with 'throw' => false, like s3
    });
    Storage::set('attachments', $failing);
    $png = UploadedFile::fake()->createWithContent('a.png', imageBytes('png', 50, 50));

    expect(fn () => app(AttachmentService::class)->store($this->issue, $this->bob, $png, 'a.png'))->toThrow(RuntimeException::class, 'Could not store the upload.');

    expect($calls)->toBe($fails)->and(Attachment::withTrashed()->count())->toBe(0)->and($real->allFiles())->toBe([]);
})->with(['the file' => 1, 'its thumbnail' => 2]);

test('PR 119 review: when an upload is refused and its cleanup fails, the refusal comes through and the cleanup is logged', function (Closure $delete) {
    $failing = Mockery::mock(Storage::disk('attachments'))->makePartial();
    $failing->shouldReceive('delete')->once()->andReturnUsing($delete);
    Storage::set('attachments', $failing);
    Log::spy();
    Issue::whereKey($this->issue->id)->delete(); // after the caller's own check: refused under the lock, with the file stored

    expect(fn () => ($this->store)($this->issue))->toThrow(ValidationException::class, "{$this->issue->key} was deleted.");

    Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c) => $m === 'Files of a failed upload were not deleted.' && count($c['paths']) === 1)->once();
})->with(['the disk throws' => [fn () => throw new RuntimeException('disk down')], 'the disk returns false' => [fn () => false]]);
