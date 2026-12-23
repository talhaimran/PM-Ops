<?php

use App\Enums\StatusCategory;
use App\Models\IssueStatusHistory;
use App\Models\Status;
use App\Models\User;
use App\Services\IssueService;
use App\Services\ReportService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

// 10-R5 cumulative flow: issues per status at the end of each UTC day, board order then other statuses by name.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->web = makeProject($this->ann, 'WEB');
    $this->issues = app(IssueService::class);
    $this->at = fn (string $time) => $this->travelTo(CarbonImmutable::parse($time, 'UTC'));
    $this->edit = fn (int $n, array $data) => $this->issues->update($this->issues->resolve($this->ann, "WEB-{$n}"), $this->ann, $data);
    $this->report = fn (array $params = []) => app(ReportService::class)->report($this->web->refresh(), $this->ann, 'cumulative_flow', ['from' => '2026-12-01', 'to' => '2026-12-04', ...$params]);
    $this->counts = fn (array $r) => collect($r['series'])->mapWithKeys(fn ($s) => [$s['name'] => collect($s['points'])->pluck('y')->all()])->all();

    ($this->at)('2026-12-01 10:00:00');
    makeIssue($this->web, $this->ann, ['story_points' => 3]); // WEB-1
    makeIssue($this->web, $this->ann, ['story_points' => 5]); // WEB-2, deleted later
    makeIssue($this->web, $this->ann, ['type' => 'epic']);    // WEB-3, not on the board
    ($this->at)('2026-12-02 10:00:00');
    ($this->edit)(1, ['status' => 'In Progress']);
    ($this->at)('2026-12-03 10:00:00');
    ($this->edit)(1, ['status' => 'Done']);
    makeIssue($this->web, $this->ann, ['story_points' => 2]); // WEB-4
    ($this->at)('2026-12-04 10:00:00');
    $this->issues->delete($this->issues->resolve($this->ann, 'WEB-2'), $this->ann);
    ($this->at)('2026-12-05 10:00:00');
});

test('per status per day, board order; deleted issues and epics are left out', function () {
    $r = ($this->report)();

    expect(($this->counts)($r))->toEqual([
        'To Do' => [1, 0, 1, 1],
        'In Progress' => [0, 1, 0, 0],
        'In Review' => [0, 0, 0, 0],
        'Done' => [0, 0, 1, 1],
    ])->and(collect($r['series'][0]['points'])->pluck('x')->all())->toBe(['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04'])
        ->and($r['series'][0])->toMatchArray(['name' => 'To Do', 'category' => 'to_do', 'color' => null])
        ->and($r['rows'][2])->toEqual(['date' => '2026-12-03', 'To Do' => 1, 'In Progress' => 0, 'In Review' => 0, 'Done' => 1]);

    expect(($this->counts)(($this->report)(['measure' => 'estimate'])))->toMatchArray(['To Do' => [3, 0, 2, 2], 'Done' => [0, 0, 3, 3]]);
});

test('counting issues never flags them unestimated; summing estimates does', function () {
    ($this->at)('2026-12-02 12:00:00');
    makeIssue($this->web, $this->ann); // WEB-5, no estimate
    ($this->at)('2026-12-05 10:00:00');

    expect(($this->report)()['meta']['unestimated'])->toBe(0)
        ->and(($this->report)(['measure' => 'estimate'])['meta']['unestimated'])->toBe(1);
});

test('a status no longer on the board comes after the board\'s, by name; an issue with no history is approximate', function () {
    $blocked = Status::create(['workspace_id' => $this->web->workspace_id, 'name' => 'Blocked', 'category' => StatusCategory::InProgress, 'color' => 'coral']);
    $four = $this->issues->resolve($this->ann, 'WEB-4');
    IssueStatusHistory::forceCreate(['issue_id' => $four->id, 'to_status_id' => $blocked->id, 'to_category' => 'in_progress', 'via' => 'web', 'created_at' => '2026-12-03 12:00:00']);
    IssueStatusHistory::forceCreate(['issue_id' => $four->id, 'to_status_id' => $four->status_id, 'to_category' => 'to_do', 'via' => 'web', 'created_at' => '2026-12-04 12:00:00']);
    IssueStatusHistory::where('issue_id', $this->issues->resolve($this->ann, 'WEB-1')->id)->delete();

    $r = ($this->report)();
    expect(collect($r['series'])->pluck('name')->all())->toBe(['To Do', 'In Progress', 'In Review', 'Done', 'Blocked'])
        ->and(collect($r['series'])->last())->toMatchArray(['color' => 'coral', 'category' => 'in_progress'])
        // WEB-1 has no history now: Done (its status today) from its creation.
        ->and(($this->counts)($r))->toEqual(['To Do' => [0, 0, 0, 1], 'In Progress' => [0, 0, 0, 0], 'In Review' => [0, 0, 0, 0], 'Done' => [1, 1, 1, 1], 'Blocked' => [0, 0, 1, 0]])
        ->and($r['meta']['approximate'])->toBe(1);
});

