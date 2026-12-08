<?php

use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\GetIssue;
use App\Mcp\Tools\SearchIssues;
use App\Models\DevLink;
use App\Models\User;
use App\Services\Entitlements;
use App\Services\IssueService;
use Illuminate\Support\Facades\DB;

// Spec 7.14 (7-R19): the Development panel's props, the PR badge's state, the dev-link filters, and dev_links in REST and get_issue.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->project = makeProject($this->ann, 'WEB');
    $this->bob = addMember($this->project, User::factory()->create(), ProjectRole::Member);
    $this->link = fn ($issue, string $type, ?string $state = null, array $more = []) => DevLink::create([
        'issue_id' => $issue->id, 'type' => $type, 'external_id' => "acme/web:{$type}-".uniqid(), 'title' => "{$type} title", 'state' => $state,
        'url' => 'https://github.com/acme/web/x', ...$more,
    ]);
    $this->page = fn (string $path) => $this->get(w($path))->assertOk()->viewData('page')['props'];
});

test('the full issue page carries the panel with up to 100 commits and the connected flag; the drawer carries none', function () {
    $issue = makeIssue($this->project, $this->ann);
    ($this->link)($issue, 'branch');
    ($this->link)($issue, 'pr', 'open', ['check_status' => 'passing', 'checks' => ['run:1:ci' => ['x']]]);
    foreach (range(1, 105) as $n) {
        ($this->link)($issue, 'commit', null, ['title' => "commit {$n}"]);
    }
    $this->actingAs($this->bob);

    $links = ($this->page)('/issues/WEB-1')['issue']['dev_links'];
    expect($links['branches'])->toHaveCount(1)->and($links['pull_requests'][0])->toMatchArray(['state' => 'open', 'check_status' => 'passing'])
        ->and($links['commits'])->toHaveCount(100)->and($links['commits_total'])->toBe(105)->and($links['connected'])->toBeFalse()
        ->and(json_encode($links))->not->toContain('run:1:ci');

    makeGithubConnection($this->project);
    expect(($this->page)('/issues/WEB-1')['issue']['dev_links']['connected'])->toBeTrue();

    $peek = ($this->page)('/projects/WEB?issue=WEB-1')['peek']['issue'];
    expect($peek)->not->toHaveKey('dev_links');
});

test('a deleted issue or one the viewer cannot see shows no panel', function () {
    $issue = makeIssue($this->project, $this->ann);
    ($this->link)($issue, 'branch');
    $stranger = User::factory()->create();
    joinWorkspace($stranger);
    app(IssueService::class)->delete($issue, $this->ann);

    expect($this->actingAs($this->bob)->get(w('/issues/WEB-1'))->status())->not->toBe(200)
        ->and($this->actingAs($stranger)->get(w('/issues/WEB-1'))->status())->not->toBe(200);
});

test('board cards and list rows carry the most relevant PR state', function () {
    [$open, $draft, $merged, $both, $closed, $none] = array_map(fn ($t) => makeIssue($this->project, $this->ann, ['title' => $t]), ['open', 'draft', 'merged', 'both', 'closed', 'none']);
    ($this->link)($open, 'pr', 'open');
    ($this->link)($draft, 'pr', 'draft');
    ($this->link)($merged, 'pr', 'merged');
    ($this->link)($both, 'pr', 'merged');
    ($this->link)($both, 'pr', 'open');
    ($this->link)($closed, 'pr', 'closed');
    ($this->link)($none, 'branch');
    $this->actingAs($this->bob);

    $expected = ['open' => 'open', 'draft' => 'open', 'merged' => 'merged', 'both' => 'open', 'closed' => null, 'none' => null];
    $cards = collect(($this->page)('/projects/WEB')['board']['columns'])->pluck('issues')->flatten(1)->pluck('pr', 'title')->all();
    expect($cards)->toEqual($expected);

    $rows = collect(($this->page)('/projects/WEB/issues')['issues']['data'])->pluck('pr', 'title')->all();
    expect($rows)->toEqual($expected);
});

