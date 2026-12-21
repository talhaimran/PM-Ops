<?php

use App\Enums\AgentLevel;
use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Enums\WorkspaceRole;
use App\Exceptions\PlanLimitReached;
use App\Models\AuditLog;
use App\Models\CustomField;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\Entitlements;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/*
 * Step 11 PR 1 reviewer attack tests (task 1 review). Each test asserts the safe behaviour; a failing one is a finding.
 */

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->web = makeProject($this->owner, 'WEB');
    $this->ops = makeProject($this->owner, 'OPS');
    $this->ws = $this->web->workspace;
    $this->fields = app(CustomFieldService::class);
    $this->types = app(IssueTypeService::class);
    $this->limit = fn (Entitlement $key, string $value) => app(Entitlements::class)->set($this->ws, $key, $value, 'plan');
    $this->own = fn (string $name, array $extra = []) => $this->fields->create($this->ws, $this->owner, ['name' => $name, 'type' => 'number', 'confirm' => true, ...$extra]);
});

// Names: the column collation (utf8mb4_unicode_ci) is accent-insensitive, the PHP duplicate check is not.

test('names: an accent-only variant of an existing name is a clean 422, never a unique-index 500 (create)', function () {
    ($this->own)('Résumé');

    expect(fn () => ($this->own)('Resume'))->toThrow(ValidationException::class);
    expect(CustomField::where('workspace_id', $this->ws->id)->where('catalog', false)->count())->toBe(1);
});

test('names: an accent-only variant of a catalog name, confirmed past the warning, is a clean 422 (create)', function () {
    expect(fn () => ($this->own)('Rísk'))->toThrow(ValidationException::class);
});

test('names: renaming to an accent-only variant of another field is a clean 422, never a 500 (update)', function () {
    $score = ($this->own)('Score');

    expect(fn () => $this->fields->update($score, $this->owner, ['name' => 'Rísk']))->toThrow(ValidationException::class);
    expect($score->fresh()->name)->toBe('Score');
});

test('names: a comma is refused on rename too; 40 multibyte characters fit; 41 do not', function () {
    $score = ($this->own)('Score');

    expect(fn () => $this->fields->update($score, $this->owner, ['name' => 'Score, total']))->toThrow(ValidationException::class, "can't contain a comma");
    $long = ($this->own)(str_repeat('é', 39).'x');
    expect(mb_strlen($long->name))->toBe(40)
        ->and(fn () => ($this->own)(str_repeat('ü', 41)))->toThrow(ValidationException::class, 'must not be greater than 40 characters');
});

test('keys: every odd name gives a key matching ^[a-z][a-z0-9_]{1,39}$, unique, from unicode, symbols, digits and 40-char collisions', function () {
    $names = ['Ünïcødé', '!!!', '???', '🔥🔥', '7', 'x', '测试字段', str_repeat('a', 39).'!', str_repeat('a', 39).'?', 'Ωmega_ratio', '_lead'];
    $keys = array_map(fn ($n) => ($this->own)($n)->key, $names);

    foreach ($keys as $key) {
        expect($key)->toMatch('/^[a-z][a-z0-9_]{1,39}$/');
    }
    expect(array_unique($keys))->toHaveCount(count($keys));
});

// Limits.

test('limits: own_max equal to the cap gives the cap message, own_max 0 with full mode is a plan limit', function () {
    ($this->limit)(Entitlement::CustomFieldsMode, 'full');
    ($this->limit)(Entitlement::CustomFieldsOwnMax, '0');
    expect(fn () => ($this->own)('Score'))->toThrow(PlanLimitReached::class, 'Your plan allows 0 custom fields.');

    ($this->limit)(Entitlement::CustomFieldsOwnMax, '25');
    foreach (range(1, 24) as $n) {
        ($this->own)("Metric {$n}");
    }
    ($this->own)('Metric 25');
    expect(fn () => ($this->own)('Metric 26'))->toThrow(ValidationException::class, 'You have 25 custom fields, the most a workspace can have.');
});

