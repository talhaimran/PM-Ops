<?php

use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Enums\WorkspaceRole;
use App\Models\AuditLog;
use App\Models\CustomField;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\Entitlements;
use Inertia\Testing\AssertableInertia as Assert;

// Step 11 PR 3 (spec 7.6, 11-R5, R6, R7): Settings → Fields. The rules are CustomFieldService's; these are the web seams.

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->web = makeProject($this->owner, 'WEB');
    $this->ops = makeProject($this->owner, 'OPS', 'Operations');
    $this->ws = $this->web->workspace;
    $this->fields = app(CustomFieldService::class);
    $this->alex = User::factory()->create();
    $this->ws->addMember($this->alex, WorkspaceRole::Admin);
    $this->pat = addMember($this->web, User::factory()->create(), ProjectRole::Admin);
    $this->sam = addMember($this->web, User::factory()->create(), ProjectRole::Member);
    $this->free = function () {
        foreach ([[Entitlement::CustomFieldsMode, 'catalog_only'], [Entitlement::CustomFieldsEnabledMax, '3'], [Entitlement::CustomFieldsOwnMax, '0']] as [$key, $value]) {
            app(Entitlements::class)->set($this->ws, $key, $value, 'plan');
        }
    };
    $this->tier = fn () => $this->fields->create($this->ws, $this->owner, ['name' => 'Customer tier', 'type' => 'select', 'options' => ['Gold', 'Silver']]);
});

