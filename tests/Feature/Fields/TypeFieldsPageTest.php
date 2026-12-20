<?php

use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Enums\WorkspaceRole;
use App\Models\AuditLog;
use App\Models\IssueTypeField;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\Entitlements;
use App\Services\IssueTypeService;
use Inertia\Testing\AssertableInertia as Assert;

// Step 11 PR 3 (11-R4, R9, R19): a type's fields, its template and the Spike / Incident presets, on Settings → Issue types.

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->web = makeProject($this->owner, 'WEB');
    $this->ws = $this->web->workspace;
    $this->alex = User::factory()->create();
    $this->ws->addMember($this->alex, WorkspaceRole::Admin);
    $this->pat = addMember($this->web, User::factory()->create(), ProjectRole::Admin);
    $this->type = fn (string $key) => $this->ws->issueTypes()->where('key', $key)->sole();
    $this->free = function (int $enabled = 3) {
        foreach ([[Entitlement::CustomFieldsMode, 'catalog_only'], [Entitlement::CustomFieldsEnabledMax, (string) $enabled], [Entitlement::CustomFieldsOwnMax, '0']] as [$key, $value]) {
            app(Entitlements::class)->set($this->ws, $key, $value, 'plan');
        }
    };
});

test('the page carries each type\'s fields (defaults as names), its template and the library to add from', function () {
    $this->actingAs($this->owner)->get(w('/settings/issue-types'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('types', function ($types) {
            $bug = collect($types)->firstWhere('key', 'bug');
            $story = collect($types)->firstWhere('key', 'story');

            return array_column($bug['fields'], 'key') === ['severity', 'environment'] && $bug['description_template'] === IssueTypeService::BUG_TEMPLATE
                && $story['fields'][0]['key'] === 'acceptance_criteria' && $story['fields'][0]['type'] === 'long_text' && $story['description_template'] === null;
        })
        ->where('library', fn ($lib) => count($lib) === 18 && collect($lib)->firstWhere('key', 'severity')['group'] === 'Bugs'
            && collect($lib)->firstWhere('key', 'severity')['options'] === ['S1', 'S2', 'S3', 'S4'])
        ->where('presets', [
            ['key' => 'spike', 'name' => 'Spike', 'icon' => 'FlaskConical', 'added' => false],
            ['key' => 'incident', 'name' => 'Incident', 'icon' => 'Siren', 'added' => false],
        ])
        ->where('library', fn ($lib) => collect($lib)->firstWhere('key', 'severity')['fits_on_card'] === true && collect($lib)->firstWhere('key', 'root_cause')['fits_on_card'] === false
            && collect($lib)->firstWhere('key', 'customer')['takes_default'] === true));
});

test('Owners and Admins save a type\'s fields in order with required, default and on card; the audit row lists them', function () {
    $bug = ($this->type)('bug');
    $body = ['fields' => [
        ['field' => 'environment', 'required' => true, 'default' => 'Production', 'on_card' => true],
        ['field' => 'severity', 'required' => false, 'default' => null, 'on_card' => false],
        ['field' => 'approved', 'required' => false, 'default' => true, 'on_card' => false],
    ]];
    foreach ([$this->owner, $this->alex] as $person) {
        $this->actingAs($person)->put(w("/settings/issue-types/{$bug->id}/fields"), $body)->assertSessionHasNoErrors();
    }

    $rows = IssueTypeField::where('issue_type_id', $bug->id)->orderBy('position')->with('field')->get();
    expect($rows->pluck('field.key')->all())->toBe(['environment', 'severity', 'approved'])->and($rows[0]->required)->toBeTrue()->and($rows[0]->on_card)->toBeTrue()
        ->and(AuditLog::where('action', 'issue_type.updated')->count())->toBe(1);
});

test('a refusal names the row it is about; Members and project Admins get 403', function () {
    $bug = ($this->type)('bug');
    $sam = addMember($this->web, User::factory()->create(), ProjectRole::Member);

    $this->actingAs($this->owner)->put(w("/settings/issue-types/{$bug->id}/fields"), ['fields' => [['field' => 'severity', 'default' => 'S9']]])
        ->assertSessionHasErrors('fields.0.default');
    $this->actingAs($this->owner)->put(w("/settings/issue-types/{$bug->id}/fields"), ['fields' => [['field' => 'nope']]])->assertSessionHasErrors('fields.0.field');
    foreach ([$sam, $this->pat] as $person) {
        $this->actingAs($person)->put(w("/settings/issue-types/{$bug->id}/fields"), ['fields' => []])->assertForbidden();
        $this->actingAs($person)->put(w("/settings/issue-types/{$bug->id}/template"), ['description_template' => 'x'])->assertForbidden();
        $this->actingAs($person)->post(w('/settings/issue-types/presets'), ['preset' => 'spike'])->assertForbidden();
    }
    expect(IssueTypeField::where('issue_type_id', $bug->id)->count())->toBe(2);
});

test('Free: a 4th catalog field on a type opens the plan-limit dialog and changes nothing', function () {
    ($this->free)();
    $task = ($this->type)('task');

    $this->actingAs($this->owner)->put(w("/settings/issue-types/{$task->id}/fields"), ['fields' => [['field' => 'risk']]])
        ->assertSessionHas('planLimit.limit', 'custom_fields_enabled_max')->assertSessionHasErrors('plan_limit');
    expect(IssueTypeField::where('issue_type_id', $task->id)->count())->toBe(0);
});

test('the template saves, clears and is capped at 5,000 characters', function () {
    $story = ($this->type)('story');
    $this->actingAs($this->owner)->put(w("/settings/issue-types/{$story->id}/template"), ['description_template' => "  ## As a\n\n## I want  "])->assertSessionHasNoErrors();
    expect($story->fresh()->description_template)->toBe("## As a\n\n## I want");
    $this->actingAs($this->owner)->put(w("/settings/issue-types/{$story->id}/template"), ['description_template' => str_repeat('x', 5001)])->assertSessionHasErrors('description_template');
    $this->actingAs($this->owner)->put(w("/settings/issue-types/{$story->id}/template"), ['description_template' => ''])->assertSessionHasNoErrors();
    expect($story->fresh()->description_template)->toBeNull();
});

test('presets: Spike and Incident are added with their fields; a second Spike is refused', function () {
    $this->actingAs($this->owner)->post(w('/settings/issue-types/presets'), ['preset' => 'spike'])->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->post(w('/settings/issue-types/presets'), ['preset' => 'incident'])->assertSessionHasNoErrors();

    $spike = $this->ws->issueTypes()->where('name', 'Spike')->sole();
    $incident = $this->ws->issueTypes()->where('name', 'Incident')->sole();
    $keys = fn ($t) => IssueTypeField::where('issue_type_id', $t->id)->orderBy('position')->with('field')->get()->pluck('field.key')->all();
    expect($spike->only(['level', 'icon', 'color']))->toBe(['level' => 0, 'icon' => 'FlaskConical', 'color' => 'teal'])->and($keys($spike))->toBe(['acceptance_criteria'])
        ->and($incident->only(['level', 'icon', 'color']))->toBe(['level' => 0, 'icon' => 'Siren', 'color' => 'bad'])->and($keys($incident))->toBe(['severity', 'environment', 'customer_impact']);

    $this->actingAs($this->owner)->post(w('/settings/issue-types/presets'), ['preset' => 'spike'])->assertSessionHasErrors();
    $this->actingAs($this->owner)->post(w('/settings/issue-types/presets'), ['preset' => 'epic'])->assertSessionHasErrors(['preset' => 'Presets: spike, incident.']);
});

test('presets on Free leave a catalog field off when the plan has no room, and say which', function () {
    ($this->free)(3);
    // Severity, Environment, Acceptance criteria are already enabled (Bug, Story): Incident's Customer impact is the 4th.
    $response = $this->actingAs($this->owner)->post(w('/settings/issue-types/presets'), ['preset' => 'incident']);

    $response->assertSessionHasNoErrors()->assertSessionHas('warning', 'Incident added. Left off: Customer impact (your plan allows 3 enabled catalog fields).');
    $incident = $this->ws->issueTypes()->where('name', 'Incident')->sole();
    expect(IssueTypeField::where('issue_type_id', $incident->id)->orderBy('position')->with('field')->get()->pluck('field.key')->all())->toBe(['severity', 'environment']);
});

test('every page carries each type\'s template and live fields as definitions (no values), and the issue page its own values', function () {
    $bug = ($this->type)('bug');
    app(IssueTypeService::class)->setFields($bug, $this->owner, [
        ['field' => 'severity', 'required' => true, 'default' => 'S2', 'on_card' => true],
        ['field' => 'environment'],
        ['field' => 'browser_device', 'default' => ['Safari']],
    ]);
    app(CustomFieldService::class)->archive(field($this->ws, 'environment'), $this->owner);
    $issue = makeIssue($this->web, $this->owner, ['type' => 'Bug', 'custom_fields' => ['severity' => 'S1']]);

    $this->actingAs($this->owner)->get(w("/issues/{$issue->key}"))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->where('field_defs.Bug.template', IssueTypeService::BUG_TEMPLATE)
        ->where('field_defs.Bug.fields', fn ($f) => array_column($f->toArray(), 'key') === ['severity', 'browser_device'] && $f[0]['fits_on_card'] === true && $f[1]['takes_default'] === true
            && $f[0]['required'] === true && $f[0]['default'] === 'S2' && $f[0]['on_card'] === true && $f[0]['options'] === ['S1', 'S2', 'S3', 'S4']
            && $f[1]['default'] === ['Safari'])
        ->where('field_defs.Task.fields', [])
        ->where('issue.custom_fields.severity', 'S1'));
});

