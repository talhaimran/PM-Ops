<?php

use App\Models\Issue;
use App\Models\User;
use App\Services\IssueService;
use App\Services\ProjectService;
use Illuminate\Validation\ValidationException;

// 9-R9, Review Focus 5: delete, restore, purge and project delete take level −1 children only.

beforeEach(function () {
    $this->ann = User::factory()->create();
    makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->initiative = makeIssue($this->web, $this->ann, ['title' => 'Initiative', 'type' => 'initiative']);
    $this->epic = makeIssue($this->web, $this->ann, ['title' => 'Epic', 'parent' => 'WEB-1']);
    $this->story = makeIssue($this->web, $this->ann, ['title' => 'Story', 'type' => 'story', 'parent' => 'WEB-2']);
    $this->sub = makeIssue($this->web, $this->ann, ['title' => 'Sub', 'parent' => 'WEB-3']);
    $this->opsEpic = makeIssue($this->ops, $this->ann, ['title' => 'Ops epic', 'parent' => 'WEB-1']);
    $this->issues = app(IssueService::class);
});

function live(): array
{
    return Issue::orderBy('id')->pluck('title')->all();
}

test('soft-deleting an epic keeps its stories (and their link); the story shows no parent meanwhile; restore brings back the epic only', function () {
    $this->issues->delete($this->epic, $this->ann);

    expect(live())->toBe(['Initiative', 'Story', 'Sub', 'Ops epic'])
        ->and($this->story->fresh()->parent_id)->toBe($this->epic->id)
        ->and($this->issues->deleted($this->web))->toHaveCount(1);
    apiAs($this->ann);
    $this->getJson('/api/v1/issues/WEB-3')->assertOk()->assertJsonPath('data.parent', null)->assertJsonPath('data.epic', null);

    $this->issues->restore($this->epic->fresh(), $this->ann);
    expect(live())->toBe(['Initiative', 'Epic', 'Story', 'Sub', 'Ops epic']);
});

test('an Initiative with children in two projects goes alone', function () {
    $this->issues->delete($this->initiative, $this->ann);

    expect(live())->toBe(['Epic', 'Story', 'Sub', 'Ops epic'])
        ->and($this->opsEpic->fresh()->parent_id)->toBe($this->initiative->id);
});

test('a story takes its sub-tasks along and brings them back', function () {
    $this->issues->delete($this->story, $this->ann);
    expect(live())->toBe(['Initiative', 'Epic', 'Ops epic'])
        ->and(collect($this->issues->deleted($this->web))->pluck('key')->all())->toBe(['WEB-3']);

    $this->issues->restore($this->story->fresh(), $this->ann);
    expect(live())->toBe(['Initiative', 'Epic', 'Story', 'Sub', 'Ops epic']);
});

test('a story deleted while its epic is deleted is listed and can be restored on its own; a sub-task still needs its parent back', function () {
    $this->issues->delete($this->epic, $this->ann);
    $this->travel(2)->seconds();
    $this->issues->delete($this->story->fresh(), $this->ann);

    expect(collect($this->issues->deleted($this->web))->pluck('key')->sort()->values()->all())->toBe(['WEB-2', 'WEB-3']);
    expect(fn () => $this->issues->restore(Issue::withTrashed()->find($this->sub->id), $this->ann))
        ->toThrow(ValidationException::class, 'WEB-4 is a sub-task of WEB-3, which is deleted. Restore WEB-3 first.');

    $this->issues->restore(Issue::withTrashed()->find($this->story->id), $this->ann);
    expect(live())->toBe(['Initiative', 'Story', 'Sub', 'Ops epic']);
});

test('issues:purge removes an epic for good and leaves its stories with no parent; a purged story takes its sub-tasks', function () {
    makeIssue($this->web, $this->ann, ['title' => 'Story 2', 'type' => 'story', 'parent' => 'WEB-2']);
    makeIssue($this->web, $this->ann, ['title' => 'Sub 2', 'parent' => 'WEB-3']);
    $this->issues->delete($this->epic, $this->ann);
    $this->issues->delete($this->story->fresh(), $this->ann);
    $this->travel(31)->days();

    $this->artisan('issues:purge')->assertSuccessful();

    expect(Issue::withTrashed()->orderBy('id')->pluck('title')->all())->toBe(['Initiative', 'Ops epic', 'Story 2'])
        ->and(Issue::where('title', 'Story 2')->value('parent_id'))->toBeNull();
});

test('deleting a project removes its issues for good; children in other projects stay, with no parent', function () {
    makeIssue($this->web, $this->ann, ['title' => 'Story 2', 'type' => 'story', 'parent' => 'WEB-2']);
    $this->issues->delete($this->sub, $this->ann);

    app(ProjectService::class)->delete($this->web);

    expect(Issue::withTrashed()->pluck('title')->all())->toBe(['Ops epic'])
        ->and($this->opsEpic->fresh()->parent_id)->toBeNull();
});
