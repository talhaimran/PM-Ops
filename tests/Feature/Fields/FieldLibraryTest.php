<?php

use App\Enums\ProjectRole;
use App\Models\AuditLog;
use App\Models\CustomField;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use App\Services\WorkspaceMemberService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Step 11 PR 1 (spec 7.6, 11-R1, R2, R7, R8): the workspace field library, written only by CustomFieldService.

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->web = makeProject($this->owner, 'WEB');
    $this->ws = $this->web->workspace;
    $this->fields = app(CustomFieldService::class);
    $this->tier = fn () => $this->fields->create($this->ws, $this->owner, ['name' => 'Customer tier', 'type' => 'select', 'options' => ['Gold', 'Silver']]);
});

test('create: the key comes from the name, options get ids, and field.created is audited', function () {
    $field = ($this->tier)();

    expect($field->only(['key', 'name', 'catalog']))->toBe(['key' => 'customer_tier', 'name' => 'Customer tier', 'catalog' => false])
        ->and($field->type->value)->toBe('select')
        ->and($field->options)->toEqual([['id' => 1, 'name' => 'Gold'], ['id' => 2, 'name' => 'Silver']]);
    $audit = AuditLog::where('action', 'field.created')->sole();
    expect($audit->target_label)->toBe('Customer tier')->and($audit->metadata)->toEqual(['key' => 'customer_tier', 'type' => 'select', 'options' => ['Gold', 'Silver']]);
});

test('11-R2: keys are readable, collide to _2 with any field (catalog and archived too), and never change', function () {
    expect($this->fields->create($this->ws, $this->owner, ['name' => 'QA lead (EU)', 'type' => 'user'])->key)->toBe('qa_lead_eu')
        ->and($this->fields->create($this->ws, $this->owner, ['name' => '2nd reviewer', 'type' => 'user'])->key)->toBe('field_2nd_reviewer');

    // "Root-cause" is near "Root cause" (catalog), so it needs confirm; its key root_cause is taken.
    $root = $this->fields->create($this->ws, $this->owner, ['name' => 'Root-cause', 'type' => 'short_text', 'confirm' => true]);
    expect($root->key)->toBe('root_cause_2');
    $this->fields->archive($root, $this->owner);
    expect($this->fields->create($this->ws, $this->owner, ['name' => 'Root_cause', 'type' => 'short_text', 'confirm' => true])->key)->toBe('root_cause_3');

    $renamed = $this->fields->update($root->fresh(), $this->owner, ['name' => 'Cause of failure']);
    expect($renamed->key)->toBe('root_cause_2')->and($renamed->name)->toBe('Cause of failure');
});

test('11-R2: resolve takes the key or the name in any case, the exact key before a name equal to it, and lists this workspace\'s fields only', function () {
    $tier = ($this->tier)();
    // A field named like the catalog QA owner's key: its own key collides (qa_owner_2). The exact key "qa_owner" stays the
    // catalog field (keys are fixed); another case of it is a name match, so it resolves to the new field.
    $named = $this->fields->create($this->ws, $this->owner, ['name' => 'qa_owner', 'type' => 'short_text', 'confirm' => true]);

    expect($named->key)->toBe('qa_owner_2')
        ->and($this->fields->resolve($this->ws, 'CUSTOMER TIER')->id)->toBe($tier->id)
        ->and($this->fields->resolve($this->ws, 'customer_tier')->id)->toBe($tier->id)
        ->and($this->fields->resolve($this->ws, 'qa_owner')->key)->toBe('qa_owner')
        ->and($this->fields->resolve($this->ws, 'QA_OWNER')->id)->toBe($named->id)
        ->and($this->fields->resolve($this->ws, 'QA owner')->key)->toBe('qa_owner');

    $eve = User::factory()->create();
    $beta = makeWorkspace($eve, 'beta');
    $this->fields->create($beta, $eve, ['name' => 'Beta only', 'type' => 'number']);
    useWorkspace($this->ws, $this->owner);
    expect(fn () => $this->fields->resolve($this->ws, 'beta_only'))->toThrow(ValidationException::class, 'Unknown field "beta_only". Fields in this workspace: ');
    try {
        $this->fields->resolve($this->ws, 'beta_only');
    } catch (ValidationException $e) {
        expect($e->errors()['custom_fields'][0])->toContain('Customer tier')->not->toContain('Beta only');
    }
});

