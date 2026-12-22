<?php

use App\Models\Attachment;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

// CVE-2026-149603: an upload object can carry a server path PHP never received as an upload (isValid() is false).
// Every file input must refuse it before reading the path, whatever the Symfony version does.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->web = makeProject($this->ann, 'WEB');
    makeIssue($this->web, $this->ann);
    $this->path = tempnam(sys_get_temp_dir(), 'pm-secret');
    // A valid CSV, so only the upload check can refuse it.
    file_put_contents($this->path, "Title\nSERVER-SECRET\n");
    $this->forged = fn (string $name, string $mime, bool $real = false) => new UploadedFile($this->path, $name, $mime, UPLOAD_ERR_OK, $real);
});

afterEach(fn () => @unlink($this->path));

test('an attachment that is not a real upload is refused on the web and REST', function () {
    $this->actingAs($this->ann)->post(w('/issues/WEB-1/attachments'), ['file' => ($this->forged)('a.txt', 'text/plain')], ['Accept' => 'application/json'])
        ->assertStatus(422)->assertJsonValidationErrors('file')->assertDontSee('SERVER-SECRET');

    app('auth')->forgetGuards();
    apiAs($this->ann);
    $api = fn (bool $real = false) => $this->post('/api/v1/issues/WEB-1/attachments', ['file' => ($this->forged)('a.txt', 'text/plain', $real)], ['Accept' => 'application/json']);
    $api()->assertStatus(422)->assertJsonValidationErrors('file')->assertDontSee('SERVER-SECRET');
    // The idempotency middleware runs before validation: it must not read the path either (a read of the missing file would be a 500).
    $gone = ($this->forged)('a.txt', 'text/plain');
    rename($this->path, "{$this->path}.moved");
    $this->post('/api/v1/issues/WEB-1/attachments', ['file' => $gone], ['Accept' => 'application/json', 'Idempotency-Key' => 'k1'])->assertStatus(422);
    rename("{$this->path}.moved", $this->path);

    expect(Attachment::withTrashed()->count())->toBe(0)
        ->and(Storage::disk(config('pm.attachment_disk'))->allFiles())->toBe([]);
    // The control: the same file as a real upload goes through, so only the upload check refused it.
    $api(real: true)->assertCreated();
});

test('a CSV import that is not a real upload is refused and nothing is kept for the preview', function () {
    $this->actingAs($this->ann)->from(w('/projects/WEB/import'))
        ->post(w('/projects/WEB/import/upload'), ['file' => ($this->forged)('i.csv', 'text/csv')])->assertSessionHasErrors('file');
    $pending = fn () => Cache::get("pm:import:{$this->web->workspace_id}:{$this->ann->id}:{$this->web->id}");
    expect($pending())->toBeNull();

    $this->post(w('/projects/WEB/import/upload'), ['file' => ($this->forged)('i.csv', 'text/csv', true)])->assertSessionHasNoErrors();
    expect($pending())->not->toBeNull();
});

test('a workspace logo that is not a real upload is refused', function () {
    imagepng(imagecreatetruecolor(4, 4), $this->path);
    $this->actingAs($this->ann)->from(w('/settings'))
        ->post(w('/settings/logo'), ['logo' => ($this->forged)('l.png', 'image/png')])->assertSessionHasErrors('logo');

    $files = fn () => Storage::disk(config('pm.attachment_disk'))->allFiles();
    expect($files())->toBe([]);

    $this->post(w('/settings/logo'), ['logo' => ($this->forged)('l.png', 'image/png', true)])->assertSessionHasNoErrors();
    expect($files())->toHaveCount(1);
});
