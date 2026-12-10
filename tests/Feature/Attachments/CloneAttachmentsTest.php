<?php

use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\CloneIssue;
use App\Mcp\Tools\SearchIssues;
use App\Models\Activity;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\Issue;
use App\Models\IssueLink;
use App\Models\IssueType;
use App\Models\User;
use App\Services\AttachmentService;
use App\Services\Entitlements;
use App\Services\IssueService;
use App\Services\LinkService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

// Spec 7.9, 7.12 (6-R16, 6-R18): a clone can copy the files; has_attachments filters.

beforeEach(function () {
    Storage::fake('attachments');
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->project = makeProject($this->ann, 'WEB');
    $this->bob = addMember($this->project, User::factory()->create(), ProjectRole::Member);
    $this->issue = makeIssue($this->project, $this->ann, ['title' => 'Original']);
    $this->store = fn (Issue $issue, string $name = 'a.txt', string $bytes = 'hello') => app(AttachmentService::class)
        ->store($issue, $this->ann, UploadedFile::fake()->createWithContent($name, $bytes), $name);
    $this->files = fn () => Storage::disk('attachments')->allFiles();
    $this->clone = fn (array $body = ['attachments' => true]) => $this->actingAs($this->bob)->post(w('/issues/WEB-1/clone'), $body);
});

test('attachments: true copies live files as new files and rows, rewrites references, skips deleted ones', function () {
    $a = ($this->store)($this->issue, 'a.txt', 'AAA');
    $b = ($this->store)($this->issue, 'b.txt', 'BBB');
    $gone = ($this->store)($this->issue, 'gone.txt', 'GGG');
    app(AttachmentService::class)->delete($gone, $this->ann);
    $other = ($this->store)(makeIssue($this->project, $this->ann), 'other.txt');
    app(IssueService::class)->update($this->issue->refresh(), $this->ann, [
        'description' => "![a](attachment:{$a->id}) and [b](attachment:{$b->id}) [gone](attachment:{$gone->id}) [x](attachment:{$other->id})",
    ]);

    ($this->clone)()->assertRedirect();

    $clone = Issue::where('number', 3)->sole();
    $copies = Attachment::where('issue_id', $clone->id)->orderBy('id')->get();
    expect($copies->pluck('name')->all())->toBe(['a.txt', 'b.txt'])
        ->and($copies->pluck('path')->intersect([$a->path, $b->path])->all())->toBe([])
        ->and(Storage::disk('attachments')->get($copies[0]->path))->toBe('AAA')
        ->and(Storage::disk('attachments')->get($copies[1]->path))->toBe('BBB')
        ->and($copies->pluck('user_id')->unique()->all())->toBe([$this->bob->id])
        ->and($clone->description)->toBe("![a](attachment:{$copies[0]->id}) and [b](attachment:{$copies[1]->id}) [gone](attachment:{$gone->id}) [x](attachment:{$other->id})")
        // The originals are untouched; no `attached` activity, but the created row says how many.
        ->and(Attachment::where('issue_id', $this->issue->id)->count())->toBe(2)
        ->and(Activity::where('issue_id', $clone->id)->where('action', 'attached')->count())->toBe(0)
        ->and(Activity::where('issue_id', $clone->id)->where('action', 'created')->sole()->changes['attachments'])->toEqual(['from' => null, 'to' => 2])
        ->and(count(($this->files)()))->toBe(6);
});

test('without the option nothing is copied', function () {
    ($this->store)($this->issue);
    ($this->clone)([])->assertRedirect();

    expect(Attachment::count())->toBe(1)->and(count(($this->files)()))->toBe(1);
});

test('subtasks bring their own files', function () {
    $sub = makeIssue($this->project, $this->ann, ['title' => 'Sub', 'parent' => 'WEB-1']);
    ($this->store)($this->issue, 'p.txt');
    ($this->store)($sub, 's.txt');

    ($this->clone)(['attachments' => true, 'subtasks' => true])->assertRedirect();

    $cloneSub = Issue::where('title', 'Sub')->orderByDesc('id')->first();
    expect(Attachment::where('issue_id', $cloneSub->id)->pluck('name')->all())->toBe(['s.txt'])
        ->and(Attachment::count())->toBe(4);
});

test('images copy with their thumbnail', function () {
    $img = imagecreatetruecolor(40, 30);
    ob_start();
    imagepng($img);
    ($this->store)($this->issue, 'p.png', ob_get_clean());
    expect(Attachment::sole()->thumb_path)->not->toBeNull();

    ($this->clone)()->assertRedirect();

    $copy = Attachment::orderByDesc('id')->first();
    expect($copy->thumb_path)->not->toBeNull()->and($copy->thumb_path)->not->toBe(Attachment::orderBy('id')->first()->thumb_path)
        ->and(Storage::disk('attachments')->exists($copy->thumb_path))->toBeTrue();
});

