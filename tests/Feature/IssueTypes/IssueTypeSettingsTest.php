<?php

use App\Enums\ProjectRole;
use App\Enums\WorkspaceRole;
use App\Models\AuditLog;
use App\Models\IssueType;
use App\Models\User;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

// Spec 7.6, 9-R5: Settings → Issue types (Owners and Admins, web only).

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->web = makeProject($this->owner, 'WEB');
    $this->ws = $this->web->workspace;
    $this->alex = User::factory()->create();
    $this->ws->addMember($this->alex, WorkspaceRole::Admin);
    $this->sam = User::factory()->create();
    addMember($this->web, $this->sam, ProjectRole::Member);
    $this->type = fn (string $name) => IssueType::where('workspace_id', $this->ws->id)->where('name', $name)->sole();
    $this->spike = ['name' => 'Spike', 'icon' => 'FlaskConical', 'color' => 'teal', 'level' => 0];
});

test('Owners and Admins see the types in level order with usage (soft-deleted issues count); Members get 403', function () {
    makeIssue($this->web, $this->owner, ['type' => 'bug']);
    makeIssue($this->web, $this->owner, ['type' => 'bug'])->delete();

    foreach ([$this->owner, $this->alex] as $admin) {
        $this->actingAs($admin)->get(w('/settings/issue-types'))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Workspaces/Settings/IssueTypes')
            ->has('types', 6)
            ->where('types.0.name', 'Initiative')
            ->where('types.5.name', 'Sub-task')
            ->where('types.4.name', 'Bug')
            ->where('types.4.issues_count', 2)
            ->where('types.3.issues_count', 0)
            ->has('icons', 16)->has('colors', 9));
    }
    $this->actingAs($this->sam)->get(w('/settings/issue-types'))->assertForbidden();
    $this->actingAs($this->sam)->post(w('/settings/issue-types'), $this->spike)->assertForbidden();
    expect($this->ws->issueTypes()->count())->toBe(6);
});

test('Owners and Admins create, rename, recolour and re-icon with audit rows', function () {
    foreach ([$this->owner, $this->alex] as $i => $admin) {
        foreach ([2, 1, 0, -1] as $level) {
            $this->actingAs($admin)->post(w('/settings/issue-types'), [...$this->spike, 'name' => "T{$i}L{$level}", 'level' => $level])->assertSessionHasNoErrors();
        }
    }
    expect($this->ws->issueTypes()->count())->toBe(14)
        ->and(AuditLog::where('action', 'issue_type.created')->count())->toBe(8);
    $row = AuditLog::where('action', 'issue_type.created')->orderBy('id')->first();
    expect($row->actor_user_id)->toBe($this->owner->id)->and($row->target_label)->toBe('T0L2')
        ->and($row->metadata)->toEqual(['name' => 'T0L2', 'level' => 2, 'icon' => 'FlaskConical', 'color' => 'teal']);

    $bug = ($this->type)('Bug');
    $this->actingAs($this->alex)->patch(w("/settings/issue-types/{$bug->id}"), ['name' => ' Defect ', 'color' => 'bad', 'icon' => 'Siren'])->assertSessionHasNoErrors();
    expect($bug->fresh()->only(['name', 'color', 'icon', 'key']))->toBe(['name' => 'Defect', 'color' => 'bad', 'icon' => 'Siren', 'key' => 'bug']);
    expect(AuditLog::where('action', 'issue_type.updated')->sole()->metadata)->toEqual([
        'before' => ['name' => 'Bug', 'color' => 'coral', 'icon' => 'Bug'], 'after' => ['name' => 'Defect', 'color' => 'bad', 'icon' => 'Siren'],
    ]);

    // Nothing changed: no audit row.
    $this->actingAs($this->alex)->patch(w("/settings/issue-types/{$bug->id}"), ['name' => 'Defect'])->assertSessionHasNoErrors();
    expect(AuditLog::where('action', 'issue_type.updated')->count())->toBe(1);
});

test('a renamed type keeps resolving by its key and the new name; the old name is unknown', function () {
    $bug = ($this->type)('Bug');
    $this->actingAs($this->owner)->patch(w("/settings/issue-types/{$bug->id}"), ['name' => 'Defect'])->assertSessionHasNoErrors();

    $issues = app(IssueService::class);
    expect($issues->create($this->web, $this->owner, ['title' => 'A', 'type' => 'bug'])->issueType->name)->toBe('Defect')
        ->and($issues->create($this->web, $this->owner, ['title' => 'B', 'type' => 'defect'])->issueType->name)->toBe('Defect')
        ->and(fn () => $issues->create($this->web, $this->owner, ['title' => 'C', 'type' => 'Bug!']))->toThrow(ValidationException::class, 'Unknown type "Bug!"');
});

