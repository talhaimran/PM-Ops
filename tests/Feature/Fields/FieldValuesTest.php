<?php

use App\Enums\ProjectRole;
use App\Http\Resources\IssueResource;
use App\Models\Activity;
use App\Models\CustomField;
use App\Models\InboxItem;
use App\Models\IssueFieldValue;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use App\Services\WatcherService;
use App\Services\WorkspaceMemberService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Step 11 PR 2 (11-R1, 11-R10, 11-R13): custom field values through IssueService, every kind, typed and readable errors.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com', 'name' => 'Ann']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ws = $this->web->workspace;
    $this->bob = addMember($this->web, User::factory()->create(['email' => 'bob@example.com', 'name' => 'Bob']), ProjectRole::Member);
    $this->bugType = $this->ws->issueTypes()->where('key', 'bug')->sole();
    app(IssueTypeService::class)->setFields($this->bugType, $this->ann, array_map(fn ($f) => ['field' => $f], [
        'severity', 'environment', 'browser_device', 'root_cause', 'business_value', 'target_launch_date', 'reviewer', 'approved', 'design_link', 'customer',
    ]));
    $this->issues = app(IssueService::class);
    $this->bug = makeIssue($this->web, $this->ann, ['title' => 'Crash', 'type' => 'bug']);
    $this->set = fn (array $values, ?User $by = null) => $this->issues->update($this->bug->fresh(), $by ?? $this->ann, ['custom_fields' => $values]);
    $this->refusal = function (array $values) {
        try {
            ($this->set)($values);
        } catch (ValidationException $e) {
            return $e->errors();
        }
        throw new Exception('Not refused: '.json_encode($values));
    };
    $this->out = fn ($issue) => json_decode(json_encode((new IssueResource($issue))->resolve()['custom_fields']), true);
});

test('every kind round-trips: stored typed, output by key in type order, logged as readable text, version bumped', function () {
    $issue = ($this->set)([
        'severity' => 's1', 'Environment' => 'Production', 'browser_device' => ['Safari', 'chrome'], 'root_cause' => 'A **race**',
        'business_value' => '8.5', 'target_launch_date' => '2027-01-31', 'reviewer' => ' BOB@example.com ', 'approved' => true,
        'design_link' => 'https://figma.com/file/x', 'customer' => '  Acme  ',
    ]);

    expect($issue->version)->toBe(2)
        ->and(($this->out)($issue->fresh()))->toBe([
            'severity' => 'S1', 'environment' => 'Production', 'browser_device' => ['Safari', 'Chrome'], 'root_cause' => 'A **race**', 'business_value' => 8.5,
            'target_launch_date' => '2027-01-31', 'reviewer' => ['name' => 'Bob', 'email' => 'bob@example.com'], 'approved' => true,
            'design_link' => 'https://figma.com/file/x', 'customer' => 'Acme',
        ])
        ->and(Activity::latest('id')->first()->changes)->toEqual([
            'field:severity' => ['from' => null, 'to' => 'S1'], 'field:environment' => ['from' => null, 'to' => 'Production'],
            'field:browser_device' => ['from' => null, 'to' => 'Safari, Chrome'], 'field:root_cause' => ['from' => null, 'to' => 'A **race**'],
            'field:business_value' => ['from' => null, 'to' => '8.5'], 'field:target_launch_date' => ['from' => null, 'to' => '2027-01-31'],
            'field:reviewer' => ['from' => null, 'to' => 'bob@example.com'], 'field:approved' => ['from' => null, 'to' => 'Yes'],
            'field:design_link' => ['from' => null, 'to' => 'https://figma.com/file/x'], 'field:customer' => ['from' => null, 'to' => 'Acme'],
        ]);
    $severity = field($this->ws, 'severity');
    expect(IssueFieldValue::where('custom_field_id', $severity->id)->sole()->only(['seq', 'value_number', 'value_text']))->toEqual(['seq' => 0, 'value_number' => '1.0000', 'value_text' => null])
        ->and(IssueFieldValue::where('custom_field_id', field($this->ws, 'browser_device')->id)->orderBy('seq')->pluck('value_number')->map(fn ($v) => (int) $v)->all())->toBe([3, 1]);

    // Only the keys sent change; null, [] and false clear; the same values again change nothing.
    $issue = ($this->set)(['severity' => null, 'browser_device' => [], 'approved' => false, 'business_value' => 8.5]);
    expect(($this->out)($issue->fresh()))->not->toHaveKeys(['severity', 'browser_device', 'approved'])->toHaveKey('environment', 'Production')
        ->and(Activity::latest('id')->first()->changes)->toEqual([
            'field:severity' => ['from' => 'S1', 'to' => null], 'field:browser_device' => ['from' => 'Safari, Chrome', 'to' => null], 'field:approved' => ['from' => 'Yes', 'to' => null],
        ])
        ->and($issue->version)->toBe(3)
        ->and(($this->set)(['environment' => 'production'])->version)->toBe(3);
});

