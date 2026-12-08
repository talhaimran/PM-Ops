<?php

use App\Models\Activity;
use App\Models\DevLink;
use App\Models\InboxItem;
use App\Models\Issue;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\AiRequestGuard;
use App\Services\DevLinkService;
use App\Services\IssueService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

// Spec 7.14 (7-D2, 7-R17): keys in branches, commits and PRs link to this project's live issues only.

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    AiRequestGuard::resolveUsing(fn () => ['93.184.216.34']);
    $this->ann = User::factory()->create();
    $this->project = makeProject($this->ann, 'WEB');
    foreach (range(1, 4) as $i) {
        makeIssue($this->project, $this->ann, ['title' => "Issue {$i}"]);
    }
    $this->issue = fn (int $n) => Issue::where('project_id', $this->project->id)->where('number', $n)->sole();
    $this->c = makeGithubConnection($this->project);
    $this->sha = fn (string $seed) => sha1($seed);
    $this->pr = fn (array $pr = [], string $action = 'opened') => ['action' => $action, 'pull_request' => [
        'number' => 12, 'title' => 'WEB-1 Login page', 'body' => null, 'state' => 'open', 'draft' => false, 'merged' => false,
        'head' => ['ref' => 'feature/login', 'sha' => sha1('head')], 'updated_at' => '2026-12-08T10:00:00Z',
        'html_url' => 'javascript:alert(1)', ...$pr,
    ]];
});
afterEach(fn () => AiRequestGuard::resolveUsing(null));

test('a push with three commits naming WEB-1 and WEB-2 links each commit to both, and its branch', function () {
    githubPost($this->c, 'push', ['ref' => 'refs/heads/feature/web-3-login', 'commits' => collect([1, 2, 3])->map(fn ($i) => [
        'id' => sha1("c{$i}"), 'message' => "Fix login WEB-1 WEB-2 part {$i}\n\nLong body", 'timestamp' => '2026-12-08T10:00:0'.$i.'Z', 'url' => 'javascript:alert(1)',
    ])->all()])->assertOk();

    foreach ([1, 2] as $n) {
        $commits = ($this->issue)($n)->devLinks()->where('type', 'commit')->orderBy('id')->get();
        expect($commits)->toHaveCount(3)
            ->and($commits[0])->external_id->toBe('acme/web@'.sha1('c1'))->title->toBe('Fix login WEB-1 WEB-2 part 1')->sha->toBe(sha1('c1'))
            ->url->toBe('https://github.com/acme/web/commit/'.sha1('c1'));
    }
    expect(($this->issue)(3)->devLinks()->sole())->type->toBe('branch')->external_id->toBe('acme/web:feature/web-3-login')->title->toBe('feature/web-3-login')
        ->url->toBe('https://github.com/acme/web/tree/feature%2Fweb-3-login')
        ->and(DevLink::where('github_connection_id', $this->c->id)->count())->toBe(7);
});

test('branch names match case-insensitively at a word edge; commit text needs the uppercase key', function () {
    githubPost($this->c, 'create', ['ref_type' => 'branch', 'ref' => 'feature/web-1-login'])->assertOk();
    githubPost($this->c, 'create', ['ref_type' => 'branch', 'ref' => 'xweb-2'])->assertOk();
    githubPost($this->c, 'create', ['ref_type' => 'tag', 'ref' => 'web-3'])->assertOk();
    githubPost($this->c, 'push', ['ref' => 'refs/heads/main', 'commits' => [
        ['id' => sha1('a'), 'message' => 'web-2 lower, NEWWEB-3, WEB-4x, WEB-12a', 'timestamp' => '2026-12-08T10:00:00Z'],
    ]])->assertOk();

    expect(DevLink::pluck('external_id')->all())->toBe(['acme/web:feature/web-1-login']);
});

test('delete of a branch removes its rows; a push deleting a ref adds nothing', function () {
    githubPost($this->c, 'create', ['ref_type' => 'branch', 'ref' => 'web-1-and-WEB-2']);
    expect(DevLink::count())->toBe(2);

    githubPost($this->c, 'push', ['ref' => 'refs/heads/web-3', 'deleted' => true, 'commits' => []])->assertOk();
    githubPost($this->c, 'delete', ['ref_type' => 'branch', 'ref' => 'web-1-and-WEB-2'])->assertOk();
    expect(DevLink::count())->toBe(0);
});

