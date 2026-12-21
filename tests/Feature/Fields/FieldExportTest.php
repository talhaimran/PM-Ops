<?php

use App\Enums\ProjectRole;
use App\Models\Issue;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use App\Services\MembershipService;
use App\Services\ProjectExportService;
use Illuminate\Support\Facades\DB;

// Step 11 PR 5 (11-R17): the project export carries the workspace's field definitions (archived too) and, per issue, every value
// it holds (archived and hidden ones too; people by email; numbers exact), in a fixed number of queries.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com', 'name' => 'Ann']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ws = $this->web->workspace;
    addMember($this->web, User::factory()->create(['email' => 'bob@example.com', 'name' => 'Bob']), ProjectRole::Member);
    $this->bug = $this->ws->issueTypes()->where('key', 'bug')->sole();
    app(IssueTypeService::class)->setFields($this->bug, $this->ann, [
        ['field' => 'severity'], ['field' => 'browser_device'], ['field' => 'reviewer'], ['field' => 'business_value'], ['field' => 'approved'], ['field' => 'environment'],
    ]);
    $this->export = fn () => json_decode(implode('', iterator_to_array(app(ProjectExportService::class)->stream($this->web, $this->ann), false)), true);
    $this->bugInput = fn (int $i) => ['title' => "Bug {$i}", 'type' => 'bug', 'custom_fields' => [
        'severity' => 'S1', 'browser_device' => ['Chrome', 'Safari'], 'reviewer' => 'bob@example.com', 'business_value' => '12345678901.1234', 'approved' => true, 'environment' => 'Staging'],
    ];
});

test('the export lists every field definition, archived ones too, and each issue every value it holds', function () {
    $issue = app(IssueService::class)->create($this->web, $this->ann, ($this->bugInput)(1));
    $service = app(CustomFieldService::class);
    // Archived: still exported; removed from the type: hidden in the app but kept in the export.
    $service->archive($this->ws->customFields()->where('key', 'environment')->sole(), $this->ann);
    app(IssueTypeService::class)->setFields($this->bug, $this->ann, [['field' => 'severity']]);

    $json = ($this->export)();
    $defs = collect($json['custom_fields'])->keyBy('key');
    expect($defs->keys()->count())->toBe($this->ws->customFields()->count())
        ->and($defs['severity'])->toBe(['key' => 'severity', 'name' => 'Severity', 'type' => 'select', 'options' => ['S1', 'S2', 'S3', 'S4'], 'help' => $defs['severity']['help'], 'catalog' => true, 'archived' => false])
        ->and($defs['environment']['archived'])->toBeTrue();

    $raw = implode('', iterator_to_array(app(ProjectExportService::class)->stream($this->web, $this->ann), false));
    // 15 digits survive as written, not rounded to a float's 14.
    expect($raw)->toContain('"business_value":12345678901.1234');
    $values = collect($json['issues'])->firstWhere('key', $issue->key)['custom_fields'];
    // JSON object order isn't part of the shape.
    expect($values)->toEqual([
        'severity' => 'S1', 'environment' => 'Staging', 'browser_device' => ['Chrome', 'Safari'], 'reviewer' => 'bob@example.com',
        'business_value' => 12345678901.1234, 'approved' => true,
    ]);
});

test('an issue without values exports an empty object, and the export holds the same number of queries for 3 issues as for 30', function () {
    app(IssueService::class)->create($this->web, $this->ann, ['title' => 'Plain']);
    expect(implode('', iterator_to_array(app(ProjectExportService::class)->stream($this->web, $this->ann), false)))->toContain('"custom_fields":{}');

    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        ($this->export)();
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $n;
    };
    foreach (range(1, 2) as $i) {
        app(IssueService::class)->create($this->web, $this->ann, ($this->bugInput)($i));
    }
    $few = $count();
    foreach (range(3, 29) as $i) {
        app(IssueService::class)->create($this->web, $this->ann, ($this->bugInput)($i));
    }

    expect(Issue::count())->toBe(30)->and($count())->toBe($few);
});

test('cleanup A5 (CR3): a person who left prints as {name, email} on the assignee and as the email in a user field', function () {
    $bob = User::where('email', 'bob@example.com')->sole();
    $issue = app(IssueService::class)->create($this->web, $this->ann, ['title' => 'x', 'type' => 'bug', 'assignee' => 'bob@example.com', 'custom_fields' => ['reviewer' => 'bob@example.com']]);
    app(MembershipService::class)->remove($this->web, $bob);

    $row = collect(($this->export)()['issues'])->firstWhere('key', $issue->key);
    expect(array_intersect_key($row['assignee'], ['name' => 1, 'email' => 1]))->toBe(['name' => 'Bob', 'email' => 'bob@example.com'])->and($row['custom_fields']['reviewer'])->toBe('bob@example.com');
});
