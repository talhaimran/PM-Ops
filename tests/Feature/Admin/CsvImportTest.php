<?php

use App\Enums\IssuePriority;
use App\Enums\IssueType;
use App\Enums\ProjectRole;
use App\Models\AuditLog;
use App\Models\Issue;
use App\Models\Label;
use App\Models\Project;
use App\Models\User;
use App\Services\CsvImportService;
use App\Services\CurrentWorkspace;
use App\Services\GroupService;
use App\Services\ProjectService;
use App\Services\WorkspaceMemberService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

// Spec 7.15, 5-D7, 5-R17: CSV import (web only, people only, all or nothing).

beforeEach(function () {
    Queue::fake();
    $this->owner = User::factory()->create(['email' => 'olive@example.com']);
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
    $this->sam = addMember($this->web, User::factory()->create(['email' => 'sam@example.com']), ProjectRole::Member);
    $this->vic = addMember($this->web, User::factory()->create(['email' => 'vic@example.com']), ProjectRole::Viewer);
    $groups = app(GroupService::class);
    $qa = $groups->create($this->ws, $this->owner, ['name' => 'QA', 'handle' => 'qa']);
    $groups->attach($this->web, $qa, ProjectRole::Member, $this->owner);
    $this->web->labels()->create(['name' => 'ui', 'color' => '#6b7280']);
    makeIssue($this->web, $this->owner, ['title' => 'Epic one', 'type' => 'epic']);
    makeIssue($this->web, $this->owner, ['title' => 'Story one', 'type' => 'story']);
});

function csvUpload($t, string $content, ?User $as = null, string $name = 'issues.csv')
{
    return $t->actingAs($as ?? $t->sam)->from(w('/projects/WEB/import'))
        ->post(w('/projects/WEB/import/upload'), ['file' => UploadedFile::fake()->createWithContent($name, $content)]);
}

/** Field => column index, for the header "Title,Status,…" order used by csvRows(). */
const CSV_MAPPING = ['title' => 0, 'description' => 1, 'type' => 2, 'status' => 3, 'priority' => 4, 'assignee' => 5, 'group' => 6, 'labels' => 7,
    'story_points' => 8, 'due_date' => 9, 'start_date' => 10, 'epic' => 11, 'parent' => 12];

function csvRows(array $rows): string
{
    $out = fopen('php://temp', 'r+');
    fputcsv($out, ['Title', 'Description', 'Type', 'Status', 'Priority', 'Assignee', 'Team', 'Labels', 'Estimate', 'Due', 'Start', 'Epic', 'Parent'], escape: '');
    foreach ($rows as $row) {
        fputcsv($out, $row, escape: '');
    }
    rewind($out);

    return stream_get_contents($out);
}

function csvPreview($t, array $mapping = CSV_MAPPING, ?User $as = null)
{
    return $t->actingAs($as ?? $t->sam)->from(w('/projects/WEB/import'))->post(w('/projects/WEB/import/preview'), ['mapping' => $mapping]);
}

/** Import, sending back the upload id the page got with its preview (by default, the upload now in the session). */
function csvImport($t, array $mapping = CSV_MAPPING, ?User $as = null, ?string $upload = null)
{
    return $t->actingAs($as ?? $t->sam)->from(w('/projects/WEB/import'))
        ->post(w('/projects/WEB/import'), ['mapping' => $mapping, 'upload' => $upload ?? csvPending($as ?? $t->sam)['id'] ?? str_repeat('0', 64)]);
}

/** The upload waiting in the cache for $user and the project (owner-approved change to 5-R17: cache, not session). */
function csvPending(User $user, string $key = 'WEB'): ?array
{
    $project = Project::where('workspace_id', app(CurrentWorkspace::class)->id())->where('key', $key)->sole();

    return Cache::get("pm:import:{$project->workspace_id}:{$user->id}:{$project->id}");
}