test('a deleted status is counted under the category its history rows kept', function () {
    $status = fn (string $name, StatusCategory $category) => Status::create(['workspace_id' => $this->web->workspace_id, 'name' => $name, 'category' => $category, 'color' => 'coral']);
    $gone = [$status('Doing', StatusCategory::InProgress), $status('Parked', StatusCategory::ToDo), $status('Shipped', StatusCategory::Done)];
    $one = $this->issues->resolve($this->ann, 'WEB-1');
    foreach ($gone as $i => $s) {
        IssueStatusHistory::forceCreate(['issue_id' => $one->id, 'to_status_id' => $s->id, 'to_category' => $s->category->value, 'via' => 'web', 'created_at' => ['2026-12-01', '2026-12-03', '2026-12-04'][$i].' 12:00:00']);
    }
    IssueStatusHistory::where('issue_id', $one->id)->whereNotIn('to_status_id', collect($gone)->pluck('id'))->delete();
    collect($gone)->each->delete();
    // A live status already holding one of the made-up names keeps its own row key.
    $taken = $status('Deleted status (Done)', StatusCategory::Done);
    IssueStatusHistory::where('issue_id', $this->issues->resolve($this->ann, 'WEB-4')->id)->update(['to_status_id' => $taken->id, 'to_category' => 'done']);

    $ids = [];
    DB::listen(function ($q) use (&$ids) {
        str_contains($q->sql, 'from `statuses` where `id` in') && array_push($ids, ...$q->bindings);
    });
    $r = ($this->report)();
    // Only real status ids are looked up, never the made-up "deleted-…" keys (MySQL would read those as 0).
    expect($ids)->toBe([$taken->id]);
    $deleted = collect($r['series'])->filter(fn ($s) => str_starts_with($s['key'], 'deleted-'));
    expect($deleted->map(fn ($s) => [$s['name'], $s['category']])->values()->all())->toBe([['Deleted status (To do)', 'to_do'], ['Deleted status (In progress)', 'in_progress'], ['Deleted status (Done) *', 'done']])
        ->and(($this->counts)($r))->toMatchArray([
            'Deleted status (To do)' => [0, 0, 1, 0],
            'Deleted status (In progress)' => [1, 1, 0, 0],
            'Deleted status (Done) *' => [0, 0, 0, 1],
            'Deleted status (Done)' => [0, 0, 1, 1],
        ])->and($r['rows'][0])->toMatchArray(['Deleted status (In progress)' => 1, 'Deleted status (Done) *' => 0]);
});

test('a status named "date" keeps its own row key, so it never overwrites the day', function () {
    ($this->at)('2026-12-01 09:00:00');
    $named = fn (string $name) => Status::create(['workspace_id' => $this->web->workspace_id, 'name' => $name, 'category' => StatusCategory::InProgress, 'color' => null]);
    [$date, $star] = [$named('date'), $named('date *')];
    foreach ([[1, $date], [4, $star]] as [$n, $status]) {
        IssueStatusHistory::where('issue_id', $this->issues->resolve($this->ann, "WEB-{$n}")->id)->update(['to_status_id' => $status->id, 'to_category' => 'in_progress']);
    }
    ($this->at)('2026-12-05 10:00:00');

    $r = ($this->report)();
    expect(collect($r['rows'])->pluck('date')->all())->toBe(['2026-12-01', '2026-12-02', '2026-12-03', '2026-12-04'])
        ->and($r['rows'][2])->toMatchArray(['date *' => 1, 'date * *' => 1])
        ->and(collect($r['series'])->pluck('name')->all())->toContain('date', 'date *');

    $csv = $this->actingAs($this->ann)->get(w('/projects/WEB/reports/cumulative_flow.csv?from=2026-12-01&to=2026-12-04'))->assertOk()->streamedContent();
    expect($csv)->toContain('2026-12-03');
});

test('statuses named with whole numbers keep their names in the rows and the CSV', function () {
    ($this->at)('2026-12-01 09:00:00');
    foreach ([[1, '7'], [4, '0']] as [$n, $name]) {
        $status = Status::create(['workspace_id' => $this->web->workspace_id, 'name' => $name, 'category' => StatusCategory::InProgress, 'color' => null]);
        IssueStatusHistory::where('issue_id', $this->issues->resolve($this->ann, "WEB-{$n}")->id)->update(['to_status_id' => $status->id, 'to_category' => 'in_progress']);
    }
    ($this->at)('2026-12-05 10:00:00');

    $r = ($this->report)();
    $columns = array_map(strval(...), array_keys($r['rows'][2]));
    expect($columns[0])->toBe('date')
        ->and(array_slice($columns, 1))->toBe(collect($r['series'])->pluck('name')->all())
        ->and($r['rows'][2]['7'])->toEqual(1)->and($r['rows'][2]['0'])->toEqual(1);

    $csv = $this->actingAs($this->ann)->get(w('/projects/WEB/reports/cumulative_flow.csv?from=2026-12-01&to=2026-12-04'))->assertOk()->streamedContent();
    $header = str_getcsv(strtok(ltrim($csv, "\u{FEFF}"), "\n"), escape: '');
    expect($header)->toContain('7', '0')->and($header)->toHaveCount(count($columns));
});