test('only this project\'s live issues link: not OPS-1, not another workspace\'s WEB-1, not a deleted WEB-4', function () {
    $ops = makeProject($this->ann, 'OPS');
    makeIssue($ops, $this->ann);
    $bob = User::factory()->create();
    makeWorkspace($bob, 'bravo');
    $otherWeb = makeIssue(makeProject($bob, 'WEB'), $bob);
    useWorkspace($this->project->workspace, $this->ann);
    app(IssueService::class)->delete(($this->issue)(4), $this->ann);

    githubPost($this->c, 'push', ['ref' => 'refs/heads/main', 'commits' => [
        ['id' => sha1('x'), 'message' => 'OPS-1 WEB-1 WEB-4 WEB-99', 'timestamp' => '2026-12-08T10:00:00Z'],
    ]])->assertOk();

    expect(DevLink::pluck('issue_id')->all())->toBe([($this->issue)(1)->id])
        ->and($otherWeb->devLinks()->count())->toBe(0);
});

test('at most 50 keys per text and github_max_links issue-items per delivery', function () {
    foreach (range(5, 70) as $i) {
        makeIssue($this->project, $this->ann);
    }
    $keys = collect(range(1, 300))->map(fn ($n) => "WEB-{$n}")->implode(' ');
    githubPost($this->c, 'push', ['ref' => 'refs/heads/main', 'commits' => [['id' => sha1('k'), 'message' => $keys, 'timestamp' => '2026-12-08T10:00:00Z']]]);
    expect(DevLink::count())->toBe(50);

    DevLink::query()->delete();
    config(['pm.github_max_links' => 7]);
    githubPost($this->c, 'push', ['ref' => 'refs/heads/main', 'commits' => collect(range(1, 5))->map(fn ($i) => ['id' => sha1("m{$i}"), 'message' => 'WEB-1 WEB-2', 'timestamp' => '2026-12-08T10:00:00Z'])->all()]);
    expect(DevLink::count())->toBe(7);
});

test('pull_request states: open, draft, ready, merged, closed; URL built by the service, title stored as text', function () {
    githubPost($this->c, 'pull_request', ($this->pr)(['draft' => true, 'body' => 'Also WEB-2 <script>alert(1)</script>']))->assertOk();
    $row = fn (int $n) => ($this->issue)($n)->devLinks()->where('type', 'pr')->sole();
    expect($row(1))->state->toBe('draft')->external_id->toBe('acme/web#12')->title->toBe('WEB-1 Login page')->sha->toBe(sha1('head'))
        ->url->toBe('https://github.com/acme/web/pull/12')
        ->and($row(2)->state)->toBe('draft');

    githubPost($this->c, 'pull_request', ($this->pr)(['updated_at' => '2026-12-08T10:01:00Z'], 'ready_for_review'));
    expect($row(1)->state)->toBe('open');
    githubPost($this->c, 'pull_request', ($this->pr)(['state' => 'closed', 'updated_at' => '2026-12-08T10:02:00Z'], 'closed'));
    expect($row(1)->state)->toBe('closed');
    githubPost($this->c, 'pull_request', ($this->pr)(['state' => 'closed', 'merged' => true, 'updated_at' => '2026-12-08T10:03:00Z'], 'closed'));
    expect($row(1)->state)->toBe('merged');
});

test('the head branch links a PR too, and a synchronize clears the check status', function () {
    githubPost($this->c, 'pull_request', ($this->pr)(['title' => 'No key', 'head' => ['ref' => 'web-3-fix', 'sha' => sha1('one')]]));
    $row = fn () => ($this->issue)(3)->devLinks()->where('type', 'pr')->sole();
    $row()->update(['check_status' => 'passing', 'checks' => ['run:15368:build' => ['id' => 1, 'state' => 'success', 'done' => true]]]);

    githubPost($this->c, 'pull_request', ($this->pr)(['title' => 'No key', 'head' => ['ref' => 'web-3-fix', 'sha' => sha1('two')], 'updated_at' => '2026-12-08T10:05:00Z'], 'synchronize'));
    expect($row())->check_status->toBeNull()->checks->toBeNull()->sha->toBe(sha1('two'));
});

test('an old opened replayed after the merge leaves it merged and adds no activity', function () {
    githubPost($this->c, 'pull_request', ($this->pr)(['state' => 'closed', 'merged' => true, 'updated_at' => '2026-12-08T11:00:00Z'], 'closed'));
    githubPost($this->c, 'pull_request', ($this->pr)());

    expect(($this->issue)(1)->devLinks()->sole()->state)->toBe('merged')
        ->and(Activity::where('action', 'like', 'pr_%')->pluck('action')->all())->toBe(['pr_merged']);
});