test('limits: an entitlement below the cap: archive frees a slot, restore over it is a plan limit, delete frees one too', function () {
    ($this->limit)(Entitlement::CustomFieldsOwnMax, '2');
    $a = ($this->own)('Alpha');
    ($this->own)('Bravo');
    $this->fields->archive($a, $this->owner);
    $c = ($this->own)('Charlie');

    expect(fn () => $this->fields->restore($a->fresh(), $this->owner))->toThrow(PlanLimitReached::class, 'Your plan allows 2 custom fields.');
    $this->fields->delete($c, $this->owner);
    $this->fields->restore($a->fresh(), $this->owner);
    expect($a->fresh()->archived_at)->toBeNull();
});

test('limits: Free, two new catalog fields at once at 2 of 3 is refused and nothing is written', function () {
    ($this->limit)(Entitlement::CustomFieldsMode, 'catalog_only');
    ($this->limit)(Entitlement::CustomFieldsEnabledMax, '3');
    ($this->limit)(Entitlement::CustomFieldsOwnMax, '0');
    $this->types->setFields($this->ws->issueTypes()->where('key', 'story')->sole(), $this->owner, []);
    $task = $this->ws->issueTypes()->where('key', 'task')->sole();

    expect(fn () => $this->types->setFields($task, $this->owner, [['field' => 'risk'], ['field' => 'effort']]))
        ->toThrow(PlanLimitReached::class, 'Your plan allows 3 enabled catalog fields.');
    expect($task->fields()->count())->toBe(0)->and($this->fields->enabledCatalogCount($this->ws))->toBe(2);
});

test('limits: Free, restoring an archived own field and enabling an archived catalog field both stay refused', function () {
    $score = ($this->own)('Score');
    $this->fields->archive($score, $this->owner);
    ($this->limit)(Entitlement::CustomFieldsMode, 'catalog_only');
    ($this->limit)(Entitlement::CustomFieldsEnabledMax, '3');

    expect(fn () => $this->fields->restore($score->fresh(), $this->owner))->toThrow(PlanLimitReached::class, 'Your plan includes the predefined catalog only.');
    // A catalog field archived while on Bug, then another enabled in its slot: the restore would make 4.
    $this->fields->archive(field($this->ws, 'environment'), $this->owner);
    $this->types->setFields($this->ws->issueTypes()->where('key', 'task')->sole(), $this->owner, [['field' => 'customer_impact']]);
    expect(fn () => $this->fields->restore(field($this->ws, 'environment'), $this->owner))->toThrow(PlanLimitReached::class);
    expect($this->fields->enabledCatalogCount($this->ws))->toBe(3);
});

// Policy.

test('policy: a project Admin of WEB only can\'t edit, archive, restore or delete a field whose only other value is on a soft-deleted OPS issue', function () {
    $tier = $this->fields->create($this->ws, $this->owner, ['name' => 'Tier', 'type' => 'select', 'options' => ['Gold', 'Silver']]);
    $issue = makeIssue($this->ops, $this->owner);
    fieldValue($issue, $tier, ['value_number' => 1]);
    app(IssueService::class)->delete($issue, $this->owner);
    $pat = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Admin));

    foreach ([
        fn () => $this->fields->update($tier->fresh(), $pat, ['options' => ['Gold']]),
        fn () => $this->fields->archive($tier->fresh(), $pat),
        fn () => $this->fields->delete($tier->fresh(), $pat),
    ] as $write) {
        expect($write)->toThrow(AuthorizationException::class, "Ask a workspace Admin: Tier is used in projects you don't administer.");
    }
    $this->fields->archive($tier, $this->owner);
    expect(fn () => $this->fields->restore($tier->fresh(), $pat))->toThrow(AuthorizationException::class);
    expect($tier->fresh()->options)->toHaveCount(2);
});

test('policy: a project Admin in another workspace is not a project Admin here', function () {
    $pat = User::factory()->create();
    $beta = makeWorkspace($pat, 'beta');
    makeProject($pat, 'BET');
    useWorkspace($this->ws);
    $this->ws->addMember($pat, WorkspaceRole::Member);
    addMember($this->web, $pat, ProjectRole::Member);

    expect(fn () => $this->fields->create($this->ws, $pat, ['name' => 'Score', 'type' => 'number']))->toThrow(AuthorizationException::class);
    expect($beta->id)->not->toBe($this->ws->id);
});

