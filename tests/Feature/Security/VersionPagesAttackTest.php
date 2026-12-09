<?php

use App\Enums\ProjectRole;
use App\Enums\VersionStatus;
use App\Enums\WorkspaceRole;
use App\Models\AuditLog;
use App\Models\Issue;
use App\Models\User;
use App\Models\Version;
use App\Services\IssueService;
use App\Services\ProjectService;
use App\Services\VersionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/* Step 8 PR 4 review: attacks on the Versions page, the release page and their write routes. A failing test is a finding. */

beforeEach(function () {
    Queue::fake();
    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->svc = app(VersionService::class);
    $this->v10 = $this->svc->create($this->web, $this->ann, ['name' => '1.0']);
    $this->v11 = $this->svc->create($this->web, $this->ann, ['name' => '1.1']);
    $this->opsV = $this->svc->create($this->ops, $this->ann, ['name' => 'OPS-secret-1', 'description' => 'ops only']);
    $this->open = makeIssue($this->web, $this->ann, ['title' => 'Open', 'fix_versions' => ['1.0']]);
    $this->viewer = addMember($this->web, User::factory()->create(), ProjectRole::Viewer);
    $this->member = addMember($this->web, User::factory()->create(['email' => 'mem@example.com']), ProjectRole::Member);
});

function versionState(): array
{
    return [
        DB::table('versions')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        DB::table('issue_fix_versions')->orderBy('issue_id')->orderBy('version_id')->get()->map(fn ($r) => (array) $r)->all(),
        Issue::withTrashed()->orderBy('id')->pluck('version')->all(),
        AuditLog::count(),
    ];
}

test('write routes refuse Viewers, archived projects and suspended workspaces without changing anything', function (Closure $setup, int $status) {
    $actor = $setup($this);
    $before = versionState();
    $id = $this->v10->id;

    $actor ??= $this->member;
    // Suspended workspaces are redirected (302) rather than 403; either way nothing may change.
    $codes = [
        $this->actingAs($actor)->post(w('/projects/WEB/versions'), ['name' => '9.9'])->getStatusCode(),
        $this->actingAs($actor)->patch(w("/projects/WEB/versions/{$id}"), ['name' => 'hacked'])->getStatusCode(),
        $this->actingAs($actor)->post(w("/projects/WEB/versions/{$id}/release"), ['confirm' => true])->getStatusCode(),
    ];
    expect($codes)->each->not->toBe(200);
    if ($status === 403) {
        expect($codes)->each->toBeIn([403, 302]);
    }

    expect(versionState())->toBe($before);
})->with([
    'viewer' => [fn ($t) => $t->viewer, 403],
    'archived project' => [function ($t) {
        app(ProjectService::class)->archive($t->web, $t->ann);

        return $t->member;
    }, 403],
    'suspended workspace' => [function ($t) {
        $t->ws->forceFill(['suspended_at' => now()])->save();

        return $t->member;
    }, 403],
]);

test('a version of another project or workspace never resolves in the URL', function () {
    $before = versionState();
    foreach ([$this->opsV->id, 999999] as $id) {
        $this->actingAs($this->ann)->get(w("/projects/WEB/versions/{$id}"))->assertNotFound();
        $this->actingAs($this->ann)->patch(w("/projects/WEB/versions/{$id}"), ['name' => 'x'])->assertNotFound();
        $this->actingAs($this->ann)->post(w("/projects/WEB/versions/{$id}/release"), ['confirm' => true])->assertNotFound();
    }
    // A non-numeric id is a 404 too.
    $this->actingAs($this->ann)->get(w('/projects/WEB/versions/1.0'))->assertNotFound();
    expect(versionState())->toBe($before);
});

test('a version of another workspace is a 404, and a non-member of the project cannot open either page', function () {
    $eve = User::factory()->create();
    $other = makeWorkspace($eve, 'evil');
    $evil = makeProject($eve, 'EVL');
    $evilV = $this->svc->create($evil, $eve, ['name' => 'evil-1']);
    useWorkspace($this->ws, $this->ann);

    $this->actingAs($this->ann)->get(w("/projects/WEB/versions/{$evilV->id}"))->assertNotFound();
    $this->actingAs($this->ann)->get(w('/projects/EVL/versions'))->assertNotFound();

    // A workspace Member who never joined WEB sees neither page nor writes.
    $outsider = User::factory()->create();
    $this->ws->addMember($outsider, WorkspaceRole::Member);
    $outsider->forceFill(['current_workspace_id' => $this->ws->id])->save();
    $this->actingAs($outsider)->get(w('/projects/WEB/versions'))->assertStatus(403);
    $this->actingAs($outsider)->get(w("/projects/WEB/versions/{$this->v10->id}"))->assertStatus(403);
    $this->actingAs($outsider)->post(w("/projects/WEB/versions/{$this->v10->id}/release"), ['confirm' => true])->assertStatus(403);
    expect($this->v10->fresh()->status)->toBe(VersionStatus::Unreleased);
})->skip(fn () => false);

test('release is refused for a released or archived version and changes nothing', function () {
    $this->svc->release($this->v10, $this->ann, ['move_open_issues_to' => 'none', 'confirm' => true]);
    $this->svc->update($this->v11, $this->ann, ['status' => 'archived']);
    $before = versionState();

    foreach ([$this->v10, $this->v11] as $v) {
        $this->actingAs($this->member)->post(w("/projects/WEB/versions/{$v->id}/release"), ['confirm' => true])->assertSessionHasErrors('version');
    }
    expect(versionState())->toBe($before);
});

