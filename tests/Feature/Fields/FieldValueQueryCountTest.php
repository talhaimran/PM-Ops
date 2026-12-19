<?php

use App\Enums\ProjectRole;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use App\Services\ProjectExportService;
use Illuminate\Support\Facades\DB;

// Step 11 PR 2 (Review Focus 5): values load in a fixed number of queries, whatever the number of fields or issues.

beforeEach(function () {
    // The token's last-used stamp is written at most once a minute: a run crossing one would count it.
    $this->freezeSecond();
    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ws = $this->web->workspace;
    addMember($this->web, User::factory()->create(['email' => 'bob@example.com']), ProjectRole::Member);
    foreach (range(1, 7) as $n) {
        app(CustomFieldService::class)->create($this->ws, $this->ann, ['name' => "Metric {$n}", 'type' => 'number', 'confirm' => true]);
    }
    [, $this->token] = makeAgent($this->ann);
});

/** $issues Tasks with values in $fields of the workspace's fields; returns the queries a REST list (or the export) of them takes. */
function listQueries(int $fields, int $issues, string $key, bool $export = false): int
{
    $project = makeProject(test()->ann, $key);
    addMember($project, User::whereEmail('bob@example.com')->sole(), ProjectRole::Member);
    // A person field in every run, so each loads the same relations.
    $all = test()->ws->customFields()->orderByRaw("type = 'user' desc")->orderBy('id')->get()->take($fields);
    app(IssueTypeService::class)->setFields(test()->ws->issueTypes()->where('key', 'task')->sole(), test()->ann, $all->map(fn ($f) => ['field' => $f->key])->values()->all());
    $value = fn ($f) => match ($f->type->value) {
        'select' => $f->options[0]['name'], 'multi_select' => [$f->options[0]['name'], $f->options[1]['name']], 'number' => 3, 'date' => '2027-01-31',
        'user' => 'bob@example.com', 'checkbox' => true, 'url' => 'https://example.com', default => 'text',
    };
    $values = $all->mapWithKeys(fn ($f) => [$f->key => $value($f)])->all();
    foreach (range(1, $issues) as $n) {
        app(IssueService::class)->create($project, test()->ann, ['title' => "Issue {$n}", 'custom_fields' => $values]);
    }

    if ($export) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $json = implode('', iterator_to_array(app(ProjectExportService::class)->stream($project->fresh(), test()->ann), false));
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();
        expect(substr_count($json, '"metric_1":3'))->toBe($issues);

        return $count;
    }

    // Once before counting: the token's last-used stamps are written at most once a minute.
    asToken(test()->token)->getJson("/api/v1/projects/{$key}/issues")->assertOk();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $data = asToken(test()->token)->getJson("/api/v1/projects/{$key}/issues?per_page=100")->assertOk()->json('data');
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();
    expect(collect($data)->every(fn ($i) => count($i['custom_fields']) === $fields))->toBeTrue();

    return $count;
}

test('a REST list of issues takes the same number of queries for 2 or 25 fields, and for 5 or 50 issues', function () {
    $few = listQueries(2, 5, 'AAA');
    expect(listQueries(25, 5, 'BBB'))->toBe($few)
        ->and(listQueries(25, 50, 'CCC'))->toBe($few);
});

test('the project export takes the same number of queries for 5 or 50 issues with values', function () {
    expect(listQueries(25, 50, 'BBB', export: true))->toBe(listQueries(25, 5, 'AAA', export: true));
});
