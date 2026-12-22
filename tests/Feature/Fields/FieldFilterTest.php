<?php

use App\Enums\ProjectRole;
use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\SearchIssues;
use App\Models\SavedFilter;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\FilterService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;

// Step 11 PR 4 (11-R14): the custom_fields filter, every kind and form, on REST, MCP, the web and saved filters.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com', 'name' => 'Ann']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ws = $this->web->workspace;
    $this->bob = addMember($this->web, User::factory()->create(['email' => 'bob@example.com', 'name' => 'Bob']), ProjectRole::Member);
    app(IssueTypeService::class)->setFields($this->ws->issueTypes()->where('key', 'bug')->sole(), $this->ann, array_map(fn ($f) => ['field' => $f], [
        'severity', 'browser_device', 'reviewer', 'target_launch_date', 'business_value', 'approved', 'customer', 'design_link', 'customer_impact',
    ]));
    $make = fn (array $values, string $type = 'bug') => makeIssue($this->web, $this->ann, ['type' => $type, 'custom_fields' => $values]);
    $make(['severity' => 'S1', 'browser_device' => ['Chrome', 'Safari'], 'reviewer' => 'bob@example.com', 'target_launch_date' => '2027-01-10', 'business_value' => 5, 'approved' => true, 'customer_impact' => 'None']);
    $make(['severity' => 'S2', 'browser_device' => ['Firefox'], 'reviewer' => 'ann@example.com', 'target_launch_date' => '2027-02-10', 'business_value' => -3.5]);
    $make([]);
    $make([], 'task');
    $this->find = function (array $filter, string $path = '/api/v1/issues') {
        $this->ann->currentAccessToken() || apiAs($this->ann);

        return collect($this->getJson($path.'?'.http_build_query(['custom_fields' => $filter]))->assertOk()->json('data'))->pluck('key')->sort()->values()->all();
    };
});

test('select and multi-select: option names (any case) OR, none is empty, unknown names match nothing', function () {
    expect(($this->find)(['severity' => ['s1']]))->toBe(['WEB-1'])
        ->and(($this->find)(['severity' => ['S1', 'S2']]))->toBe(['WEB-1', 'WEB-2'])
        // CR1: an issue whose type lacks the field is neither a value nor empty (WEB-4 is a Task).
        ->and(($this->find)(['severity' => ['none']]))->toBe(['WEB-3'])
        ->and(($this->find)(['severity' => ['S2', 'none']]))->toBe(['WEB-2', 'WEB-3'])
        ->and(($this->find)(['severity' => 'S9']))->toBe([])
        ->and(($this->find)(['browser_device' => ['safari', 'Firefox']]))->toBe(['WEB-1', 'WEB-2'])
        ->and(($this->find)(['Browser / device' => 'Chrome']))->toBe(['WEB-1'])
        // An option named None: "None" picks it, lowercase none is empty.
        ->and(($this->find)(['customer_impact' => 'None']))->toBe(['WEB-1'])
        ->and(($this->find)(['customer_impact' => 'none']))->toBe(['WEB-2', 'WEB-3']);
});

test('user: emails, me and none; date and number ranges; checkbox true and false (false = no row)', function () {
    expect(($this->find)(['reviewer' => 'BOB@example.com']))->toBe(['WEB-1'])
        ->and(($this->find)(['reviewer' => ['me']]))->toBe(['WEB-2'])
        ->and(($this->find)(['reviewer' => ['none', 'me']]))->toBe(['WEB-2', 'WEB-3'])
        ->and(($this->find)(['target_launch_date' => ['from' => '2027-01-10', 'to' => '2027-01-31']]))->toBe(['WEB-1'])
        ->and(($this->find)(['target_launch_date' => ['from' => '2027-01-11']]))->toBe(['WEB-2'])
        ->and(($this->find)(['business_value' => ['min' => -4, 'max' => 0]]))->toBe(['WEB-2'])
        ->and(($this->find)(['business_value' => ['min' => '5']]))->toBe(['WEB-1'])
        ->and(($this->find)(['approved' => 'true']))->toBe(['WEB-1'])
        ->and(($this->find)(['approved' => 'false']))->toBe(['WEB-2', 'WEB-3'])
        // Fields are AND.
        ->and(($this->find)(['approved' => 'false', 'severity' => 'S2']))->toBe(['WEB-2']);
});

