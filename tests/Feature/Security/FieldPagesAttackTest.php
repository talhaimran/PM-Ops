<?php

use App\Enums\ProjectRole;
use App\Models\AuditLog;
use App\Models\CustomField;
use App\Models\IssueTypeField;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\SupportSessionService;
use Illuminate\Support\Facades\DB;

/*
 * Step 11 PR 3 review: Settings → Fields and a type's fields (11-R5, R6, R7). Each test asserts the safe behaviour; a failing one is a finding.
 */

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->web = makeProject($this->owner, 'WEB');
    $this->ops = makeProject($this->owner, 'OPS', 'Operations');
    $this->ws = $this->web->workspace;
    $this->fields = app(CustomFieldService::class);
    $this->pat = addMember($this->web, User::factory()->create(), ProjectRole::Admin);
    $this->tier = $this->fields->create($this->ws, $this->owner, ['name' => 'Customer tier', 'type' => 'select', 'options' => ['Gold', 'Silver']]);
    $this->bug = $this->ws->issueTypes()->where('key', 'bug')->sole();
});

test('a token never reaches the field routes or the type fields, template and preset routes', function () {
    [, $token] = makeAgent($this->owner);
    $routes = [
        ['getJson', '/settings/fields', []], ['postJson', '/settings/fields', ['name' => 'Score', 'type' => 'number']],
        ['patchJson', "/settings/fields/{$this->tier->id}", ['name' => 'X']], ['postJson', "/settings/fields/{$this->tier->id}/archive", []],
        ['deleteJson', "/settings/fields/{$this->tier->id}", []], ['putJson', "/settings/issue-types/{$this->bug->id}/fields", ['fields' => []]],
        ['putJson', "/settings/issue-types/{$this->bug->id}/template", ['description_template' => 'x']], ['postJson', '/settings/issue-types/presets', ['preset' => 'spike']],
    ];
    foreach ($routes as [$method, $path, $body]) {
        asToken($token)->{$method}(w($path), $body)->assertUnauthorized();
    }
    expect($this->tier->fresh()->only(['name', 'archived_at']))->toBe(['name' => 'Customer tier', 'archived_at' => null])
        ->and(IssueTypeField::where('issue_type_id', $this->bug->id)->count())->toBe(2);
});

test('a suspended workspace and a support session take no field writes, even from the Owner', function () {
    $this->actingAs($this->owner);
    $this->ws->forceFill(['suspended_at' => now()])->save();
    $this->postJson(w('/settings/fields'), ['name' => 'Score', 'type' => 'number'])->assertForbidden();
    $this->postJson(w("/settings/fields/{$this->tier->id}/archive"))->assertForbidden();
    $this->putJson(w("/settings/issue-types/{$this->bug->id}/fields"), ['fields' => []])->assertForbidden();
    $this->postJson(w('/settings/issue-types/presets'), ['preset' => 'spike'])->assertForbidden();
    $this->ws->forceFill(['suspended_at' => null])->save();

    $url = app(SupportSessionService::class)->start($this->ws, $this->owner, ['name' => 'Staff', 'email' => 'staff@example.com'], 'Ticket', 30);
    test()->flushHeaders();
    app('auth')->forgetGuards();
    $this->get(parse_url($url, PHP_URL_PATH));
    $this->postJson(w('/settings/fields'), ['name' => 'Score', 'type' => 'number'])->assertForbidden();
    $this->patchJson(w("/settings/fields/{$this->tier->id}"), ['name' => 'X'])->assertForbidden();
    $this->putJson(w("/settings/issue-types/{$this->bug->id}/template"), ['description_template' => 'x'])->assertForbidden();

    expect(CustomField::where('name', 'Score')->exists())->toBeFalse()->and($this->tier->fresh()->only(['name', 'archived_at']))->toBe(['name' => 'Customer tier', 'archived_at' => null])
        ->and($this->ws->issueTypes()->where('name', 'Spike')->exists())->toBeFalse()->and(IssueTypeField::where('issue_type_id', $this->bug->id)->count())->toBe(2);
});

// Finding (Minor): index authorizes `create`, whose guard refuses a read-only workspace, so the Owner can't even read
// the library while suspended; Settings → Issue types (manageIssueTypes) still opens. A read-only workspace stays readable.
test('the Owner can still read Settings → Fields in a suspended workspace, with nothing editable', function () {
    $this->ws->forceFill(['suspended_at' => now()])->save();

    $this->actingAs($this->owner)->get(w('/settings/issue-types'))->assertOk();
    $this->actingAs($this->owner)->get(w('/settings/fields'))->assertOk();
});

