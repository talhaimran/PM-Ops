<?php

use App\Enums\ProjectRole;
use App\Enums\WorkspaceRole;
use App\Models\Attachment;
use App\Models\User;
use App\Services\AttachmentService;
use App\Services\IssueService;
use App\Services\MembershipService;
use App\Services\ProjectService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

// Spec 7.8 (6-R6, 6-R9; Review Focus 1 and 2 on the web): every byte goes out through the app, after an access check,
// typed from the bytes, active content as a download.

beforeEach(function () {
    Storage::fake('attachments');
    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->project = makeProject($this->ann, 'WEB');
    $this->bob = addMember($this->project, User::factory()->create(['email' => 'bob@example.com']), ProjectRole::Member);
    $this->vic = addMember($this->project, User::factory()->create(['email' => 'vic@example.com']), ProjectRole::Viewer);
    $this->issue = makeIssue($this->project, $this->ann);
    $this->store = fn (string $name, string $bytes) => app(AttachmentService::class)->store($this->issue, $this->bob, UploadedFile::fake()->createWithContent($name, $bytes), $name);
    $this->url = fn (Attachment $a, bool $thumb = false) => app(AttachmentService::class)->url($a, $thumb);
});

function assertFileHeaders($response, string $type, string $disposition, bool $sandbox = true): void
{
    expect($response->headers->get('Content-Type'))->toBe($type)
        ->and($response->headers->get('Content-Disposition'))->toStartWith($disposition)
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Cache-Control'))->toBe('max-age=600, private')
        ->and($response->headers->get('Cross-Origin-Resource-Policy'))->toBe('same-origin')
        ->and($response->headers->get('Content-Security-Policy'))->toBe($sandbox ? "default-src 'none'; sandbox" : "default-src 'none'");
}

