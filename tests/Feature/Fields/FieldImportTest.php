<?php

use App\Enums\ProjectRole;
use App\Http\Resources\IssueResource;
use App\Models\Issue;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\IssueTypeService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

// Step 11 PR 5 (11-R17, 11-R11): CSV import maps a column to any live field (`field:{key}` in the mapping), parses it as input,
// refuses a row per spreadsheet row number, and reads field definitions once per import.

beforeEach(function () {
    Queue::fake();
    $this->owner = User::factory()->create(['email' => 'olive@example.com']);
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
    $this->sam = addMember($this->web, User::factory()->create(['email' => 'sam@example.com', 'name' => 'Sam']), ProjectRole::Member);
    $bug = $this->ws->issueTypes()->where('key', 'bug')->sole();
    app(IssueTypeService::class)->setFields($bug, $this->owner, [
        ['field' => 'severity', 'required' => true],
        ['field' => 'environment'],
        ['field' => 'browser_device'],
        ['field' => 'approved'],
        ['field' => 'business_value'],
        ['field' => 'reviewer'],
        ['field' => 'target_launch_date'],
    ]);
    $this->out = fn (Issue $issue) => json_decode(json_encode((new IssueResource($issue->fresh()))->resolve()['custom_fields']), true);
});

function fieldCsv($t, array $header, array $rows)
{
    $out = fopen('php://temp', 'r+');
    fputcsv($out, $header, escape: '');
    foreach ($rows as $row) {
        fputcsv($out, $row, escape: '');
    }
    rewind($out);

    return $t->actingAs($t->sam)->from(w('/projects/WEB/import'))
        ->post(w('/projects/WEB/import/upload'), ['file' => UploadedFile::fake()->createWithContent('issues.csv', stream_get_contents($out))]);
}

function fieldPreview($t, array $mapping)
{
    return $t->actingAs($t->sam)->from(w('/projects/WEB/import'))->post(w('/projects/WEB/import/preview'), ['mapping' => $mapping]);
}

function fieldImport($t, array $mapping)
{
    $project = $t->web;
    $id = Cache::get("pm:import:{$project->workspace_id}:{$t->sam->id}:{$project->id}")['id'] ?? str_repeat('0', 64);

    return $t->actingAs($t->sam)->from(w('/projects/WEB/import'))->post(w('/projects/WEB/import'), ['mapping' => $mapping, 'upload' => $id]);
}

const FIELD_HEADER = ['Title', 'Type', 'Severity', 'Browser / device', 'Approved', 'Business value', 'Reviewer', 'Target launch date', 'Environment'];
const FIELD_MAPPING = ['title' => 0, 'type' => 1, 'field:severity' => 2, 'field:browser_device' => 3, 'field:approved' => 4, 'field:business_value' => 5,
    'field:reviewer' => 6, 'field:target_launch_date' => 7, 'field:environment' => 8];