function csvLine(string $title, string $status = '', string $labels = ''): array
{
    return [$title, '', '', $status, '', '', '', $labels, '', '', '', '', ''];
}

test('an upload reads the header and the first 5 rows and suggests a mapping by header name', function () {
    $csv = "Summary,Notes,Issue Type,Status,Priority,Assignee,Team,Labels,Story Points,Due Date,Start Date,Epic,Parent,Key\n"
        .implode("\n", array_map(fn ($i) => "Row {$i},,,,,,,,,,,,,X-{$i}", range(1, 7)))."\n";

    csvUpload($this, $csv)->assertRedirect(w('/projects/WEB/import'))->assertSessionHasNoErrors();

    $this->actingAs($this->sam)->get(w('/projects/WEB/import'))->assertOk()->assertInertia(fn (Assert $p) => $p
        ->component('Projects/Import')
        ->where('upload.name', 'issues.csv')
        ->where('upload.rows', 7)
        ->where('upload.headers.0', 'Summary')
        ->has('upload.sample', 5)
        ->where('upload.sample.4.0', 'Row 5')
        ->where('upload.mapping', ['title' => 0, 'description' => null, 'type' => 2, 'status' => 3, 'priority' => 4, 'assignee' => 5, 'group' => 6,
            'labels' => 7, 'fix_versions' => null, 'affects_versions' => null, 'story_points' => 8, 'due_date' => 9, 'start_date' => 10, 'epic' => 11, 'parent' => 12]));
});

test('every field maps through the shared input shape; all good imports N issues by the importer, in file order, with one audit row', function () {
    $csv = "\u{FEFF}".csvRows([
        ['Login fails', 'Steps **here**', 'Bug', 'In Progress', 'High', 'OLIVE@example.com', 'QA', 'ui; New-One, new-one', '3', '2026-12-20', '2026-12-10', 'WEB-1', ''],
        ['Sub of story', '', 'task', 'to do', 'low', '', '@qa', '', '', '', '', '', 'WEB-2'],
        ['Plain', '', '', '', '', '', '', '', '', '', '', '', ''],
    ]);
    csvUpload($this, $csv)->assertSessionHasNoErrors();

    csvPreview($this)->assertSessionHasNoErrors()->assertSessionHas('import_preview', fn ($p) => $p['errors'] === [] && count($p['items']) === 3 && $p['labels'] === ['New-One']);
    expect(Issue::count())->toBe(2);

    csvImport($this)->assertSessionHasNoErrors()->assertRedirect(w('/projects/WEB/issues'));

    $issues = Issue::where('number', '>', 2)->with(['status', 'assignee', 'group', 'labels', 'epic', 'parent'])->orderBy('rank')->get();
    expect($issues->pluck('title')->all())->toBe(['Login fails', 'Sub of story', 'Plain'])
        ->and($issues->pluck('reporter_id')->unique()->all())->toBe([$this->sam->id]);
    $first = $issues[0];
    expect($first->description)->toBe('Steps **here**')
        ->and($first->type)->toBe(IssueType::Bug)
        ->and($first->status->name)->toBe('In Progress')
        ->and($first->priority)->toBe(IssuePriority::High)
        ->and($first->assignee->email)->toBe('olive@example.com')
        ->and($first->group->handle)->toBe('qa')
        ->and($first->labels->pluck('name')->sort()->values()->all())->toBe(['New-One', 'ui'])
        ->and($first->story_points)->toBe(3)
        ->and($first->due_date->toDateString())->toBe('2026-12-20')
        ->and($first->start_date->toDateString())->toBe('2026-12-10')
        ->and($first->epic->number)->toBe(1)
        ->and($issues[1]->parent->number)->toBe(2)
        ->and($issues[1]->status->name)->toBe('To Do')
        ->and($issues[2]->type)->toBe(IssueType::Task);
    expect($this->web->labels()->where('name', 'New-One')->count())->toBe(1);

    $audit = AuditLog::where('action', 'issues.imported')->sole();
    expect($audit->target_id)->toBe($this->web->id)->and($audit->actor_user_id)->toBe($this->sam->id)
        ->and($audit->metadata)->toEqual(['count' => 3, 'file' => 'issues.csv']);
    // The session copy is gone: a second Import has nothing to import.
    expect(csvPending($this->sam))->toBeNull();
    csvImport($this)->assertSessionHasErrors(['file' => 'Upload a CSV file first.']);
    expect(Issue::count())->toBe(5);
});