test('11-R2: names are trimmed, at most 40, with no comma, unique in any case; near-duplicates warn until confirmed', function () {
    ($this->tier)();
    $make = fn (array $data) => fn () => $this->fields->create($this->ws, $this->owner, ['type' => 'short_text', ...$data]);

    expect($make(['name' => '  customer TIER ']))->toThrow(ValidationException::class, 'A field named "customer TIER" already exists.')
        ->and($make(['name' => 'Tier, level']))->toThrow(ValidationException::class, "A field name can't contain a comma.")
        ->and($make(['name' => str_repeat('a', 41)]))->toThrow(ValidationException::class, 'must not be greater than 40 characters')
        ->and($make(['name' => '   ']))->toThrow(ValidationException::class, 'The name field is required.')
        ->and($make(['name' => 'Odd', 'type' => 'formula']))->toThrow(ValidationException::class, 'Types: short_text, long_text, number, date, select, multi_select, user, checkbox, url.');

    try {
        $make(['name' => 'Severiti'])();
        $this->fail('no warning');
    } catch (ValidationException $e) {
        expect($e->errors())->toBe(['field_similar' => ['Severity already exists (Bugs catalog). Add Severiti anyway?']]);
    }
    expect($make(['name' => 'Customer tiers']))->toThrow(ValidationException::class, 'Customer tier already exists. Add Customer tiers anyway?')
        // Short names only match exactly (after dropping non-letters and a trailing s).
        ->and($make(['name' => 'Risks']))->toThrow(ValidationException::class, 'Risk already exists (Planning catalog).');
    expect($make(['name' => 'Severiti', 'confirm' => true])()->key)->toBe('severiti')
        ->and($make(['name' => 'Rusk'])()->name)->toBe('Rusk');
});

test('11-R8: options are names, unique in a field, at most 60 characters and 100 options; only selects have them', function () {
    $make = fn (string $type, mixed $options) => fn () => $this->fields->create($this->ws, $this->owner, ['name' => 'Plan', 'type' => $type, 'options' => $options]);

    expect($make('select', []))->toThrow(ValidationException::class, 'A select field needs at least one option.')
        ->and($make('select', ['Gold', 'gold ']))->toThrow(ValidationException::class, '"gold" is listed twice.')
        ->and($make('multi_select', [str_repeat('x', 61)]))->toThrow(ValidationException::class, 'An option name is at most 60 characters.')
        ->and($make('select', ['A, B']))->toThrow(ValidationException::class, "An option name can't contain a comma.")
        ->and($make('select', range(1, 101)))->toThrow(ValidationException::class, 'A field has at most 100 options.')
        ->and($make('select', [['bad' => 1]]))->toThrow(ValidationException::class, 'Each option is a name')
        ->and($make('number', ['One']))->toThrow(ValidationException::class, 'Only select and multi-select fields have options.');
});

test('an option can\'t be named exactly "none", the Empty filter keyword; None works and the migration renames an older "none"', function () {
    $refused = 'Option name "none" is kept for the Empty filter. Use None instead.';
    expect(fn () => $this->fields->create($this->ws, $this->owner, ['name' => 'Plan', 'type' => 'select', 'options' => ['Gold', 'none']]))
        ->toThrow(ValidationException::class, $refused);
    $tier = ($this->tier)();
    expect(fn () => $this->fields->update($tier, $this->owner, ['options' => [['id' => 1, 'name' => 'none'], 'Silver']]))->toThrow(ValidationException::class, $refused);
    expect($this->fields->update($tier, $this->owner, ['options' => ['Gold', 'Silver', 'None']])->options)->toContain(['id' => 3, 'name' => 'None']);

    // A field saved with "none" before this rule: the migration renames it (and a removed one), keeping ids and values.
    DB::table('custom_fields')->where('id', $tier->id)->update(['options' => json_encode([['id' => 1, 'name' => 'none'], ['id' => 2, 'name' => 'Silver'], ['id' => 3, 'name' => 'none x'], ['id' => 4, 'name' => 'none', 'removed' => true]])]);
    $issue = makeIssue($this->web, $this->owner);
    fieldValue($issue, $tier, ['value_number' => 1]);
    (require database_path('migrations/2026_12_28_000002_rename_none_field_options.php'))->up();

    expect(json_decode(DB::table('custom_fields')->where('id', $tier->id)->value('options'), true))
        ->toBe([['id' => 1, 'name' => 'None'], ['id' => 2, 'name' => 'Silver'], ['id' => 3, 'name' => 'none x'], ['id' => 4, 'name' => 'None', 'removed' => true]])
        ->and($tier->fresh()->option('None')['id'])->toBe(1);
});