test('readable errors per kind, keyed custom_fields.<key>, listing the valid options; nothing is saved', function () {
    $links = 'Links must start with http:// or https://.';
    $cases = [
        [['design_link' => 'javascript:alert(1)'], 'design_link', $links],
        [['design_link' => 'JAVASCRIPT:alert(1)'], 'design_link', $links],
        [['design_link' => 'data:text/html,<b>x</b>'], 'design_link', $links],
        [['design_link' => 'https://exa mple.com/x'], 'design_link', $links],
        [['design_link' => 'ftp://example.com/x'], 'design_link', $links],
        [['design_link' => 'https://example.com/'.str_repeat('a', 2030)], 'design_link', 'Design link takes a link up to 2,048 characters.'],
        [['business_value' => INF], 'business_value', 'Business value takes a number with at most 15 digits, up to 4 after the point.'],
        [['business_value' => '12abc'], 'business_value', 'Business value takes a number with at most 15 digits, up to 4 after the point.'],
        [['business_value' => '1.23456'], 'business_value', 'Business value takes a number with at most 15 digits, up to 4 after the point.'],
        [['business_value' => 1e16], 'business_value', 'Business value takes a number with at most 15 digits, up to 4 after the point.'],
        [['target_launch_date' => '2027-02-30'], 'target_launch_date', 'Target launch date takes a date like 2027-01-31.'],
        [['target_launch_date' => '31/01/2027'], 'target_launch_date', 'Target launch date takes a date like 2027-01-31.'],
        [['target_launch_date' => "2027-01-31\n"], 'target_launch_date', 'Target launch date takes a date like 2027-01-31.'],
        [['browser_device' => array_fill(0, 21, 'Safari')], 'browser_device', 'Browser / device takes at most 20 options.'],
        [['browser_device' => ['Safari', 'safari']], 'browser_device', 'Browser / device lists "safari" twice.'],
        [['browser_device' => 'Safari'], 'browser_device', 'Browser / device takes a list of option names. Options: Chrome, Firefox, Safari, Edge, iOS, Android.'],
        [['severity' => 1], 'severity', 'Severity takes an option name. Options: S1, S2, S3, S4.'],
        [['severity' => ['S1']], 'severity', 'Severity takes an option name. Options: S1, S2, S3, S4.'],
        [['severity' => 'S5'], 'severity', 'Severity has no option "S5". Options: S1, S2, S3, S4.'],
        [['customer' => ['Acme']], 'customer', 'Customer takes text up to 255 characters.'],
        [['customer' => str_repeat('a', 256)], 'customer', 'Customer takes text up to 255 characters.'],
        [['root_cause' => str_repeat('a', 20001)], 'root_cause', 'Root cause takes Markdown text up to 20,000 characters.'],
        [['root_cause' => ['x']], 'root_cause', 'Root cause takes Markdown text up to 20,000 characters.'],
        [['approved' => 'yes'], 'approved', 'Approved takes true or false.'],
        [['reviewer' => ['bob@example.com']], 'reviewer', "Reviewer takes a person's email."],
        [['reviewer' => 'nobody@example.com'], 'reviewer', 'nobody@example.com is not a member of WEB. Reviewer takes one of: ann@example.com, bob@example.com.'],
        [['nope' => 'x'], 'nope', 'Unknown field "nope". Bug\'s fields: severity, environment, browser_device, root_cause, business_value, target_launch_date, reviewer, approved, design_link, customer.'],
        [['effort' => 'S'], 'effort', 'Effort isn\'t a field of Bug. Bug\'s fields: severity, environment, browser_device, root_cause, business_value, target_launch_date, reviewer, approved, design_link, customer.'],
    ];
    foreach ($cases as [$values, $key, $message]) {
        expect(($this->refusal)($values))->toBe(["custom_fields.{$key}" => [$message]]);
    }
    expect(fn () => $this->issues->update($this->bug->fresh(), $this->ann, ['custom_fields' => ['S1']]))
        ->toThrow(ValidationException::class, 'custom_fields maps field keys to values, e.g. {"severity": "S1"}.');

    // The same field by key and by name is ambiguous.
    expect(($this->refusal)(['severity' => 'S1', 'Severity' => 'S2']))->toBe(['custom_fields.severity' => ['Severity is named twice.']]);

    expect(IssueFieldValue::count())->toBe(0)->and($this->bug->fresh()->version)->toBe(1);
});