test('a project Admin cannot restore, delete or rename-option a field used in a project they don\'t administer; OPS is never named', function () {
    fieldValue(makeIssue($this->ops, $this->owner), $this->tier, ['value_number' => 2]);
    $this->fields->archive($this->tier, $this->owner);

    foreach ([['post', "/settings/fields/{$this->tier->id}/restore", []], ['delete', "/settings/fields/{$this->tier->id}", []],
        ['patch', "/settings/fields/{$this->tier->id}", ['options' => [['id' => 1, 'name' => 'Gold']]]]] as [$method, $path, $body]) {
        $response = $this->actingAs($this->pat)->{$method}(w($path), $body);
        $response->assertForbidden();
        expect($response->getContent())->not->toContain('OPS')->not->toContain('Operations');
    }
    expect($this->tier->fresh()->archived_at)->not->toBeNull()->and($this->tier->fresh()->options)->toHaveCount(2)
        ->and(AuditLog::whereIn('action', ['field.restored', 'field.deleted', 'field.updated'])->count())->toBe(0);
});

test('a project Admin whose only Admin project is archived gets no create right and no page', function () {
    $this->web->forceFill(['archived_at' => now()])->save();

    $this->actingAs($this->pat)->get(w('/settings/fields'))->assertForbidden();
    $this->actingAs($this->pat)->post(w('/settings/fields'), ['name' => 'Score', 'type' => 'number'])->assertForbidden();
    expect(CustomField::where('name', 'Score')->exists())->toBeFalse();
});

test('mass assignment: key, catalog, workspace_id and archived_at in the body are ignored on create and update', function () {
    $eve = User::factory()->create();
    $beta = makeWorkspace($eve, 'beta');
    useWorkspace($this->ws, $this->owner);

    $this->actingAs($this->owner)->post(w('/settings/fields'), ['name' => 'Score', 'type' => 'number', 'key' => 'severity', 'catalog' => true, 'workspace_id' => $beta->id, 'archived_at' => now()->toDateTimeString()])
        ->assertSessionHasNoErrors();
    $score = CustomField::where('name', 'Score')->sole();
    expect($score->only(['key', 'catalog', 'workspace_id', 'archived_at']))->toBe(['key' => 'score', 'catalog' => false, 'workspace_id' => $this->ws->id, 'archived_at' => null]);

    $this->actingAs($this->owner)->patch(w("/settings/fields/{$score->id}"), ['key' => 'other', 'catalog' => true, 'workspace_id' => $beta->id, 'type' => 'number'])->assertSessionHasNoErrors();
    expect($score->fresh()->only(['key', 'catalog', 'workspace_id']))->toBe(['key' => 'score', 'catalog' => false, 'workspace_id' => $this->ws->id]);
    $this->actingAs($this->owner)->patch(w("/settings/fields/{$score->id}"), ['type' => 'date'])->assertSessionHasErrors('type');
});

test('Paid: at 25 live own fields create and restore are refused; archiving one frees the slot', function () {
    $this->fields->archive($this->tier, $this->owner);
    foreach (range(1, 25) as $i) {
        $this->fields->create($this->ws, $this->owner, ['name' => "Own {$i}", 'type' => 'number', 'confirm' => true]);
    }

    $this->actingAs($this->owner)->post(w('/settings/fields'), ['name' => 'Score', 'type' => 'number'])
        ->assertSessionHasErrors(['field' => 'You have 25 custom fields, the most a workspace can have. Archive one you no longer use, or enable a catalog field.']);
    $this->actingAs($this->owner)->post(w("/settings/fields/{$this->tier->id}/restore"))->assertSessionHasErrors('field');
    expect($this->tier->fresh()->archived_at)->not->toBeNull();

    $this->fields->archive(CustomField::where('name', 'Own 1')->sole(), $this->owner);
    $this->actingAs($this->owner)->post(w("/settings/fields/{$this->tier->id}/restore"))->assertSessionHasNoErrors();
    expect($this->tier->fresh()->archived_at)->toBeNull();
});

// Finding (Important, CLAUDE.md "no N+1"): `can_edit` runs FieldPolicy::update per field, which queries the workspace,
// the person's role, their Admin projects and the values (4 queries a field for a project Admin).
test('Settings → Fields runs a fixed number of queries whatever the number of fields (project Admin)', function () {
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->pat)->get(w('/settings/fields'))->assertOk();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    };
    $count(); // warms what only the first request of a person reads
    $few = $count();
    foreach (range(1, 10) as $i) {
        $this->fields->create($this->ws, $this->owner, ['name' => "Own {$i}", 'type' => 'number', 'confirm' => true]);
    }

    expect($count())->toBe($few);
});