test('each bad row is listed with its spreadsheet row number (header = row 1) and the create_issue message; Import is refused and nothing is created', function () {
    $dee = addMember($this->web, User::factory()->create(['email' => 'dee@example.com']), ProjectRole::Member);
    app(WorkspaceMemberService::class)->deactivate($this->ws, $this->owner, $dee);
    $csv = csvRows([
        ['Good one', '', '', '', '', '', '', '', '', '', '', '', ''],
        ['Bad status', '', '', 'Nope', '', '', '', '', '', '', '', '', ''],
        ['Outsider', '', '', '', '', 'stranger@example.com', '', '', '', '', '', '', ''],
        ['Gone', '', '', '', '', 'dee@example.com', '', '', '', '', '', '', ''],
        ['No team', '', '', '', '', '', 'Design', '', '', '', '', '', ''],
        [str_repeat('x', 10_000), '', '', '', '', '', '', '', '', '', '', '', ''],
        ['', 'no title', 'Feature', '', 'urgent', '', '', '', 'lots', '20/12/2026', '', 'WEB-99', ''],
        ['=HYPERLINK("http://x")', '', '', '', '', '', '', '', '', '', '', '', ''],
    ]);
    csvUpload($this, $csv)->assertSessionHasNoErrors();

    csvPreview($this)->assertSessionHasNoErrors();
    $errors = session('import_preview')['errors'];
    $by = collect($errors)->groupBy('row')->map(fn ($e) => $e->pluck('message')->implode(' | '));

    expect($by->keys()->all())->toBe([3, 4, 5, 6, 7, 8])
        ->and($by[3])->toBe('Unknown status "Nope". Valid statuses for WEB: To Do, In Progress, In Review, Done.')
        ->and($by[4])->toStartWith('stranger@example.com is not a member of WEB. Assign one of:')
        ->and($by[5])->toStartWith('dee@example.com is deactivated in Acme. Assign one of:')
        ->and($by[6])->toBe('Design is not a team on WEB. Use one of: QA.')
        ->and($by[7])->toBe('The title field must not be greater than 255 characters.')
        ->and($by[8])->toContain('The title field is required.')
        ->and($by[8])->toContain('The type must be one of: task, bug, story, epic.')
        ->and($by[8])->toContain('The priority must be one of:')
        ->and($by[8])->toContain('The story points field must be an integer.')
        ->and($by[8])->toContain('The due date must be a date like 2026-12-31.');

    csvImport($this)->assertSessionHasErrors('rows');
    expect(session('errors')->first('rows'))->toBe('6 rows have errors, so nothing was imported. Row 3: Unknown status "Nope". Valid statuses for WEB: To Do, In Progress, In Review, Done.');
    expect(Issue::count())->toBe(2)->and(AuditLog::where('action', 'issues.imported')->count())->toBe(0);
});

test('an unknown epic key is a row error, the same message create_issue gives', function () {
    csvUpload($this, csvRows([['A', '', '', '', '', '', '', '', '', '', '', 'WEB-99', '']]));
    csvPreview($this);

    expect(session('import_preview')['errors'])->toBe([['row' => 2, 'message' => 'Issue "WEB-99" was not found in WEB. Links must point to an issue in the same project (e.g. WEB-1).']]);
});