test('6-R6: the inline allowlist is served inline with its sniffed type; everything else is an octet-stream download', function (string $name, string $bytes, string $type, bool $inline) {
    $a = ($this->store)($name, $bytes);
    $response = $this->actingAs($this->vic)->get(($this->url)($a))->assertOk();

    assertFileHeaders($response, $inline ? $type : 'application/octet-stream', $inline ? 'inline' : 'attachment', $type !== 'application/pdf');
    expect($a->mime)->toBe($type);
})->with([
    'jpeg' => ['a.jpg', imageBytes('jpeg'), 'image/jpeg', true],
    'png' => ['a.png', imageBytes('png'), 'image/png', true],
    'gif' => ['a.gif', imageBytes('gif'), 'image/gif', true],
    'webp' => ['a.webp', imageBytes('webp'), 'image/webp', true],
    'mp4' => ['a.mp4', "\0\0\0\x18ftypmp42\0\0\0\0mp42isom".str_repeat("\0", 64), 'video/mp4', true],
    'webm' => ['a.webm', "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04\x42\xF3\x81\x08\x42\x82\x84webm\x42\x87\x81\x04\x42\x85\x81\x02", 'video/webm', true],
    'pdf' => ['a.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n", 'application/pdf', true],
    'bmp' => ['a.bmp', imageBytes('bmp'), 'image/bmp', false],
    'text' => ['a.txt', 'hello', 'text/plain', false],
]);

test('Review Focus 1: hostile files are stored under a uuid, typed from their bytes and served as downloads', function () {
    $svg = ($this->store)('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    $html = ($this->store)('photo.png', '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>');
    $polyglot = ($this->store)('cat.jpg', imageBytes('jpeg').'<html><script>alert(document.cookie)</script></html>');
    $env = ($this->store)('../../.env', 'APP_KEY=x');
    $crlf = ($this->store)("a\"\r\nX-Evil: 1.pdf", 'x');
    $rlo = ($this->store)("photo\u{202E}gnp.exe", 'MZ');
    $empty = ($this->store)('empty.txt', '');

    foreach ([$svg, $html, $polyglot, $env, $crlf, $rlo, $empty] as $a) {
        expect($a->path)->toMatch("#^{$this->ws->id}/{$this->project->id}/[0-9a-f-]{36}$#");
    }
    expect([$svg->mime, $html->mime, $polyglot->mime, $empty->mime])->toBe(['image/svg+xml', 'text/html', 'image/jpeg', 'application/x-empty'])
        ->and([$env->name, $crlf->name, $rlo->name, $empty->size])->toBe(['env', 'a"X-Evil: 1.pdf', 'photognp.exe', 0])
        // The polyglot was re-encoded by GD: the HTML is gone.
        ->and(Storage::disk('attachments')->get($polyglot->path))->not->toContain('<script');

    foreach ([$svg, $html, $env, $rlo, $empty] as $a) {
        assertFileHeaders($this->actingAs($this->bob)->get(($this->url)($a))->assertOk(), 'application/octet-stream', 'attachment');
    }
    assertFileHeaders($this->get(($this->url)($polyglot))->assertOk(), 'image/jpeg', 'inline');

    $response = $this->get(($this->url)($crlf))->assertOk();
    expect($response->headers->has('X-Evil'))->toBeFalse()
        ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename="a\"X-Evil: 1.pdf"');
});

test('a video answers a Range request with 206, so it can seek', function () {
    $a = ($this->store)('clip.mp4', "\0\0\0\x18ftypmp42\0\0\0\0mp42isom".str_repeat("\1", 1000));

    $response = $this->actingAs($this->bob)->get(($this->url)($a), ['Range' => 'bytes=0-99'])->assertStatus(206);
    expect($response->headers->get('Content-Range'))->toBe('bytes 0-99/1024')->and($response->headers->get('Content-Length'))->toBe('100');
});

test('?thumb=1 serves the WebP thumbnail; a file without one is a 404', function () {
    $image = ($this->store)('a.png', imageBytes('png', 1200, 600));
    $text = ($this->store)('a.txt', 'x');

    $response = $this->actingAs($this->bob)->get(($this->url)($image, true))->assertOk();
    expect($response->headers->get('Content-Type'))->toBe('image/webp')
        ->and(getimagesizefromstring(Storage::disk('attachments')->get($image->thumb_path))[0])->toBe(480);
    $this->get(($this->url)($text, true))->assertNotFound();
});

test('Review Focus 2 (web): access is checked again at download time', function () {
    $a = ($this->store)('a.txt', 'secret');
    $url = ($this->url)($a);

    // No signature, a tampered one, a signed URL reused for the thumbnail: 403.
    $this->actingAs($this->bob)->get(w("/attachments/{$a->id}"))->assertForbidden();
    $this->get(str_replace('signature=', 'signature=0', $url))->assertForbidden();
    $this->get($url.'&thumb=1')->assertForbidden();

    // A Viewer reads it; so does a reader of an archived project (5-R3).
    $this->actingAs($this->vic)->get($url)->assertOk();
    app(ProjectService::class)->archive($this->project, $this->ann);
    $this->get($url)->assertOk();
    app(ProjectService::class)->restore($this->project->fresh(), $this->ann);

    // Someone outside the project, even with the link: 404.
    $stranger = User::factory()->create();
    $this->ws->addMember($stranger, WorkspaceRole::Member);
    $this->actingAs($stranger)->get($url)->assertNotFound();

    // Removed from the project after the link was made.
    app(MembershipService::class)->remove($this->project, $this->vic);
    $this->actingAs($this->vic)->get($url)->assertNotFound();

    // The issue deleted, then the attachment deleted.
    app(IssueService::class)->delete($this->issue, $this->ann);
    $this->actingAs($this->bob)->get($url)->assertNotFound();
    app(IssueService::class)->restore($this->issue->fresh(), $this->ann);
    $this->get($url)->assertOk();
    $a->delete();
    $this->get($url)->assertNotFound();

    // The link outlives its 10 minutes: 403.
    $b = ($this->store)('b.txt', 'x');
    $late = ($this->url)($b);
    $this->travel(11)->minutes();
    $this->get($late)->assertForbidden();
});

test('a member of another workspace gets 404, even with a link signed for that workspace\'s own prefix', function () {
    $a = ($this->store)('a.txt', 'secret');
    $url = ($this->url)($a);
    $eve = User::factory()->create();
    $other = makeWorkspace($eve, 'other');
    makeProject($eve, 'WEB');

    $this->actingAs($eve)->get($url)->assertNotFound();
    $this->actingAs($eve)->get(str_replace('/acme/', '/other/', $url))->assertForbidden();
    $signed = URL::temporarySignedRoute('attachments.show', now()->addMinutes(10), ['workspace' => $other->slug, 'attachment' => $a->id], absolute: false);
    $this->actingAs($eve)->get($signed)->assertNotFound();
});

test('a name with no ASCII spelling still downloads, with a "file" fallback and the UTF-8 name', function (string $name, string $fallback) {
    $a = ($this->store)($name, 'x');

    $response = $this->actingAs($this->bob)->get(($this->url)($a))->assertOk();
    expect($response->headers->get('Content-Disposition'))->toBe("attachment; filename={$fallback}; filename*=utf-8''".rawurlencode($name));
})->with([
    'cjk' => ['照片', 'file'],
    'emoji with extension' => ['📄.pdf', 'file.pdf'],
    'only emoji' => ['😀😀', 'file'],
]);
