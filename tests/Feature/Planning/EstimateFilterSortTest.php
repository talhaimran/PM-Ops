<?php

use App\Models\User;
use App\Services\ProjectService;

// Spec 7.13 / 10-R2: the estimate filter and the Estimate sort read each issue's own project unit.

beforeEach(function () {
    $this->owner = User::factory()->create();
    makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
    $this->ops = makeProject($this->owner, 'OPS');
    app(ProjectService::class)->updatePlanning($this->ops, $this->owner, ['estimate_unit' => 'hours']);
    makeIssue($this->web, $this->owner, ['story_points' => 5, 'estimate_hours' => 1]);   // WEB-1: 5 (points)
    makeIssue($this->web, $this->owner, ['story_points' => 1, 'estimate_hours' => 9]);   // WEB-2: 1 (points)
    makeIssue($this->ops, $this->owner, ['story_points' => 8, 'estimate_hours' => 3]);   // OPS-1: 3 (hours)
    apiAs($this->owner);
    $this->keys = fn (string $query) => collect($this->getJson("/api/v1/issues?{$query}")->assertOk()->json('data'))->pluck('key')->all();
});

test('the estimate filter reads hours in an hours project and points in a points project', function () {
    expect(($this->keys)('estimate[min]=2&estimate[max]=4&sort=key'))->toBe(['OPS-1'])
        ->and(($this->keys)('estimate[min]=5&sort=key'))->toBe(['WEB-1']);
});

test('the estimate sort orders a mixed list by each issue\'s own unit value', function () {
    expect(($this->keys)('sort=estimate'))->toBe(['WEB-2', 'OPS-1', 'WEB-1'])
        ->and(($this->keys)('sort=-estimate'))->toBe(['WEB-1', 'OPS-1', 'WEB-2']);
});
