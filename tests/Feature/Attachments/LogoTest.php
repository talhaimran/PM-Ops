<?php

use App\Enums\WorkspaceRole;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\WorkspaceService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;

// Spec 7.0b / 6-D4: a workspace logo, Owners and Admins only, cleaned, 256 px, served to members of that workspace only.

beforeEach(function () {
    Storage::fake('attachments');
    $this->owner = User::factory()->create();
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->member = User::factory()->create();
    $this->ws->addMember($this->member, WorkspaceRole::Member);
    $this->member->forceFill(['current_workspace_id' => $this->ws->id])->save();
    $this->png = fn (int $w = 600, int $h = 300) => UploadedFile::fake()->createWithContent('logo.png', imageBytes('png', $w, $h));
    $this->upload = fn (User $u, $file) => $this->actingAs($u)->post(w('/settings/logo'), ['logo' => $file], ['Accept' => 'text/html']);
});

test('an Owner uploads a logo: cleaned, resized to 256 px, stored under the workspace folder, audited without file details', function () {
    ($this->upload)($this->owner, ($this->png)())->assertRedirect();
    $path = $this->ws->refresh()->logo_path;
    $disk = Storage::disk('attachments');

    expect($path)->toMatch('#^'.$this->ws->id.'/logo/[0-9a-f-]{36}\.webp$#')
        ->and($disk->exists($path))->toBeTrue();
    [$w, $h] = getimagesizefromstring($disk->get($path));
    expect(max($w, $h))->toBe(256)
        ->and(getimagesizefromstring($disk->get($path))['mime'])->toBe('image/webp');
    $row = AuditLog::where('action', 'workspace.updated')->latest('id')->first();
    expect($row->metadata)->toEqual(['before' => ['logo' => null], 'after' => ['logo' => 'changed']])
        ->and(json_encode($row->metadata))->not->toContain('logo.png');
});

test('replacing and removing delete the old file after the change; removing is audited', function () {
    ($this->upload)($this->owner, ($this->png)());
    $first = $this->ws->refresh()->logo_path;
    ($this->upload)($this->owner, ($this->png)(100, 100));
    $second = $this->ws->refresh()->logo_path;
    expect($second)->not->toBe($first)
        ->and(Storage::disk('attachments')->exists($first))->toBeFalse()
        ->and(Storage::disk('attachments')->exists($second))->toBeTrue();

    $this->actingAs($this->owner)->delete(w('/settings/logo'))->assertRedirect();
    expect($this->ws->refresh()->logo_path)->toBeNull()
        ->and(Storage::disk('attachments')->exists($second))->toBeFalse()
        ->and(AuditLog::where('action', 'workspace.updated')->latest('id')->first()->metadata)->toEqual(['before' => ['logo' => 'changed'], 'after' => ['logo' => 'removed']]);
});

test('a Member cannot upload or remove', function () {
    ($this->upload)($this->member, ($this->png)())->assertForbidden();
    $this->actingAs($this->member)->delete(w('/settings/logo'))->assertForbidden();
    expect($this->ws->refresh()->logo_path)->toBeNull();
});

test('only PNG, JPEG and WebP up to 1 MB, judged by the bytes', function () {
    ($this->upload)($this->owner, UploadedFile::fake()->createWithContent('logo.png', imageBytes('gif')))->assertSessionHasErrors('logo');
    ($this->upload)($this->owner, UploadedFile::fake()->createWithContent('logo.png', '<svg xmlns="http://www.w3.org/2000/svg"/>'))->assertSessionHasErrors('logo');
    ($this->upload)($this->owner, UploadedFile::fake()->create('big.png', 1025))->assertSessionHasErrors('logo');
    expect($this->ws->refresh()->logo_path)->toBeNull();
    foreach (['jpeg', 'webp'] as $type) {
        ($this->upload)($this->owner, UploadedFile::fake()->createWithContent("l.$type", imageBytes($type)))->assertSessionHasNoErrors();
    }
    expect($this->ws->refresh()->logo_path)->not->toBeNull();
});

test('the signed link serves the logo to members of that workspace only', function () {
    ($this->upload)($this->owner, ($this->png)());
    $url = fn (string $slug = 'acme') => URL::temporarySignedRoute('workspace.logo', now()->addMinutes(10), ['workspace' => $slug], absolute: false);

    $this->actingAs($this->member)->get($url())->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->get('/acme/logo')->assertForbidden(); // unsigned

    $outsider = User::factory()->create();
    makeWorkspace($outsider, 'other');
    $this->actingAs($outsider)->get($url())->assertNotFound();
    auth()->forgetGuards();
    $this->get($url())->assertRedirect(); // signed, signed out
});

