<?php

use App\Enums\ProjectRole;
use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\SearchIssues;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\IssueTypeService;

// Step 11 PR 4 (11-R14, 11-R8): sort by field.<key>, per kind, nulls last, ties by id; select by option order.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com', 'name' => 'Ann']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ws = $this->web->workspace;
    addMember($this->web, User::factory()->create(['email' => 'zoe@example.com', 'name' => 'Zoe']), ProjectRole::Member);
    addMember($this->web, User::factory()->create(['email' => 'bob@example.com', 'name' => 'Bob']), ProjectRole::Member);
    app(IssueTypeService::class)->setFields($this->ws->issueTypes()->where('key', 'bug')->sole(), $this->ann, array_map(fn ($f) => ['field' => $f], [
        'severity', 'browser_device', 'reviewer', 'target_launch_date', 'business_value', 'approved', 'customer',
    ]));
    // Option order is sort order (11-R8): S3 moved first.
    app(CustomFieldService::class)->update(field($this->ws, 'severity'), $this->ann, ['options' => [['id' => 3, 'name' => 'S3'], ['id' => 1, 'name' => 'S1'], ['id' => 2, 'name' => 'S2'], ['id' => 4, 'name' => 'S4']]]);
    foreach ([
        ['severity' => 'S1', 'reviewer' => 'zoe@example.com', 'target_launch_date' => '2027-03-01', 'business_value' => 10, 'approved' => true],
        [],
        ['severity' => 'S3', 'reviewer' => 'bob@example.com', 'target_launch_date' => '2027-01-01', 'business_value' => -2.5],
        ['severity' => 'S1', 'reviewer' => 'bob@example.com', 'target_launch_date' => '2027-01-01', 'business_value' => 10, 'approved' => true],
    ] as $values) {
        makeIssue($this->web, $this->ann, ['type' => 'bug', 'custom_fields' => $values]);
    }
    // A Task holds no Bug fields: it sorts with the empties.
    makeIssue($this->web, $this->ann, ['type' => 'task']);
    apiAs($this->ann);
    $this->sorted = fn (string $sort) => collect($this->getJson("/api/v1/projects/WEB/issues?sort={$sort}")->assertOk()->json('data'))->pluck('key')->all();
});

test('each sortable kind, both directions, nulls last, ties by id in the same direction', function () {
    expect(($this->sorted)('field.severity'))->toBe(['WEB-3', 'WEB-1', 'WEB-4', 'WEB-2', 'WEB-5'])
        ->and(($this->sorted)('-field.severity'))->toBe(['WEB-4', 'WEB-1', 'WEB-3', 'WEB-5', 'WEB-2'])
        ->and(($this->sorted)('field.reviewer'))->toBe(['WEB-3', 'WEB-4', 'WEB-1', 'WEB-2', 'WEB-5'])
        ->and(($this->sorted)('field.target_launch_date'))->toBe(['WEB-3', 'WEB-4', 'WEB-1', 'WEB-2', 'WEB-5'])
        ->and(($this->sorted)('-field.business_value'))->toBe(['WEB-4', 'WEB-1', 'WEB-3', 'WEB-5', 'WEB-2'])
        ->and(($this->sorted)('field.business_value'))->toBe(['WEB-3', 'WEB-1', 'WEB-4', 'WEB-2', 'WEB-5'])
        ->and(($this->sorted)('field.approved'))->toBe(['WEB-1', 'WEB-4', 'WEB-2', 'WEB-3', 'WEB-5']);
});

test('multi-select, text, unknown, archived and other-workspace fields are refused with the sortable keys', function () {
    $this->getJson('/api/v1/issues?sort=field.browser_device')->assertUnprocessable()
        ->assertJsonValidationErrors(['sort' => "Browser / device can't be sorted: it's a multi-select field. Sorts take select, user, date, number and checkbox fields."]);
    $this->getJson('/api/v1/issues?sort=-field.customer')->assertUnprocessable()->assertJsonValidationErrors(['sort' => "Customer can't be sorted: it's a short text field."]);
    app(CustomFieldService::class)->archive(field($this->ws, 'approved'), (clone $this->ann)->withAccessToken(null));
    $error = $this->getJson('/api/v1/issues?sort=field.approved')->assertUnprocessable()->json('errors.sort.0');
    expect($error)->toStartWith('No field "approved" to sort by. Sortable fields: ')->toContain('severity')->not->toContain('approved,');
    $this->getJson('/api/v1/issues?sort=field.')->assertUnprocessable();
    $this->getJson('/api/v1/issues?sort=bogus')->assertUnprocessable()->assertJsonValidationErrors(['sort' => 'field.<key>']);
});

test('MCP search_issues and the web list sort by a field', function () {
    PmServer::tool(SearchIssues::class, ['project' => 'WEB', 'sort' => 'field.severity', 'fields' => 'key'])->assertOk()->assertSee('"key":"WEB-3"');
    PmServer::tool(SearchIssues::class, ['sort' => 'field.browser_device'])->assertHasErrors(["can't be sorted"]);
    $page = $this->actingAs($this->ann)->get(w('/projects/WEB/issues?sort=-field.severity'))->assertOk()->viewData('page')['props'];
    expect(collect($page['issues']['data'])->pluck('key')->first())->toBe('WEB-4')->and($page['sort'])->toBe('-field.severity');
});
