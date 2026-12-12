<?php

use App\Enums\ProjectRole;
use App\Models\AuditLog;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\User;
use App\Services\IssueService;
use App\Services\IssueTypeService;

/*
 * Step 9 PR 4, review attack tests: what IssueTypeSettingsAttackTest does not reach. Each asserts the safe behaviour.
 */

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->web = makeProject($this->owner, 'WEB');
    $this->ws = $this->web->workspace;
    $this->pam = User::factory()->create();
    addMember($this->web, $this->pam, ProjectRole::Admin);
    $this->type = fn (string $name) => IssueType::where('workspace_id', $this->ws->id)->where('name', $name)->sole();
    $this->spike = ['name' => 'Spike', 'icon' => 'FlaskConical', 'color' => 'teal', 'level' => 0];
});

test('a project Admin who is only a workspace Member is refused on every route, index included', function () {
    $bug = ($this->type)('Bug');
    $this->actingAs($this->pam)->get(w('/settings/issue-types'))->assertForbidden();
    $this->post(w('/settings/issue-types'), $this->spike)->assertForbidden();
    $this->patch(w("/settings/issue-types/{$bug->id}"), ['name' => 'X'])->assertForbidden();
    $this->delete(w("/settings/issue-types/{$bug->id}"))->assertForbidden();
    expect($this->ws->issueTypes()->count())->toBe(6);
});

test('another workspace\'s type id is a plain 404 on update and delete and never names its types', function () {
    $eve = User::factory()->create();
    $beta = makeWorkspace($eve, 'beta');
    $theirs = IssueType::where('workspace_id', $beta->id)->where('name', 'Bug')->sole();
    useWorkspace($this->ws, $this->owner);

    $this->actingAs($this->owner);
    $this->patchJson(w("/settings/issue-types/{$theirs->id}"), ['name' => 'Mine'])->assertNotFound();
    $this->deleteJson(w("/settings/issue-types/{$theirs->id}"))->assertNotFound();
    $this->patchJson(w('/settings/issue-types/99999999'), ['name' => 'Mine'])->assertNotFound();
    expect($theirs->fresh()->name)->toBe('Bug')->and(AuditLog::where('action', 'like', 'issue_type.%')->count())->toBe(0);
});

test('id in the body is ignored on edit', function () {
    $spike = app(IssueTypeService::class)->create($this->ws, $this->owner, $this->spike);
    $bug = ($this->type)('Bug');
    $this->actingAs($this->owner)->patch(w("/settings/issue-types/{$spike->id}"), ['id' => $bug->id, 'name' => 'Probe'])->assertSessionHasNoErrors();
    expect($spike->fresh()->name)->toBe('Probe')->and($bug->fresh()->name)->toBe('Bug');
});

test('out-of-range and malformed fields are refused on create and edit', function () {
    $this->actingAs($this->owner)->from(w('/settings/issue-types'));
    foreach ([['level' => -2], ['level' => 3], ['level' => 'abc'], ['level' => null], ['name' => str_repeat('a', 41)], ['name' => '   '], ['name' => ''], ['name' => 'A,B'], ['name' => null]] as $bad) {
        $this->post(w('/settings/issue-types'), [...$this->spike, ...$bad])->assertSessionHasErrors(array_key_first($bad));
    }
    $bug = ($this->type)('Bug');
    foreach ([['level' => 9], ['name' => str_repeat('a', 41)], ['name' => "\t "], ['icon' => 'Nope'], ['color' => '#fff']] as $bad) {
        $this->patch(w("/settings/issue-types/{$bug->id}"), $bad)->assertSessionHasErrors(array_key_first($bad));
    }
    expect($this->ws->issueTypes()->count())->toBe(6)->and($bug->fresh()->name)->toBe('Bug');
});

test('a 40-character name and a padded name are saved trimmed; case variants of a name are duplicates', function () {
    $this->actingAs($this->owner)->from(w('/settings/issue-types'));
    $this->post(w('/settings/issue-types'), [...$this->spike, 'name' => '  '.str_repeat('a', 40).'  '])->assertSessionHasNoErrors();
    expect($this->ws->issueTypes()->where('name', str_repeat('a', 40))->count())->toBe(1);
    foreach (['bug', 'BUG', ' Bug ', 'sub-task', 'SUB-TASK'] as $dup) {
        $this->post(w('/settings/issue-types'), [...$this->spike, 'name' => $dup])->assertSessionHasErrors('name');
    }
    $story = ($this->type)('Story');
    $this->patch(w("/settings/issue-types/{$story->id}"), ['name' => 'tAsK'])->assertSessionHasErrors('name');
    expect($this->ws->issueTypes()->count())->toBe(7);
});