test('an unknown, archived or other-workspace key matches nothing (4-R4, 11-R7)', function () {
    $other = User::factory()->create();
    $theirs = makeWorkspace($other, 'theirs');
    app(CustomFieldService::class)->create($theirs, $other, ['name' => 'Squad', 'type' => 'select', 'options' => ['Red']]);
    useWorkspace($this->ws);
    app(CustomFieldService::class)->archive(field($this->ws, 'approved'), $this->ann);

    expect(($this->find)(['nope' => 'x']))->toBe([])
        ->and(($this->find)(['squad' => 'Red']))->toBe([])
        ->and(($this->find)(['approved' => 'false']))->toBe([]);
    // Kept as written, so a saved filter still runs.
    expect(app(FilterService::class)->normalize(['custom_fields' => ['nope' => ' x ', 'approved' => 'true']], $this->ann))
        ->toBe(['custom_fields' => ['approved' => 'true', 'nope' => 'x']]);
});

test('normalize: keys, option names and keywords in one case; text and URL fields and bad forms are refused with the forms they take', function () {
    $filters = app(FilterService::class);
    expect($filters->normalize(['custom_fields' => [
        'Severity' => ['s1', 'NONE', 's1'], 'reviewer' => ' Me ', 'business_value' => ['min' => '1.50'], 'approved' => '0', 'target_launch_date' => ['to' => ' -7D '],
    ]], $this->ann))->toBe(['custom_fields' => [
        'approved' => false, 'business_value' => ['min' => 1.5], 'reviewer' => ['me'], 'severity' => ['S1', 'none'], 'target_launch_date' => ['to' => '-7d'],
    ]]);

    $refusal = function (array $value) use ($filters) {
        try {
            $filters->normalize(['custom_fields' => $value], $this->ann);
        } catch (ValidationException $e) {
            return $e->errors();
        }
        throw new Exception('Not refused');
    };
    expect($refusal(['customer' => 'Acme']))->toBe(['custom_fields.customer' => ["Customer can't be a filter: it's a short text field. Filters take select, multi-select, user, date, number and checkbox fields."]])
        ->and($refusal(['design_link' => 'x'])['custom_fields.design_link'][0])->toContain("it's a URL field")
        ->and($refusal(['severity' => ['from' => '2027-01-01']]))->toBe(['custom_fields.severity' => ['Severity takes option names or none. Options: S1, S2, S3, S4.']])
        ->and($refusal(['reviewer' => true]))->toBe(['custom_fields.reviewer' => ['Reviewer takes emails, me or none.']])
        ->and($refusal(['target_launch_date' => ['from' => '2027-02-30']]))->toBe(['custom_fields.target_launch_date' => ['Target launch date takes {from, to} with dates as YYYY-MM-DD or relative days like today, -7d, +3d or -2w.']])
        ->and($refusal(['business_value' => ['min' => '12abc']]))->toBe(['custom_fields.business_value' => ['Business value takes {min, max} with numbers.']])
        ->and($refusal(['approved' => 'yes']))->toBe(['custom_fields.approved' => ['Approved takes true or false.']]);

    // The shape is checked before anything is looked up (REST and MCP name the forms).
    apiAs($this->ann);
    $this->getJson('/api/v1/issues?custom_fields=S1')->assertUnprocessable()->assertJsonValidationErrors(['custom_fields']);
    $this->getJson('/api/v1/issues?'.http_build_query(['custom_fields' => ['customer' => 'Acme']]))->assertUnprocessable()->assertSee('Filters take select');
});

test('MCP search_issues takes custom_fields in the filter object and its schema documents it', function () {
    apiAs($this->ann);
    PmServer::tool(SearchIssues::class, ['filter' => ['custom_fields' => ['severity' => ['S2'], 'reviewer' => 'me']]])
        ->assertOk()->assertSee(['WEB-2', '"custom_fields":{"reviewer":["me"],"severity":["S2"]}'])->assertDontSee('WEB-1');
    expect(JsonSchema::fromArray(FilterService::schema())->toArray()['properties']['custom_fields']['description'])->toContain('field key');
});

