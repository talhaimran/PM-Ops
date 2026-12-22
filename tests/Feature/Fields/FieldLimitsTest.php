<?php

use App\Enums\Entitlement;
use App\Exceptions\PlanLimitReached;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\Entitlements;
use App\Services\IssueTypeService;
use Illuminate\Validation\ValidationException;

// Step 11 PR 1 (spec 4, 7.6, 11-D2, 11-R6): Free is catalog only with 3 enabled; the 25 own-field cap holds in every edition.

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->fields = app(CustomFieldService::class);
    $this->types = app(IssueTypeService::class);
    $this->type = fn (string $key) => $this->ws->issueTypes()->where('key', $key)->sole();
    $this->own = fn (string $name) => $this->fields->create($this->ws, $this->owner, ['name' => $name, 'type' => 'number', 'confirm' => true]);
    $this->limit = fn (Entitlement $key, string $value) => app(Entitlements::class)->set($this->ws, $key, $value, 'plan');
    $this->free = function () {
        ($this->limit)(Entitlement::CustomFieldsMode, 'catalog_only');
        ($this->limit)(Entitlement::CustomFieldsEnabledMax, '3');
        ($this->limit)(Entitlement::CustomFieldsOwnMax, '0');
    };
});

test('Free: creating an own field is refused with plan_limit, and the refusal is logged', function () {
    ($this->free)();

    try {
        ($this->own)('Score');
        $this->fail('created');
    } catch (PlanLimitReached $e) {
        expect($e->getMessage())->toBe('Your plan includes the predefined catalog only.')->and($e->toArray()['limit'])->toBe('custom_fields_mode');
    }
    expect($this->ws->customFields()->where('catalog', false)->count())->toBe(0)
        ->and(AuditLog::where('action', 'plan_limit.reached')->sole()->metadata['limit'])->toBe('custom_fields_mode');
});

test('Free: a 4th catalog field is refused; one already enabled elsewhere or swapped in the same list passes', function () {
    ($this->free)();
    $task = ($this->type)('task');

    expect(fn () => $this->types->setFields($task, $this->owner, [['field' => 'risk']]))
        ->toThrow(PlanLimitReached::class, 'Your plan allows 3 enabled catalog fields. Upgrade to add more.');
    // Severity is already on (Bug), so Task may have it too.
    $this->types->setFields($task, $this->owner, [['field' => 'severity']]);
    // Story swaps Acceptance criteria for Risk: still 3.
    $this->types->setFields(($this->type)('story'), $this->owner, [['field' => 'risk']]);

    expect($this->fields->enabledCatalogCount($this->ws))->toBe(3);
});

test('Free: restoring an archived catalog field a type still has counts as enabling it', function () {
    ($this->free)();
    $this->fields->archive(field($this->ws, 'environment'), $this->owner);
    expect($this->fields->enabledCatalogCount($this->ws))->toBe(2);
    $this->types->setFields(($this->type)('task'), $this->owner, [['field' => 'risk']]);

    expect(fn () => $this->fields->restore(field($this->ws, 'environment'), $this->owner))->toThrow(PlanLimitReached::class, 'Your plan allows 3 enabled catalog fields.');
    expect(field($this->ws, 'environment')->archived_at)->not->toBeNull();
    // A catalog field no type has is restored freely.
    $this->fields->archive(field($this->ws, 'effort'), $this->owner);
    $this->fields->restore(field($this->ws, 'effort'), $this->owner);
    expect(field($this->ws, 'effort')->archived_at)->toBeNull();
});

test('after a drop to Free nothing is switched off; adding an own field to a type is refused, keeping one is not', function () {
    ($this->own)('Score');
    ($this->own)('Weight');
    $task = ($this->type)('task');
    $this->types->setFields($task, $this->owner, [['field' => 'score']]);
    ($this->free)();

    $this->types->setFields($task, $this->owner, [['field' => 'score', 'required' => true]]);
    expect(fn () => $this->types->setFields($task, $this->owner, [['field' => 'score'], ['field' => 'weight']]))
        ->toThrow(PlanLimitReached::class, 'Your plan includes the predefined catalog only.')
        ->and(fn () => $this->fields->restore(tap(field($this->ws, 'weight'), fn ($f) => $this->fields->archive($f, $this->owner))->fresh(), $this->owner))
        ->toThrow(PlanLimitReached::class, 'Your plan includes the predefined catalog only.');
});

test('the 25 cap holds with no plan row (self-hosted); archive frees a slot and restore takes it back', function () {
    foreach (range(1, 25) as $n) {
        ($this->own)("Metric {$n}");
    }
    $message = 'You have 25 custom fields, the most a workspace can have. Archive one you no longer use, or enable a catalog field.';
    expect(fn () => ($this->own)('Metric 26'))->toThrow(ValidationException::class, $message);

    $this->fields->archive(field($this->ws, 'metric_1'), $this->owner);
    ($this->own)('Metric 26');
    expect(fn () => $this->fields->restore(field($this->ws, 'metric_1'), $this->owner))->toThrow(ValidationException::class, $message)
        // Catalog fields don't count.
        ->and($this->ws->customFields()->where('catalog', false)->whereNull('archived_at')->count())->toBe(25);
});

test('Paid: own_max 25 is the cap message; a lower own_max is a plan limit', function () {
    ($this->limit)(Entitlement::CustomFieldsMode, 'full');
    ($this->limit)(Entitlement::CustomFieldsOwnMax, '2');
    ($this->own)('Score');
    ($this->own)('Weight');

    expect(fn () => ($this->own)('Third'))->toThrow(PlanLimitReached::class, 'Your plan allows 2 custom fields. Upgrade to add more.');
    ($this->limit)(Entitlement::CustomFieldsOwnMax, '40');
    config(['pm.custom_fields_cap' => 2]);
    expect(fn () => ($this->own)('Third'))->toThrow(ValidationException::class, 'You have 2 custom fields, the most a workspace can have.');
});

test('cleanup A5 (CR2): own fields including archived stop at pm.custom_fields_total_cap; the message names the archived ones; restore is not a create', function () {
    config(['pm.custom_fields_total_cap' => 3]);
    foreach (['Metric A', 'Metric B', 'Metric C'] as $name) {
        ($this->own)($name);
    }
    $this->fields->archive(field($this->ws, 'metric_a'), $this->owner);
    $this->fields->archive(field($this->ws, 'metric_b'), $this->owner);

    expect(fn () => ($this->own)('Metric D'))->toThrow(ValidationException::class, 'You have 3 custom fields counting archived ones, the most a workspace can have. Delete archived fields you no longer need: Metric A, Metric B.');

    // Restoring adds no row, so it only answers to the live cap.
    $this->fields->restore(field($this->ws, 'metric_a'), $this->owner);
    $this->fields->delete(field($this->ws, 'metric_b'), $this->owner);
    expect(($this->own)('Metric D')->name)->toBe('Metric D');
});
