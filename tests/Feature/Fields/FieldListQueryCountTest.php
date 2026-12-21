<?php

use App\Enums\ProjectRole;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

// Step 11 PR 4 (Review Focus 5): the list and Search with field columns, the board with card fields, search_issues and the
// CSV export take a fixed number of queries, the same for 2 or 25 fields.

beforeEach(function () {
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

/** A project of $issues Tasks with values in $fields fields (3 on the card); the queries $page takes, with 8 field columns. */
function fieldPageQueries(int $fields, int $issues, string $key, string $page): int
{
    $project = makeProject(test()->ann, $key);
    addMember($project, User::whereEmail('bob@example.com')->sole(), ProjectRole::Member);
    $all = test()->ws->customFields()->orderByRaw("type = 'user' desc")->orderBy('id')->get()->take($fields);
    app(IssueTypeService::class)->setFields(test()->ws->issueTypes()->where('key', 'task')->sole(), test()->ann,
        $all->values()->map(fn ($f, $i) => ['field' => $f->key, 'on_card' => $i < 3 && $f->type->fitsOnCard()])->all());
    $value = fn ($f) => match ($f->type->value) {
        'select' => $f->options[0]['name'], 'multi_select' => [$f->options[0]['name'], $f->options[1]['name']], 'number' => 3, 'date' => '2027-01-31',
        'user' => 'bob@example.com', 'checkbox' => true, 'url' => 'https://example.com', default => 'text',
    };
    foreach (range(1, $issues) as $n) {
        app(IssueService::class)->create($project, test()->ann, ['title' => "Issue {$n}", 'custom_fields' => $all->mapWithKeys(fn ($f) => [$f->key => $value($f)])->all()]);
    }
    $columns = $all->take(8)->pluck('key')->implode(',');
    $run = fn () => match ($page) {
        'list' => test()->actingAs(test()->ann)->get(w("/projects/{$key}/issues?per_page=100&columns={$columns}"))->assertOk(),
        'search' => test()->actingAs(test()->ann)->get(w("/search?per_page=100&project={$key}&columns={$columns}"))->assertOk(),
        'board' => test()->actingAs(test()->ann)->get(w("/projects/{$key}"))->assertOk(),
        'export' => test()->actingAs(test()->ann)->get(w("/issues/export.csv?project={$key}&columns={$columns}")),
        'mcp' => mcpJson(test()->token, 'search_issues', ['project' => $key, 'per_page' => 50]),
    };
    $run();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = $run();
    if ($page === 'export') {
        $csv = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : $response->getContent();
        expect(substr_count($csv, "\n"))->toBe($issues + 1);
    }
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

test('the same number of queries for 2 or 25 fields, and for 5 or 40 issues', function (string $page) {
    $few = fieldPageQueries(2, 5, 'AAA', $page);
    expect(fieldPageQueries(25, 5, 'BBB', $page))->toBe($few)
        ->and(fieldPageQueries(25, 40, 'CCC', $page))->toBe($few);
})->with(['list', 'search', 'board', 'export', 'mcp']);