test('row numbers count the header and blank lines, and a multi-line cell is one row', function () {
    $header = 'Title,Description,Type,Status,Priority,Assignee,Team,Labels,Estimate,Due,Start,Epic,Parent';
    csvUpload($this, "{$header}\nA,,,,,,,,,,,,\n\n\"Multi\nline\",,,,,,,,,,,,\nBad,,,Nope,,,,,,,,,\n");
    csvPreview($this);

    expect(session('import_preview')['errors'])->toHaveCount(1)->and(session('import_preview')['errors'][0]['row'])->toBe(5)
        ->and(session('import_preview')['numbers'])->toBe([2, 4, 5]);
    csvImport($this)->assertSessionHasErrors(['rows' => '1 row has errors, so nothing was imported. Row 5: Unknown status "Nope". Valid statuses for WEB: To Do, In Progress, In Review, Done.']);
});

test('an import re-checks the project is writable after locking it', function () {
    csvUpload($this, csvRows([csvLine('A')]));
    $preview = app(CsvImportService::class)->preview($this->web, $this->sam, CSV_MAPPING);
    // The controller's check passed on the loaded model; the archive commits before the lock.
    Project::whereKey($this->web->id)->update(['archived_at' => now()]);

    expect(fn () => app(CsvImportService::class)->import($this->web, $this->sam, CSV_MAPPING, $preview['upload']))
        ->toThrow(AuthorizationException::class, 'WEB is archived. Restore it to make changes.');
    expect(Issue::count())->toBe(2);
});

test('Review Focus 4: a formula cell is imported as text and the CSV export gives it the leading quote', function () {
    csvUpload($this, csvRows([['=HYPERLINK("http://x")', '@cmd', '', '', '', '', '', '', '', '', '', '', '']]));
    csvImport($this)->assertSessionHasNoErrors();

    expect(Issue::where('number', 3)->value('title'))->toBe('=HYPERLINK("http://x")');
    $export = $this->actingAs($this->sam)->get(w('/issues/export.csv?project=WEB'))->streamedContent();
    expect($export)->toContain('"\'=HYPERLINK(""http://x"")"');
});

test('Review Focus 4: a big, long, empty, Latin-1 or duplicated-header file is refused at upload and nothing is kept', function (string $content, string $message) {
    csvUpload($this, $content)->assertSessionHasErrors(['file' => $message]);

    expect(csvPending($this->sam))->toBeNull();
    csvPreview($this, ['title' => 0])->assertSessionHasErrors(['file' => 'Upload a CSV file first.']);
    expect(Issue::count())->toBe(2);
})->with([
    '3 MB' => fn () => ["Title\n".str_repeat(str_repeat('x', 3_000)."\n", 1_050), 'The file is over 2 MB. An import takes at most 2 MB and 1,000 rows.'],
    '1,001 rows' => fn () => ["Title\n".str_repeat("x\n", 1_001), 'The file has more than 1,000 rows. Split it and import each part.'],
    'header only' => fn () => ["Title,Status\n", 'The file has no rows under its header row.'],
    'empty' => fn () => ["\n", 'The file has no rows under its header row.'],
    'Latin-1' => fn () => ["Title\nCaf\xE9\n", 'Save the file as CSV UTF-8 and upload it again.'],
    'UTF-16' => fn () => [mb_convert_encoding("Title\nx\n", 'UTF-16LE', 'UTF-8'), 'Save the file as CSV UTF-8 and upload it again.'],
    'duplicated headers' => fn () => ["Title,Status, title\nx,y,z\n", 'The header row has "title" twice. Give each column its own name.'],
]);

test('a file that is not .csv is refused', function () {
    csvUpload($this, "Title\nx\n", name: 'issues.xlsx')->assertSessionHasErrors('file');
    expect(csvPending($this->sam))->toBeNull();
});

