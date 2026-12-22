<?php

use App\Enums\StatusCategory;
use App\Models\Status;
use App\Models\User;
use App\Services\ColumnService;
use App\Services\IssueService;
use App\Services\ReportService;
use App\Services\SprintService;
use App\Services\StatusService;
use Carbon\CarbonImmutable;

// CR5 (step 11 cleanup): merging or deleting a status after history was recorded leaves the reports' numbers alone.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->web = makeProject($this->ann, 'WEB');
    $issues = app(IssueService::class);
    $sprints = app(SprintService::class);
    $columns = app(ColumnService::class);
    $at = fn (string $time) => $this->travelTo(CarbonImmutable::parse($time, 'UTC'));
    $move = fn (int $n, string $status) => $issues->update($issues->resolve($this->ann, "WEB-{$n}"), $this->ann, ['status' => $status]);
    $column = fn (string $name) => $columns->resolve($this->web, $name);

    $at('2026-12-01 09:00:00');
    $columns->addStatus($column('In Progress'), $this->ann, ['name' => 'Building', 'category' => 'in_progress']);
    $columns->addStatus($column('Done'), $this->ann, ['name' => 'Shipped', 'category' => 'done']);
    app(StatusService::class)->create($this->web->workspace, $this->ann, 'Spare', StatusCategory::InProgress);
    $sprint = $sprints->create($this->web, ['name' => 'S1']);
    foreach ([3, 5, 2] as $points) {
        makeIssue($this->web, $this->ann, ['sprint' => 'S1', 'story_points' => $points]);
    }
    $sprints->start($sprint, [], $this->ann);
    $at('2026-12-02 10:00:00');
    $move(1, 'Building');
    $move(2, 'In Progress');
    $move(3, 'Building');
    $at('2026-12-03 10:00:00');
    $move(1, 'Shipped');
    $move(2, 'Building');
    $at('2026-12-04 10:00:00');
    $move(2, 'Done');
    $at('2026-12-05 10:00:00');
    $sprints->complete($sprint->refresh(), $this->ann, 'backlog');
    $at('2026-12-06 10:00:00');

    $this->reports = fn () => collect(['burndown', 'cumulative_flow', 'cycle_time', 'velocity'])->mapWithKeys(fn (string $report) => [
        $report => app(ReportService::class)->report($this->web->refresh(), $this->ann, $report, $report === 'velocity' ? [] : ['from' => '2026-12-01', 'to' => '2026-12-05']),
    ])->all();
    $this->status = fn (string $name) => Status::where('workspace_id', $this->web->workspace_id)->where('name', $name)->sole();
    $this->flow = fn (array $report) => collect($report['series'])->mapWithKeys(fn ($s) => [$s['name'] => collect($s['points'])->pluck('y')->all()])->all();
});

test('burndown, cycle time and velocity are unchanged, and cumulative flow adds the merged status into the survivor', function () {
    $before = ($this->reports)();
    // The history the comparison rests on is really there.
    expect(array_sum(($this->flow)($before['cumulative_flow'])['Building']))->toBeGreaterThan(0)
        ->and(array_sum(($this->flow)($before['cumulative_flow'])['Shipped']))->toBeGreaterThan(0)
        ->and($before['cycle_time']['rows'])->toHaveCount(2);

    app(StatusService::class)->merge(($this->status)('Building'), 'In Progress', $this->ann);
    app(StatusService::class)->merge(($this->status)('Shipped'), 'Done', $this->ann);
    app(StatusService::class)->delete(($this->status)('Spare'), $this->ann);
    $after = ($this->reports)();

    foreach (['burndown', 'cycle_time', 'velocity'] as $report) {
        expect($after[$report])->toEqual($before[$report]);
    }
    $expected = ($this->flow)($before['cumulative_flow']);
    foreach (['Building' => 'In Progress', 'Shipped' => 'Done'] as $from => $into) {
        $expected[$into] = array_map(fn ($a, $b) => $a + $b, $expected[$into], $expected[$from]);
        unset($expected[$from]);
    }
    expect(($this->flow)($after['cumulative_flow']))->toEqual($expected)
        ->and($after['cumulative_flow']['meta'])->toEqual($before['cumulative_flow']['meta']);
});
