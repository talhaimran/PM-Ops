<?php

use App\Enums\ProjectRole;
use App\Models\BoardPreference;
use App\Models\User;
use App\Services\BoardService;
use Inertia\Testing\AssertableInertia as Assert;

// 10-R11: swimlanes and density are remembered per person per project board.

beforeEach(function () {
    $this->ann = User::factory()->create(['name' => 'Ann']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->vic = addMember($this->web, User::factory()->create(['name' => 'Vic']), ProjectRole::Viewer);
});

test('saved per person per project; the board page uses them; others keep theirs', function () {
    makeIssue($this->web, $this->ann, ['priority' => 'high']);
    $this->actingAs($this->ann)->put(w('/projects/WEB/board/preferences'), ['swimlanes' => 'priority', 'density' => 'compact'])->assertRedirect();
    // A viewer may arrange their own view.
    $this->actingAs($this->vic)->put(w('/projects/WEB/board/preferences'), ['swimlanes' => 'assignee'])->assertRedirect();

    $this->actingAs($this->ann)->get(w('/projects/WEB'))->assertInertia(fn (Assert $page) => $page
        ->where('preferences', ['swimlanes' => 'priority', 'density' => 'compact'])
        ->where('board.lanes', [['key' => 'priority:high', 'name' => 'High']])
        ->where('board.columns.0.issues.0.lane', 'priority:high'));
    $this->actingAs($this->ann)->get(w('/projects/OPS'))->assertInertia(fn (Assert $page) => $page
        ->where('preferences', ['swimlanes' => 'none', 'density' => null])
        ->where('board.lanes', null));
    $this->actingAs($this->vic)->get(w('/projects/WEB'))->assertInertia(fn (Assert $page) => $page
        ->where('preferences', ['swimlanes' => 'assignee', 'density' => null]));
    expect(BoardPreference::count())->toBe(2);
});

test('saving again updates the one row; density back to automatic', function () {
    $board = app(BoardService::class);
    $board->savePreferences($this->web, $this->ann, ['swimlanes' => 'epic', 'density' => 'compact']);
    $saved = $board->savePreferences($this->web, $this->ann, ['density' => null]);

    expect($saved->only(['swimlanes', 'density']))->toBe(['swimlanes' => 'epic', 'density' => null])->and(BoardPreference::count())->toBe(1);
});

test('only the listed values', function () {
    $this->actingAs($this->ann)->put(w('/projects/WEB/board/preferences'), ['swimlanes' => 'label', 'density' => 'tiny'])
        ->assertSessionHasErrors(['swimlanes' => 'Swimlanes are none, assignee, epic or priority.', 'density' => 'Density is comfortable, compact, or empty for automatic.']);
});

test('every density and swimlane value fits its column', function () {
    foreach (BoardPreference::DENSITIES as $density) {
        $this->actingAs($this->ann)->put(w('/projects/WEB/board/preferences'), ['density' => $density])->assertRedirect();
        expect(BoardPreference::where('user_id', $this->ann->id)->value('density'))->toBe($density);
    }
    foreach (BoardPreference::SWIMLANES as $lanes) {
        $this->actingAs($this->ann)->put(w('/projects/WEB/board/preferences'), ['swimlanes' => $lanes])->assertRedirect();
        expect(BoardPreference::where('user_id', $this->ann->id)->value('swimlanes'))->toBe($lanes);
    }
});