test('11-R8: renaming an option keeps values; options are added and reordered; type never changes', function () {
    $tier = ($this->tier)();
    $issue = makeIssue($this->web, $this->owner);
    fieldValue($issue, $tier, ['value_number' => 1]);

    $tier = $this->fields->update($tier, $this->owner, ['options' => ['Bronze', ['id' => 2, 'name' => 'Silver'], ['id' => 1, 'name' => 'Platinum']], 'help' => 'The customer\'s plan.']);

    expect($tier->options)->toEqual([['id' => 3, 'name' => 'Bronze'], ['id' => 2, 'name' => 'Silver'], ['id' => 1, 'name' => 'Platinum']])
        ->and($tier->help)->toBe('The customer\'s plan.')
        ->and(DB::table('issue_field_values')->where('custom_field_id', $tier->id)->value('value_number'))->toEqual(1)
        ->and($tier->option('platinum'))->toBe(['id' => 1, 'name' => 'Platinum']);
    $audit = AuditLog::where('action', 'field.updated')->sole();
    expect($audit->metadata)->toEqual(['before' => ['options' => ['Gold', 'Silver'], 'help' => null], 'after' => ['options' => ['Bronze', 'Silver', 'Platinum'], 'help' => 'The customer\'s plan.']]);

    expect(fn () => $this->fields->update($tier, $this->owner, ['type' => 'multi_select']))->toThrow(ValidationException::class, "A field's type can't change. Make a new field instead.")
        ->and(fn () => $this->fields->update($tier, $this->owner, ['options' => [['id' => 9, 'name' => 'X']]]))->toThrow(ValidationException::class, 'Option 9 doesn\'t exist. Options: Bronze, Silver, Platinum.');
});

test('11-R8: removing an option still used (a soft-deleted issue\'s too) or set as a type\'s default is refused', function () {
    $tier = ($this->tier)();
    $issue = makeIssue($this->web, $this->owner);
    fieldValue($issue, $tier, ['value_number' => 2]);
    app(IssueService::class)->delete($issue, $this->owner);

    expect(fn () => $this->fields->update($tier, $this->owner, ['options' => ['Gold']]))->toThrow(ValidationException::class, 'Silver is used by 1 deleted issue. Change them first. Deleted issues are removed for good 30 days after deletion.');

    DB::table('issue_field_values')->delete();
    $task = $this->ws->issueTypes()->where('key', 'task')->sole();
    app(IssueTypeService::class)->setFields($task, $this->owner, [['field' => 'customer_tier', 'default' => 'Silver']]);
    expect(fn () => $this->fields->update($tier, $this->owner, ['options' => ['Gold']]))->toThrow(ValidationException::class, 'Silver is the default on Task. Change the default first.');

    app(IssueTypeService::class)->setFields($task, $this->owner, [['field' => 'customer_tier']]);
    expect($this->fields->update($tier, $this->owner, ['options' => ['Gold']])->options)->toEqual([['id' => 1, 'name' => 'Gold']]);
});

test('11-R7: archive hides nothing it holds: values and type bindings stay, restore brings it back; both audited', function () {
    $tier = ($this->tier)();
    $task = $this->ws->issueTypes()->where('key', 'task')->sole();
    app(IssueTypeService::class)->setFields($task, $this->owner, [['field' => 'customer_tier', 'on_card' => true]]);
    fieldValue(makeIssue($this->web, $this->owner), $tier, ['value_number' => 1]);

    $this->fields->archive($tier, $this->owner);
    expect($tier->fresh()->archived_at)->not->toBeNull()
        ->and(CustomField::live()->whereKey($tier->id)->exists())->toBeFalse()
        ->and(DB::table('issue_field_values')->count())->toBe(1)
        ->and(DB::table('issue_type_fields')->where('custom_field_id', $tier->id)->count())->toBe(1);

    $this->fields->restore($tier->fresh(), $this->owner);
    expect($tier->fresh()->archived_at)->toBeNull()
        ->and(AuditLog::whereIn('action', ['field.archived', 'field.restored'])->orderBy('id')->pluck('action')->all())->toBe(['field.archived', 'field.restored']);
});

test('11-R7: delete only an own field with no value (soft-deleted issues count); it takes its bindings; catalog fields never', function () {
    $tier = ($this->tier)();
    $task = $this->ws->issueTypes()->where('key', 'task')->sole();
    app(IssueTypeService::class)->setFields($task, $this->owner, [['field' => 'customer_tier']]);
    $issue = makeIssue($this->web, $this->owner);
    fieldValue($issue, $tier, ['value_number' => 1]);
    app(IssueService::class)->delete($issue, $this->owner);

    expect(fn () => $this->fields->delete($tier, $this->owner))->toThrow(ValidationException::class, 'Customer tier is used by 1 issue. Archive it instead.')
        ->and(fn () => $this->fields->delete(field($this->ws, 'severity'), $this->owner))->toThrow(ValidationException::class, "Catalog fields can't be deleted. Archive it instead.");

    DB::table('issue_field_values')->delete();
    $this->fields->delete($tier, $this->owner);
    expect(CustomField::find($tier->id))->toBeNull()
        ->and(DB::table('issue_type_fields')->where('custom_field_id', $tier->id)->exists())->toBeFalse()
        ->and(AuditLog::where('action', 'field.deleted')->sole()->target_label)->toBe('Customer tier');
});

