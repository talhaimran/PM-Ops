<?php

use App\Enums\ProjectRole;
use App\Models\AuditLog;
use App\Models\Project;
use App\Models\ProjectCategory;
use App\Models\User;
use App\Services\ProjectService;
use Inertia\Testing\AssertableInertia as Assert;

// Spec 7.15, 5-R6: workspace project categories, set in Settings → Projects and shown as sidebar groups.

beforeEach(function () {
    $this->owner = User::factory()->create(['name' => 'Olive Owner']);
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
    $this->ops = makeProject($this->owner, 'OPS', 'Operations');
    $this->member = addMember($this->web, User::factory()->create(), ProjectRole::Member);
    addMember($this->ops, $this->member, ProjectRole::Member);
});

function category($t, string $name): ProjectCategory
{
    $t->actingAs($t->owner)->post(w('/settings/categories'), ['name' => $name])->assertRedirect();

    return ProjectCategory::where('name', $name)->sole();
}

test('Owners and Admins create, rename, reorder and delete categories; Members cannot', function () {
    $this->actingAs($this->member)->post(w('/settings/categories'), ['name' => 'Nope'])->assertForbidden();
    $this->actingAs($this->member)->get(w('/settings/projects'))->assertForbidden();

    $eng = category($this, 'Engineering');
    $ops = category($this, 'Operations');
    expect(ProjectCategory::orderBy('position')->pluck('name')->all())->toBe(['Engineering', 'Operations']);

    $this->actingAs($this->owner)->patch(w("/settings/categories/{$eng->id}"), ['name' => 'Product'])->assertRedirect();
    $this->actingAs($this->owner)->post(w("/settings/categories/{$ops->id}/move"), ['direction' => 'up'])->assertRedirect();
    expect(ProjectCategory::orderBy('position')->pluck('name')->all())->toBe(['Operations', 'Product']);
    // Moving the first one up is a no-op, not an error.
    $this->actingAs($this->owner)->post(w("/settings/categories/{$ops->id}/move"), ['direction' => 'up'])->assertRedirect();
    expect(ProjectCategory::orderBy('position')->pluck('name')->all())->toBe(['Operations', 'Product']);

    $this->actingAs($this->member)->patch(w("/settings/categories/{$eng->id}"), ['name' => 'X'])->assertForbidden();
    $this->actingAs($this->member)->post(w("/settings/categories/{$eng->id}/move"), ['direction' => 'down'])->assertForbidden();
    $this->actingAs($this->member)->delete(w("/settings/categories/{$eng->id}"))->assertForbidden();

    $this->actingAs($this->owner)->delete(w("/settings/categories/{$ops->id}"))->assertRedirect();
    expect(ProjectCategory::pluck('name')->all())->toBe(['Product']);

    expect(AuditLog::where('action', 'category.created')->count())->toBe(2)
        // Rename, then the one real move; the no-op move logs nothing.
        ->and(AuditLog::where('action', 'category.updated')->orderBy('id')->pluck('metadata')->all())->toEqual([
            ['from' => 'Engineering', 'to' => 'Product'],
            ['field' => 'position', 'from' => 2, 'to' => 1],
        ])
        ->and(AuditLog::where('action', 'category.updated')->orderBy('id')->pluck('target_label')->all())->toBe(['Product', 'Operations'])
        ->and(AuditLog::where('action', 'category.deleted')->sole()->target_label)->toBe('Operations');
});

test('names are required, at most 40 characters and unique in the workspace', function () {
    category($this, 'Engineering');

    $this->actingAs($this->owner)->post(w('/settings/categories'), ['name' => 'engineering'])->assertSessionHasErrors('name');
    $this->actingAs($this->owner)->post(w('/settings/categories'), ['name' => str_repeat('x', 41)])->assertSessionHasErrors('name');
    $this->actingAs($this->owner)->post(w('/settings/categories'), ['name' => ' '])->assertSessionHasErrors('name');
    expect(ProjectCategory::count())->toBe(1);
});

