<?php

use App\Enums\ProjectRole;
use App\Models\AuditLog;
use App\Models\IssueType;
use App\Models\User;
use App\Services\IssueService;
use App\Services\SupportSessionService;

/*
 * Step 9 PR 4, security trial: Settings → Issue types (9-R5, A-D2). Each test asserts the safe behaviour; a failing one is a finding.
 */

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->web = makeProject($this->owner, 'WEB');
    $this->ws = $this->web->workspace;
    $this->sam = User::factory()->create();
    addMember($this->web, $this->sam, ProjectRole::Member);
    $this->vic = User::factory()->create();
    addMember($this->web, $this->vic, ProjectRole::Viewer);
    $this->bug = IssueType::where('workspace_id', $this->ws->id)->where('name', 'Bug')->sole();
    $this->spike = ['name' => 'Spike', 'icon' => 'FlaskConical', 'color' => 'teal', 'level' => 0];
    $this->unchanged = function () {
        expect($this->ws->issueTypes()->count())->toBe(6)->and($this->bug->fresh()->only(['name', 'icon', 'color', 'level']))->toBe(['name' => 'Bug', 'icon' => 'Bug', 'color' => 'coral', 'level' => 0]);
    };
});

test('Members, Viewers and a Project admin who is no workspace Admin cannot write; nothing changes', function () {
    foreach ([$this->sam, $this->vic] as $user) {
        $this->actingAs($user)->post(w('/settings/issue-types'), $this->spike)->assertForbidden();
        $this->patch(w("/settings/issue-types/{$this->bug->id}"), ['name' => 'X'])->assertForbidden();
        $this->delete(w("/settings/issue-types/{$this->bug->id}"))->assertForbidden();
    }
    ($this->unchanged)();
    expect(AuditLog::where('action', 'like', 'issue_type.%')->count())->toBe(0);
});

test('a token never reaches the type routes, whatever its level', function () {
    [, $token] = makeAgent($this->owner);
    foreach ([['getJson', ''], ['postJson', ''], ['patchJson', "/{$this->bug->id}"], ['deleteJson', "/{$this->bug->id}"]] as [$method, $suffix]) {
        asToken($token)->{$method}(w('/settings/issue-types'.$suffix), $method === 'getJson' || $method === 'deleteJson' ? [] : $this->spike)->assertUnauthorized();
    }
    ($this->unchanged)();
});

test('a support session and a suspended or archived workspace take no writes, even from the Owner', function () {
    $this->actingAs($this->owner);
    $this->ws->forceFill(['suspended_at' => now()])->save();
    $this->postJson(w('/settings/issue-types'), $this->spike)->assertForbidden();
    $this->deleteJson(w("/settings/issue-types/{$this->bug->id}"))->assertForbidden();
    $this->ws->forceFill(['suspended_at' => null, 'archived_at' => now()])->save();
    $this->postJson(w('/settings/issue-types'), $this->spike)->assertForbidden();
    $this->ws->forceFill(['archived_at' => null])->save();

    $url = app(SupportSessionService::class)->start($this->ws, $this->owner, ['name' => 'Staff', 'email' => 'staff@example.com'], 'Ticket', 30);
    test()->flushHeaders();
    app('auth')->forgetGuards();
    $this->get(parse_url($url, PHP_URL_PATH));
    $this->postJson(w('/settings/issue-types'), $this->spike)->assertForbidden();
    $this->patchJson(w("/settings/issue-types/{$this->bug->id}"), ['name' => 'X'])->assertForbidden();
    ($this->unchanged)();
});

test('an Admin of another workspace cannot write here, by this workspace\'s path or by its own with this workspace\'s type id', function () {
    $eve = User::factory()->create();
    $b = makeWorkspace($eve, 'beta');
    useWorkspace($this->ws, $this->owner);

    $this->actingAs($eve)->postJson(w('/settings/issue-types'), $this->spike)->assertNotFound();
    $this->patchJson(w("/settings/issue-types/{$this->bug->id}"), ['name' => 'X'])->assertNotFound();
    // Her own workspace's path, our type's id: a 404, and our type is untouched.
    $this->actingAs($eve)->deleteJson('/beta/settings/issue-types/'.$this->bug->id)->assertNotFound();
    $this->patchJson('/beta/settings/issue-types/'.$this->bug->id, ['name' => 'X'])->assertNotFound();
    ($this->unchanged)();
    expect($b->issueTypes()->count())->toBe(6);
});

test('mass assignment: key and workspace_id in the body are ignored on create and edit', function () {
    $eve = User::factory()->create();
    $b = makeWorkspace($eve, 'beta');
    useWorkspace($this->ws, $this->owner);

    $this->actingAs($this->owner)->post(w('/settings/issue-types'), [...$this->spike, 'key' => 'task', 'workspace_id' => $b->id])->assertSessionHasNoErrors();
    $spike = $this->ws->issueTypes()->where('name', 'Spike')->sole();
    expect($spike->key)->toBeNull()->and($b->issueTypes()->count())->toBe(6);

    $this->patch(w("/settings/issue-types/{$spike->id}"), ['key' => 'bug', 'workspace_id' => $b->id, 'name' => 'Spike 2'])->assertSessionHasNoErrors();
    expect($spike->fresh()->only(['key', 'workspace_id', 'name']))->toBe(['key' => null, 'workspace_id' => $this->ws->id, 'name' => 'Spike 2']);
});

test('a name equal to another type\'s key is refused, so renaming cannot take over input like "subtask"', function () {
    $this->actingAs($this->owner)->from(w('/settings/issue-types'));
    $this->patch(w("/settings/issue-types/{$this->bug->id}"), ['name' => 'SubTask'])->assertSessionHasErrors(['name' => '"SubTask" is the key of the built-in type Sub-task. Pick another name.']);
    $this->post(w('/settings/issue-types'), [...$this->spike, 'name' => 'epic'])->assertSessionHasErrors('name');
    ($this->unchanged)();

    // A type may take its own key as its name.
    $sub = $this->ws->issueTypes()->where('key', 'subtask')->sole();
    $this->patch(w("/settings/issue-types/{$sub->id}"), ['name' => 'subtask'])->assertSessionHasNoErrors();
    expect(app(IssueService::class)->create($this->web, $this->owner, ['title' => 'A', 'type' => 'subtask', 'parent' => makeIssue($this->web, $this->owner)->key])->issueType->id)->toBe($sub->id);
});

test('the bounds hold: a float, a numeric string or an array level, and non-string names, are refused', function () {
    $this->actingAs($this->owner)->from(w('/settings/issue-types'));
    foreach ([['level' => 1.5], ['level' => [1]], ['level' => '1e0'], ['name' => ['a']], ['name' => 5], ['icon' => ['Bug']], ['color' => ['slate']], ['icon' => 'bug']] as $bad) {
        $this->post(w('/settings/issue-types'), [...$this->spike, ...$bad])->assertSessionHasErrors(array_key_first($bad));
    }
    expect($this->ws->issueTypes()->count())->toBe(6);
});

test('a refused level change or delete leaves no audit row and no half change', function () {
    makeIssue($this->web, $this->owner, ['type' => 'bug']);
    $this->actingAs($this->owner)->from(w('/settings/issue-types'));
    $this->patch(w("/settings/issue-types/{$this->bug->id}"), ['name' => 'Defect', 'level' => 1])->assertSessionHasErrors('type');
    $this->delete(w("/settings/issue-types/{$this->bug->id}"))->assertSessionHasErrors('type');
    ($this->unchanged)();
    expect(AuditLog::where('action', 'like', 'issue_type.%')->count())->toBe(0);
});