test('11-R7: usage counts issues and projects the viewer can see and flags the rest as hidden', function () {
    $tier = ($this->tier)();
    $ops = makeProject($this->owner, 'OPS');
    fieldValue(makeIssue($this->web, $this->owner), $tier, ['value_number' => 1]);
    fieldValue(makeIssue($this->web, $this->owner), $tier, ['value_number' => 2]);
    fieldValue(makeIssue($ops, $this->owner), $tier, ['value_number' => 1]);
    $multi = $this->fields->create($this->ws, $this->owner, ['name' => 'Regions', 'type' => 'multi_select', 'options' => ['EU', 'US']]);
    $both = makeIssue($ops, $this->owner);
    fieldValue($both, $multi, ['value_number' => 1]);
    fieldValue($both, $multi, ['value_number' => 2], 1);

    expect($this->fields->usage($this->ws, $this->owner))->toBe([
        $tier->id => ['issues' => 3, 'projects' => 2, 'hidden' => false],
        $multi->id => ['issues' => 1, 'projects' => 1, 'hidden' => false],
    ]);

    $sam = User::factory()->create();
    addMember($this->web, $sam, ProjectRole::Member);
    asWorkspaceMember($sam);
    expect($this->fields->usage($this->ws, $sam))->toBe([
        $tier->id => ['issues' => 2, 'projects' => 1, 'hidden' => true],
        $multi->id => ['issues' => 0, 'projects' => 0, 'hidden' => true],
    ]);
});

test('deleting an account takes its user-field values with it (value_user_id cascades), never a server error', function () {
    $reviewer = field($this->ws, 'reviewer');
    $sam = addMember($this->web, User::factory()->create(), ProjectRole::Member);
    fieldValue(makeIssue($this->web, $this->owner), $reviewer, ['value_user_id' => $sam->id]);

    app(WorkspaceMemberService::class)->deleteAccount($sam);

    expect(User::find($sam->id))->toBeNull()->and(DB::table('issue_field_values')->count())->toBe(0);
});

test('11-R2: a type\'s field refs match like resolve: any case and any accent', function () {
    // By name, not key (cafe_creme): only the collation matches "cafe creme" to "Café crème".
    $this->fields->create($this->ws, $this->owner, ['name' => 'Café crème', 'type' => 'number']);
    $task = $this->ws->issueTypes()->where('key', 'task')->sole();

    app(IssueTypeService::class)->setFields($task, $this->owner, [['field' => 'cafe creme'], ['field' => 'SEVERITY']]);

    expect($task->fields()->with('field')->get()->map(fn ($b) => $b->field->name)->all())->toBe(['Café crème', 'Severity']);
});

test('11-R8: an option refusal counts only what the person can see and says "and others" for the rest; a hidden project is never named', function () {
    $ops = makeProject($this->owner, 'OPS', 'Operations');
    $tier = ($this->tier)();
    $sam = addMember($this->web, User::factory()->create(), ProjectRole::Member);
    fieldValue(makeIssue($this->web, $this->owner), $tier, ['value_number' => 2]);
    fieldValue(makeIssue($ops, $this->owner), $tier, ['value_number' => 2]);
    // The policy keeps such a person from editing, so the wording is checked on the check itself.
    $refuse = function (User $who) use ($tier) {
        $check = new ReflectionMethod(CustomFieldService::class, 'ensureOptionsUnused');

        try {
            $check->invoke($this->fields, $tier->fresh(), [2], $who);
        } catch (ValidationException $e) {
            return $e->errors()['options'][0];
        }
    };
    $both = ($refuse)($this->owner);
    $some = ($refuse)($sam);
    fieldValue(makeIssue($ops, $this->owner), $tier, ['value_number' => 1]);
    DB::table('issue_field_values')->whereIn('issue_id', fn ($q) => $q->select('id')->from('issues')->where('project_id', $this->web->id))->delete();
    $none = ($refuse)($sam);

    expect($both)->toBe('Silver is used by 2 issues. Change them first.')
        ->and($some)->toBe("Silver is used by 1 issue, and others in projects you can't see. Change them first.")
        ->and($none)->toBe("Silver is used by issues in projects you can't see. Change them first.")
        ->and($some.$none)->not->toContain('OPS')->not->toContain('Operations');
});
