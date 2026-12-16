<?php

use App\Enums\ProjectRole;
use App\Models\BoardPreference;
use App\Models\Column;
use App\Models\ColumnWipLimit;
use App\Models\User;
use App\Services\ProjectService;

// Step 10 PR 4: the board's new writes. WIP limits are project Admins' settings (web, people); preferences are one
// person's own; neither reaches another project's column or another person's row.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->mia = addMember($this->web, User::factory()->create(), ProjectRole::Member);
    asWorkspaceMember($this->mia);
    $this->opsColumn = Column::where('project_id', $this->ops->id)->where('name', 'In Review')->sole();
});

test('a WIP limit for another project\'s column through this project\'s URL is a 404', function () {
    $this->actingAs($this->ann)->put(w("/projects/WEB/columns/{$this->opsColumn->id}/wip-limit"), ['limit' => 1])->assertNotFound();
    expect(ColumnWipLimit::count())->toBe(0);
});

test('a project Member, a Viewer and a non-member cannot set a WIP limit', function () {
    $column = Column::where('project_id', $this->web->id)->where('name', 'In Review')->sole();
    $vic = addMember($this->web, User::factory()->create(), ProjectRole::Viewer);

    $this->actingAs($this->mia)->put(w("/projects/WEB/columns/{$column->id}/wip-limit"), ['limit' => 1])->assertForbidden();
    $this->actingAs($vic)->put(w("/projects/WEB/columns/{$column->id}/wip-limit"), ['limit' => 1])->assertForbidden();
    $this->actingAs($this->mia)->put(w("/projects/OPS/columns/{$this->opsColumn->id}/wip-limit"), ['limit' => 1])->assertForbidden();
    expect(ColumnWipLimit::count())->toBe(0);
});

test('agent tokens never reach the web board settings', function () {
    $column = Column::where('project_id', $this->web->id)->where('name', 'In Review')->sole();
    [, $token] = makeAgent($this->ann);

    asToken($token)->put(w("/projects/WEB/columns/{$column->id}/wip-limit"), ['limit' => 1])->assertRedirect();
    asToken($token)->put(w('/projects/WEB/board/preferences'), ['swimlanes' => 'epic'])->assertRedirect();
    expect(ColumnWipLimit::count())->toBe(0)->and(BoardPreference::count())->toBe(0);
});

test('preferences for a project you cannot see are refused; a request never writes another person\'s row', function () {
    $this->actingAs($this->mia)->put(w('/projects/OPS/board/preferences'), ['swimlanes' => 'epic'])->assertForbidden();
    $this->actingAs($this->mia)->put(w('/projects/WEB/board/preferences'), ['swimlanes' => 'epic', 'user_id' => $this->ann->id, 'project_id' => $this->ops->id])->assertRedirect();

    expect(BoardPreference::sole()->only(['user_id', 'project_id', 'swimlanes']))->toBe(['user_id' => $this->mia->id, 'project_id' => $this->web->id, 'swimlanes' => 'epic']);
});

test('an archived project refuses a WIP limit on the web', function () {
    $column = Column::where('project_id', $this->web->id)->where('name', 'In Review')->sole();
    app(ProjectService::class)->archive($this->web, $this->ann);

    $this->actingAs($this->ann)->put(w("/projects/WEB/columns/{$column->id}/wip-limit"), ['limit' => 1])->assertForbidden();
    expect(ColumnWipLimit::count())->toBe(0);
});