test('an archived field is refused; a value kept through archive comes back on restore', function () {
    ($this->set)(['severity' => 'S2']);
    $fields = app(CustomFieldService::class);
    $fields->archive(field($this->ws, 'severity'), $this->ann);

    expect(($this->refusal)(['severity' => 'S1']))->toBe(['custom_fields.severity' => ['Severity is archived.']])
        ->and(($this->out)($this->bug->fresh()))->not->toHaveKey('severity');
    $fields->restore(field($this->ws, 'severity'), $this->ann);
    expect(($this->out)($this->bug->fresh()))->toHaveKey('severity', 'S2');
});

test('removing a field from the type hides its value; adding it back shows it again', function () {
    ($this->set)(['severity' => 'S2', 'environment' => 'Staging']);
    app(IssueTypeService::class)->setFields($this->bugType, $this->ann, [['field' => 'environment']]);
    expect(($this->out)($this->bug->fresh()))->toBe(['environment' => 'Staging'])
        ->and(IssueFieldValue::count())->toBe(2);
    app(IssueTypeService::class)->setFields($this->bugType, $this->ann, [['field' => 'severity'], ['field' => 'environment']]);
    expect(($this->out)($this->bug->fresh()))->toBe(['severity' => 'S2', 'environment' => 'Staging']);
});

test('a user field takes an active project member only: not an outsider, another workspace\'s person or someone deactivated', function () {
    $outsider = User::factory()->create(['email' => 'out@example.com']);
    joinWorkspace($outsider);
    $carol = addMember($this->web, User::factory()->create(['email' => 'carol@example.com', 'name' => 'Carol']), ProjectRole::Member);
    ($this->set)(['reviewer' => 'carol@example.com']);
    app(WorkspaceMemberService::class)->deactivate($this->ws, $this->ann, $carol);

    // The current value re-sent unchanged is still fine (as an assignee is, 5-R14); naming her anew is not.
    expect(($this->set)(['reviewer' => 'carol@example.com', 'severity' => 'S1'])->version)->toBe(3);
    ($this->set)(['reviewer' => 'bob@example.com']);
    expect(($this->refusal)(['reviewer' => 'out@example.com']))->toBe(['custom_fields.reviewer' => ['out@example.com is not a member of WEB. Reviewer takes one of: ann@example.com, bob@example.com.']])
        ->and(($this->refusal)(['requested_by' => 'bob@example.com']))->toHaveKey('custom_fields.requested_by')
        ->and(($this->refusal)(['reviewer' => 'CAROL@example.com']))->toBe(['custom_fields.reviewer' => ["CAROL@example.com is deactivated in {$this->ws->name}. Reviewer takes one of: ann@example.com, bob@example.com."]]);
});

