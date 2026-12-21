<?php

use App\Models\AuditLog;
use App\Models\IssueTypeField;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\FieldValueService;
use App\Services\IssueTypeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Step 11 PR 1 (11-R9, 11-R19): an issue type's fields (order, required, defaults, on cards) and its description template.

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->web = makeProject($this->owner, 'WEB');
    $this->ws = $this->web->workspace;
    $this->types = app(IssueTypeService::class);
    $this->fields = app(CustomFieldService::class);
    $this->bug = $this->ws->issueTypes()->where('key', 'bug')->sole();
    $this->task = $this->ws->issueTypes()->where('key', 'task')->sole();
    $this->rows = fn ($type) => IssueTypeField::where('issue_type_id', $type->id)->orderBy('position')->with('field')->get()
        ->map(fn ($b) => [$b->field->key, $b->position, $b->required, $b->default, $b->on_card])->all();
});

test('setFields replaces the list in order: position, required, defaults stored as option ids, on card', function () {
    $this->types->setFields($this->bug, $this->owner, [
        ['field' => 'Environment', 'required' => true, 'default' => 'production', 'on_card' => true],
        ['field' => 'severity', 'required' => true, 'on_card' => true],
        ['field' => 'browser_device', 'default' => ['Safari', 'Chrome']],
        ['field' => 'approved', 'default' => true],
        ['field' => 'business_value', 'default' => '8.25', 'on_card' => true],
        ['field' => 'customer', 'default' => '  Acme  '],
    ]);

    expect(($this->rows)($this->bug))->toBe([
        ['environment', 0, true, 1, true],
        ['severity', 1, true, null, true],
        ['browser_device', 2, false, [3, 1], false],
        ['approved', 3, false, true, false],
        ['business_value', 4, false, '8.25', true],
        ['customer', 5, false, 'Acme', false],
    ]);
    $audit = AuditLog::where('action', 'issue_type.updated')->sole();
    expect($audit->target_label)->toBe('Bug')->and($audit->metadata)->toEqual([
        'before' => ['fields' => ['Severity', 'Environment']],
        'after' => ['fields' => [
            'Environment (required, default Production, on card)', 'Severity (required, on card)', 'Browser / device (default Safari, Chrome)',
            'Approved (default true)', 'Business value (default 8.25, on card)', 'Customer (default Acme)',
        ]],
    ]);

    // The same list again changes nothing and logs nothing.
    $this->types->setFields($this->bug, $this->owner, [
        ['field' => 'environment', 'required' => true, 'default' => 'Production', 'on_card' => true],
        ['field' => 'severity', 'required' => true, 'on_card' => true],
        ['field' => 'browser_device', 'default' => ['Safari', 'Chrome']],
        ['field' => 'approved', 'default' => true],
        ['field' => 'business_value', 'default' => 8.25, 'on_card' => true],
        ['field' => 'customer', 'default' => 'Acme'],
    ]);
    expect(AuditLog::where('action', 'issue_type.updated')->count())->toBe(1);
});

test('11-R9: at most 3 on cards, and only select, multi-select, user, date, number and checkbox fields', function () {
    $set = fn (array $fields) => fn () => $this->types->setFields($this->bug, $this->owner, $fields);

    expect($set([['field' => 'severity', 'on_card' => true], ['field' => 'environment', 'on_card' => true], ['field' => 'risk', 'on_card' => true], ['field' => 'effort', 'on_card' => true]]))
        ->toThrow(ValidationException::class, 'At most 3 fields can show on cards. On cards: Severity, Environment, Risk, Effort.')
        ->and($set([['field' => 'root_cause', 'on_card' => true]]))->toThrow(ValidationException::class, "Root cause can't show on cards. Card fields are select, multi-select, user, date, number and checkbox fields.")
        ->and($set([['field' => 'design_link', 'on_card' => true]]))->toThrow(ValidationException::class, "Design link can't show on cards.");
    expect(($this->rows)($this->bug))->toHaveCount(2);
});

