<?php

use App\Enums\ProjectRole;
use App\Enums\VersionStatus;
use App\Models\AuditLog;
use App\Models\Issue;
use App\Models\User;
use App\Models\Version;
use App\Services\VersionService;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

// 8-R2, 8-R7, 8-R9: the Versions page, the release page and dialog, and the pickers.

beforeEach(function () {
    Queue::fake();
    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    $this->project = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->member = addMember($this->project, User::factory()->create(), ProjectRole::Member);
    $this->viewer = addMember($this->project, User::factory()->create(), ProjectRole::Viewer);
    $this->svc = app(VersionService::class);
    $this->v10 = $this->svc->create($this->project, $this->ann, ['name' => '1.0', 'release_date' => '2026-12-20']);
    $this->v11 = $this->svc->create($this->project, $this->ann, ['name' => '1.1', 'release_date' => '2027-01-10']);
    $this->open = makeIssue($this->project, $this->ann, ['title' => 'Open', 'fix_versions' => ['1.0']]);
    $this->done = makeIssue($this->project, $this->ann, ['title' => 'Finished', 'status' => 'Done', 'fix_versions' => ['1.0']]);
    makeIssue($this->project, $this->ann, ['title' => 'Other', 'fix_versions' => ['1.1']]);
});

test('the versions page lists them by status with counts, read-only for viewers', function () {
    $this->svc->update($this->svc->create($this->project, $this->ann, ['name' => '0.9']), $this->ann, ['status' => 'archived']);

    $this->actingAs($this->viewer)->get(w('/projects/WEB/versions'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('Projects/Versions')
        ->where('can.contribute', false)
        ->has('versions', 3)
        ->where('versions.0', fn ($v) => $v['name'] === '1.0' && $v['status'] === 'unreleased' && $v['issues'] === ['total' => 2, 'open' => 1, 'resolved' => 1, 'done' => 1])
        ->where('versions.2.status', 'archived'));

    $this->actingAs($this->member)->get(w('/projects/WEB/versions'))->assertInertia(fn (Assert $p) => $p->where('can.contribute', true));
});

test('the progress bars count resolution Done only; Won\'t do is resolved, not done', function () {
    makeIssue($this->project, $this->ann, ['title' => 'Dropped', 'status' => 'Done', 'resolution' => 'wont_do', 'fix_versions' => ['1.0']]);

    $counts = ['total' => 3, 'open' => 1, 'resolved' => 2, 'done' => 1];
    $this->actingAs($this->member)->get(w('/projects/WEB/versions'))->assertInertia(fn (Assert $p) => $p->where('versions.0.issues', $counts));
    $this->actingAs($this->member)->get(w("/projects/WEB/versions/{$this->v10->id}"))->assertInertia(fn (Assert $p) => $p
        ->where('version.issues', $counts)->where('summary.resolved', 2));
});

test('members create, edit, archive and restore; viewers cannot', function () {
    $this->actingAs($this->viewer)->post(w('/projects/WEB/versions'), ['name' => '3.0'])->assertForbidden();
    $this->actingAs($this->viewer)->patch(w("/projects/WEB/versions/{$this->v10->id}"), ['name' => 'x'])->assertForbidden();
    $this->actingAs($this->viewer)->post(w("/projects/WEB/versions/{$this->v10->id}/release"), ['confirm' => true])->assertForbidden();
    expect(Version::where('name', '3.0')->exists())->toBeFalse();

    $this->actingAs($this->member)->post(w('/projects/WEB/versions'), ['name' => '3.0', 'start_date' => '2027-01-01'])->assertRedirect();
    $three = Version::where('name', '3.0')->firstOrFail();
    $this->actingAs($this->member)->patch(w("/projects/WEB/versions/{$three->id}"), ['name' => '3.0.1', 'release_date' => '2027-02-01'])->assertRedirect();
    expect($three->fresh())->name->toBe('3.0.1')->and($three->fresh()->release_date->toDateString())->toBe('2027-02-01');

    $this->actingAs($this->member)->patch(w("/projects/WEB/versions/{$three->id}"), ['status' => 'archived'])->assertRedirect();
    expect($three->fresh()->status)->toBe(VersionStatus::Archived);
    $this->actingAs($this->member)->patch(w("/projects/WEB/versions/{$three->id}"), ['status' => 'unreleased'])->assertRedirect();
    expect($three->fresh()->status)->toBe(VersionStatus::Unreleased);

    $this->actingAs($this->member)->post(w('/projects/WEB/versions'), ['name' => '1.0'])->assertSessionHasErrors('name');
    $this->actingAs($this->member)->post(w('/projects/WEB/versions'), ['name' => 'a,b'])->assertSessionHasErrors('name');
});

test('a version of another project is not found through this project', function () {
    $other = $this->svc->create($this->ops, $this->ann, ['name' => 'ops-1']);

    $this->actingAs($this->ann)->get(w("/projects/WEB/versions/{$other->id}"))->assertNotFound();
    $this->actingAs($this->ann)->patch(w("/projects/WEB/versions/{$other->id}"), ['name' => 'x'])->assertNotFound();
    $this->actingAs($this->ann)->post(w("/projects/WEB/versions/{$other->id}/release"), ['confirm' => true])->assertNotFound();
});

test('the release page matches the summary and lists only this version\'s issues', function () {
    $this->actingAs($this->viewer)->get(w("/projects/WEB/versions/{$this->v10->id}"))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('Projects/Release')
        ->where('can.contribute', false)
        ->where('version.name', '1.0')
        ->where('summary.open', 1)->where('summary.resolved', 1)
        ->where('summary.categories', ['todo' => 1, 'in_progress' => 0, 'done' => 1])
        ->where('summary.warnings.0.code', 'open_issues')
        ->where('summary.suggested_target', '1.1')->where('summary.targets', ['1.1'])
        ->has('issues.data', 2)
        ->where('issues.data', fn ($rows) => collect($rows)->pluck('title')->sort()->values()->all() === ['Finished', 'Open']));
});

