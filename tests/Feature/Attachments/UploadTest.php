<?php

use App\Enums\AgentLevel;
use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Models\Activity;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\InboxItem;
use App\Models\User;
use App\Services\AttachmentService;
use App\Services\CommentService;
use App\Services\Entitlements;
use App\Services\IssueService;
use App\Services\ProjectService;
use App\Services\WatcherService;
use App\Services\WorkspaceUsage;
use App\Support\ImageCleaner;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

// Spec 7.8 (6-R1, 6-R3, 6-R4, 6-R8, 6-R11, 6-D2): who uploads where, the limits, and nothing left on disk after a refusal.

beforeEach(function () {
    Storage::fake('attachments');
    $this->ann = User::factory()->create(['name' => 'Ann Admin', 'email' => 'ann@example.com']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->project = makeProject($this->ann, 'WEB');
    $this->bob = addMember($this->project, User::factory()->create(['name' => 'Bob Builder', 'email' => 'bob@example.com']), ProjectRole::Member);
    $this->vic = addMember($this->project, User::factory()->create(['email' => 'vic@example.com']), ProjectRole::Viewer);
    $this->issue = makeIssue($this->project, $this->ann);
    app(WatcherService::class)->watch($this->issue, $this->ann, $this->ann);
    InboxItem::query()->delete();
    $this->upload = fn (User $as, $file, array $data = []) => $this->actingAs($as)->postJson(w('/issues/WEB-1/attachments'), ['file' => $file, ...$data]);
    $this->disk = fn () => Storage::disk('attachments')->allFiles();
});

test('a member uploads to the panel, the description and a comment: row, file, activity and one batched notification', function () {
    $comment = app(CommentService::class)->add($this->issue, $this->bob, 'See the screenshot');
    InboxItem::query()->delete();

    $panel = ($this->upload)($this->bob, UploadedFile::fake()->createWithContent('notes.txt', 'hello'))->assertCreated();
    ($this->upload)($this->bob, UploadedFile::fake()->createWithContent('shot.png', imageBytes('png')))->assertCreated();
    $inline = ($this->upload)($this->bob, UploadedFile::fake()->createWithContent('log.txt', 'boom'), ['comment_id' => $comment->id])->assertCreated();

    $row = Attachment::findOrFail($panel->json('id'));
    expect($row->only(['workspace_id', 'issue_id', 'comment_id', 'user_id', 'agent_id', 'via', 'name', 'mime', 'size']))->toEqual([
        'workspace_id' => $this->ws->id, 'issue_id' => $this->issue->id, 'comment_id' => null, 'user_id' => $this->bob->id,
        'agent_id' => null, 'via' => 'web', 'name' => 'notes.txt', 'mime' => 'text/plain', 'size' => 5,
    ])->and($row->path)->toMatch("#^{$this->ws->id}/{$this->project->id}/[0-9a-f-]{36}$#")
        ->and(Storage::disk('attachments')->get($row->path))->toBe('hello')
        ->and($row->thumb_path)->toBeNull()
        ->and(Attachment::find($inline->json('id'))->comment_id)->toBe($comment->id)
        ->and($panel->json('url'))->toContain('signature=');

    $image = Attachment::where('name', 'shot.png')->sole();
    expect($image->mime)->toBe('image/png')->and(Storage::disk('attachments')->exists($image->thumb_path))->toBeTrue();

    $activity = Activity::where('action', 'attached')->orderBy('id')->get();
    expect($activity)->toHaveCount(3)
        ->and($activity[0]->changes)->toEqual(['attachment' => ['from' => null, 'to' => 'notes.txt', 'id' => $row->id, 'size' => 5]])
        ->and($activity[2]->changes['comment_id'])->toBe($comment->id)
        ->and($activity[0]->user_id)->toBe($this->bob->id)->and($activity[0]->via)->toBe('web')
        // Like reactions, attaching doesn't move the issue's version.
        ->and($this->issue->fresh()->version)->toBe($this->issue->version);

    // ann watches: one row for bob's three quick uploads (batched), never for bob himself.
    $inbox = InboxItem::where('user_id', $this->ann->id)->sole();
    expect($inbox->event)->toBe('attached')->and($inbox->count)->toBe(3)
        ->and(InboxItem::where('user_id', $this->bob->id)->count())->toBe(0);
});

test('a viewer, an archived project, a deleted issue and another issue\'s comment are refused with nothing on disk', function () {
    $file = fn () => UploadedFile::fake()->createWithContent('a.txt', 'x');
    ($this->upload)($this->vic, $file())->assertForbidden();

    $other = makeIssue($this->project, $this->ann, ['title' => 'Other']);
    $foreign = app(CommentService::class)->add($other, $this->ann, 'Elsewhere');
    expect(($this->upload)($this->bob, $file(), ['comment_id' => $foreign->id])->assertNotFound()->json('errors.comment_id.0'))
        ->toBe("Comment {$foreign->id} is not on WEB-1. Get the issue to see its comment ids.");

    app(IssueService::class)->delete($this->issue, $this->ann);
    ($this->upload)($this->bob, $file())->assertNotFound();
    app(IssueService::class)->restore($this->issue->fresh(), $this->ann);

    app(ProjectService::class)->archive($this->project, $this->ann);
    expect(($this->upload)($this->bob, $file())->assertForbidden()->json('message'))->toBe('WEB is archived. Restore it to make changes.');

    expect(($this->disk)())->toBe([])->and(Attachment::count())->toBe(0);
});

test('a read-only agent may not attach; Write level may', function () {
    apiAs($this->bob, AgentLevel::Read);
    expect(Gate::forUser($this->bob)->allows('create', [Attachment::class, $this->issue]))->toBeFalse();
    apiAs($this->bob, AgentLevel::Write);
    expect(Gate::forUser($this->bob)->allows('create', [Attachment::class, $this->issue]))->toBeTrue();
});

test('the service re-checks inside the lock: archived meanwhile, or the issue deleted meanwhile, leaves no file', function () {
    $service = app(AttachmentService::class);
    $issue = $this->issue->fresh()->load('project');
    app(ProjectService::class)->archive($this->project, $this->ann);
    expect(fn () => $service->store($issue, $this->bob, UploadedFile::fake()->createWithContent('a.txt', 'x'), 'a.txt'))
        ->toThrow(AuthorizationException::class, 'WEB is archived. Restore it to make changes.');
    app(ProjectService::class)->restore($this->project->fresh(), $this->ann);

    app(IssueService::class)->delete($this->issue, $this->ann);
    expect(fn () => $service->store($issue, $this->bob, UploadedFile::fake()->createWithContent('a.txt', 'x'), 'a.txt'))
        ->toThrow(ValidationException::class, 'WEB-1 was deleted.');

    expect(($this->disk)())->toBe([]);
});

test('max_file_mb: a 2 MB file on a 1 MB plan is plan_limit naming max_file_mb, and nothing stays', function () {
    app(Entitlements::class)->set($this->ws, Entitlement::MaxFileMb, '1', 'override');

    ($this->upload)($this->bob, UploadedFile::fake()->createWithContent('big.bin', random_bytes(2 * 1024 * 1024)))
        ->assertForbidden()->assertJson(['error' => 'plan_limit', 'limit' => 'max_file_mb', 'allowed' => 1, 'current' => 2, 'message' => 'Your plan allows files up to 1 MB. Upgrade to add more.']);

    expect(($this->disk)())->toBe([])->and(Attachment::count())->toBe(0);
});

test('with no max_file_mb row, the server ceiling (pm.attachment_max_mb) is a 422, before and after cleaning', function () {
    // The request rule reads the reported size, so a 101 MB upload is turned away before anything is copied.
    ($this->upload)($this->bob, UploadedFile::fake()->create('huge.bin', 101 * 1024))
        ->assertUnprocessable()->assertJsonPath('errors.file.0', 'Files can be at most 100 MB.');

    // The service counts the bytes it stores (MCP sends a temp file, not an upload).
    config(['pm.attachment_max_mb' => 1]);
    expect(fn () => app(AttachmentService::class)->store($this->issue, $this->bob, UploadedFile::fake()->createWithContent('b.bin', random_bytes(2 * 1024 * 1024)), 'b.bin'))
        ->toThrow(ValidationException::class, 'WEB-1: b.bin is 2 MB; files can be at most 1 MB.');
    expect(($this->disk)())->toBe([]);
});

test('storage_mb: 0.9 MB used of 1 MB and a 0.2 MB file is plan_limit storage_mb; the refused file is gone', function () {
    ($this->upload)($this->bob, UploadedFile::fake()->createWithContent('first.bin', random_bytes(943_718)))->assertCreated();
    app(Entitlements::class)->set($this->ws, Entitlement::StorageMb, '1', 'override');

    ($this->upload)($this->bob, UploadedFile::fake()->createWithContent('second.bin', random_bytes(209_716)))
        ->assertForbidden()->assertJson(['error' => 'plan_limit', 'limit' => 'storage_mb', 'allowed' => 1, 'current' => 1, 'message' => 'Your plan allows 1 MB of storage. Upgrade to add more.']);

    expect(($this->disk)())->toHaveCount(1)->and(Attachment::count())->toBe(1);
    // What still fits is taken.
    ($this->upload)($this->bob, UploadedFile::fake()->createWithContent('third.bin', random_bytes(100_000)))->assertCreated();
});

test('storage counts every row until purged: soft-deleted attachments and those of soft-deleted issues', function () {
    $service = app(AttachmentService::class);
    $a = $service->store($this->issue, $this->bob, UploadedFile::fake()->createWithContent('a.bin', str_repeat('a', 1000)), 'a.bin');
    $other = makeIssue($this->project, $this->ann, ['title' => 'Other']);
    $service->store($other, $this->bob, UploadedFile::fake()->createWithContent('b.bin', str_repeat('b', 500)), 'b.bin');
    $a->delete();
    app(IssueService::class)->delete($other, $this->ann);

    expect(app(WorkspaceUsage::class)->storageBytes($this->ws))->toBe(1500);
});

test('6-D2: images we can\'t clean are refused with the fix in the message, and nothing stays', function (string $name, string $bytes) {
    ($this->upload)($this->bob, UploadedFile::fake()->createWithContent($name, $bytes))->assertUnprocessable()
        ->assertJsonPath('errors.file.0', "WEB-1: {$name} can't be uploaded: convert it to JPEG or PNG first (we remove location data from photos and can't for this type).");

    expect(($this->disk)())->toBe([]);
})->with([
    'heic' => ['photo.heic', "\0\0\0\x18ftypheic\0\0\0\0mif1heic".str_repeat("\0", 32)],
    'heif' => ['photo.heif', "\0\0\0\x18ftypmif1\0\0\0\0mif1heic".str_repeat("\0", 32)],
    'avif' => ['photo.avif', "\0\0\0\x1cftypavif\0\0\0\0avifmif1miaf".str_repeat("\0", 32)],
    'tiff' => ['scan.tif', "II*\0\x08\0\0\0".str_repeat("\0", 32)],
    'animated webp' => ['anim.webp', "RIFF\x1a\0\0\0WEBPVP8X\x0a\0\0\0\x02\0\0\0\0\0\0\0\0\0ANIM".str_repeat("\0", 32)],
]);

test('only the uploader (a person) or a project admin may delete, never an agent', function () {
    $a = app(AttachmentService::class)->store($this->issue, $this->bob, UploadedFile::fake()->createWithContent('a.txt', 'x'), 'a.txt');
    $carol = addMember($this->project, User::factory()->create(), ProjectRole::Member);

    expect(Gate::forUser($this->bob)->allows('delete', $a))->toBeTrue()
        ->and(Gate::forUser($this->ann)->allows('delete', $a))->toBeTrue()
        ->and(Gate::forUser($carol)->allows('delete', $a))->toBeFalse()
        ->and(Gate::forUser($this->vic)->allows('delete', $a))->toBeFalse();
    apiAs($this->bob, AgentLevel::Delete);
    expect(Gate::forUser($this->bob)->allows('delete', $a))->toBeFalse();
});

test('6-R5: every leading dot and space goes, however they mix', function () {
    expect(AttachmentService::cleanName('. .env'))->toBe('env')
        ->and(AttachmentService::cleanName(' . . ..hidden name.txt'))->toBe('hidden name.txt')
        ->and(AttachmentService::cleanName(' . . '))->toBe('file');
});

test('6-D2: a HEIF-family file is refused from its ftyp bytes whatever its name and sniffed type', function () {
    // jxl: libmagic here calls it application/octet-stream, as an older libmagic calls HEIC.
    ($this->upload)($this->bob, UploadedFile::fake()->createWithContent('photo.bin', "\0\0\0\x18ftypjxl \0\0\0\0mif1heic".str_repeat("\0", 32)))
        ->assertUnprocessable()
        ->assertJsonPath('errors.file.0', "WEB-1: photo.bin can't be uploaded: convert it to JPEG or PNG first (we remove location data from photos and can't for this type).");

    expect(($this->disk)())->toBe([]);
});

test('6-R4: with a max_file_mb entitlement above the server ceiling, the entitlement is the limit, not the ceiling', function () {
    app(Entitlements::class)->set($this->ws, Entitlement::MaxFileMb, '150', 'override');

    // A reported 120 MB (the fake holds no bytes): past the 100 MB ceiling, inside the plan.
    ($this->upload)($this->bob, UploadedFile::fake()->create('video.mp4', 120 * 1024))->assertCreated();
});

test('an upload over max_file_mb is refused from its raw size before it is copied or cleaned', function () {
    app(Entitlements::class)->set($this->ws, Entitlement::MaxFileMb, '1', 'override');
    $this->mock(ImageCleaner::class)->shouldNotReceive('clean');
    $temp = fn () => count(glob(sys_get_temp_dir().'/pm-upload*'));
    $before = $temp();

    ($this->upload)($this->bob, UploadedFile::fake()->create('big.png', 2 * 1024))
        ->assertForbidden()->assertJson(['error' => 'plan_limit', 'limit' => 'max_file_mb', 'allowed' => 1, 'current' => 2]);

    expect(($this->disk)())->toBe([])->and($temp())->toBe($before)
        ->and(AuditLog::where('action', 'plan_limit.reached')->count())->toBe(1);
});