test('the switcher gets a signed logo link for each of the viewer\'s workspaces, null without a logo', function () {
    ($this->upload)($this->owner, ($this->png)());
    $this->actingAs($this->member)->get(w('/dashboard'))->assertInertia(fn (Assert $page) => $page
        ->where('workspace.logo', fn ($u) => str_starts_with($u, '/acme/logo?') && str_contains($u, 'signature='))
        ->where('workspaces.0.logo', fn ($u) => str_contains($u, '/acme/logo?')));
    $other = User::factory()->create();
    makeWorkspace($other, 'plain');
    $this->actingAs($other)->get('/plain/dashboard')->assertInertia(fn (Assert $page) => $page->where('workspace.logo', null));
});

test('a Member gets 403 before the file is looked at', function () {
    ($this->upload)($this->member, UploadedFile::fake()->create('big.png', 5000))->assertForbidden();
});

/** The attachments disk with deletes of $old failing (the real disk throws); everything else passes through. */
function diskFailingToDelete(string $old): void
{
    $fake = Storage::disk('attachments');
    $mock = Mockery::mock($fake)->makePartial();
    $mock->shouldReceive('delete')->andReturnUsing(fn ($paths) => $paths === $old ? throw new RuntimeException('disk gone') : $fake->delete($paths));
    Storage::set('attachments', $mock);
}

test('owner review: a failed delete of the old logo never undoes the new one; it is logged', function () {
    ($this->upload)($this->owner, ($this->png)());
    $old = $this->ws->refresh()->logo_path;
    diskFailingToDelete($old);
    Log::spy();

    ($this->upload)($this->owner, ($this->png)(100, 100))->assertRedirect()->assertSessionHasNoErrors();
    $new = $this->ws->refresh()->logo_path;

    expect($new)->not->toBe($old)->and(Storage::disk('attachments')->exists($new))->toBeTrue();
    Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c) => $m === 'Workspace logo file was not deleted.' && $c['path'] === $old && $c['workspace'] === $this->ws->id)->once();
});

test('owner review: removing the logo with a failing delete still clears it and logs', function () {
    ($this->upload)($this->owner, ($this->png)());
    $old = $this->ws->refresh()->logo_path;
    diskFailingToDelete($old);
    Log::spy();

    $this->actingAs($this->owner)->delete(w('/settings/logo'))->assertRedirect()->assertSessionHasNoErrors();

    expect($this->ws->refresh()->logo_path)->toBeNull();
    Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c) => $m === 'Workspace logo file was not deleted.' && $c['path'] === $old)->once();
});

test('fetching another workspace\'s logo (the switcher does it on every page) changes neither current workspace nor last activity', function () {
    $beta = makeWorkspace($this->owner, 'beta');
    $beta->addMember($this->member, WorkspaceRole::Member);
    ($this->upload)($this->owner, ($this->png)());
    $this->actingAs($this->owner);
    $this->post(w('/settings/logo'), ['logo' => ($this->png)()], ['Accept' => 'text/html']);
    $this->member->forceFill(['current_workspace_id' => $this->ws->id])->save();
    $this->ws->members()->updateExistingPivot($this->member->id, ['last_active_at' => now()]);
    $beta->members()->updateExistingPivot($this->member->id, ['last_active_at' => null]);
    expect($beta->refresh()->logo_path)->not->toBeNull();

    $url = URL::temporarySignedRoute('workspace.logo', now()->addMinutes(10), ['workspace' => 'beta'], absolute: false);
    $this->actingAs($this->member)->get($url)->assertOk()->assertHeader('Content-Type', 'image/webp');

    expect($this->member->refresh()->current_workspace_id)->toBe($this->ws->id)
        ->and($beta->members()->whereKey($this->member->id)->first()->pivot->last_active_at)->toBeNull();
});

test('PR 119 review: a storage write that fails without an exception keeps the old logo and its file', function () {
    ($this->upload)($this->owner, ($this->png)());
    $old = $this->ws->refresh()->logo_path;
    $failing = Mockery::mock(Storage::disk('attachments'))->makePartial();
    $failing->shouldReceive('put')->once()->andReturn(false); // a disk with 'throw' => false, like s3
    Storage::set('attachments', $failing);

    ($this->upload)($this->owner, ($this->png)(100, 100))->assertServerError();

    expect($this->ws->refresh()->logo_path)->toBe($old)
        ->and(Storage::disk('attachments')->allFiles())->toBe([$old])
        ->and(AuditLog::where('action', 'workspace.updated')->count())->toBe(1);
});

test('PR 119 review: when the upload and its cleanup both fail, the first error comes through and the cleanup is logged', function () {
    $failing = Mockery::mock(Storage::disk('attachments'))->makePartial();
    $failing->shouldReceive('put')->andThrow(new RuntimeException('disk full'));
    $failing->shouldReceive('delete')->once()->andThrow(new RuntimeException('disk down'));
    Storage::set('attachments', $failing);
    Log::spy();

    expect(fn () => app(WorkspaceService::class)->setLogo($this->ws, ($this->png)()))->toThrow(RuntimeException::class, 'disk full');

    Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c) => $m === 'Workspace logo file was not deleted.' && $c['exception'] === 'RuntimeException: disk down')->once();
});