test('the mapping page lists the live fields and suggests a column by field name or key; archived ones are left out', function () {
    app(CustomFieldService::class)->archive($this->ws->customFields()->where('key', 'risk')->sole(), $this->owner);
    fieldCsv($this, ['Title', 'Severity', 'browser_device', 'Risk'], [['A', 'S1', 'Chrome', 'High']])->assertSessionHasNoErrors();

    $this->actingAs($this->sam)->get(w('/projects/WEB/import'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('Projects/Import')
        ->where('upload.mapping.field:severity', 1)
        ->where('upload.mapping.field:browser_device', 2)
        ->missing('upload.mapping.field:risk')
        ->where('upload.fields', fn ($fields) => collect($fields)->pluck('key')->contains('severity') && ! collect($fields)->pluck('key')->contains('risk')
            && collect($fields)->firstWhere('key', 'severity') == ['key' => 'severity', 'name' => 'Severity']));
});

test('a field column is parsed as input per type and imported through create', function () {
    fieldCsv($this, FIELD_HEADER, [
        ['Crash on save', 'Bug', 's2', 'Chrome, Firefox', 'Yes', '12345678901.1234', 'OLIVE@example.com', '2027-01-31', 'Production'],
        ['Plain task', 'Task', '', '', '', '', '', '', ''],
    ])->assertSessionHasNoErrors();

    fieldPreview($this, FIELD_MAPPING)->assertSessionHasNoErrors()->assertSessionHas('import_preview', fn ($p) => $p['errors'] === []
        && $p['items'][0]['custom_fields']['severity'] === 's2' && ! isset($p['items'][1]['custom_fields']));
    fieldImport($this, FIELD_MAPPING)->assertSessionHasNoErrors()->assertRedirect(w('/projects/WEB/issues'));

    $bug = Issue::where('title', 'Crash on save')->sole();
    expect(($this->out)($bug))->toBe([
        'severity' => 'S2', 'environment' => 'Production', 'browser_device' => ['Chrome', 'Firefox'], 'approved' => true,
        'business_value' => 12345678901.1234,
        'reviewer' => ['name' => $this->owner->name, 'email' => 'olive@example.com'], 'target_launch_date' => '2027-01-31',
    ])->and(DB::table('issue_field_values')->where('issue_id', $bug->id)->where('custom_field_id', $this->ws->customFields()->where('key', 'business_value')->value('id'))->value('value_number'))
        ->toBe('12345678901.1234')
        ->and(($this->out)(Issue::where('title', 'Plain task')->sole()))->toBe([]);
});

test('a checkbox No stays off when the type defaults it on (an empty cell takes the default); a multi-select splits on commas only', function () {
    app(CustomFieldService::class)->update(field($this->ws, 'browser_device'), $this->owner, ['options' => [...collect(field($this->ws, 'browser_device')->options)->pluck('name'), 'North; West']]);
    app(IssueTypeService::class)->setFields($this->ws->issueTypes()->where('key', 'bug')->sole(), $this->owner, [
        ['field' => 'severity', 'required' => true], ['field' => 'browser_device'], ['field' => 'approved', 'default' => true],
    ]);
    $mapping = ['title' => 0, 'type' => 1, 'field:severity' => 2, 'field:browser_device' => 3, 'field:approved' => 4];
    fieldCsv($this, ['Title', 'Type', 'Severity', 'Browser / device', 'Approved'], [
        ['Said no', 'Bug', 'S1', 'North; West, Chrome', 'No'],
        ['Said nothing', 'Bug', 'S1', '', ''],
    ])->assertSessionHasNoErrors();
    fieldImport($this, $mapping)->assertSessionHasNoErrors()->assertRedirect(w('/projects/WEB/issues'));

    expect(($this->out)(Issue::where('title', 'Said no')->sole()))->toBe(['severity' => 'S1', 'browser_device' => ['North; West', 'Chrome']])
        ->and(($this->out)(Issue::where('title', 'Said nothing')->sole()))->toBe(['severity' => 'S1', 'approved' => true]);
});

test('a row is refused with its spreadsheet row number: required, a field its type lacks, a bad option, a bad value; nothing is imported', function () {
    fieldCsv($this, FIELD_HEADER, [
        ['Fine', 'Bug', 'S1', '', '', '', '', '', ''],
        ['No severity', 'Bug', '', '', '', '', '', '', ''],
        ['Wrong type', 'Task', 'S1', '', '', '', '', '', ''],
        ['Bad option', 'Bug', 'S9', '', '', '', '', '', ''],
        ['Bad number', 'Bug', 'S1', '', '', '', '', 'soon', ''],
        ['Bad checkbox', 'Bug', 'S1', '', 'maybe', '', '', '', ''],
    ])->assertSessionHasNoErrors();

    fieldPreview($this, FIELD_MAPPING)->assertSessionHasNoErrors();
    $by = collect(session('import_preview')['errors'])->groupBy('row')->map(fn ($e) => $e->pluck('message')->implode(' | '));
    expect($by->keys()->all())->toBe([3, 4, 5, 6, 7])
        ->and($by[3])->toBe('Severity is required for Bug. Options: S1, S2, S3, S4.')
        ->and($by[4])->toBe("Severity isn't a field of Task. Task has no custom fields.")
        ->and($by[5])->toBe('Severity has no option "S9". Options: S1, S2, S3, S4.')
        ->and($by[6])->toBe('Target launch date takes a date like 2027-01-31.')
        ->and($by[7])->toBe('Approved takes true or false.');

    fieldImport($this, FIELD_MAPPING)->assertSessionHasErrors('rows');
    expect(session('errors')->first('rows'))->toStartWith('5 rows have errors, so nothing was imported. Row 3: Severity is required for Bug.')
        ->and(Issue::count())->toBe(0);
});

test('a mapped field that is unknown or archived is refused up front, naming the column key', function () {
    app(CustomFieldService::class)->archive($this->ws->customFields()->where('key', 'environment')->sole(), $this->owner);
    fieldCsv($this, ['Title', 'X'], [['A', 'B']]);

    fieldPreview($this, ['title' => 0, 'field:nope' => 1])->assertSessionHasErrors(['mapping.field:nope']);
    fieldPreview($this, ['title' => 0, 'field:environment' => 1])->assertSessionHasErrors(['mapping.field:environment' => 'Environment is archived.']);
    fieldPreview($this, ['title' => 0, 'bogus' => 1])->assertSessionHasErrors('mapping');
});

test('field definitions and bindings are read once per import, not per row', function () {
    $count = function (int $rows) {
        $data = array_map(fn ($i) => ["Bug {$i}", 'Bug', 'S1', 'Chrome', 'Yes', '8', 'olive@example.com', '2027-01-31', 'Staging'], range(1, $rows));
        fieldCsv($this, FIELD_HEADER, $data)->assertSessionHasNoErrors();
        DB::flushQueryLog();
        DB::enableQueryLog();
        fieldPreview($this, FIELD_MAPPING)->assertSessionHasNoErrors();
        fieldImport($this, FIELD_MAPPING)->assertSessionHasNoErrors();
        $log = collect(DB::getQueryLog())->pluck('query')->filter(fn ($q) => preg_match('/from `(custom_fields|issue_type_fields)`|union all/', $q))->count();
        DB::disableQueryLog();

        return $log;
    };

    expect($count(3))->toBe($count(30));
    expect(Issue::count())->toBe(33);
});

test('cleanup A5: two entries naming one field, or one column mapped twice, are refused under the second entry', function () {
    fieldCsv($this, ['Title', 'A', 'B'], [['A', 'S1', 'S2']]);

    fieldPreview($this, ['title' => 0, 'field:severity' => 1, 'field:Severity' => 2])->assertSessionHasErrors(['mapping.field:Severity' => 'Severity is mapped twice.']);
    fieldPreview($this, ['title' => 0, 'field:severity' => 1, 'field:environment' => 1])->assertSessionHasErrors(['mapping.field:environment' => 'Column 2 is mapped twice.']);
    fieldPreview($this, ['title' => 0, 'field:severity' => 1, 'field:environment' => 2])->assertSessionHasNoErrors();
});
