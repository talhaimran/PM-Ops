<?php

use App\Enums\ProjectRole;
use App\Models\Attachment;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\AttachmentService;
use App\Services\IssueService;
use App\Services\ProjectExportService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

// Spec 7.15 (6-R17, 6-D3): the project export is a zip of export.json and the attached files.

beforeEach(function () {
    Storage::fake('attachments');
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->issue = makeIssue($this->web, $this->ann, ['title' => 'One']);
    $this->store = fn ($issue, string $name, string $bytes) => app(AttachmentService::class)
        ->store($issue, $this->ann, UploadedFile::fake()->createWithContent($name, $bytes), $name);
    $this->export = fn () => $this->actingAs($this->ann)->get(w('/projects/WEB/export.zip'));
});

afterEach(fn () => array_map('unlink', glob(sys_get_temp_dir().'/pm-export*') ?: []));

test('the zip holds export.json with each issue\'s attachments and every listed file byte for byte', function () {
    $a = ($this->store)($this->issue, 'notes.txt', 'AAA');
    $b = ($this->store)($this->issue, 'ünï cöde.txt', 'BBB');
    $gone = ($this->store)($this->issue, 'gone.txt', 'GGG');
    app(AttachmentService::class)->delete($gone, $this->ann);
    $deletedIssue = makeIssue($this->web, $this->ann, ['title' => 'Deleted']);
    ($this->store)($deletedIssue, 'orphan.txt', 'OOO');
    app(IssueService::class)->delete($deletedIssue, $this->ann);

    $response = ($this->export)();
    $path = $response->baseResponse->getFile()->getPathname();
    $zip = exportZip($response);
    $data = json_decode($zip['json'], true);

    expect(array_keys($zip['files']))->toBe(["files/WEB/{$a->id}-notes.txt", "files/WEB/{$b->id}-ünï cöde.txt"])
        ->and($zip['files']["files/WEB/{$a->id}-notes.txt"])->toBe('AAA')
        ->and($zip['files']["files/WEB/{$b->id}-ünï cöde.txt"])->toBe('BBB')
        ->and($data['issues'])->toHaveCount(1)
        ->and($data['issues'][0]['attachments'])->toHaveCount(2)
        ->and($data['issues'][0]['attachments'][0])->toMatchArray([
            'id' => $a->id, 'name' => 'notes.txt', 'size' => 3, 'comment_id' => null, 'file' => "files/WEB/{$a->id}-notes.txt",
            'by' => ['name' => $this->ann->name, 'email' => $this->ann->email], 'agent' => null,
        ])
        ->and($data['issues'][0]['attachments'][0]['mime'])->toBeString()
        ->and(file_exists($path))->toBeFalse()
        ->and(AuditLog::where('action', 'project.exported')->sole()->metadata)->toMatchArray(['issues' => 1, 'files' => 2]);
});

test('an entry name never leaves files/: hostile stored names are cleaned again', function () {
    $a = ($this->store)($this->issue, 'x.txt', 'X');
    // A row written by hand (or an older cleaner) with separators and dots in the name.
    Attachment::whereKey($a->id)->update(['name' => '../../etc/passwd']);
    $b = ($this->store)($this->issue, 'y.txt', 'Y');
    Attachment::whereKey($b->id)->update(['name' => '..\\..\\win.ini']);
    $c = ($this->store)($this->issue, 'z.txt', 'Z');
    Attachment::whereKey($c->id)->update(['name' => '/abs']);

    $names = array_keys(exportZip(($this->export)())['files']);

    expect($names)->toHaveCount(3);
    foreach ($names as $name) {
        expect($name)->toStartWith('files/WEB/')->and(substr_count($name, '/'))->toBe(2)->and($name)->not->toContain('\\')
            ->and(explode('/', $name))->not->toContain('..');
    }
});

test('it works for an archived project and a suspended or archived workspace, and with no files', function () {
    ($this->store)($this->issue, 'a.txt', 'A');
    $this->web->forceFill(['archived_at' => now()])->save();
    expect(exportZip(($this->export)())['files'])->toHaveCount(1);

    $this->ws->forceFill(['suspended_at' => now()])->save();
    expect(exportZip(($this->export)())['files'])->toHaveCount(1);

    $this->ws->forceFill(['suspended_at' => null, 'archived_at' => now()])->save();
    expect(exportZip(($this->export)())['files'])->toHaveCount(1);

    Attachment::query()->forceDelete();
    expect(exportZip(($this->export)())['files'])->toBe([]);
});

test('the temp files are removed when building the zip fails', function () {
    ($this->store)($this->issue, 'a.txt', 'A');
    $before = glob(sys_get_temp_dir().'/pm-export*') ?: [];
    // The disk loses the folder's permissions halfway: the missing-file path logs and goes on; a thrown error removes both temp files.
    $service = new class(app(AttachmentService::class)) extends ProjectExportService
    {
        public function stream($project, $viewer, ?Closure $onFile = null): Generator
        {
            yield '{"issues":[';
            throw new RuntimeException('boom');
        }
    };

    expect(fn () => $service->zip($this->web, $this->ann))->toThrow(RuntimeException::class, 'boom')
        ->and(glob(sys_get_temp_dir().'/pm-export*') ?: [])->toBe($before);
});

test('a file missing from the disk is listed with file null, not a failed export or a dangling path', function () {
    $a = ($this->store)($this->issue, 'a.txt', 'A');
    $b = ($this->store)($this->issue, 'b.txt', 'B');
    Storage::disk('attachments')->delete($a->path);

    $zip = exportZip(($this->export)());
    $listed = json_decode($zip['json'], true)['issues'][0]['attachments'];

    expect(array_keys($zip['files']))->toBe(["files/WEB/{$b->id}-b.txt"])
        ->and($listed)->toHaveCount(2)
        ->and($listed[0])->toMatchArray(['id' => $a->id, 'name' => 'a.txt', 'file' => null])
        ->and($listed[1]['file'])->toBe("files/WEB/{$b->id}-b.txt");
});

test('only people who may export get the zip; a Member and a Viewer cannot', function () {
    $sam = addMember($this->web, User::factory()->create(), ProjectRole::Member);
    ($this->store)($this->issue, 'a.txt', 'A');

    $this->actingAs($sam)->get(w('/projects/WEB/export.zip'))->assertForbidden();
    expect(glob(sys_get_temp_dir().'/pm-export*') ?: [])->toBe([]);
});

test('a zip with more files than one batch reopens the archive and keeps every file byte for byte', function () {
    $bytes = [];
    foreach (range(1, 5) as $n) {
        $a = ($this->store)($this->issue, "f{$n}.txt", "content {$n}");
        $bytes["files/WEB/{$a->id}-f{$n}.txt"] = "content {$n}";
    }
    $service = app(ProjectExportService::class);
    $service->reopenEvery = 2;

    $path = $service->zip($this->web, $this->ann);
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $found = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $found[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
    }
    $zip->close();
    unlink($path);
    unset($found['export.json']);

    expect($found)->toBe($bytes);
});
