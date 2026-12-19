<?php

use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\IssueTypeService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Step 11 PR 1 (11-D1, 11-R3): the custom fields migration up/down/up on two workspaces, one with a custom type.
// DDL commits in MySQL, so this lives in Integration.

function fieldSnapshot(): array
{
    return [
        'fields' => DB::table('custom_fields')->orderBy('workspace_id')->orderBy('key')->get(['workspace_id', 'key', 'name', 'type', 'options', 'help', 'catalog', 'archived_at'])
            ->map(fn ($r) => [...(array) $r, 'options' => json_decode($r->options ?? 'null', true)])->all(),
        'bindings' => DB::table('issue_type_fields')->join('issue_types', 'issue_types.id', '=', 'issue_type_fields.issue_type_id')
            ->join('custom_fields', 'custom_fields.id', '=', 'issue_type_fields.custom_field_id')
            ->orderBy('issue_types.workspace_id')->orderBy('issue_types.name')->orderBy('position')
            ->get(['issue_types.workspace_id', 'issue_types.name as type', 'custom_fields.key', 'position', 'required', 'default', 'on_card'])->map(fn ($r) => (array) $r)->all(),
        'templates' => DB::table('issue_types')->orderBy('id')->get(['workspace_id', 'name', 'description_template'])->map(fn ($r) => (array) $r)->all(),
    ];
}

test('up seeds every workspace like a new one; down refuses while own fields or values exist, then drops it all; up again', function () {
    $migration = require database_path('migrations/2026_12_26_000001_create_custom_fields.php');
    $ann = User::factory()->create();
    $acme = makeWorkspace($ann, 'acme');
    app(IssueTypeService::class)->create($acme, $ann, ['name' => 'Spike', 'icon' => 'FlaskConical', 'color' => 'teal', 'level' => 0]);
    $web = makeProject($ann, 'WEB');
    $issue = makeIssue($web, $ann, ['type' => 'bug']);
    $eve = User::factory()->create();
    makeWorkspace($eve, 'beta');
    // What the service seeds for new workspaces: the migration must agree.
    $seeded = fieldSnapshot();
    $issues = DB::table('issues')->get()->map(fn ($r) => (array) $r)->all();

    try {
        $score = app(CustomFieldService::class)->create($acme, $ann, ['name' => 'Score', 'type' => 'number']);
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, "Can't roll back: 1 own custom fields would be lost. Delete them first.");
        DB::table('custom_fields')->where('id', $score->id)->delete();
        fieldValue($issue, field($acme, 'severity'), ['value_number' => 1]);
        expect(fn () => $migration->down())->toThrow(RuntimeException::class, "Can't roll back: 1 custom field values would be lost.");
        DB::table('issue_field_values')->delete();

        $migration->down();
        expect(Schema::hasTable('custom_fields'))->toBeFalse()->and(Schema::hasTable('issue_type_fields'))->toBeFalse()
            ->and(Schema::hasTable('issue_field_values'))->toBeFalse()->and(Schema::hasColumn('issue_types', 'description_template'))->toBeFalse()
            ->and(DB::table('issues')->get()->map(fn ($r) => (array) $r)->all())->toEqual($issues);

        $migration->up();
        expect(fieldSnapshot())->toEqual($seeded)
            ->and(collect(fieldSnapshot()['fields'])->where('workspace_id', $acme->id))->toHaveCount(18)
            ->and(collect(fieldSnapshot()['bindings'])->where('type', 'Spike'))->toHaveCount(0)
            ->and(collect(Schema::getIndexes('issue_field_values'))->pluck('columns')->all())
            ->toContain(['issue_id', 'custom_field_id', 'seq'], ['custom_field_id', 'value_number'], ['custom_field_id', 'value_date'], ['custom_field_id', 'value_user_id'])
            ->and(collect(Schema::getForeignKeys('issue_field_values'))->firstWhere('columns', ['custom_field_id'])['on_delete'])->toBe('restrict')
            ->and(DB::table('issues')->get()->map(fn ($r) => (array) $r)->all())->toEqual($issues);
    } finally {
        DB::table('issue_field_values')->delete();
        DB::table('custom_fields')->where('catalog', false)->delete();
        Schema::hasTable('custom_fields') && $migration->down();
        $migration->up();
        // The later migration changed value_user_id to cascade; recreating the tables undid that.
        (require database_path('migrations/2026_12_27_000001_cascade_field_value_users.php'))->up();
    }
});

test('value_user_id cascades on delete; down puts the restrict key back, up again cascades; value rows untouched', function () {
    $migration = require database_path('migrations/2026_12_27_000001_cascade_field_value_users.php');
    $ann = User::factory()->create();
    $acme = makeWorkspace($ann, 'acme');
    fieldValue(makeIssue(makeProject($ann, 'WEB'), $ann), field($acme, 'reviewer'), ['value_user_id' => $ann->id]);
    $onDelete = fn () => collect(Schema::getForeignKeys('issue_field_values'))->firstWhere('columns', ['value_user_id'])['on_delete'];

    try {
        expect($onDelete())->toBe('cascade');
        $migration->down();
        expect($onDelete())->toBeIn(['restrict', 'no action'])->and(DB::table('issue_field_values')->count())->toBe(1);
        $migration->up();
        expect($onDelete())->toBe('cascade')->and(DB::table('issue_field_values')->value('value_user_id'))->toBe($ann->id);
    } finally {
        $onDelete() === 'cascade' || $migration->up();
    }
});