test('the badge adds no queries per issue on the board and the list', function () {
    $count = function (string $path) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get(w($path))->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $first = makeIssue($this->project, $this->ann);
    ($this->link)($first, 'pr', 'open');
    $this->actingAs($this->bob);
    $this->get(w('/projects/WEB'));
    [$board1, $list1] = [$count('/projects/WEB'), $count('/projects/WEB/issues')];

    foreach (range(1, 19) as $n) {
        ($this->link)(makeIssue($this->project, $this->ann), 'pr', $n % 2 ? 'open' : 'merged');
    }

    expect($count('/projects/WEB'))->toBe($board1)->and($count('/projects/WEB/issues'))->toBe($list1);
});

test('has_open_pr, pr_merged and has_branch are true and false on search, REST and MCP', function () {
    $open = makeIssue($this->project, $this->ann, ['title' => 'Open']);
    $draft = makeIssue($this->project, $this->ann, ['title' => 'Draft']);
    $merged = makeIssue($this->project, $this->ann, ['title' => 'Merged']);
    $closed = makeIssue($this->project, $this->ann, ['title' => 'Closed']);
    $branch = makeIssue($this->project, $this->ann, ['title' => 'Branch']);
    ($this->link)($open, 'pr', 'open');
    ($this->link)($draft, 'pr', 'draft');
    ($this->link)($merged, 'pr', 'merged');
    ($this->link)($merged, 'branch');
    ($this->link)($closed, 'pr', 'closed');
    ($this->link)($branch, 'branch');
    ($this->link)($branch, 'commit');
    apiAsPerson($this->bob);

    $titles = fn (string $q) => collect($this->getJson("/api/v1/issues?{$q}")->assertOk()->json('data'))->pluck('title')->sort()->values()->all();
    expect($titles('has_open_pr=true'))->toBe(['Draft', 'Open'])
        ->and($titles('has_open_pr=false'))->toBe(['Branch', 'Closed', 'Merged'])
        ->and($titles('pr_merged=true'))->toBe(['Merged'])
        ->and($titles('pr_merged=false'))->toBe(['Branch', 'Closed', 'Draft', 'Open'])
        ->and($titles('has_branch=true'))->toBe(['Branch', 'Merged'])
        ->and($titles('has_branch=false'))->toBe(['Closed', 'Draft', 'Open']);

    PmServer::tool(SearchIssues::class, ['filter' => ['has_open_pr' => true]])->assertOk()->assertSee('Open')->assertSee('Draft')->assertDontSee('Merged');
    PmServer::tool(SearchIssues::class, ['filter' => ['pr_merged' => false]])->assertOk()->assertSee('Open')->assertDontSee('"Merged"');
    PmServer::tool(SearchIssues::class, ['filter' => ['has_branch' => 'maybe']])->assertHasErrors(['The has_branch filter must be true or false.']);
    $this->actingAs($this->bob)->get(w('/search?has_open_pr=true&pr_merged=false&has_branch=true'))->assertOk();
});

test('get_issue and REST show dev_links with the latest 10 commits and the total', function () {
    $issue = makeIssue($this->project, $this->ann);
    ($this->link)($issue, 'branch');
    ($this->link)($issue, 'pr', 'merged', ['check_status' => 'failing']);
    foreach (range(1, 12) as $n) {
        ($this->link)($issue, 'commit', null, ['title' => "commit {$n}"]);
    }
    apiAsPerson($this->bob);

    $rest = $this->getJson('/api/v1/issues/WEB-1')->assertOk()->json('data.dev_links');
    expect($rest['commits'])->toHaveCount(10)->and($rest['commits_total'])->toBe(12)->and($rest['branches'])->toHaveCount(1)
        ->and($rest['pull_requests'][0])->toMatchArray(['state' => 'merged', 'check_status' => 'failing', 'repo' => 'acme/web'])
        ->and($rest)->not->toHaveKey('connected');

    PmServer::tool(GetIssue::class, ['issue' => 'WEB-1'])->assertOk()->assertSee('commits_total')->assertSee('pull_requests');
    // Lists don't carry it.
    expect($this->getJson('/api/v1/issues')->json('data.0'))->not->toHaveKey('dev_links');
});

test('on a plan without GitHub the existing links still show', function () {
    $issue = makeIssue($this->project, $this->ann);
    ($this->link)($issue, 'pr', 'open');
    app(Entitlements::class)->set($this->project->workspace, Entitlement::Github, false, 'plan');

    expect($this->actingAs($this->bob)->get(w('/issues/WEB-1'))->viewData('page')['props']['issue']['dev_links']['pull_requests'])->toHaveCount(1);
});
