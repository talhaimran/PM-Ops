<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\CreateVersion;
use App\Mcp\Tools\ListVersions;
use App\Mcp\Tools\UpdateVersion;
use App\Models\User;
use App\Models\Version;
use App\Services\IssueService;
use App\Services\ProjectService;
use App\Services\VersionService;

// 8-R2, 8-R6, 8-R12: version CRUD on REST and MCP.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->project = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->svc = app(VersionService::class);
});

test('create, list, show and update over REST', function () {
    apiAs($this->ann);

    $this->postJson('/api/v1/projects/WEB/versions', ['name' => '1.0', 'release_date' => '2026-06-01'])
        ->assertCreated()->assertJsonPath('data.name', '1.0')->assertJsonPath('data.status', 'unreleased')
        ->assertJsonPath('data.issues', ['total' => 0, 'open' => 0, 'resolved' => 0, 'done' => 0]);
    $this->postJson('/api/v1/projects/WEB/versions', ['name' => '1.1']);
    $this->postJson('/api/v1/projects/OPS/versions', ['name' => '9.9']);

    $this->getJson('/api/v1/projects/WEB/versions')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/projects/WEB/versions/1.0')->assertOk()->assertJsonPath('data.release_date', '2026-06-01');
    $this->patchJson('/api/v1/projects/WEB/versions/1.0', ['name' => '1.0.0', 'description' => 'GA'])->assertOk()->assertJsonPath('data.name', '1.0.0');
    $this->patchJson('/api/v1/projects/WEB/versions/1.0.0', ['status' => 'archived'])->assertOk()->assertJsonPath('data.status', 'archived');
    $this->getJson('/api/v1/projects/WEB/versions')->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/projects/WEB/versions?status=archived')->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', '1.0.0');
    $this->patchJson('/api/v1/projects/WEB/versions/1.1', ['status' => 'released'])->assertUnprocessable();
});

test('validation and 404s list this project\'s versions only', function () {
    apiAs($this->ann);
    $this->postJson('/api/v1/projects/WEB/versions', ['name' => '1.0'])->assertCreated();
    $other = $this->svc->create($this->ops, $this->ann, ['name' => '9.9']);

    $this->postJson('/api/v1/projects/WEB/versions', ['name' => 'a,b'])->assertUnprocessable()->assertJsonValidationErrors('name');
    $this->postJson('/api/v1/projects/WEB/versions', ['name' => 'x', 'start_date' => '2026-02-02', 'release_date' => '2026-01-01'])->assertUnprocessable();
    $this->postJson('/api/v1/projects/WEB/versions', ['name' => '1.0'])->assertUnprocessable();
    $this->getJson("/api/v1/projects/WEB/versions/{$other->id}")->assertNotFound()->assertJsonPath('errors.version.0', fn ($m) => str_contains($m, '1.0') && ! str_contains($m, '9.9'));
    $this->patchJson('/api/v1/projects/WEB/versions/9.9', ['name' => 'z'])->assertNotFound();
});

test('issue counts follow the fix versions and the viewer sees only live issues', function () {
    apiAs($this->ann);
    $v = $this->svc->create($this->project, $this->ann, ['name' => '1.0']);
    $a = makeIssue($this->project, $this->ann, ['fix_versions' => ['1.0']]);
    makeIssue($this->project, $this->ann, ['fix_versions' => ['1.0'], 'status' => 'Done']);
    $gone = makeIssue($this->project, $this->ann, ['fix_versions' => ['1.0']]);
    makeIssue($this->project, $this->ann, ['affects_versions' => ['1.0']]);
    app(IssueService::class)->delete($gone, $this->ann);

    $this->getJson('/api/v1/projects/WEB/versions/1.0')->assertJsonPath('data.issues', ['total' => 2, 'open' => 1, 'resolved' => 1, 'done' => 1]);
});

test('viewers and read-only tokens read but never write; archived projects refuse writes', function () {
    $this->svc->create($this->project, $this->ann, ['name' => '1.0']);
    $viewer = addMember($this->project, User::factory()->create(), ProjectRole::Viewer);
    apiAs($viewer);
    $this->getJson('/api/v1/projects/WEB/versions')->assertOk()->assertJsonCount(1, 'data');
    $this->postJson('/api/v1/projects/WEB/versions', ['name' => '2.0'])->assertForbidden();
    $this->patchJson('/api/v1/projects/WEB/versions/1.0', ['name' => 'x'])->assertForbidden();

    [, $token] = makeAgent($this->ann, AgentLevel::Read);
    asToken($token)->getJson('/api/v1/projects/WEB/versions')->assertOk();
    asToken($token)->postJson('/api/v1/projects/WEB/versions', ['name' => '2.0'])->assertForbidden();
    asToken($token)->patchJson('/api/v1/projects/WEB/versions/1.0', ['name' => 'x'])->assertForbidden();

    app(ProjectService::class)->archive($this->project, $this->ann);
    [, $write] = makeAgent($this->ann, AgentLevel::Write);
    asToken($write)->postJson('/api/v1/projects/WEB/versions', ['name' => '2.0'])->assertStatus(403);
    expect(Version::pluck('name')->all())->toBe(['1.0']);
});

test('the version tools', function () {
    apiAs($this->ann);

    PmServer::tool(CreateVersion::class, ['project' => 'WEB', 'name' => '1.0'])->assertOk()->assertSee('Created version 1.0');
    PmServer::tool(CreateVersion::class, ['project' => 'WEB', 'name' => '1.0'])->assertHasErrors();
    PmServer::tool(UpdateVersion::class, ['project' => 'WEB', 'version' => '1.0', 'description' => 'GA', 'release_date' => '2026-06-01'])->assertOk()->assertSee('"description":"GA"');
    PmServer::tool(UpdateVersion::class, ['project' => 'WEB', 'version' => '1.0', 'status' => 'released'])->assertHasErrors();
    PmServer::tool(ListVersions::class, ['project' => 'WEB'])->assertOk()->assertSee('"name":"1.0"');
    PmServer::tool(UpdateVersion::class, ['project' => 'WEB', 'version' => 'nope'])->assertHasErrors(['1.0']);

    $viewer = addMember($this->project, User::factory()->create(), ProjectRole::Viewer);
    app('auth')->forgetGuards();
    apiAs($viewer);
    PmServer::tool(ListVersions::class, ['project' => 'WEB'])->assertOk();
    PmServer::tool(CreateVersion::class, ['project' => 'WEB', 'name' => '2.0'])->assertHasErrors();
    PmServer::tool(UpdateVersion::class, ['project' => 'WEB', 'version' => '1.0', 'name' => 'x'])->assertHasErrors();
});