test('filter options list the live filterable fields with their option names: no text fields, no archived ones, none from another workspace', function () {
    app(CustomFieldService::class)->archive(field($this->ws, 'approved'), $this->ann);
    $other = User::factory()->create();
    $theirs = makeWorkspace($other, 'theirs');
    app(IssueTypeService::class)->setFields($theirs->issueTypes()->where('key', 'bug')->sole(), $other, [['field' => 'effort']]);
    useWorkspace($this->ws);

    $options = $this->actingAs($this->ann)->get(w('/search'))->assertOk()->viewData('page')['props']['filter_options']['custom_fields'];
    expect(collect($options)->pluck('key')->all())->toEqualCanonicalizing(['severity', 'browser_device', 'reviewer', 'target_launch_date', 'business_value', 'customer_impact'])
        ->and(collect($options)->firstWhere('key', 'severity'))->toBe(['key' => 'severity', 'name' => 'Severity', 'type' => 'select', 'options' => ['S1', 'S2', 'S3', 'S4']])
        ->and(collect($options)->firstWhere('key', 'reviewer')['options'])->toBe([]);
});

test('a saved filter keeps custom_fields in canonical form and runs it again', function () {
    $this->actingAs($this->ann)->post(w('/saved-filters'), ['name' => 'S1 bugs', 'filter' => ['custom_fields' => ['Severity' => 's1']], 'visibility' => 'private'])->assertSessionHasNoErrors();
    $saved = SavedFilter::sole();
    expect($saved->filter)->toEqual(['custom_fields' => ['severity' => ['S1']]]);

    apiAs($this->ann);
    $this->getJson("/api/v1/saved-filters/{$saved->id}/issues")->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.key', 'WEB-1');
});

test('the board and the web list filter by a field too', function () {
    $keys = fn ($page) => collect($page['issues']['data'] ?? collect($page['board']['columns'])->flatMap(fn ($c) => $c['issues'])->all())->pluck('key')->sort()->values()->all();
    $list = $this->actingAs($this->ann)->get(w('/projects/WEB/issues?'.http_build_query(['custom_fields' => ['severity' => ['S2']]])))->assertOk()->viewData('page')['props'];
    expect($keys($list))->toBe(['WEB-2'])->and((array) $list['filter'])->toEqual(['custom_fields' => ['severity' => ['S2']]]);
    $board = $this->actingAs($this->ann)->get(w('/projects/WEB?'.http_build_query(['custom_fields' => ['approved' => 'true']])))->assertOk()->viewData('page')['props'];
    expect($keys($board))->toBe(['WEB-1']);
    expect(app(IssueService::class)->query($this->ann, null, ['custom_fields' => ['severity' => 'S1']])->pluck('number')->all())->toBe([1]);
});

test('PR 4 review: an empty value is dropped like the built-in fields do; a false checkbox is still a filter', function () {
    $filters = app(FilterService::class);
    expect($filters->normalize(['custom_fields' => ['severity' => [''], 'reviewer' => [' '], 'target_launch_date' => ['from' => '', 'to' => ''], 'business_value' => ['min' => '']]], $this->ann))->toBe([])
        ->and($filters->normalize(['custom_fields' => ['target_launch_date' => ['from' => ''], 'approved' => false]], $this->ann))->toBe(['custom_fields' => ['approved' => false]])
        ->and(($this->find)(['severity' => [''], 'business_value' => ['min' => '']]))->toBe(['WEB-1', 'WEB-2', 'WEB-3', 'WEB-4']);
});

test('cleanup A5: an empty value on a removed, archived or unknown field is dropped like a live one; a real value is kept', function () {
    app(CustomFieldService::class)->archive(field($this->ws, 'customer'), $this->ann);
    $filters = app(FilterService::class);

    expect($filters->normalize(['custom_fields' => ['customer' => [''], 'nope' => ['from' => '', 'to' => ''], 'gone' => '  ', 'old' => ['min' => ' ']]], $this->ann))->toBe([])
        ->and($filters->normalize(['custom_fields' => ['nope' => ['x'], 'gone' => false]], $this->ann))->toBe(['custom_fields' => ['gone' => false, 'nope' => ['x']]]);
});