test('the fields editor carries how many live issues hold a value of each field (soft-deleted ones do not count)', function () {
    $ops = makeProject($this->owner, 'OPS', 'Operations');
    $bug = ($this->type)('bug');
    makeIssue($this->web, $this->owner, ['type' => 'Bug', 'custom_fields' => ['severity' => 'S1']]);
    makeIssue($this->web, $this->owner, ['type' => 'Bug', 'custom_fields' => ['severity' => 'S2']]);
    makeIssue($this->web, $this->owner, ['type' => 'Bug'])->delete();
    makeIssue($ops, $this->owner, ['type' => 'Bug', 'custom_fields' => ['severity' => 'S3']]);
    makeIssue($this->web, $this->owner, ['type' => 'Task']);
    $values = fn ($who) => $this->actingAs($who)->get(w('/settings/issue-types'))->viewData('page')['props']['types'];
    $severity = fn ($types) => collect(collect($types)->firstWhere('key', 'bug')['fields'])->firstWhere('key', 'severity')['values'];

    expect($severity($values($this->owner)))->toBe(3);
});

test('field_defs is left off pages that never draw issue fields (settings, profile)', function () {
    $this->actingAs($this->owner)->get(w('/settings/issue-types'))->assertInertia(fn (Assert $p) => $p->where('field_defs', []));
    $this->actingAs($this->owner)->get(w('/projects/WEB'))->assertInertia(fn (Assert $p) => $p->has('field_defs.Bug'));
});