test('the mapping needs a title column and columns that exist; unknown fields are refused', function () {
    csvUpload($this, csvRows([['A', '', '', '', '', '', '', '', '', '', '', '', '']]));

    csvPreview($this, ['status' => 3])->assertSessionHasErrors('mapping.title');
    csvPreview($this, ['title' => 13])->assertSessionHasErrors(['mapping.title' => "Column 14 isn't in the file; it has 13 columns."]);
    csvImport($this, ['title' => 0, 'reporter' => 5])->assertSessionHasErrors('mapping');
    expect(Issue::count())->toBe(2);
});

test('a Viewer, an archived project and an agent token never reach the import', function () {
    $csv = csvRows([['A', '', '', '', '', '', '', '', '', '', '', '', '']]);
    $this->actingAs($this->vic)->get(w('/projects/WEB/import'))->assertForbidden();
    csvUpload($this, $csv, $this->vic)->assertForbidden();
    expect(csvPending($this->vic))->toBeNull();

    csvUpload($this, $csv)->assertSessionHasNoErrors();
    csvPreview($this, as: $this->vic)->assertForbidden();
    csvImport($this, as: $this->vic)->assertForbidden();

    app(ProjectService::class)->archive($this->web, $this->owner);
    $refused = csvImport($this, as: $this->owner->fresh())->assertForbidden();
    expect($refused->exception->getMessage())->toBe('WEB is archived. Restore it to make changes.');
    $this->actingAs($this->owner)->get(w('/projects/WEB/import'))->assertForbidden();
    expect(Issue::count())->toBe(2);

    [, $token] = makeAgent($this->owner);
    $this->flushSession();
    app('auth')->forgetGuards();
    foreach (['import/upload', 'import/preview', 'import'] as $path) {
        $this->withToken($token)->postJson(w("/projects/WEB/{$path}"), ['mapping' => ['title' => 0]])->assertUnauthorized();
    }
    $this->withToken($token)->getJson(w('/projects/WEB/import'))->assertUnauthorized();
    expect(Issue::count())->toBe(2);
});

