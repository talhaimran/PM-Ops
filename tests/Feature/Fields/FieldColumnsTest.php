<?php

use App\Enums\ProjectRole;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\DashboardService;
use App\Services\IssueTypeService;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

// Step 11 PR 4 (11-R15): field columns on the list and Search, the CSV export's columns, the breakdown widget by a field.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com', 'name' => 'Ann']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ws = $this->web->workspace;
    addMember($this->web, User::factory()->create(['email' => 'bob@example.com', 'name' => '=Bob']), ProjectRole::Member);
    app(IssueTypeService::class)->setFields($this->ws->issueTypes()->where('key', 'bug')->sole(), $this->ann, array_map(fn ($f) => ['field' => $f], [
        'severity', 'browser_device', 'reviewer', 'target_launch_date', 'business_value', 'approved', 'customer', 'design_link',
    ]));
    makeIssue($this->web, $this->ann, ['type' => 'bug', 'custom_fields' => [
        'severity' => 'S1', 'browser_device' => ['Chrome', 'Safari'], 'reviewer' => 'bob@example.com', 'target_launch_date' => '2027-01-31',
        'business_value' => 8.5, 'approved' => true, 'customer' => '=HYPERLINK("http://x")', 'design_link' => 'https://figma.com/x',
    ]]);
    makeIssue($this->web, $this->ann, ['type' => 'bug', 'custom_fields' => ['severity' => 'S2']]);
    makeIssue($this->web, $this->ann, ['type' => 'task']);
});

test('the list and Search take columns=key,key: the chosen live fields in order, unknown and archived keys left out, the values on each row', function () {
    app(CustomFieldService::class)->archive(field($this->ws, 'approved'), $this->ann);
    foreach ([w('/projects/WEB/issues'), w('/search')] as $path) {
        $page = $this->actingAs($this->ann)->get($path.'?columns=Severity,reviewer,nope,approved,customer')->assertOk()->viewData('page')['props'];
        expect($page['columns'])->toBe([
            ['key' => 'severity', 'name' => 'Severity', 'type' => 'select'],
            ['key' => 'reviewer', 'name' => 'Reviewer', 'type' => 'user'],
            ['key' => 'customer', 'name' => 'Customer', 'type' => 'short_text'],
        ]);
        $rows = collect($page['issues']['data'])->keyBy('key');
        expect((array) $rows['WEB-1']['custom_fields'])->toMatchArray(['severity' => 'S1', 'reviewer' => ['name' => '=Bob', 'email' => 'bob@example.com']])
            ->and((array) $rows['WEB-3']['custom_fields'])->toBe([]);
    }
    expect($this->actingAs($this->ann)->get(w('/search'))->viewData('page')['props']['columns'])->toBe([]);
});

test('more than 8 columns is refused', function () {
    $nine = 'severity,browser_device,reviewer,target_launch_date,business_value,approved,customer,design_link,effort';
    $this->actingAs($this->ann)->get(w('/search?columns='.$nine))->assertSessionHasErrors(['columns' => 'Pick up to 8 field columns.']);
});

test('the CSV export adds the chosen field columns, readable and formula-safe', function () {
    $response = $this->actingAs($this->ann)->get(w('/issues/export.csv?sort=key&columns=severity,browser_device,reviewer,target_launch_date,business_value,approved,customer,design_link'))->assertOk();
    $csv = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : $response->getContent();
    $rows = array_map(fn ($l) => str_getcsv($l, escape: ''), array_values(array_filter(explode("\n", trim($csv)))));

    expect(array_slice($rows[0], -8))->toBe(['Severity', 'Browser / device', 'Reviewer', 'Target launch date', 'Business value', 'Approved', 'Customer', 'Design link'])
        ->and(array_slice($rows[1], -8))->toBe(['S1', 'Chrome, Safari', "'=Bob", '2027-01-31', '8.5', 'Yes', "'=HYPERLINK(\"http://x\")", 'https://figma.com/x'])
        ->and(array_slice($rows[2], -8))->toBe(['S2', '', '', '', '', '', '', ''])
        ->and(array_slice($rows[3], -8))->toBe(['', '', '', '', '', '', '', '']);
});

test('a CSV number cell keeps every digit at the precision limit (15 digits, 4 after the point); a minus is formula-guarded like any cell', function () {
    makeIssue($this->web, $this->ann, ['type' => 'bug', 'custom_fields' => ['business_value' => '12345678901.2345']]);
    makeIssue($this->web, $this->ann, ['type' => 'bug', 'custom_fields' => ['business_value' => '-99999999999.9999']]);
    $response = $this->actingAs($this->ann)->get(w('/issues/export.csv?sort=key&columns=business_value'))->assertOk();
    $csv = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : $response->getContent();
    $rows = array_map(fn ($l) => str_getcsv($l, escape: ''), array_values(array_filter(explode("\n", trim($csv)))));

    expect(array_map(fn ($r) => end($r), array_slice($rows, 1)))->toBe(['8.5', '', '', '12345678901.2345', "'-99999999999.9999"]);
});

test('the breakdown widget counts open issues by a select, multi-select, user or checkbox field', function () {
    $dashboards = app(DashboardService::class);
    $d = $dashboards->create($this->ann, ['name' => 'Mine']);
    $data = fn (string $by) => $dashboards->widgetData($dashboards->addWidget($d, $this->ann, 'breakdown', ['project' => 'WEB', 'by' => $by]), $this->ann)['data'];

    expect($data('field:severity'))->toBe(['by' => 'field:severity', 'chart' => 'pie', 'rows' => [
        ['label' => 'S1', 'count' => 1], ['label' => 'S2', 'count' => 1], ['label' => 'None', 'count' => 1],
    ]])
        ->and($data('field:browser_device')['rows'])->toBe([['label' => 'Chrome', 'count' => 1], ['label' => 'Safari', 'count' => 1], ['label' => 'None', 'count' => 2]])
        ->and($data('field:reviewer')['rows'])->toBe([['label' => '=Bob', 'count' => 1], ['label' => 'None', 'count' => 2]])
        ->and($data('field:approved')['rows'])->toBe([['label' => 'Yes', 'count' => 1], ['label' => 'No', 'count' => 2]]);

    expect(fn () => $dashboards->addWidget($d, $this->ann, 'breakdown', ['project' => 'WEB', 'by' => 'field:customer']))
        ->toThrow(ValidationException::class, 'Breakdowns take select, multi-select, user and checkbox fields.');
    expect(fn () => $dashboards->addWidget($d, $this->ann, 'breakdown', ['project' => 'WEB', 'by' => 'field:nope']))->toThrow(ValidationException::class, 'Unknown field "nope"');

    // Archived later: the widget says why it has no data.
    $widget = $dashboards->addWidget($d, $this->ann, 'breakdown', ['project' => 'WEB', 'by' => 'field:severity']);
    app(CustomFieldService::class)->archive(field($this->ws, 'severity'), $this->ann);
    expect($dashboards->widgetData($widget, $this->ann)['unavailable'])->toBe('Severity is archived.');
});
