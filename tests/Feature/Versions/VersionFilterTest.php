<?php

use App\Enums\VersionStatus;
use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\SearchIssues;
use App\Models\SavedFilter;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\FilterService;
use App\Services\IssueService;
use App\Services\VersionService;
use Illuminate\Support\Facades\Queue;

// 8-R7: fix_version / affects_version go through the one filter (names, none, unreleased; archived names still filter).

beforeEach(function () {
    Queue::fake();
    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $svc = app(VersionService::class);
    $this->v10 = $svc->create($this->web, $this->ann, ['name' => '1.0']);
    $svc->create($this->web, $this->ann, ['name' => '2.0']);
    $this->opsV10 = $svc->create($this->ops, $this->ann, ['name' => '1.0']);
    $svc->create($this->ops, $this->ann, ['name' => '7.7']);
    // 1.0 is released; 2.0 and OPS's 7.7 are not.
    $this->v10->update(['status' => VersionStatus::Released, 'released_at' => now()]);
    $this->opsV10->update(['status' => VersionStatus::Released, 'released_at' => now()]);

    makeIssue($this->web, $this->ann, ['title' => 'a', 'fix_versions' => ['1.0'], 'affects_versions' => ['2.0']]);   // WEB-1
    makeIssue($this->web, $this->ann, ['title' => 'b', 'fix_versions' => ['2.0']]);                                   // WEB-2
    makeIssue($this->web, $this->ann, ['title' => 'c']);                                                              // WEB-3
    makeIssue($this->ops, $this->ann, ['title' => 'd', 'fix_versions' => ['1.0']]);                                   // OPS-1
    makeIssue($this->ops, $this->ann, ['title' => 'e', 'fix_versions' => ['7.7']]);                                   // OPS-2
    apiAs($this->ann);
    $this->find = fn (array $params) => collect($this->getJson('/api/v1/issues?'.http_build_query($params))->assertOk()->json('data'))->pluck('key')->sort()->values()->all();
});

test('names, none and unreleased on REST, each project matching only its own issues', function () {
    expect(($this->find)(['fix_version' => '1.0']))->toBe(['OPS-1', 'WEB-1'])
        ->and(($this->find)(['fix_version' => '1.0', 'project' => 'WEB']))->toBe(['WEB-1'])
        ->and(($this->find)(['fix_version' => ['1.0', '2.0'], 'project' => 'WEB']))->toBe(['WEB-1', 'WEB-2'])
        ->and(($this->find)(['fix_version' => 'none', 'project' => 'WEB']))->toBe(['WEB-3'])
        ->and(($this->find)(['fix_version' => 'UNRELEASED']))->toBe(['OPS-2', 'WEB-2'])
        ->and(($this->find)(['affects_version' => '2.0']))->toBe(['WEB-1'])
        ->and(($this->find)(['affects_version' => 'none', 'project' => 'WEB']))->toBe(['WEB-2', 'WEB-3'])
        ->and(($this->find)(['affects_version' => 'unreleased']))->toBe(['WEB-1']);
});

test('a version name from another project matches nothing in this one; an unknown name matches nothing', function () {
    expect(($this->find)(['fix_version' => '7.7', 'project' => 'WEB']))->toBe([])
        ->and(($this->find)(['fix_version' => '9.9']))->toBe([]);
});

test('an archived version still filters by name, but options leave it out', function () {
    app(VersionService::class)->update($this->v10, $this->ann, ['status' => 'archived']);

    expect(($this->find)(['fix_version' => '1.0', 'project' => 'WEB']))->toBe(['WEB-1'])
        ->and(app(FilterService::class)->options($this->ann, $this->web)['versions'])->toBe(['2.0'])
        ->and(app(FilterService::class)->options($this->ann, $this->web)['archived_versions'])->toBe(['1.0']);
});

test('MCP search_issues takes the version fields in filter', function () {
    PmServer::tool(SearchIssues::class, ['filter' => ['fix_version' => 'none', 'project' => 'WEB']])->assertOk()->assertSee(['WEB-3', '"fix_version":["none"]'])->assertDontSee('WEB-1');
    PmServer::tool(SearchIssues::class, ['filter' => ['affects_version' => ['2.0']]])->assertOk()->assertSee('WEB-1')->assertDontSee('WEB-2');
});

test('a saved filter keeps and runs a version filter', function () {
    $this->actingAs($this->ann)->post(w('/saved-filters'), ['name' => 'Unreleased', 'filter' => ['fix_version' => ['Unreleased']], 'visibility' => 'private'])->assertSessionHasNoErrors();

    $saved = SavedFilter::sole();
    expect($saved->filter)->toEqual(['fix_version' => ['unreleased']]);
    $keys = app(IssueService::class)->query($this->ann, null, $saved->filter)->with('project')->get()->map->key->sort()->values()->all();
    expect($keys)->toBe(['OPS-2', 'WEB-2']);
});

test('a webhook filter on a fix version sends only matching issues of its project', function () {
    $hook = makeWebhook($this->web, $this->ann, ['events' => ['issue.created'], 'filter' => ['fix_version' => 'none']])['webhook'];

    makeIssue($this->web, $this->ann, ['fix_versions' => ['2.0']]);
    makeIssue($this->web, $this->ann);
    makeIssue($this->ops, $this->ann);

    expect(WebhookDelivery::where('webhook_id', $hook->id)->get()->pluck('payload.issue.key')->all())->toBe(['WEB-5']);
});