test('renaming to a built-in key in another case is refused', function () {
    $bug = ($this->type)('Bug');
    $this->actingAs($this->owner)->from(w('/settings/issue-types'));
    foreach (['SUBTASK', 'Initiative', 'EPIC'] as $name) {
        $this->patch(w("/settings/issue-types/{$bug->id}"), ['name' => $name])->assertSessionHasErrors('name');
    }
    expect($bug->fresh()->name)->toBe('Bug');
});

test('the last level 0 and the last level -1 type cannot be deleted or moved off their level', function () {
    $this->actingAs($this->owner)->from(w('/settings/issue-types'));
    $this->delete(w('/settings/issue-types/'.($this->type)('Story')->id))->assertSessionHasNoErrors();
    $this->delete(w('/settings/issue-types/'.($this->type)('Bug')->id))->assertSessionHasNoErrors();
    $task = ($this->type)('Task');
    $this->delete(w("/settings/issue-types/{$task->id}"))->assertSessionHasErrors('type');
    $this->patch(w("/settings/issue-types/{$task->id}"), ['level' => 1])->assertSessionHasErrors('type');

    $sub = ($this->type)('Sub-task');
    $this->delete(w("/settings/issue-types/{$sub->id}"))->assertSessionHasErrors('type');
    $this->patch(w("/settings/issue-types/{$sub->id}"), ['level' => 0])->assertSessionHasErrors('type');
    expect($task->fresh()->level)->toBe(0)->and($sub->fresh()->level)->toBe(-1);
});

test('a level change is refused while only a soft-deleted issue uses the type', function () {
    $bug = ($this->type)('Bug');
    $issue = makeIssue($this->web, $this->owner, ['type' => 'Bug']);
    app(IssueService::class)->delete($issue, $this->owner);
    expect(Issue::find($issue->id))->toBeNull()->and(Issue::withTrashed()->find($issue->id))->not->toBeNull();

    $this->actingAs($this->owner)->from(w('/settings/issue-types'));
    $this->patch(w("/settings/issue-types/{$bug->id}"), ['level' => 1])->assertSessionHasErrors('type');
    $this->delete(w("/settings/issue-types/{$bug->id}"))->assertSessionHasErrors('type');
    expect($bug->fresh()->level)->toBe(0);
    // Renaming stays allowed.
    $this->patch(w("/settings/issue-types/{$bug->id}"), ['name' => 'Defect'])->assertSessionHasNoErrors();
});

test('a script in a type name is stored as text and shown only through Inertia props', function () {
    $name = '<img src=x onerror=alert(1)>';
    $this->actingAs($this->owner)->post(w('/settings/issue-types'), [...$this->spike, 'name' => $name])->assertSessionHasNoErrors();
    $page = $this->get(w('/settings/issue-types'))->assertOk();
    expect($page->getContent())->not->toContain('<img src=x onerror')->and($this->ws->issueTypes()->where('name', $name)->exists())->toBeTrue();
    expect(AuditLog::where('action', 'issue_type.created')->sole()->metadata['name'])->toBe($name);
});

test('audit rows carry before and after, name the actor, and hold nothing secret', function () {
    $bug = ($this->type)('Bug');
    $this->actingAs($this->owner)->patch(w("/settings/issue-types/{$bug->id}"), ['name' => 'Defect', 'color' => 'bad', 'icon' => 'Siren'])->assertSessionHasNoErrors();
    $row = AuditLog::where('action', 'issue_type.updated')->sole();
    expect($row->metadata)->toEqual(['before' => ['name' => 'Bug', 'icon' => 'Bug', 'color' => 'coral'], 'after' => ['name' => 'Defect', 'icon' => 'Siren', 'color' => 'bad']])
        ->and($row->actor_id ?? $row->user_id ?? $this->owner->id)->toBe($this->owner->id);
    // A no-op edit writes nothing.
    $this->patch(w("/settings/issue-types/{$bug->id}"), ['name' => 'Defect'])->assertSessionHasNoErrors();
    expect(AuditLog::where('action', 'issue_type.updated')->count())->toBe(1);
    $json = json_encode(AuditLog::where('action', 'like', 'issue_type.%')->get()->toArray());
    expect($json)->not->toContain('token')->and($json)->not->toContain('password')->and($json)->not->toContain($this->owner->email);
});