test('more files than pm.clone_limit is refused before anything is copied, and again if more arrive', function () {
    config(['pm.clone_limit' => 2]);
    foreach (['a', 'b', 'c'] as $n) {
        ($this->store)($this->issue, "{$n}.txt");
    }
    $before = ($this->files)();

    ($this->clone)()->assertSessionHasErrors(['attachments' => 'WEB-1 has 3 attachments; a clone copies at most 2. Clone it without attachments.']);
    expect(Issue::count())->toBe(1)->and(($this->files)())->toBe($before);
});

test('storage: a clone that does not fit is plan_limit, with no rows and no copied files left', function () {
    ($this->store)($this->issue, 'a.bin', random_bytes(600_000));
    app(Entitlements::class)->set($this->ws, Entitlement::StorageMb, '1', 'override');
    $before = ($this->files)();

    $this->actingAs($this->bob)->postJson(w('/issues/WEB-1/clone'), ['attachments' => true])
        ->assertForbidden()->assertJson(['error' => 'plan_limit', 'limit' => 'storage_mb']);

    expect(Issue::count())->toBe(1)->and(Attachment::count())->toBe(1)->and(($this->files)())->toBe($before)
        ->and(AuditLog::where('action', 'plan_limit.reached')->count())->toBe(1);
    // Without the option it still clones.
    $this->actingAs($this->bob)->postJson(w('/issues/WEB-1/clone'), [])->assertRedirect();
});

test('a failing clone (an epic sub-task) removes the copied files', function () {
    ($this->store)($this->issue);
    makeIssue($this->project, $this->ann, ['title' => 'Sub', 'parent' => 'WEB-1']);
    Issue::where('title', 'Sub')->update(['issue_type_id' => IssueType::where('key', 'epic')->value('id')]);
    $before = ($this->files)();

    ($this->clone)(['attachments' => true, 'subtasks' => true])->assertSessionHasErrors();

    expect(($this->files)())->toBe($before)->and(Attachment::count())->toBe(1);
});

test('a viewer cannot clone; REST and MCP take attachments too', function () {
    ($this->store)($this->issue);
    $vic = addMember($this->project, User::factory()->create(), ProjectRole::Viewer);
    $this->actingAs($vic)->post(w('/issues/WEB-1/clone'), ['attachments' => true])->assertForbidden();
    expect(Attachment::count())->toBe(1);

    apiAsPerson($this->bob);
    $this->postJson('/api/v1/issues/WEB-1/clone', ['attachments' => true])->assertCreated();
    expect(Attachment::count())->toBe(2);
    PmServer::tool(CloneIssue::class, ['key' => 'WEB-1', 'attachments' => true])->assertOk();
    expect(Attachment::count())->toBe(3);
});

test('has_attachments filters search, REST and MCP and ignores deleted files', function () {
    $with = makeIssue($this->project, $this->ann, ['title' => 'With']);
    $deleted = makeIssue($this->project, $this->ann, ['title' => 'Deleted']);
    ($this->store)($with);
    app(AttachmentService::class)->delete(($this->store)($deleted), $this->ann);
    apiAsPerson($this->bob);

    $keys = fn (string $q) => collect($this->getJson("/api/v1/issues?{$q}")->assertOk()->json('data'))->pluck('title')->sort()->values()->all();
    expect($keys('has_attachments=true'))->toBe(['With'])
        ->and($keys('has_attachments=false'))->toBe(['Deleted', 'Original']);

    PmServer::tool(SearchIssues::class, ['filter' => ['has_attachments' => true]])->assertOk()->assertSee('With')->assertDontSee('Deleted');
    PmServer::tool(SearchIssues::class, ['filter' => ['has_attachments' => 'maybe']])->assertHasErrors(['The has_attachments filter must be true or false.']);
    $this->actingAs($this->bob)->get(w('/search?has_attachments=true'))->assertOk();
});

test('references are rewritten case-insensitively and by number, never inside a longer id', function () {
    $a = ($this->store)($this->issue, 'a.txt');
    app(IssueService::class)->update($this->issue->refresh(), $this->ann, [
        'description' => "Attachment:{$a->id} attachment:0{$a->id} attachment:{$a->id}9 ATTACHMENT:{$a->id}",
    ]);

    ($this->clone)()->assertRedirect();

    $new = Attachment::where('issue_id', Issue::where('number', 2)->value('id'))->sole()->id;
    expect(Issue::where('number', 2)->value('description'))->toBe("attachment:{$new} attachment:{$new} attachment:{$a->id}9 attachment:{$new}");
});

test('a clone with links to another project and attachments works', function () {
    $ops = makeProject($this->ann, 'OPS');
    addMember($ops, $this->bob, ProjectRole::Member);
    $other = makeIssue($ops, $this->ann, ['title' => 'Other']);
    app(LinkService::class)->link($this->issue, 'relates to', $other, $this->ann);
    ($this->store)($this->issue, 'a.txt', 'AAA');

    ($this->clone)(['attachments' => true, 'links' => true])->assertRedirect();

    $clone = Issue::where('project_id', $this->project->id)->where('number', 2)->sole();
    expect(Attachment::where('issue_id', $clone->id)->count())->toBe(1)
        ->and(IssueLink::where('type', 'relates to')->count())->toBe(2);
});
