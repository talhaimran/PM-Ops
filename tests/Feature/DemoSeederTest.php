<?php

use App\Models\Issue;
use App\Models\Workspace;
use App\Services\FieldValueService;
use Database\Seeders\DemoSeeder;

// Step 11 PR 5: the demo seed makes custom fields through the services: an own field, Bug's fields, Severity required on create.

test('the demo workspace has Customer tier, Severity required on Bug and values on every demo bug', function () {
    $this->seed(DemoSeeder::class);

    $workspace = Workspace::where('slug', 'demo')->sole();
    $tier = $workspace->customFields()->where('key', 'customer_tier')->sole();
    $bug = $workspace->issueTypes()->where('key', 'bug')->sole();
    expect($tier->catalog)->toBeFalse()->and($tier->type->value)->toBe('select')->and(collect($tier->options)->pluck('name')->all())->toBe(['Free', 'Pro', 'Enterprise']);

    $fields = $bug->fields()->with('field')->orderBy('position')->get();
    expect($fields->pluck('field.key')->all())->toBe(['severity', 'environment', 'customer_tier'])
        ->and($fields->firstWhere('field.key', 'severity')->required)->toBeTrue();

    $bugs = Issue::where('issue_type_id', $bug->id)->get();
    expect($bugs->count())->toBeGreaterThanOrEqual(6);
    $bugs->each(fn (Issue $i) => expect(app(FieldValueService::class)->present($i))->toHaveKey('severity'));
    expect(app(FieldValueService::class)->present(Issue::where('title', 'Cart total rounds wrong with 3+ discounts')->sole()))->toBe(['severity' => 'S2', 'environment' => 'Production', 'customer_tier' => 'Enterprise']);
});