test('PR opened, merged and closed write activity as GitHub: via github, no user, no version bump, no inbox, no outbound webhook', function () {
    makeWebhook($this->project, $this->ann);
    $version = ($this->issue)(1)->version;
    $inbox = InboxItem::count();

    githubPost($this->c, 'pull_request', ($this->pr)());
    githubPost($this->c, 'pull_request', ($this->pr)(['title' => 'WEB-1 Login page', 'number' => 13, 'state' => 'closed', 'merged' => true, 'updated_at' => '2026-12-08T10:01:00Z'], 'closed'));
    githubPost($this->c, 'pull_request', ($this->pr)(['number' => 14, 'state' => 'closed', 'updated_at' => '2026-12-08T10:02:00Z'], 'closed'));
    githubPost($this->c, 'pull_request', ($this->pr)(['number' => 12, 'title' => 'WEB-1 Login page v2', 'updated_at' => '2026-12-08T10:03:00Z'], 'edited'));

    $rows = Activity::where('issue_id', ($this->issue)(1)->id)->where('action', 'like', 'pr_%')->orderBy('id')->get();
    expect($rows->pluck('action')->all())->toBe(['pr_opened', 'pr_merged', 'pr_closed'])
        ->and($rows->pluck('via')->unique()->all())->toBe(['github'])
        ->and($rows->pluck('user_id')->filter()->all())->toBe([])
        ->and($rows[1]->changes)->toEqual(['pr' => ['from' => null, 'to' => '#13 WEB-1 Login page']])
        ->and(($this->issue)(1)->version)->toBe($version)
        ->and(InboxItem::count())->toBe($inbox)
        ->and(WebhookDelivery::count())->toBe(0);
});

test('the same event replayed twice leaves one row (the concurrent case is tests/Integration/DevLinkConcurrencyTest)', function () {
    $links = app(DevLinkService::class);
    $payload = ['repository' => ['full_name' => 'acme/web'], ...($this->pr)()];
    $links->handle($this->c, 'pull_request', $payload);
    $links->handle($this->c, 'pull_request', $payload);

    expect(DevLink::count())->toBe(1)->and(Activity::where('action', 'pr_opened')->count())->toBe(1);
});

test('branch names that differ only in case are two rows (external_id compares bytes)', function () {
    githubPost($this->c, 'create', ['ref_type' => 'branch', 'ref' => 'Web-1-x'])->assertOk();
    githubPost($this->c, 'create', ['ref_type' => 'branch', 'ref' => 'web-1-x'])->assertOk();
    githubPost($this->c, 'delete', ['ref_type' => 'branch', 'ref' => 'web-1-x'])->assertOk();

    expect(DevLink::pluck('external_id')->all())->toBe(['acme/web:Web-1-x']);
});

test('DevLink::forIssue groups branches, PRs and the latest 10 commits with a total', function () {
    $issue = ($this->issue)(1);
    githubPost($this->c, 'create', ['ref_type' => 'branch', 'ref' => 'web-1']);
    githubPost($this->c, 'pull_request', ($this->pr)());
    githubPost($this->c, 'push', ['ref' => 'refs/heads/web-1', 'commits' => collect(range(1, 12))->map(fn ($i) => [
        'id' => sha1("f{$i}"), 'message' => "WEB-1 step {$i}", 'timestamp' => sprintf('2026-12-08T10:%02d:00Z', $i),
    ])->all()]);

    $links = DevLink::forIssue($issue);
    expect($links['branches'])->toHaveCount(1)->and($links['pull_requests'])->toHaveCount(1)
        ->and($links['commits'])->toHaveCount(10)->and($links['commits_total'])->toBe(12)
        ->and($links['commits'][0]['title'])->toBe('WEB-1 step 12')
        ->and(array_keys($links['pull_requests'][0]))->toBe(['type', 'repo', 'title', 'state', 'check_status', 'url', 'updated_at'])
        ->and($links['pull_requests'][0])->toMatchArray(['type' => 'pr', 'repo' => 'acme/web', 'state' => 'open', 'url' => 'https://github.com/acme/web/pull/12']);
});

test('keys in reverse order (WEB-3 then WEB-1) still link both issues (rows written in issue id order)', function () {
    githubPost($this->c, 'pull_request', ($this->pr)(['title' => 'WEB-3 and then WEB-1']))->assertOk();

    expect(DevLink::orderBy('id')->pluck('issue_id')->all())->toBe([($this->issue)(1)->id, ($this->issue)(3)->id]);
});