test('a project is put in a category from Settings → Projects, and deleting the category un-categorizes it', function () {
    $eng = category($this, 'Engineering');

    $this->actingAs($this->member)->patch(w('/settings/projects/WEB/category'), ['category_id' => $eng->id])->assertForbidden();
    $this->actingAs($this->owner)->patch(w('/settings/projects/WEB/category'), ['category_id' => $eng->id])->assertRedirect();
    expect($this->web->fresh()->category_id)->toBe($eng->id)
        ->and(AuditLog::where('action', 'project.category_changed')->sole()->metadata)->toEqual(['from' => null, 'to' => 'Engineering']);

    $this->actingAs($this->owner)->get(w('/settings/projects'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('Settings/Projects')
        ->where('categories.0.name', 'Engineering')
        ->where('categories.0.projects', 1)
        ->where('projects.0.key', 'OPS')->where('projects.1.category_id', $eng->id));

    $this->actingAs($this->owner)->patch(w('/settings/projects/WEB/category'), ['category_id' => 9999])->assertSessionHasErrors('category_id');
    $this->actingAs($this->owner)->patch(w('/settings/projects/WEB/category'), ['category_id' => null])->assertRedirect();
    expect($this->web->fresh()->category_id)->toBeNull();

    $this->actingAs($this->owner)->patch(w('/settings/projects/WEB/category'), ['category_id' => $eng->id]);
    $this->actingAs($this->owner)->delete(w("/settings/categories/{$eng->id}"))->assertRedirect();
    expect(Project::where('key', 'WEB')->sole()->category_id)->toBeNull();
});

test('an archived project cannot be re-categorized', function () {
    $eng = category($this, 'Engineering');
    app(ProjectService::class)->archive($this->ops, $this->owner);

    $this->actingAs($this->owner)->patch(w('/settings/projects/OPS/category'), ['category_id' => $eng->id])->assertForbidden();
    expect($this->ops->fresh()->category_id)->toBeNull();
});

test('the sidebar groups the person\'s projects by category order, Other last, leaving archived ones out', function () {
    $ops = category($this, 'Operations');
    $eng = category($this, 'Engineering');
    foreach (['ZED' => $ops, 'APP' => $eng, 'WEB' => $eng] as $key => $category) {
        $key === 'WEB' || makeProject($this->owner, $key);
        $this->actingAs($this->owner)->patch(w("/settings/projects/{$key}/category"), ['category_id' => $category->id]);
    }
    app(ProjectService::class)->archive(makeProject($this->owner, 'ARC'), $this->owner);

    $this->actingAs($this->owner)->get(w('/dashboard'))->assertInertia(fn (Assert $p) => $p
        ->where('sidebarProjects.groups', fn ($groups) => collect($groups)->map(fn ($g) => [$g['name'], collect($g['projects'])->pluck('key')->all()])->all() === [
            ['Operations', ['ZED']], ['Engineering', ['APP', 'WEB']], ['Other', ['OPS']],
        ])->where('sidebarProjects.more', false));

    // A member sees only their own projects.
    $this->actingAs($this->member)->get(w('/dashboard'))->assertInertia(fn (Assert $p) => $p
        ->where('sidebarProjects.groups', fn ($groups) => collect($groups)->flatMap(fn ($g) => collect($g['projects'])->pluck('key'))->sort()->values()->all() === ['OPS', 'WEB']));
});

test('a category named Other stays apart from the uncategorized projects', function () {
    $other = category($this, 'Other');
    $this->actingAs($this->owner)->patch(w('/settings/projects/WEB/category'), ['category_id' => $other->id]);

    $this->actingAs($this->owner)->get(w('/dashboard'))->assertInertia(fn (Assert $p) => $p
        ->where('sidebarProjects.groups', fn ($groups) => collect($groups)->map(fn ($g) => [$g['name'], collect($g['projects'])->pluck('key')->all()])->all() === [['Other', ['WEB']], ['Other', ['OPS']]]));
});

test('the sidebar lists at most 30 projects, then points to All projects', function () {
    foreach (range(1, 31) as $i) {
        makeProject($this->owner, 'P'.str_pad($i, 2, '0', STR_PAD_LEFT));
    }

    $this->actingAs($this->owner)->get(w('/dashboard'))->assertInertia(fn (Assert $p) => $p
        ->where('sidebarProjects.more', true)
        ->where('sidebarProjects.groups', fn ($groups) => collect($groups)->sum(fn ($g) => count($g['projects'])) === 30));
});
