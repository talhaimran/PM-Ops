<?php

use App\Enums\ProjectRole;
use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Services\AttachmentService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

// Spec 7.8 / 5.1: the issue page's attachments panel gets signed links and what the viewer may delete, from the server.

beforeEach(function () {
    Storage::fake('attachments');
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->project = makeProject($this->ann, 'WEB');
    $this->bob = addMember($this->project, User::factory()->create(), ProjectRole::Member);
    $this->carol = addMember($this->project, User::factory()->create(), ProjectRole::Member);
    $this->vic = addMember($this->project, User::factory()->create(), ProjectRole::Viewer);
    $this->issue = makeIssue($this->project, $this->ann);
    $this->store = fn (string $name, string $bytes) => app(AttachmentService::class)->store($this->issue, $this->bob, UploadedFile::fake()->createWithContent($name, $bytes), $name);
});

test('the issue page lists non-deleted attachments with signed urls, a thumb only for images, and can_delete per viewer', function () {
    $img = ($this->store)('a.png', imageBytes('png'));
    $txt = ($this->store)('b.txt', 'hello');
    $gone = ($this->store)('c.txt', 'bye');
    app(AttachmentService::class)->delete($gone, $this->bob);

    $check = fn (User $who, bool $bobRow, bool $annRow) => $this->actingAs($who)->get(w('/issues/WEB-1'))->assertInertia(fn (Assert $page) => $page
        ->has('issue.attachments', 2)
        ->where('issue.attachments.0.id', $img->id)
        ->where('issue.attachments.0.url', fn ($url) => str_starts_with($url, '/acme/attachments/'.$img->id.'?') && str_contains($url, 'signature='))
        ->where('issue.attachments.0.thumb', fn ($url) => str_contains($url, 'thumb=1') && str_contains($url, 'signature='))
        ->where('issue.attachments.0.can_delete', $bobRow)
        ->where('issue.attachments.1.id', $txt->id)
        ->where('issue.attachments.1.thumb', null)
        ->where('issue.attachments.1.can_delete', $annRow));

    $check($this->bob, true, true);   // the uploader's own
    $check($this->ann, true, true);   // a project Admin
    $check($this->carol, false, false); // another member
    $check($this->vic, false, false); // a viewer
});

test('a workspace member outside the project is turned away and sees no attachment data', function () {
    ($this->store)('a.png', imageBytes('png'));
    $stranger = User::factory()->create();
    $this->ws->addMember($stranger, WorkspaceRole::Member);
    $stranger->forceFill(['current_workspace_id' => $this->ws->id])->save();

    $this->actingAs($stranger)->get(w('/issues/WEB-1'))->assertRedirect()->assertSessionHasErrors();
});

test('the page costs the same number of queries for one attachment or many, and the peek drawer carries none', function () {
    ($this->store)('a.txt', 'one');
    $queries = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->carol)->get(w('/issues/WEB-1'))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $queries(); // the first request warms caches
    $one = $queries();
    foreach (['b', 'c', 'd', 'e'] as $n) {
        ($this->store)("$n.txt", $n);
    }

    expect($queries())->toBe($one);
    $this->actingAs($this->carol)->get(w('/projects/WEB?issue=WEB-1'))->assertInertia(fn (Assert $page) => $page
        ->where('peek.issue.key', 'WEB-1')->missing('peek.issue.attachments'));
});