test('11-R9: defaults are validated as values and only some kinds take one', function (string $field, mixed $default, string $message) {
    expect(fn () => $this->types->setFields($this->task, $this->owner, [['field' => $field, 'default' => $default]]))->toThrow(ValidationException::class, $message);
    expect(($this->rows)($this->task))->toBe([]);
})->with([
    'unknown option' => ['severity', 'S9', 'Severity has no option "S9". Options: S1, S2, S3, S4.'],
    'option id for a name' => ['severity', 2, 'Severity takes an option name. Options: S1, S2, S3, S4.'],
    'multi duplicate' => ['browser_device', ['Chrome', 'chrome'], 'Browser / device lists "chrome" twice.'],
    'multi too many' => ['browser_device', array_fill(0, 21, 'Chrome'), 'Browser / device takes at most 20 options.'],
    'multi string' => ['browser_device', 'Chrome', 'Browser / device takes a list of option names.'],
    'number with letters' => ['business_value', '12abc', 'Business value takes a number with at most 15 digits, up to 4 after the point.'],
    'number overflow' => ['business_value', 1e400, 'Business value takes a number'],
    'number too precise' => ['business_value', '1.23456', 'Business value takes a number'],
    'checkbox' => ['approved', 'yes', 'Approved takes true or false.'],
    'short text too long' => ['customer', str_repeat('a', 256), 'Customer takes text up to 255 characters.'],
    'short text array' => ['customer', ['a'], 'Customer takes text up to 255 characters.'],
    'long text' => ['root_cause', 'x', "Root cause can't have a default. Defaults are for select, multi-select, checkbox, number and short text fields."],
    'date' => ['target_launch_date', '2027-01-31', "Target launch date can't have a default."],
    'user' => ['reviewer', 'a@example.com', "Reviewer can't have a default."],
    'url' => ['design_link', 'https://example.com', "Design link can't have a default."],
]);

test('unknown, archived, duplicated and other-workspace fields are refused, listing this workspace\'s live fields', function () {
    $eve = User::factory()->create();
    $beta = makeWorkspace($eve, 'beta');
    $this->fields->create($beta, $eve, ['name' => 'Beta only', 'type' => 'number']);
    useWorkspace($this->ws, $this->owner);
    $this->fields->archive(field($this->ws, 'risk'), $this->owner);
    $set = fn (array $fields) => fn () => $this->types->setFields($this->task, $this->owner, $fields);

    try {
        $set([['field' => 'beta_only']])();
        $this->fail('accepted');
    } catch (ValidationException $e) {
        expect($e->errors()['fields.0.field'][0])->toStartWith('Unknown field "beta_only". Fields in this workspace: Severity, ')->not->toContain('Beta only')->not->toContain('Risk');
    }
    expect($set([['field' => 'risk']]))->toThrow(ValidationException::class, 'Risk is archived. Restore it first.')
        ->and($set([['field' => 'severity'], ['field' => 'Severity']]))->toThrow(ValidationException::class, 'Severity is listed twice.')
        ->and($set([['field' => ['x']]]))->toThrow(ValidationException::class, 'The fields.0.field field must be a string.');
});

test('an archived field\'s binding is kept when the list is replaced; removing a field keeps its values', function () {
    $this->types->setFields($this->bug, $this->owner, [['field' => 'severity'], ['field' => 'environment'], ['field' => 'risk']]);
    $issue = makeIssue($this->web, $this->owner, ['type' => 'bug']);
    fieldValue($issue, field($this->ws, 'environment'), ['value_number' => 1]);
    $this->fields->archive(field($this->ws, 'risk'), $this->owner);

    $this->types->setFields($this->bug, $this->owner, [['field' => 'severity']]);

    expect(array_column(($this->rows)($this->bug), 0))->toBe(['severity', 'risk'])
        ->and(DB::table('issue_field_values')->where('issue_id', $issue->id)->count())->toBe(1);
});

test('11-R19: the description template is set, cleared and audited without its text; at most 5,000 characters', function () {
    $this->types->setTemplate($this->task, $this->owner, "  ## Goal\n\n  ");
    expect($this->task->fresh()->description_template)->toBe('## Goal');
    $this->types->setTemplate($this->task->fresh(), $this->owner, '   ');
    expect($this->task->fresh()->description_template)->toBeNull()
        ->and(AuditLog::where('action', 'issue_type.updated')->pluck('metadata')->all())->toEqual([['template_changed' => true], ['template_changed' => true]])
        ->and(fn () => $this->types->setTemplate($this->task, $this->owner, str_repeat('a', 5001)))->toThrow(ValidationException::class, 'must not be greater than 5000 characters');
});

test('cleanup A5: a number default is stored as its normal string, so 15 digits read back exactly', function () {
    $stored = fn () => DB::table('issue_type_fields')->where('issue_type_id', $this->bug->id)->value('default');

    $this->types->setFields($this->bug, $this->owner, [['field' => 'business_value', 'default' => '123456789012345']]);
    expect($stored())->toBe('"123456789012345"')
        ->and(app(FieldValueService::class)->schema($this->bug->fresh())['properties']->business_value['default'])->toBe(123456789012345);

    $this->types->setFields($this->bug, $this->owner, [['field' => 'business_value', 'default' => 12345678901.1234]]);
    expect($stored())->toBe('"12345678901.1234"');
});