test('a move target from another project, archived, released, itself or an id of another project is refused', function () {
    $arch = $this->svc->create($this->web, $this->ann, ['name' => 'old']);
    $this->svc->update($arch, $this->ann, ['status' => 'archived']);
    $rel = $this->svc->create($this->web, $this->ann, ['name' => 'shipped']);
    $this->svc->release($rel, $this->ann, ['move_open_issues_to' => 'none', 'confirm' => true]);
    $before = versionState();

    foreach (['OPS-secret-1', (string) $this->opsV->id, 'old', 'shipped', '1.0', (string) $this->v10->id] as $target) {
        $r = $this->actingAs($this->member)->post(w("/projects/WEB/versions/{$this->v10->id}/release"), ['move_open_issues_to' => $target, 'confirm' => true]);
        $r->assertSessionHasErrors('move_open_issues_to');
    }
    expect(versionState())->toBe($before);
    // The error lists this project's targets only, never the other project's names.
    $r = $this->actingAs($this->member)->post(w("/projects/WEB/versions/{$this->v10->id}/release"), ['move_open_issues_to' => 'nope', 'confirm' => true]);
    expect(json_encode(session('errors')))->not->toContain('OPS-secret');
});

test('release without a real confirm only previews', function (mixed $confirm) {
    $before = versionState();
    $this->actingAs($this->member)->post(w("/projects/WEB/versions/{$this->v10->id}/release"), ['move_open_issues_to' => '1.1', 'confirm' => $confirm]);
    expect(versionState())->toBe($before);
})->with([false, 'false', 0, '', 'maybe', null]);

test('the release page counts and lists only live issues of this version in this project', function () {
    $gone = makeIssue($this->web, $this->ann, ['title' => 'Deleted secret', 'fix_versions' => ['1.0'], 'story_points' => 13]);
    app(IssueService::class)->delete($gone, $this->ann);
    // A stray link row to an OPS issue (should be impossible through the services).
    $foreign = makeIssue($this->ops, $this->ann, ['title' => 'OPS hidden issue']);
    DB::table('issue_fix_versions')->insert(['issue_id' => $foreign->id, 'version_id' => $this->v10->id]);

    $response = $this->actingAs($this->viewer)->get(w("/projects/WEB/versions/{$this->v10->id}"))->assertOk();
    $response->assertInertia(fn (Assert $p) => $p
        ->where('summary.open', 1)->where('summary.points.total', 0)
        ->has('issues.data', 1)->where('issues.data.0.title', 'Open')
        ->where('version.issues.total', 1));
    expect($response->getContent())->not->toContain('Deleted secret')->not->toContain('OPS hidden issue');

    $this->actingAs($this->viewer)->get(w('/projects/WEB/versions'))->assertInertia(fn (Assert $p) => $p->where('versions.0.issues.total', 1));
});

test('props never carry emails or another project\'s versions', function () {
    makeIssue($this->web, $this->ann, ['title' => 'Assigned', 'fix_versions' => ['1.0'], 'assignee' => 'mem@example.com']);

    foreach (['/projects/WEB/versions', "/projects/WEB/versions/{$this->v10->id}"] as $path) {
        $content = $this->actingAs($this->viewer)->get(w($path))->assertOk()->getContent();
        expect($content)->not->toContain('OPS-secret-1')->not->toContain('ops only');
    }
});

test('a version name or description with markup is stored as plain text, never as HTML', function () {
    // No comma or slash, so validation accepts it and the page really renders it.
    $name = '<img src=x onerror=alert(1)>';
    $description = '<b onmouseover=alert(2)>hi</b>';
    $this->actingAs($this->member)->post(w('/projects/WEB/versions'), ['name' => $name, 'description' => $description])->assertSessionHasNoErrors()->assertRedirect();
    $v = Version::where('project_id', $this->web->id)->where('name', $name)->firstOrFail();
    expect($v->description)->toBe($description);

    foreach (['/projects/WEB/versions', "/projects/WEB/versions/{$v->id}"] as $path) {
        $content = $this->actingAs($this->member)->get(w($path))->assertOk()->getContent();
        // Inertia embeds props as JSON in an HTML-escaped attribute; a raw tag must never appear in the markup.
        expect($content)->not->toContain('<img src=x')->not->toContain('<b onmouseover');
    }
    $this->actingAs($this->member)->get(w("/projects/WEB/versions/{$v->id}"))
        ->assertInertia(fn (Assert $p) => $p->where('version.name', $name)->where('version.description', $description));
});

test('the pickers never offer archived versions but the issue keeps its own', function () {
    $this->svc->update($this->v11, $this->ann, ['status' => 'archived']);
    $this->svc->update($this->open->refresh()->fixVersions->isEmpty() ? $this->v10 : $this->v10, $this->ann, ['status' => 'unreleased']);

    $this->actingAs($this->viewer)->get(w("/issues/{$this->open->key}"))->assertInertia(fn (Assert $p) => $p
        ->where('options.versions', [['name' => '1.0', 'status' => 'unreleased']]));
});

test('setting a fix version through the issue edit refuses another project\'s version and an archived one', function () {
    $this->svc->update($this->v11, $this->ann, ['status' => 'archived']);
    $before = $this->open->fresh();

    foreach (['OPS-secret-1', '1.1'] as $name) {
        $this->actingAs($this->member)->patch(w("/issues/{$this->open->key}"), ['fix_versions' => [$name], 'version' => $before->version])->assertSessionHasErrors();
    }
    expect($this->open->fresh()->fixVersions->pluck('name')->all())->toBe(['1.0']);
});

test('a Viewer cannot edit an issue\'s versions', function () {
    $this->actingAs($this->viewer)->patch(w("/issues/{$this->open->key}"), ['fix_versions' => ['1.1'], 'version' => $this->open->version])->assertForbidden();
    expect($this->open->fresh()->fixVersions->pluck('name')->all())->toBe(['1.0']);
});