test('field changes don\'t notify watchers (label-like edits, 7.10)', function () {
    app(WatcherService::class)->watch($this->bug->fresh(), $this->bob, $this->bob);
    ($this->set)(['severity' => 'S1', 'reviewer' => 'bob@example.com']);

    expect(InboxItem::where('user_id', $this->bob->id)->count())->toBe(0);
});

test('refs resolve in one query: the exact key, else a name as the column collation compares, else a key in any case', function () {
    $field = fn (int $id, string $name, string $key) => (new CustomField)->forceFill(['id' => $id, 'name' => $name, 'key' => $key]);
    $fields = (new CustomField)->newCollection([$field(1, 'Café crème', 'cafe_creme'), $field(2, 'Owner', 'team'), $field(3, 'team', 'squad')]);

    DB::enableQueryLog();
    $found = app(CustomFieldService::class)->resolveMany($fields, ['cafe creme', ' CAFE_CREME ', 'team', 'OWNER', 'nope', 'TEAM']);
    expect(count(DB::getQueryLog()))->toBe(1)
        ->and(array_map(fn ($f) => $f?->id, $found))->toBe([1, 1, 2, 2, null, 3]);
});

test('PR 4 review: a key wins over another field now named like it; a name, then a key in any case, otherwise (11-R2)', function () {
    $fields = app(CustomFieldService::class);
    $fields->update(field($this->ws, 'severity'), $this->ann, ['name' => 'Impact']);
    $new = $fields->create($this->ws, $this->ann, ['name' => 'Severity', 'type' => 'select', 'options' => ['Low', 'High'], 'confirm' => true]);
    app(IssueTypeService::class)->setFields($this->bugType, $this->ann, [['field' => 'severity'], ['field' => $new->key]]);

    expect($fields->resolve($this->ws, 'severity')->name)->toBe('Impact')
        ->and($fields->resolve($this->ws, 'Severity')->key)->toBe($new->key)
        ->and($fields->resolve($this->ws, 'SEVERITY')->key)->toBe($new->key)
        ->and($fields->resolve($this->ws, 'IMPACT')->key)->toBe('severity')
        ->and($fields->resolve($this->ws, strtoupper($new->key))->key)->toBe($new->key);

    ($this->set)(['severity' => 'S2']);
    ($this->set)(['Severity' => 'High']);
    expect(($this->out)($this->bug->fresh()))->toBe(['severity' => 'S2', $new->key => 'High']);
});

test('cleanup A5: more than 50 refs in one lookup are refused', function () {
    $fields = $this->ws->customFields()->get();
    $service = app(CustomFieldService::class);

    expect($service->resolveMany($fields, array_map(fn ($i) => "f{$i}", range(1, 50))))->toHaveCount(50)
        ->and(fn () => $service->resolveMany($fields, array_map(fn ($i) => "f{$i}", range(1, 51))))->toThrow(ValidationException::class, 'At most 50 fields per request.');
});

test('cleanup A5: a link with an international host is accepted and stored as typed; a bad scheme is still refused', function () {
    ($this->set)(['design_link' => 'https://bücher.example/x']);

    expect(($this->out)($this->bug->fresh())['design_link'])->toBe('https://bücher.example/x')
        ->and(($this->refusal)(['design_link' => 'javascript:alert(1)']))->toHaveKey('custom_fields.design_link')
        ->and(($this->refusal)(['design_link' => 'https://exa mple.com']))->toHaveKey('custom_fields.design_link');
});

test('cleanup: an IPv6 literal host is accepted, as FILTER_VALIDATE_URL accepts it', function () {
    expect(filter_var('https://[::1]/x', FILTER_VALIDATE_URL))->not->toBeFalse();
    foreach (['https://[::1]/x', 'https://[2001:db8::1]/x'] as $url) {
        ($this->set)(['design_link' => $url]);
        expect(($this->out)($this->bug->fresh())['design_link'])->toBe($url);
    }
});