test('an upload for one project is not offered or imported in another', function () {
    makeProject($this->owner, 'OPS');
    csvUpload($this, csvRows([['A', '', '', '', '', '', '', '', '', '', '', '', '']]), $this->owner);

    $this->actingAs($this->owner)->get(w('/projects/OPS/import'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('upload', null));
    $this->actingAs($this->owner)->from(w('/projects/OPS/import'))->post(w('/projects/OPS/import'), ['mapping' => ['title' => 0], 'upload' => csvPending($this->owner)['id']])
        ->assertSessionHasErrors(['file' => 'Upload a CSV file first.']);
    expect(Issue::count())->toBe(2);
});

test('fix 1: more new labels than pm.import_new_labels refuses the preview and the import, naming both numbers', function () {
    config(['pm.import_new_labels' => 3]);
    csvUpload($this, csvRows([csvLine('A', labels: 'ui, n1, n2'), csvLine('B', labels: 'n3; N1, n4')]));

    csvPreview($this)->assertSessionHasErrors(['mapping.labels' => 'The file has 4 labels WEB doesn\'t have yet; an import creates at most 3. Create them first, or map Labels to another column.']);
    csvImport($this)->assertSessionHasErrors('mapping.labels');
    expect(Issue::count())->toBe(2)->and($this->web->labels()->count())->toBe(1);
});

test('fix 2: a header row with more than 100 columns is refused at upload', function () {
    csvUpload($this, implode(',', array_map(fn ($i) => "c{$i}", range(1, 101)))."\n".str_repeat(',', 100)."x\n")
        ->assertSessionHasErrors(['file' => 'The file has 101 columns; an import reads at most 100. Remove the columns you don\'t need.']);
    expect(csvPending($this->sam))->toBeNull();

    csvUpload($this, implode(',', array_map(fn ($i) => "c{$i}", range(1, 100)))."\nx\n")->assertSessionHasNoErrors();
});

test('fix 3: Import refuses a file uploaded after the preview it was sent with', function () {
    csvUpload($this, csvRows([csvLine('Previewed')]));
    csvPreview($this)->assertSessionHasNoErrors();
    $previewed = session('import_preview')['upload'];
    expect($previewed)->toBe(csvPending($this->sam)['id']);

    csvUpload($this, csvRows([csvLine('Swapped in'), csvLine('Never previewed')]));
    csvImport($this, upload: $previewed)->assertSessionHasErrors(['file' => 'The file changed since the preview. Preview it again.']);
    expect(Issue::count())->toBe(2);

    csvImport($this)->assertSessionHasNoErrors();
    expect(Issue::count())->toBe(4);
});

test('fix 4: a row that fails inside the import transaction is named by its spreadsheet row number', function () {
    csvUpload($this, csvRows([csvLine('First'), csvLine('Second', 'In Review')]));
    $inReview = $this->web->statuses()->get()->firstWhere('name', 'In Review')->id;
    // Between the import's own re-check and the second create, In Review leaves the project.
    Issue::created(fn () => DB::table('column_statuses')->where('status_id', $inReview)->delete());

    csvImport($this)->assertSessionHasErrors(['rows' => '1 row has errors, so nothing was imported. Row 3: Unknown status "In Review". Valid statuses for WEB: To Do, In Progress, Done.']);
    expect(Issue::count())->toBe(2);
});

test('fix 4: a label someone else creates meanwhile is reported on the first row that uses it', function () {
    csvUpload($this, csvRows([csvLine('First', labels: 'alpha'), csvLine('Second', labels: 'beta')]));
    Label::created(fn (Label $l) => $l->name === 'alpha' && DB::table('labels')->insert(['project_id' => $l->project_id, 'name' => 'beta', 'color' => '#6b7280', 'created_at' => now(), 'updated_at' => now()]));

    csvImport($this)->assertSessionHasErrors(['rows' => '1 row has errors, so nothing was imported. Row 3: WEB already has a label named "beta".']);
    expect(Issue::count())->toBe(2)->and($this->web->labels()->pluck('name')->all())->toBe(['ui']);
});

test('fix 6: a suspended workspace refuses upload, preview and import', function () {
    csvUpload($this, csvRows([csvLine('A')]))->assertSessionHasNoErrors();
    $this->ws->forceFill(['suspended_at' => now()])->save();
    $message = 'This workspace is suspended. You can view and export, but not make changes.';

    csvUpload($this, csvRows([csvLine('B')]))->assertSessionHas('warning', $message);
    csvPreview($this)->assertSessionHas('warning', $message)->assertSessionMissing('import_preview');
    csvImport($this)->assertSessionHas('warning', $message);
    expect(Issue::count())->toBe(2)->and(AuditLog::where('action', 'issues.imported')->count())->toBe(0);
});

test('fix 7: the preview page carries the first 100 rows and the total, and every error', function () {
    csvUpload($this, csvRows([...array_map(fn ($i) => csvLine("Row {$i}"), range(1, 149)), csvLine('Bad', 'Nope')]));
    csvPreview($this);

    $preview = session('import_preview');
    expect($preview['items'])->toHaveCount(100)->and($preview['total'])->toBe(150)
        ->and($preview['errors'])->toBe([['row' => 151, 'message' => 'Unknown status "Nope". Valid statuses for WEB: To Do, In Progress, In Review, Done.']]);
});

test('fix 2: the upload waits in the cache, not the session, keyed per person and project, for 30 minutes', function () {
    csvUpload($this, csvRows([csvLine('CACHE-ONLY-MARKER')]))->assertSessionHasNoErrors();

    expect(json_encode(session()->all()))->not->toContain('CACHE-ONLY-MARKER')
        ->and(csvPending($this->sam))->toMatchArray(['name' => 'issues.csv', 'rows' => 1])
        ->and(csvPending($this->sam)['csv'])->toContain('CACHE-ONLY-MARKER');

    // Olive is an Admin of WEB: she still neither sees nor imports Sam's upload.
    $this->actingAs($this->owner)->get(w('/projects/WEB/import'))->assertOk()->assertInertia(fn (Assert $p) => $p->where('upload', null));
    csvPreview($this, as: $this->owner)->assertSessionHasErrors(['file' => 'Upload a CSV file first.']);
    csvImport($this, as: $this->owner, upload: csvPending($this->sam)['id'])->assertSessionHasErrors(['file' => 'Upload a CSV file first.']);
    expect(Issue::count())->toBe(2)->and(csvPending($this->sam))->not->toBeNull();

    // Expired: the same answer as never uploaded.
    csvPreview($this)->assertSessionHasNoErrors();
    $this->travel(31)->minutes();
    csvImport($this, upload: session('import_preview')['upload'] ?? str_repeat('0', 64))->assertSessionHasErrors(['file' => 'Upload a CSV file first.']);
    expect(Issue::count())->toBe(2);
});

test('PR 69: a semicolon file is read by its delimiter, a quoted comma stays in its cell, and it previews and imports', function () {
    csvUpload($this, "Summary;Description;Status;Labels\nLogin fails;\"Has, comma\";In Progress;ui\nSecond;;To Do;\n")->assertSessionHasNoErrors();

    expect(csvPending($this->sam)['delimiter'])->toBe(';');
    $this->actingAs($this->sam)->get(w('/projects/WEB/import'))->assertInertia(fn (Assert $p) => $p
        ->where('upload.headers', ['Summary', 'Description', 'Status', 'Labels'])
        ->where('upload.delimiter', ';')
        ->where('upload.sample.0', ['Login fails', 'Has, comma', 'In Progress', 'ui'])
        ->where('upload.mapping.title', 0)->where('upload.mapping.description', 1)->where('upload.mapping.status', 2)->where('upload.mapping.labels', 3));

    $mapping = ['title' => 0, 'description' => 1, 'status' => 2, 'labels' => 3];
    csvPreview($this, $mapping)->assertSessionHasNoErrors()->assertSessionHas('import_preview', fn ($p) => $p['errors'] === [] && $p['total'] === 2);
    csvImport($this, $mapping)->assertSessionHasNoErrors();

    $issues = Issue::where('number', '>', 2)->with('status')->orderBy('rank')->get();
    expect($issues->pluck('title')->all())->toBe(['Login fails', 'Second'])
        ->and($issues[0]->description)->toBe('Has, comma')
        ->and($issues->map(fn ($i) => $i->status->name)->all())->toBe(['In Progress', 'To Do']);
});

test('PR 69: a tab-separated file is read by its delimiter and imports', function () {
    csvUpload($this, "Title\tStatus\nTabbed one\tIn Progress\n")->assertSessionHasNoErrors();

    expect(csvPending($this->sam)['delimiter'])->toBe("\t");
    csvImport($this, ['title' => 0, 'status' => 1])->assertSessionHasNoErrors();
    expect(Issue::where('number', 3)->with('status')->sole())->title->toBe('Tabbed one')->status->name->toBe('In Progress');
});

test('PR 69: a semicolon inside a quoted header keeps a comma file comma-separated; no delimiter at all is one column', function () {
    csvUpload($this, "\"Title; long\",Status\nA,To Do\n")->assertSessionHasNoErrors();
    expect(csvPending($this->sam)['delimiter'])->toBe(',');
    $this->actingAs($this->sam)->get(w('/projects/WEB/import'))->assertInertia(fn (Assert $p) => $p->where('upload.headers', ['Title; long', 'Status']));

    csvUpload($this, "Title\nOnly; one, column\n")->assertSessionHasNoErrors();
    expect(csvPending($this->sam)['delimiter'])->toBe(',');
});
