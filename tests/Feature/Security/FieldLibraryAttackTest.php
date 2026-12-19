<?php

use App\Enums\ProjectRole;
use App\Models\AuditLog;
use App\Models\CustomField;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\IssueTypeService;
use App\Services\SupportSessionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/*
 * Step 11 PR 1 (11-R5, spec 5): who may manage the field library and a type's fields. Each test asserts the safe
 * behaviour; a failing one is a finding. No routes yet, so the services are the entry point.
 */

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->web = makeProject($this->owner, 'WEB');
    $this->ops = makeProject($this->owner, 'OPS');
    $this->ws = $this->web->workspace;
    $this->fields = app(CustomFieldService::class);
    $this->types = app(IssueTypeService::class);
    $this->tier = $this->fields->create($this->ws, $this->owner, ['name' => 'Customer tier', 'type' => 'select', 'options' => ['Gold', 'Silver']]);
    // Pat administers WEB only.
    $this->pat = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Admin));
    $this->sam = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Member));
    $this->vic = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Viewer));
    $this->task = $this->ws->issueTypes()->where('key', 'task')->sole();
    $this->writes = fn (User $user) => [
        'create' => fn () => $this->fields->create($this->ws, $user, ['name' => 'Score', 'type' => 'number']),
        'update' => fn () => $this->fields->update($this->tier->fresh(), $user, ['name' => 'Tier']),
        'archive' => fn () => $this->fields->archive($this->tier->fresh(), $user),
        'delete' => fn () => $this->fields->delete($this->tier->fresh(), $user),
        'setFields' => fn () => $this->types->setFields($this->task, $user, [['field' => 'severity']]),
        'setTemplate' => fn () => $this->types->setTemplate($this->task, $user, 'Hi'),
    ];
    $this->unchanged = function () {
        expect($this->tier->fresh()->only(['name', 'archived_at']))->toBe(['name' => 'Customer tier', 'archived_at' => null])
            ->and(CustomField::where('workspace_id', $this->ws->id)->where('catalog', false)->count())->toBe(1)
            ->and($this->task->fields()->count())->toBe(0)
            ->and($this->task->fresh()->description_template)->toBeNull()
            ->and(AuditLog::where('action', 'like', 'field.%')->where('action', '!=', 'field.created')->count())->toBe(0);
    };
});

test('Members and Viewers manage nothing', function () {
    foreach ([$this->sam, $this->vic] as $user) {
        foreach (($this->writes)($user) as $name => $write) {
            expect($write)->toThrow(AuthorizationException::class);
        }
    }
    ($this->unchanged)();
});

test('a project Admin creates fields and edits unused ones, but not a field used in a project they don\'t administer; the message names no project', function () {
    $score = $this->fields->create($this->ws, $this->pat, ['name' => 'Score', 'type' => 'number']);
    $this->fields->update($score, $this->pat, ['help' => 'Ours.']);
    fieldValue(makeIssue($this->web, $this->owner), $this->tier, ['value_number' => 1]);
    $this->fields->update($this->tier, $this->pat, ['help' => 'Plan.']);

    fieldValue(makeIssue($this->ops, $this->owner), $this->tier, ['value_number' => 2]);
    foreach (['update' => fn () => $this->fields->update($this->tier->fresh(), $this->pat, ['name' => 'Tier']), 'archive' => fn () => $this->fields->archive($this->tier->fresh(), $this->pat)] as $write) {
        try {
            $write();
            $this->fail('allowed');
        } catch (AuthorizationException $e) {
            expect($e->getMessage())->toBe("Ask a workspace Admin: Customer tier is used in projects you don't administer.")->not->toContain('OPS');
        }
    }
    // Type bindings stay with type management (Owners and Admins).
    expect(fn () => $this->types->setFields($this->task, $this->pat, [['field' => 'score']]))->toThrow(AuthorizationException::class);
    expect($this->tier->fresh()->name)->toBe('Customer tier');
});

test('an agent token is refused whatever its level, even the Owner\'s', function () {
    apiAs($this->owner);
    foreach (($this->writes)($this->owner) as $write) {
        expect($write)->toThrow(AuthorizationException::class, 'Only people can change fields and issue types. Do this in the web app.');
    }
    ($this->unchanged)();
});

test('a support session and a suspended or archived workspace take no writes, even from the Owner', function () {
    $this->ws->forceFill(['suspended_at' => now()])->save();
    foreach (($this->writes)($this->owner) as $write) {
        expect($write)->toThrow(AuthorizationException::class, 'This workspace is suspended.');
    }
    $this->ws->forceFill(['suspended_at' => null, 'archived_at' => now()])->save();
    expect(($this->writes)($this->owner)['create'])->toThrow(AuthorizationException::class, 'This workspace was archived');
    $this->ws->forceFill(['archived_at' => null])->save();

    app(SupportSessionService::class)->start($this->ws, $this->owner, ['name' => 'Staff', 'email' => 'staff@example.com'], 'Ticket', 30);
    request()->attributes->set('support_session', (object) ['staff_name' => 'Staff', 'staff_email' => 'staff@example.com']);
    foreach (($this->writes)($this->owner) as $write) {
        expect($write)->toThrow(AuthorizationException::class, 'This is a read-only support session.');
    }
    ($this->unchanged)();
});

