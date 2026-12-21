<?php

use App\Enums\ProjectRole;
use App\Models\CustomField;
use App\Models\SavedFilter;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\DashboardService;
use App\Services\IssueTypeService;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

// Step 11 PR 4 review: attacks on field filters, sorts, columns, the CSV export, the breakdown and bulk edit.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com', 'name' => 'Ann']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->ws = $this->web->workspace;
    $this->pat = asWorkspaceMember(addMember($this->web, User::factory()->create(['email' => 'pat@example.com', 'name' => 'Pat']), ProjectRole::Admin));
    addMember($this->ops, User::factory()->create(['email' => 'secret@example.com', 'name' => 'Secret Sam']), ProjectRole::Member);
    app(IssueTypeService::class)->setFields($this->ws->issueTypes()->where('key', 'bug')->sole(), $this->ann, [['field' => 'severity'], ['field' => 'reviewer'], ['field' => 'business_value']]);
    makeIssue($this->web, $this->ann, ['type' => 'bug', 'title' => 'Web bug', 'custom_fields' => ['severity' => 'S4']]);
    foreach (range(1, 3) as $n) {
        makeIssue($this->ops, $this->ann, ['type' => 'bug', 'title' => "OPS-SECRET {$n}", 'custom_fields' => ['severity' => 'S4', 'reviewer' => 'secret@example.com']]);
    }
    $this->csv = function (User $user, string $query) {
        $response = $this->actingAs($user)->get(w('/issues/export.csv?'.$query))->assertOk();

        return $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : $response->getContent();
    };
});

test('DEFECT: a field name is a CSV header, so a formula-looking name must be neutralised like any cell', function () {
    // A project Admin may create fields (11-R5); names allow "=" (no comma).
    $evil = app(CustomFieldService::class)->create($this->ws, $this->ann, ['name' => '=HYPERLINK("http://evil.test")', 'type' => 'select', 'options' => ['A'], 'confirm' => true]);

    $header = str_getcsv(strtok(($this->csv)($this->ann, 'columns='.$evil->key), "\n"), escape: '');
    expect(end($header))->toStartWith("'");
});

test('DEFECT: a key in the filter means that field even when another field is now named like it (keys are fixed, 11-R2)', function () {
    $service = app(CustomFieldService::class);
    $service->update(field($this->ws, 'severity'), $this->ann, ['name' => 'Impact']);
    $new = $service->create($this->ws, $this->ann, ['name' => 'Severity', 'type' => 'select', 'options' => ['S4'], 'confirm' => true]);
    expect($new->key)->not->toBe('severity');

    // The canonical filter (and a saved filter, which re-normalizes on each run) is keyed by `severity`: the old field.
    apiAs($this->ann);
    $this->getJson('/api/v1/issues?'.http_build_query(['custom_fields' => ['severity' => ['S4']]]))->assertOk()->assertJsonPath('meta.total', 4);
});

test('filter input abuse is a 422, never a 500, and option names are never SQL', function () {
    apiAs($this->ann);
    foreach ([
        ['severity' => [['S4']]],
        ['business_value' => ['min' => ['1']]],
        ['business_value' => ['min' => '1e400']],
        ['business_value' => ['min' => '12abc']],
        ['severity' => ['from' => '2027-01-01', 'min' => 1]],
        [str_repeat('k', 41) => 'x'],
        array_fill_keys(array_map(fn ($n) => "k{$n}", range(1, 51)), 'x'),
        ['severity' => array_fill(0, 21, 'S4')],
    ] as $filter) {
        $this->getJson('/api/v1/issues?'.http_build_query(['custom_fields' => $filter]))->assertUnprocessable();
    }
    $this->getJson('/api/v1/issues?custom_fields[severity]=S4%27)%20OR%201=1%20--')->assertOk()->assertJsonPath('meta.total', 0);
    $this->getJson('/api/v1/issues?custom_fields[reviewer]=%25')->assertOk()->assertJsonPath('meta.total', 0);
    $this->getJson('/api/v1/issues?sort='.urlencode('field.severity) desc, (select sleep(1)'))->assertUnprocessable();
    $this->getJson('/api/v1/issues?sort='.urlencode('field.severity'))->assertOk();
});