test('a released version has no release preview targets', function () {
    $this->svc->release($this->v10, $this->ann, ['move_open_issues_to' => 'none', 'confirm' => true]);

    $this->actingAs($this->ann)->get(w("/projects/WEB/versions/{$this->v10->id}"))->assertInertia(fn (Assert $p) => $p
        ->where('version.status', 'released')->missing('summary.targets'));
});

test('release without confirm only previews; with confirm it moves open issues', function () {
    $this->actingAs($this->member)->post(w("/projects/WEB/versions/{$this->v10->id}/release"), ['move_open_issues_to' => '1.1'])->assertRedirect();
    expect($this->v10->fresh()->status)->toBe(VersionStatus::Unreleased)->and($this->open->fresh()->fixVersions->pluck('name')->all())->toBe(['1.0']);

    $this->actingAs($this->member)->post(w("/projects/WEB/versions/{$this->v10->id}/release"), ['move_open_issues_to' => '1.1', 'release_date' => '2026-12-21', 'confirm' => true])
        ->assertRedirect()->assertSessionHas('warning', '1.0 released. 1 open issue moved to 1.1.');

    expect($this->v10->fresh()->status)->toBe(VersionStatus::Released)->and($this->v10->fresh()->release_date->toDateString())->toBe('2026-12-21')
        ->and($this->open->fresh()->fixVersions->pluck('name')->all())->toBe(['1.1'])
        ->and($this->done->fresh()->fixVersions->pluck('name')->all())->toBe(['1.0'])
        ->and(AuditLog::where('action', 'version.released')->count())->toBe(1);
});

test('a refused release returns the error on move_open_issues_to with the input kept, and changes nothing', function () {
    $this->actingAs($this->member)->post(w("/projects/WEB/versions/{$this->v10->id}/release"), ['move_open_issues_to' => 'nope', 'confirm' => true])
        ->assertSessionHasErrors('move_open_issues_to')->assertSessionHasInput('move_open_issues_to', 'nope');
    expect($this->v10->fresh()->status)->toBe(VersionStatus::Unreleased);
});

test('pickers list unreleased then released, never archived; an issue keeps its archived version', function () {
    $this->svc->release($this->v10, $this->ann, ['move_open_issues_to' => 'none', 'confirm' => true]);
    $this->svc->update($this->v11, $this->ann, ['status' => 'archived']);
    $this->svc->create($this->project, $this->ann, ['name' => '2.0']);

    $this->actingAs($this->member)->get(w("/issues/{$this->open->key}"))->assertInertia(fn (Assert $p) => $p
        ->where('options.versions', [['name' => '2.0', 'status' => 'unreleased'], ['name' => '1.0', 'status' => 'released']])
        ->where('issue.fix_versions', ['1.0']));

    $other = Issue::where('title', 'Other')->firstOrFail();
    $this->actingAs($this->member)->get(w("/issues/{$other->key}"))->assertInertia(fn (Assert $p) => $p->where('issue.fix_versions', ['1.1']));
});

test('an issue edit sets fix and affects versions and its Undo restores them', function () {
    $this->actingAs($this->member)->patch(w("/issues/{$this->open->key}"), ['fix_versions' => ['1.0', '1.1'], 'affects_versions' => ['1.0'], 'version' => $this->open->version])
        ->assertRedirect()->assertSessionHas('undo');

    expect($this->open->fresh()->fixVersions->pluck('name')->sort()->values()->all())->toBe(['1.0', '1.1'])
        ->and($this->open->fresh()->affectsVersions->pluck('name')->all())->toBe(['1.0']);

    // Send the toast's Undo back as the Toaster does: both lists return to what they were.
    $undo = session('undo');
    $this->actingAs($this->member)->call(strtoupper($undo['method']), $undo['url'], $undo['data'])->assertSessionHasNoErrors()->assertRedirect();
    $issue = $this->open->fresh();
    expect($issue->fixVersions->pluck('name')->all())->toBe(['1.0'])
        ->and($issue->affectsVersions->pluck('name')->all())->toBe([]);
});
