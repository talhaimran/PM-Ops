<?php

use App\Models\CustomField;
use App\Models\IssueType;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\IssueTypeService;
use App\Support\FieldCatalog;
use Illuminate\Validation\ValidationException;

// Step 11 PR 1 (spec 7.6, 11-R3, 11-D3, 11-R19): the predefined catalog, seeded per workspace, off until enabled on a type.

const CATALOG_KEYS = 'severity, environment, browser_device, root_cause, customer_impact, effort, business_value, risk, target_launch_date, '
    .'acceptance_criteria, customer, requested_by, reviewer, qa_owner, design_link, spec_document, approved, blocked_reason';

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->fields = app(CustomFieldService::class);
    $this->bound = fn (string $type) => IssueType::where('workspace_id', $this->ws->id)->where('key', $type)->sole()->fields()->with('field')->get()
        ->map(fn ($b) => $b->field->key.($b->required ? '!' : ''))->all();
});

test('a new workspace has the 18 catalog fields (no Team, 11-D3) with help, in catalog order', function () {
    $rows = CustomField::where('workspace_id', $this->ws->id)->orderBy('id')->get();

    expect($rows->pluck('key')->implode(', '))->toBe(CATALOG_KEYS)
        ->and($rows->every(fn ($f) => $f->catalog && $f->help && ! $f->archived_at))->toBeTrue()
        ->and($rows->pluck('name')->all())->not->toContain('Team')
        ->and(field($this->ws, 'severity')->options)->toEqual([['id' => 1, 'name' => 'S1'], ['id' => 2, 'name' => 'S2'], ['id' => 3, 'name' => 'S3'], ['id' => 4, 'name' => 'S4']])
        ->and(field($this->ws, 'environment')->type->value)->toBe('select')
        ->and(field($this->ws, 'browser_device')->type->value)->toBe('multi_select')
        ->and(field($this->ws, 'spec_document')->name)->toBe('Spec / document')
        ->and(field($this->ws, 'approved')->type->value)->toBe('checkbox')
        ->and(count(FieldCatalog::FIELDS))->toBe(18);
});

test('11-R3: Bug has Severity and Environment, Story has Acceptance criteria, none required; that is 3 enabled; Bug has its template', function () {
    expect(($this->bound)('bug'))->toBe(['severity', 'environment'])
        ->and(($this->bound)('story'))->toBe(['acceptance_criteria'])
        ->and(($this->bound)('task'))->toBe([])
        ->and($this->fields->enabledCatalogCount($this->ws))->toBe(3)
        ->and($this->ws->issueTypes()->where('key', 'bug')->value('description_template'))->toContain('## Steps to reproduce')->toContain('## Expected')->toContain('## Actual')
        ->and($this->ws->issueTypes()->where('key', 'task')->value('description_template'))->toBeNull();
});

test('seeding again adds nothing and does not re-add a default an Admin took off', function () {
    $bug = $this->ws->issueTypes()->where('key', 'bug')->sole();
    app(IssueTypeService::class)->setFields($bug, $this->owner, [['field' => 'severity']]);

    $this->fields->seed($this->ws);
    app(IssueTypeService::class)->seed($this->ws);

    expect(CustomField::where('workspace_id', $this->ws->id)->count())->toBe(18)->and(($this->bound)('bug'))->toBe(['severity']);
});

test('catalog fields can be renamed and get option and help edits, but never change type or get deleted', function () {
    $severity = $this->fields->update(field($this->ws, 'severity'), $this->owner, ['name' => 'Bug severity', 'options' => ['S1', 'S2', 'S3', 'S4', 'S5'], 'help' => 'Ours.']);

    expect($severity->only(['key', 'name', 'help', 'catalog']))->toBe(['key' => 'severity', 'name' => 'Bug severity', 'help' => 'Ours.', 'catalog' => true])
        ->and($severity->options)->toHaveCount(5)
        ->and(fn () => $this->fields->update($severity, $this->owner, ['type' => 'short_text']))->toThrow(ValidationException::class, "A field's type can't change.")
        ->and(fn () => $this->fields->delete($severity, $this->owner))->toThrow(ValidationException::class, "Catalog fields can't be deleted. Archive it instead.");
    expect(CustomField::whereKey($severity->id)->exists())->toBeTrue();
});

test('another workspace\'s catalog is its own: renaming here changes nothing there', function () {
    $eve = User::factory()->create();
    $beta = makeWorkspace($eve, 'beta');
    useWorkspace($this->ws, $this->owner);
    $this->fields->update(field($this->ws, 'risk'), $this->owner, ['name' => 'Danger']);

    expect(field($beta, 'risk')->name)->toBe('Risk')->and(field($this->ws, 'risk')->workspace_id)->not->toBe($beta->id);
});