test('policy: a deactivated workspace Admin (still project Admin of WEB) manages nothing', function () {
    $ada = addMember($this->web, User::factory()->create(), ProjectRole::Admin);
    $this->ws->members()->updateExistingPivot($ada->id, ['role' => 'admin']);
    DB::table('workspace_user')->where('workspace_id', $this->ws->id)->where('user_id', $ada->id)->update(['deactivated_at' => now()]);

    expect(fn () => $this->fields->create($this->ws, $ada, ['name' => 'Score', 'type' => 'number']))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->fields->update(field($this->ws, 'risk'), $ada, ['name' => 'Danger']))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->types->setTemplate($this->ws->issueTypes()->where('key', 'task')->sole(), $ada, 'x'))->toThrow(AuthorizationException::class);
});

test('policy: a read-only agent token of the Owner is refused for every library write', function () {
    apiAs($this->owner, AgentLevel::Read);
    $score = CustomField::where('workspace_id', $this->ws->id)->where('key', 'risk')->sole();

    foreach ([
        fn () => $this->fields->create($this->ws, $this->owner, ['name' => 'Score', 'type' => 'number']),
        fn () => $this->fields->restore($score, $this->owner),
        fn () => $this->types->setFields($this->ws->issueTypes()->where('key', 'task')->sole(), $this->owner, []),
    ] as $write) {
        expect($write)->toThrow(AuthorizationException::class, 'Only people can change fields');
    }
});

test('cross-workspace: another workspace\'s field object can\'t be bound to this workspace\'s type by name collision', function () {
    $eve = User::factory()->create();
    $beta = makeWorkspace($eve, 'beta');
    $theirs = $this->fields->create($beta, $eve, ['name' => 'Beta secret', 'type' => 'number']);
    useWorkspace($this->ws, $this->owner);

    expect(fn () => $this->types->setFields($this->ws->issueTypes()->where('key', 'task')->sole(), $this->owner, [['field' => (string) $theirs->id]]))
        ->toThrow(ValidationException::class, 'Unknown field');
    expect(fn () => $this->fields->resolve($this->ws, 'Beta secret'))->toThrow(ValidationException::class, 'Unknown field');
});

// Options.

test('options: a multi-select option held at seq 1 by a soft-deleted issue can\'t be removed', function () {
    $regions = $this->fields->create($this->ws, $this->owner, ['name' => 'Regions', 'type' => 'multi_select', 'options' => ['EU', 'US', 'APAC']]);
    $issue = makeIssue($this->web, $this->owner);
    fieldValue($issue, $regions, ['value_number' => 1]);
    fieldValue($issue, $regions, ['value_number' => 3], 1);
    app(IssueService::class)->delete($issue, $this->owner);

    expect(fn () => $this->fields->update($regions, $this->owner, ['options' => ['EU', 'US']]))->toThrow(ValidationException::class, 'APAC is used by 1 deleted issue.');
    expect($regions->fresh()->options)->toHaveCount(3);
});

test('options: a removed option\'s id is never handed to a new option (11-D1 "ids never change")', function () {
    $severity = field($this->ws, 'severity');
    $this->fields->update($severity, $this->owner, ['options' => ['S1', 'S2', 'S3']]);
    $severity = $this->fields->update($severity->fresh(), $this->owner, ['options' => ['S1', 'S2', 'S3', 'S5']]);

    expect($severity->option('S5')['id'])->not->toBe(4);
});

// Audit.

test('audit: template text and field help never land in audit metadata', function () {
    $secret = 'sk-live-THIS-SHOULD-NOT-BE-LOGGED';
    $this->types->setTemplate($this->ws->issueTypes()->where('key', 'task')->sole(), $this->owner, "## Token\n{$secret}");
    $this->fields->create($this->ws, $this->owner, ['name' => 'Score', 'type' => 'number', 'help' => $secret]);

    expect(AuditLog::whereIn('action', ['issue_type.updated', 'field.created'])->get()->every(fn ($a) => ! str_contains(json_encode($a->metadata), $secret)))->toBeTrue();
});