test('another workspace\'s Admin can\'t touch this library, and its keys are unknown here', function () {
    $eve = User::factory()->create();
    $beta = makeWorkspace($eve, 'beta');

    expect(fn () => $this->fields->update($this->tier->fresh(), $eve, ['name' => 'Mine']))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->fields->create($this->ws, $eve, ['name' => 'Mine', 'type' => 'number']))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->types->setFields($this->task, $eve, [['field' => 'severity']]))->toThrow(AuthorizationException::class)
        // Her own type naming our field's key: keys resolve inside her workspace only.
        ->and($this->types->setFields($beta->issueTypes()->where('key', 'task')->sole(), $eve, [['field' => 'customer_tier', 'default' => 'Gold']]))->toBeNull();
})->throws(ValidationException::class, 'Unknown field "customer_tier".');

test('mass assignment: key, catalog, workspace_id and archived_at in the data are ignored', function () {
    $eve = User::factory()->create();
    $beta = makeWorkspace($eve, 'beta');
    useWorkspace($this->ws, $this->owner);

    $field = $this->fields->create($this->ws, $this->owner, ['name' => 'Score', 'type' => 'number', 'key' => 'severity', 'catalog' => true, 'workspace_id' => $beta->id, 'archived_at' => now()]);
    $this->fields->update($field, $this->owner, ['key' => 'x', 'catalog' => true, 'workspace_id' => $beta->id, 'archived_at' => now()]);

    expect($field->fresh()->only(['key', 'catalog', 'workspace_id', 'archived_at']))->toBe(['key' => 'score', 'catalog' => false, 'workspace_id' => $this->ws->id, 'archived_at' => null]);
});

test('usage never counts or hints at another workspace\'s values, and a Member sees only their projects\' counts', function () {
    fieldValue(makeIssue($this->ops, $this->owner), field($this->ws, 'severity'), ['value_number' => 1]);
    $eve = User::factory()->create();
    $beta = makeWorkspace($eve, 'beta');
    $theirs = makeProject($eve, 'BET');
    fieldValue(makeIssue($theirs, $eve), field($beta, 'severity'), ['value_number' => 1]);
    useWorkspace($this->ws, $this->owner);

    expect($this->fields->usage($this->ws, $this->owner))->toBe([field($this->ws, 'severity')->id => ['issues' => 1, 'projects' => 1, 'hidden' => false]])
        ->and($this->fields->usage($this->ws, $this->sam))->toBe([field($this->ws, 'severity')->id => ['issues' => 0, 'projects' => 0, 'hidden' => true]]);
});

test('an Admin only of an archived project creates and edits no fields: archived projects grant no write rights', function () {
    $ari = asWorkspaceMember(addMember($this->ops, User::factory()->create(), ProjectRole::Admin));
    $this->ops->forceFill(['archived_at' => now()])->save();

    expect(fn () => $this->fields->create($this->ws, $ari, ['name' => 'Score', 'type' => 'number']))->toThrow(AuthorizationException::class, 'Only Owners, Admins and project Admins can add fields.')
        ->and(fn () => $this->fields->update($this->tier->fresh(), $ari, ['name' => 'Tier']))->toThrow(AuthorizationException::class, 'Only Owners, Admins and project Admins can change fields.');
    ($this->unchanged)();
});

test('an archived project an Admin also administers still covers its values: Admin of live WEB and archived OPS edits a field valued in both', function () {
    $ops = addMember($this->ops, $this->pat, ProjectRole::Admin);
    fieldValue(makeIssue($this->web, $this->owner), $this->tier, ['value_number' => 1]);
    fieldValue(makeIssue($this->ops, $this->owner), $this->tier, ['value_number' => 2]);
    $this->ops->forceFill(['archived_at' => now()])->save();

    expect($this->fields->update($this->tier->fresh(), $ops, ['name' => 'Tier'])->name)->toBe('Tier');
    $this->fields->archive($this->tier->fresh(), $this->pat);
    expect($this->tier->fresh()->archived_at)->not->toBeNull();
});

test('a value in an archived project the Admin doesn\'t administer still refuses them, naming no project', function () {
    fieldValue(makeIssue($this->ops, $this->owner), $this->tier, ['value_number' => 2]);
    $this->ops->forceFill(['archived_at' => now()])->save();

    try {
        $this->fields->update($this->tier->fresh(), $this->pat, ['name' => 'Tier']);
        $this->fail('allowed');
    } catch (AuthorizationException $e) {
        expect($e->getMessage())->toBe("Ask a workspace Admin: Customer tier is used in projects you don't administer.")->not->toContain('OPS');
    }
    ($this->unchanged)();
});