test('the page lists the catalog by group and own fields, with usage over visible projects and an archived flag', function () {
    $tier = ($this->tier)();
    $this->fields->archive(field($this->ws, 'risk'), $this->owner);
    $issue = makeIssue($this->web, $this->owner, ['custom_fields' => []]);
    fieldValue($issue, $tier, ['value_number' => 1]);

    $this->actingAs($this->owner)->get(w('/settings/fields'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('Workspaces/Settings/Fields')
        ->has('fields', 19)
        ->where('fields', fn ($fields) => collect($fields)->firstWhere('key', 'severity')['group'] === 'Bugs'
            && collect($fields)->firstWhere('key', 'risk')['archived'] === true
            && collect($fields)->firstWhere('key', 'customer_tier')['usage'] === ['issues' => 1, 'projects' => 1, 'hidden' => false]
            && collect($fields)->firstWhere('key', 'customer_tier')['group'] === null
            && collect($fields)->firstWhere('key', 'customer_tier')['options'] === [['id' => 1, 'name' => 'Gold'], ['id' => 2, 'name' => 'Silver']])
        ->where('limits.own', 1)->where('limits.cap', 25)->where('limits.catalog_only', false));
});

test('a project Admin sees usage over the projects they can see only, with a hidden flag', function () {
    $tier = ($this->tier)();
    fieldValue(makeIssue($this->ops, $this->owner), $tier, ['value_number' => 1]);

    $this->actingAs($this->pat)->get(w('/settings/fields'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('fields', fn ($fields) => collect($fields)->firstWhere('key', 'customer_tier')['usage'] === ['issues' => 0, 'projects' => 0, 'hidden' => true]
            && collect($fields)->firstWhere('key', 'customer_tier')['can_edit'] === false));
});

test('Members and viewers get 403 on every route; the library is unchanged', function () {
    $tier = ($this->tier)();
    $viewer = addMember($this->web, User::factory()->create(), ProjectRole::Viewer);

    foreach ([$this->sam, $viewer] as $person) {
        $this->actingAs($person)->get(w('/settings/fields'))->assertForbidden();
        $this->actingAs($person)->post(w('/settings/fields'), ['name' => 'Score', 'type' => 'number'])->assertForbidden();
        $this->actingAs($person)->patch(w("/settings/fields/{$tier->id}"), ['name' => 'Tier'])->assertForbidden();
        $this->actingAs($person)->post(w("/settings/fields/{$tier->id}/archive"))->assertForbidden();
        $this->actingAs($person)->delete(w("/settings/fields/{$tier->id}"))->assertForbidden();
    }
    expect($tier->fresh()->only(['name', 'archived_at']))->toBe(['name' => 'Customer tier', 'archived_at' => null])->and(CustomField::where('name', 'Score')->exists())->toBeFalse();
});

test('Owners, Admins and project Admins create a field; a near duplicate asks first (field_similar), then confirm passes', function () {
    foreach ([[$this->owner, 'Quality'], [$this->alex, 'Budget'], [$this->pat, 'Region']] as [$person, $name]) {
        $this->actingAs($person)->post(w('/settings/fields'), ['name' => $name, 'type' => 'number', 'help' => ' Out of ten '])->assertSessionHasNoErrors();
    }
    expect(CustomField::where('catalog', false)->count())->toBe(3)->and(field($this->ws, 'quality')->help)->toBe('Out of ten');

    $this->actingAs($this->owner)->post(w('/settings/fields'), ['name' => 'Severiti', 'type' => 'select', 'options' => ['a']])
        ->assertSessionHasErrors(['field_similar' => 'Severity already exists (Bugs catalog). Add Severiti anyway?']);
    expect(CustomField::where('name', 'Severiti')->exists())->toBeFalse();
    $this->actingAs($this->owner)->post(w('/settings/fields'), ['name' => 'Severiti', 'type' => 'select', 'options' => ['a'], 'confirm' => true])->assertSessionHasNoErrors();
    expect(CustomField::where('name', 'Severiti')->exists())->toBeTrue();
});

test('Free: creating and restoring an own field opens the plan-limit dialog and changes nothing', function () {
    $tier = ($this->tier)();
    $this->fields->archive($tier, $this->owner);
    ($this->free)();

    $this->actingAs($this->owner)->post(w('/settings/fields'), ['name' => 'Score', 'type' => 'number'])
        ->assertSessionHas('planLimit.limit', 'custom_fields_mode')->assertSessionHasErrors('plan_limit');
    $this->actingAs($this->owner)->post(w("/settings/fields/{$tier->id}/restore"))
        ->assertSessionHas('planLimit.limit', 'custom_fields_mode');
    expect(CustomField::where('name', 'Score')->exists())->toBeFalse()->and($tier->fresh()->archived_at)->not->toBeNull();
});

test('a rename gets the same near-duplicate warning as create, and confirm lets it through', function () {
    $tier = ($this->tier)();

    $this->actingAs($this->owner)->patch(w("/settings/fields/{$tier->id}"), ['name' => 'Severiti'])
        ->assertSessionHasErrors(['field_similar' => 'Severity already exists (Bugs catalog). Rename to Severiti anyway?']);
    expect($tier->fresh()->name)->toBe('Customer tier');
    $this->actingAs($this->owner)->patch(w("/settings/fields/{$tier->id}"), ['name' => 'Severiti', 'confirm' => true])->assertSessionHasNoErrors();
    expect($tier->fresh()->name)->toBe('Severiti')->and($tier->fresh()->key)->toBe('customer_tier');

    // A plain rename needs no confirm, and the field is never a duplicate of itself (letters only).
    $this->actingAs($this->owner)->patch(w("/settings/fields/{$tier->id}"), ['name' => 'Account tier', 'help' => 'Plan'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->patch(w("/settings/fields/{$tier->id}"), ['name' => 'ACCOUNT TIER'])->assertSessionHasNoErrors();
    expect($tier->fresh()->only(['name', 'help']))->toBe(['name' => 'ACCOUNT TIER', 'help' => 'Plan']);
});

test('options are edited through the page: rename by id, add, and a used one is refused with its count', function () {
    $tier = ($this->tier)();
    fieldValue(makeIssue($this->web, $this->owner), $tier, ['value_number' => 2]);

    $this->actingAs($this->owner)->patch(w("/settings/fields/{$tier->id}"), ['options' => [['id' => 1, 'name' => 'Gold+'], ['id' => 2, 'name' => 'Silver'], 'Bronze']])->assertSessionHasNoErrors();
    expect($tier->fresh()->options)->toEqual([['id' => 1, 'name' => 'Gold+'], ['id' => 2, 'name' => 'Silver'], ['id' => 3, 'name' => 'Bronze']]);
    $this->actingAs($this->owner)->patch(w("/settings/fields/{$tier->id}"), ['options' => [['id' => 1, 'name' => 'Gold+']]])
        ->assertSessionHasErrors(['options' => 'Silver is used by 1 issue. Change them first.']);
});

test('a project Admin edits a field only when every project holding a value is theirs; otherwise 403 without naming a project', function () {
    $tier = ($this->tier)();
    $this->actingAs($this->pat)->patch(w("/settings/fields/{$tier->id}"), ['help' => 'Plan'])->assertSessionHasNoErrors();
    expect($tier->fresh()->help)->toBe('Plan');

    fieldValue(makeIssue($this->ops, $this->owner), $tier, ['value_number' => 1]);
    $response = $this->actingAs($this->pat)->patch(w("/settings/fields/{$tier->id}"), ['help' => 'Other']);
    $response->assertForbidden();
    expect($response->getContent())->not->toContain('OPS')->and($tier->fresh()->help)->toBe('Plan');
    $this->actingAs($this->pat)->post(w("/settings/fields/{$tier->id}/archive"))->assertForbidden();
    $this->actingAs($this->alex)->post(w("/settings/fields/{$tier->id}/archive"))->assertSessionHasNoErrors();
    expect($tier->fresh()->archived_at)->not->toBeNull();
});

test('archive, restore and delete; delete is refused while a value exists and for catalog fields; every change is audited', function () {
    $tier = ($this->tier)();
    $this->actingAs($this->owner)->post(w("/settings/fields/{$tier->id}/archive"))->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post(w("/settings/fields/{$tier->id}/restore"))->assertSessionHasNoErrors();
    expect($tier->fresh()->archived_at)->toBeNull();

    fieldValue(makeIssue($this->web, $this->owner), $tier, ['value_number' => 1]);
    $this->actingAs($this->owner)->delete(w("/settings/fields/{$tier->id}"))->assertSessionHasErrors('field');
    $severity = field($this->ws, 'severity');
    $this->actingAs($this->owner)->delete(w("/settings/fields/{$severity->id}"))->assertSessionHasErrors('field');

    $score = $this->fields->create($this->ws, $this->owner, ['name' => 'Score', 'type' => 'number']);
    $this->actingAs($this->owner)->delete(w("/settings/fields/{$score->id}"))->assertSessionHasNoErrors();
    expect(CustomField::whereKey($score->id)->exists())->toBeFalse()
        ->and(AuditLog::whereIn('action', ['field.archived', 'field.restored', 'field.deleted'])->orderBy('id')->pluck('action')->all())->toBe(['field.archived', 'field.restored', 'field.deleted']);
});

test('another workspace\'s field id answers 404 with the valid choices', function () {
    $eve = User::factory()->create();
    $beta = makeWorkspace($eve, 'beta');
    $theirs = field($beta, 'severity');
    useWorkspace($this->ws, $this->owner);

    $this->actingAs($this->owner)->patchJson(w("/settings/fields/{$theirs->id}"), ['name' => 'x'])->assertNotFound();
    $this->actingAs($this->owner)->deleteJson(w('/settings/fields/999999'))->assertNotFound();
    expect($theirs->fresh()->name)->toBe('Severity');
});

test('a missing field id is a 403 for anyone who may not manage fields, so the field names are never listed', function () {
    $this->actingAs($this->sam)->patchJson(w('/settings/fields/999999'), ['name' => 'x'])->assertForbidden();
    $this->actingAs($this->sam)->deleteJson(w('/settings/fields/999999'))->assertForbidden();
    $this->actingAs($this->owner)->patchJson(w('/settings/fields/999999'), ['name' => 'x'])->assertNotFound();
});

test('a project Admin gets the page and its tab right; the Member does not', function () {
    $this->actingAs($this->pat)->get(w('/settings/fields'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('workspace.can_manage_fields', true));
    $this->actingAs($this->sam)->get(w('/settings/usage'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('workspace.can_manage_fields', false));
});

test('a suspended workspace shows the page read-only: read_only is sent and nothing is editable', function () {
    $this->ws->forceFill(['suspended_at' => now()])->save();

    $this->actingAs($this->owner)->get(w('/settings/fields'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('read_only', true)->where('fields', fn ($f) => collect($f)->every(fn ($row) => $row['can_edit'] === false)));
});

test('the limits on the page are the service\'s (the rule create and restore enforce)', function () {
    ($this->tier)();
    $expected = $this->fields->limits($this->ws);

    $this->actingAs($this->owner)->get(w('/settings/fields'))->assertInertia(fn (Assert $p) => $p->where('limits', $expected)->where('read_only', false));
    expect($expected)->toBe(['own' => 1, 'cap' => 25, 'catalog_only' => false, 'enabled' => 3, 'enabled_max' => null]);
});

test('cleanup A5: a person without the right gets 403 before any 422 on the preset, field save and type fields forms', function () {
    $tier = ($this->tier)();
    $bug = $this->ws->issueTypes()->where('key', 'bug')->sole();
    $this->actingAs($this->sam);

    $this->post(w('/settings/issue-types/presets'), ['preset' => 'nope'])->assertForbidden();
    $this->post(w('/settings/fields'), [])->assertForbidden();
    $this->patch(w("/settings/fields/{$tier->id}"), ['name' => str_repeat('x', 99)])->assertForbidden();
    $this->put(w("/settings/issue-types/{$bug->id}/fields"), ['fields' => 'x'])->assertForbidden();

    // The right person still gets the 422.
    $this->actingAs($this->owner)->post(w('/settings/issue-types/presets'), ['preset' => 'nope'])->assertSessionHasErrors('preset');
});