test('a saved filter on an archived field is kept as written and still runs after the field comes back', function () {
    $service = app(CustomFieldService::class);
    $service->archive(field($this->ws, 'reviewer'), $this->ann);
    $this->actingAs($this->ann)->post(w('/saved-filters'), ['name' => 'Mine', 'filter' => ['custom_fields' => ['reviewer' => 'me', 'severity' => 'S4']], 'visibility' => 'private'])->assertSessionHasNoErrors();
    $service->restore(field($this->ws, 'reviewer'), $this->ann);

    apiAs($this->ann);
    $id = SavedFilter::sole()->id;
    $this->getJson("/api/v1/saved-filters/{$id}/issues")->assertOk()->assertJsonPath('meta.total', 0);
});

test('a reader without OPS: filter options, columns, breakdown and bulk preview never show or count OPS', function () {
    $search = $this->actingAs($this->pat)->get(w('/search?columns=severity,reviewer&'.http_build_query(['custom_fields' => ['severity' => ['S4']]])))->assertOk();
    $props = $search->viewData('page')['props'];
    expect(collect($props['issues']['data'])->pluck('key')->all())->toBe(['WEB-1'])
        ->and(json_encode($props))->not->toContain('secret@example.com')->not->toContain('OPS-SECRET')->not->toContain('Secret Sam');

    $dashboards = app(DashboardService::class);
    $d = $dashboards->create($this->pat, ['name' => 'Mine']);
    $rows = fn (string $by) => $dashboards->widgetData($dashboards->addWidget($d, $this->pat, 'breakdown', ['project' => 'WEB', 'by' => $by]), $this->pat)['data']['rows'];
    expect($rows('field:severity'))->toBe([['label' => 'S4', 'count' => 1]])
        ->and($rows('field:reviewer'))->toBe([['label' => 'None', 'count' => 1]]);
    expect(fn () => $dashboards->addWidget($d, $this->pat, 'breakdown', ['project' => 'OPS', 'by' => 'field:severity']))->toThrow(ValidationException::class);

    $this->actingAs($this->pat)->from(w('/search'))->post(w('/bulk-edit/preview'), ['all' => true, 'filter' => ['custom_fields' => ['severity' => ['S4']]], 'changes' => ['custom_fields' => ['severity' => 'S1']]])
        ->assertSessionHasNoErrors();
    expect(collect(session('bulk')['preview']['items'])->pluck('key')->all())->toBe(['WEB-1'])
        ->and(json_encode(session('bulk')))->not->toContain('OPS');

    expect(($this->csv)($this->pat, 'columns=severity,reviewer'))->not->toContain('Secret')->not->toContain('OPS');
});

test('an other-workspace field id or key can not be reached through columns, sort or bulk edit', function () {
    $other = User::factory()->create();
    $theirs = makeWorkspace($other, 'theirs');
    $squad = app(CustomFieldService::class)->create($theirs, $other, ['name' => 'Squad', 'type' => 'select', 'options' => ['Red'], 'confirm' => true]);
    useWorkspace($this->ws);
    expect(CustomField::where('workspace_id', $this->ws->id)->where('key', $squad->key)->exists())->toBeFalse();

    expect($this->actingAs($this->ann)->get(w('/search?columns='.$squad->key))->assertOk()->viewData('page')['props']['columns'])->toBe([]);
    $this->actingAs($this->ann)->from(w('/search'))->post(w('/bulk-edit/preview'), ['keys' => ['WEB-1'], 'changes' => ['custom_fields' => [$squad->key => 'Red']]])
        ->assertSessionHasErrors(['custom_fields']);
    apiAs($this->ann);
    $this->getJson('/api/v1/issues?sort=field.'.$squad->key)->assertUnprocessable()->assertDontSee('Squad');
});
