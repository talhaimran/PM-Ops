<?php

use App\Enums\Entitlement;
use App\Models\Issue;
use App\Models\User;
use App\Services\Entitlements;
use App\Services\ReportService;

// 10-R16: the CSV is the table alternative's rows, formula-safe, same params and history window.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
});

test('the CSV rows equal the report rows, with a header', function () {
    reportSprintFixture($this->web, $this->ann);
    $response = $this->actingAs($this->ann)->get(w('/projects/WEB/reports/burndown.csv?sprint=S1'))->assertOk();
    $rows = app(ReportService::class)->report($this->web->refresh(), $this->ann, 'burndown', ['sprint' => 'S1'])['rows'];

    $lines = array_map('str_getcsv', explode("\n", trim($response->streamedContent())), array_fill(0, count($rows) + 1, ','), array_fill(0, count($rows) + 1, '"'), array_fill(0, count($rows) + 1, ''));
    expect($lines[0])->toBe(['at', 'remaining', 'ideal'])
        ->and(count($lines) - 1)->toBe(count($rows))
        ->and($lines[1])->toBe(array_map('strval', array_values($rows[0])))
        ->and($response->headers->get('Content-Disposition'))->toContain('pmops-WEB-burndown-');
});

test('titles that start like a formula are neutralised', function () {
    reportSprintFixture($this->web, $this->ann);
    Issue::where('project_id', $this->web->id)->where('number', 1)->update(['title' => '=HYPERLINK("http://x")']);

    $csv = $this->actingAs($this->ann)->get(w('/projects/WEB/reports/sprint.csv?sprint=S1'))->assertOk()->streamedContent();
    expect($csv)->toContain("'=HYPERLINK")->not->toContain(',=HYPERLINK');
});

test('a Free workspace gets the clipped window, same as the page', function () {
    app(Entitlements::class)->set($this->ws, Entitlement::HistoryDays, '90', 'override');
    $this->travelTo('2026-12-15 12:00:00');
    makeIssue($this->web, $this->ann);

    $csv = $this->actingAs($this->ann)->get(w('/projects/WEB/reports/cumulative_flow.csv?from=2025-01-01'))->assertOk()->streamedContent();
    expect(explode("\n", trim($csv)))->toHaveCount(1 + 90)
        ->and($csv)->toContain('2026-09-17');
});

test('a sprint report with no sprint is refused, not an empty file', function () {
    $this->actingAs($this->ann)->get(w('/projects/WEB/reports/burndown.csv'))->assertStatus(422);
});

test('the CSV honours the filters, labels[] included', function () {
    $this->web->labels()->create(['name' => 'ui', 'color' => '#6b7280']);
    makeIssue($this->web, $this->ann, ['priority' => 'high', 'labels' => ['ui']]);
    makeIssue($this->web, $this->ann, ['priority' => 'low']);
    $day = now()->toDateString();
    $last = fn (string $q) => collect(explode("\n", trim($this->actingAs($this->ann)->get(w("/projects/WEB/reports/cumulative_flow.csv?from={$day}&to={$day}&measure=count&{$q}"))->assertOk()->streamedContent())))->last();
    $sum = fn (string $line) => array_sum(array_slice(str_getcsv($line, ',', '"', ''), 1));

    expect($sum($last('x=1')))->toBe(2)->and($sum($last('labels[]=ui')))->toBe(1)->and($sum($last('priority=low')))->toBe(1);
});

test('a CSV refusal that is not a 404 is a 422, never a redirect', function () {
    $this->actingAs($this->ann)->get(w('/projects/WEB/reports/burnup.csv'))->assertStatus(422);
});
