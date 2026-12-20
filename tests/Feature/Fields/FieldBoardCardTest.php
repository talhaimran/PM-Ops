<?php

use App\Enums\ProjectRole;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\IssueTypeService;

// Step 11 PR 4 (11-R15): board cards show their type's on_card fields that have a value, at most 3, in type order.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com', 'name' => 'Ann']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ws = $this->web->workspace;
    addMember($this->web, User::factory()->create(['email' => 'bob@example.com', 'name' => 'Bob']), ProjectRole::Member);
    app(IssueTypeService::class)->setFields($this->ws->issueTypes()->where('key', 'bug')->sole(), $this->ann, [
        ['field' => 'severity', 'on_card' => true], ['field' => 'environment'], ['field' => 'reviewer', 'on_card' => true], ['field' => 'approved', 'on_card' => true],
    ]);
    $this->cards = fn () => collect($this->actingAs($this->ann)->get(w('/projects/WEB'))->assertOk()->viewData('page')['props']['board']['columns'])
        ->flatMap(fn ($c) => $c['issues'])->keyBy('key');
});

test('only on_card fields with a value, in type order, with readable values', function () {
    makeIssue($this->web, $this->ann, ['type' => 'bug', 'custom_fields' => ['severity' => 'S1', 'environment' => 'Production', 'reviewer' => 'bob@example.com', 'approved' => true]]);
    makeIssue($this->web, $this->ann, ['type' => 'bug', 'custom_fields' => ['environment' => 'Staging', 'approved' => true]]);
    makeIssue($this->web, $this->ann, ['type' => 'task']);

    $cards = ($this->cards)();
    expect($cards['WEB-1']['card_fields'])->toBe([
        ['key' => 'severity', 'name' => 'Severity', 'type' => 'select', 'value' => 'S1'],
        ['key' => 'reviewer', 'name' => 'Reviewer', 'type' => 'user', 'value' => ['name' => 'Bob', 'email' => 'bob@example.com']],
        ['key' => 'approved', 'name' => 'Approved', 'type' => 'checkbox', 'value' => true],
    ])
        ->and($cards['WEB-2']['card_fields'])->toBe([['key' => 'approved', 'name' => 'Approved', 'type' => 'checkbox', 'value' => true]])
        ->and($cards['WEB-3']['card_fields'])->toBe([]);

    // Archived: off the card.
    app(CustomFieldService::class)->archive(field($this->ws, 'severity'), $this->ann);
    expect(collect(($this->cards)()['WEB-1']['card_fields'])->pluck('key')->all())->toBe(['reviewer', 'approved']);
});