test('down refuses, saying what changed, while catalog fields, a type\'s fields or templates differ from the seed', function (Closure $edit, string $said) {
    $migration = require database_path('migrations/2026_12_26_000001_create_custom_fields.php');
    $ann = User::factory()->create();
    $acme = makeWorkspace($ann, 'acme');
    $edit($acme, $ann);

    expect(fn () => $migration->down())->toThrow(RuntimeException::class, $said)
        ->and(Schema::hasTable('custom_fields'))->toBeTrue()->and(Schema::hasColumn('issue_types', 'description_template'))->toBeTrue();
})->with([
    'catalog renamed' => [fn ($ws, $u) => app(CustomFieldService::class)->update(field($ws, 'severity'), $u, ['name' => 'Bug severity']), 'Rollback refused: catalog field Severity was edited.'],
    'catalog option removed (tombstone)' => [fn ($ws, $u) => app(CustomFieldService::class)->update(field($ws, 'severity'), $u, ['options' => ['S1', 'S2', 'S3']]), 'catalog field Severity was edited'],
    'catalog help' => [fn ($ws, $u) => app(CustomFieldService::class)->update(field($ws, 'risk'), $u, ['help' => 'Ours.']), 'catalog field Risk was edited'],
    'catalog archived' => [fn ($ws, $u) => app(CustomFieldService::class)->archive(field($ws, 'approved'), $u), 'catalog field Approved was edited'],
    'a default taken off' => [fn ($ws, $u) => app(IssueTypeService::class)->setFields($ws->issueTypes()->where('key', 'bug')->sole(), $u, [['field' => 'severity']]), "Rollback refused: Bug's fields were changed."],
    'a default made required' => [fn ($ws, $u) => app(IssueTypeService::class)->setFields($ws->issueTypes()->where('key', 'story')->sole(), $u, [['field' => 'acceptance_criteria', 'required' => true]]), "Story's fields were changed"],
    'a field added to Task' => [fn ($ws, $u) => app(IssueTypeService::class)->setFields($ws->issueTypes()->where('key', 'task')->sole(), $u, [['field' => 'risk']]), "Task's fields were changed"],
    'Task template' => [fn ($ws, $u) => app(IssueTypeService::class)->setTemplate($ws->issueTypes()->where('key', 'task')->sole(), $u, '## Goal'), 'Rollback refused: Task has a description template.'],
    'Bug template edited' => [fn ($ws, $u) => app(IssueTypeService::class)->setTemplate($ws->issueTypes()->where('key', 'bug')->sole(), $u, '## Steps'), "Bug's description template was changed"],
    'Bug template cleared' => [fn ($ws, $u) => app(IssueTypeService::class)->setTemplate($ws->issueTypes()->where('key', 'bug')->sole(), $u, null), "Rollback refused: Bug's description template was changed."],
    'renamed Bug template cleared' => [function ($ws, $u) {
        $bug = app(IssueTypeService::class)->update($ws->issueTypes()->where('key', 'bug')->sole(), $u, ['name' => 'Defect']);
        app(IssueTypeService::class)->setTemplate($bug, $u, null);
    }, "Rollback refused: Defect's description template was changed."],
    'several, in a second workspace' => [function ($ws, $u) {
        $eve = User::factory()->create();
        $beta = makeWorkspace($eve, 'beta');
        app(CustomFieldService::class)->update(field($beta, 'severity'), $eve, ['name' => 'Sev']);
        app(IssueTypeService::class)->setTemplate($beta->issueTypes()->where('key', 'task')->sole(), $eve, 'x');
    }, 'Rollback refused: catalog field Severity was edited in Beta; Task has a description template in Beta.'],
]);

test('no false refusal: a renamed or re-levelled Bug keeping its template, and a workspace whose Bug is gone (a custom "Bug" with no template), roll back', function () {
    $migration = require database_path('migrations/2026_12_26_000001_create_custom_fields.php');
    $ann = User::factory()->create();
    $acme = makeWorkspace($ann, 'acme');
    $types = app(IssueTypeService::class);
    $types->update($acme->issueTypes()->where('key', 'bug')->sole(), $ann, ['name' => 'Defect', 'level' => 1]);
    $eve = User::factory()->create();
    $beta = makeWorkspace($eve, 'beta');
    // Bug's default fields go with the type (cascade); a custom type named Bug has no key, so no seeded template or fields.
    $types->delete($beta->issueTypes()->where('key', 'bug')->sole(), $eve);
    $types->create($beta, $eve, ['name' => 'Bug', 'icon' => 'Bug', 'color' => 'coral', 'level' => 0]);

    try {
        $migration->down();
        expect(Schema::hasTable('custom_fields'))->toBeFalse();
    } finally {
        Schema::hasTable('custom_fields') || $migration->up();
        (require database_path('migrations/2026_12_27_000001_cascade_field_value_users.php'))->up();
    }
});