test('refused: an icon or colour outside the lists, a duplicate name in any case, a comma, a blank or long name, a level outside -1..2', function () {
    $post = fn (array $over) => $this->actingAs($this->owner)->from(w('/settings/issue-types'))->post(w('/settings/issue-types'), [...$this->spike, ...$over]);

    $post(['icon' => 'Skull'])->assertSessionHasErrors(['icon' => 'The icon must be one of: '.implode(', ', IssueTypeService::ICONS).'.']);
    $post(['color' => 'red'])->assertSessionHasErrors('color');
    $post(['name' => 'bUg'])->assertSessionHasErrors(['name' => 'A type named "bUg" already exists. Types in this workspace: Initiative, Epic, Story, Task, Bug, Sub-task.']);
    $post(['name' => 'A, B'])->assertSessionHasErrors('name');
    $post(['name' => '   '])->assertSessionHasErrors('name');
    $post(['name' => str_repeat('x', 41)])->assertSessionHasErrors('name');
    $post(['level' => 3])->assertSessionHasErrors('level');
    $post(['level' => -2])->assertSessionHasErrors('level');
    $post(['level' => 'x'])->assertSessionHasErrors('level');
    $post(['level' => null])->assertSessionHasErrors('level');

    $bug = ($this->type)('Bug');
    $story = ($this->type)('Story');
    $this->from(w('/settings/issue-types'))->patch(w("/settings/issue-types/{$bug->id}"), ['name' => 'story'])->assertSessionHasErrors('name');
    $this->from(w('/settings/issue-types'))->patch(w("/settings/issue-types/{$bug->id}"), ['icon' => 'Skull'])->assertSessionHasErrors('icon');
    expect($this->ws->issueTypes()->count())->toBe(6)->and($story->fresh()->name)->toBe('Story');
});

test('a level change and a delete are refused while any issue uses the type, soft-deleted ones included, and allowed when none does', function () {
    $this->actingAs($this->owner);
    $story = ($this->type)('Story');
    $issue = makeIssue($this->web, $this->owner, ['type' => 'story']);
    $url = w("/settings/issue-types/{$story->id}");
    $err = 'Story is used by 1 issue. Rename it instead, or move those issues to another type first.';

    $this->from(w('/settings/issue-types'))->patch($url, ['level' => 1])->assertSessionHasErrors(['type' => $err]);
    $this->from(w('/settings/issue-types'))->delete($url)->assertSessionHasErrors(['type' => $err]);
    // Rename and recolour still work while used.
    $this->patch($url, ['name' => 'Narrative', 'color' => 'sand'])->assertSessionHasNoErrors();
    // Same level is not a change.
    $this->patch($url, ['level' => 0])->assertSessionHasNoErrors();

    $issue->delete();
    $err = 'Narrative is used by 1 issue. Rename it instead, or move those issues to another type first.';
    $this->from(w('/settings/issue-types'))->delete($url)->assertSessionHasErrors(['type' => $err]);
    $this->from(w('/settings/issue-types'))->patch($url, ['level' => 1])->assertSessionHasErrors(['type' => $err]);
    expect($story->fresh()->level)->toBe(0);

    $issue->forceDelete();
    $this->patch($url, ['level' => 1])->assertSessionHasNoErrors();
    expect($story->fresh()->level)->toBe(1)
        ->and(AuditLog::where('action', 'issue_type.updated')->latest('id')->first()->metadata)->toEqual(['before' => ['level' => 0], 'after' => ['level' => 1]]);
    $this->delete($url)->assertSessionHasNoErrors();
    expect(IssueType::find($story->id))->toBeNull()
        ->and(AuditLog::where('action', 'issue_type.deleted')->sole()->metadata)->toEqual(['name' => 'Narrative', 'level' => 1, 'icon' => 'Bookmark', 'color' => 'sand']);
});

test('the workspace keeps one level 0 and one level -1 type', function () {
    $this->actingAs($this->owner);
    foreach (['Story', 'Task'] as $name) {
        $this->delete(w('/settings/issue-types/'.($this->type)($name)->id))->assertSessionHasNoErrors();
    }
    $bug = ($this->type)('Bug');
    $sub = ($this->type)('Sub-task');

    $this->from(w('/settings/issue-types'))->delete(w("/settings/issue-types/{$bug->id}"))->assertSessionHasErrors(['type' => 'This is the last level 0 type.']);
    $this->from(w('/settings/issue-types'))->patch(w("/settings/issue-types/{$bug->id}"), ['level' => 1])->assertSessionHasErrors(['type' => 'This is the last level 0 type.']);
    $this->from(w('/settings/issue-types'))->delete(w("/settings/issue-types/{$sub->id}"))->assertSessionHasErrors(['type' => 'This is the last level −1 type.']);
    $this->from(w('/settings/issue-types'))->patch(w("/settings/issue-types/{$sub->id}"), ['level' => 0])->assertSessionHasErrors(['type' => 'This is the last level −1 type.']);

    // A second one at the level frees the first.
    $this->post(w('/settings/issue-types'), [...$this->spike, 'level' => -1]);
    $this->delete(w("/settings/issue-types/{$sub->id}"))->assertSessionHasNoErrors();
    expect(IssueType::find($sub->id))->toBeNull();
});

test('another workspace\'s type is a 404 that lists only this workspace\'s names', function () {
    $other = User::factory()->create();
    $b = makeWorkspace($other, 'beta');
    $bType = $b->issueTypes()->where('name', 'Bug')->sole();
    useWorkspace($this->ws, $this->owner);

    foreach ([['patch', ['name' => 'X']], ['delete', []]] as [$method, $data]) {
        $res = $this->actingAs($this->owner)->{$method.'Json'}(w("/settings/issue-types/{$bType->id}"), $data)->assertNotFound();
        expect($res->json('errors.type.0'))->toBe('Unknown type. Types in this workspace: Initiative, Epic, Story, Task, Bug, Sub-task.');
    }
    expect($bType->fresh()->name)->toBe('Bug');
});
