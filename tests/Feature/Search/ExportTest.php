<?php

use App\Enums\ProjectRole;
use App\Models\Issue;
use App\Models\User;
use App\Services\IssueService;
use App\Services\LinkService;
use Symfony\Component\HttpFoundation\StreamedResponse;

// 4-R19, Review Focus 4: GET /{workspace}/issues/export.csv, the lists' columns for the current filter and sort.

beforeEach(function () {
    $this->admin = User::factory()->create(['email' => 'admin@example.com', 'name' => 'Ada Admin']);
    $this->web = makeProject($this->admin, 'WEB');
    $this->ops = makeProject($this->admin, 'OPS');
    $this->me = addMember($this->web, User::factory()->create(['email' => 'me@example.com']), ProjectRole::Member);
    $this->export = function (string $query = '', ?User $as = null) {
        $response = $this->actingAs($as ?? $this->me)->get(w('/issues/export.csv'.$query));
        $csv = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : $response->getContent();

        return [$response, array_map(fn ($line) => str_getcsv($line, escape: ''), array_filter(explode("\n", $csv)))];
    };
});

test('it exports the lists columns for the current filter and sort', function () {
    makeIssue($this->web, $this->admin, ['title' => 'Alpha', 'type' => 'bug', 'priority' => 'high', 'assignee' => 'admin@example.com', 'story_points' => 5, 'due_date' => '2026-12-01']);
    makeIssue($this->web, $this->admin, ['title' => 'Beta', 'type' => 'bug']);
    makeIssue($this->web, $this->admin, ['title' => 'Gamma']);

    [$response, $rows] = ($this->export)('?type=bug&sort=title');

    $response->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->assertHeaderMissing('X-Truncated');
    expect($response->headers->get('Content-Disposition'))->toContain('pmops-issues-'.now()->format('Y-m-d').'.csv')
        ->and($rows[0])->toBe(['Key', 'Title', 'Type', 'Status', 'Priority', 'Assignee', 'Team', 'Estimate', 'Unit', 'Story points', 'Hours', 'Due', 'Created', 'Updated'])
        ->and(array_slice($rows[1], 0, 12))->toBe(['WEB-1', 'Alpha', 'Bug', 'To Do', 'high', 'Ada Admin', '', '5', 'points', '5', '', '2026-12-01'])
        ->and($rows[2][0])->toBe('WEB-2')
        ->and($rows)->toHaveCount(3);

    expect(($this->export)('?type=bug&sort=-title')[1][1][0])->toBe('WEB-2');
});

test('the project filter narrows it, and it never includes hidden or deleted issues', function () {
    makeIssue($this->web, $this->admin, ['title' => 'Visible']);
    makeIssue($this->web, $this->admin, ['title' => 'Deleted']);
    makeIssue($this->ops, $this->admin, ['title' => 'Hidden in ops']);
    app(IssueService::class)->delete(Issue::where('title', 'Deleted')->with('project')->sole(), $this->admin);

    $keys = fn (array $rows) => collect($rows)->skip(1)->pluck(0)->all();

    expect($keys(($this->export)()[1]))->toBe(['WEB-1'])
        ->and($keys(($this->export)('?project=OPS')[1]))->toBe([])
        // The Owner sees every project, so OPS is there for her, still without the deleted one.
        ->and($keys(($this->export)('', $this->admin)[1]))->toEqualCanonicalizing(['WEB-1', 'OPS-1'])
        ->and($keys(($this->export)('?project=OPS', $this->admin)[1]))->toBe(['OPS-1']);
});

test('a bad filter is refused like on the list', function () {
    $this->actingAs($this->me)->get(w('/issues/export.csv?priority=nope'))->assertSessionHasErrors('priority');
});

test('it cuts at the cap and says so', function () {
    config(['pm.export_limit' => 2]);
    foreach (['One', 'Two', 'Three'] as $title) {
        makeIssue($this->web, $this->admin, ['title' => $title]);
    }

    [$response, $rows] = ($this->export)('?sort=key');

    $response->assertHeader('X-Truncated', '3');
    expect($rows)->toHaveCount(3)->and(collect($rows)->skip(1)->pluck(0)->all())->toBe(['WEB-1', 'WEB-2']);
});

test('formula cells are quoted (Review Focus 4)', function () {
    makeIssue($this->web, $this->admin, ['title' => '=HYPERLINK("http://x","y")']);
    makeIssue($this->web, $this->admin, ['title' => '@SUM(1)']);
    makeIssue($this->web, $this->admin, ['title' => "\t+1"]);
    makeIssue($this->web, $this->admin, ['title' => 'Fine - really']);

    [, $rows] = ($this->export)('?sort=key');

    expect(collect($rows)->skip(1)->pluck(1)->all())->toBe(['\'=HYPERLINK("http://x","y")', "'@SUM(1)", "'\t+1", 'Fine - really']);
});

test('a formula in an assignee name is quoted too', function () {
    $this->admin->forceFill(['name' => '-cmd'])->save();
    makeIssue($this->web, $this->admin, ['title' => 'x', 'assignee' => 'admin@example.com']);

    expect(($this->export)()[1][1][5])->toBe("'-cmd");
});

test('guests are sent to sign in', function () {
    $this->get(w('/issues/export.csv'))->assertRedirect();
});

test('line feeds and full-width formula characters are quoted too', function () {
    foreach (["\n=1+1", '＝1+1', '＋1', '－1', '＠SUM(1)'] as $title) {
        makeIssue($this->web, $this->admin, ['title' => $title]);
    }

    $csv = $this->actingAs($this->me)->get(w('/issues/export.csv?sort=key'))->streamedContent();
    $rows = array_map(fn ($r) => $r[1], array_slice(str_getcsv_all($csv), 1));

    expect($rows)->toBe(["'\n=1+1", "'＝1+1", "'＋1", "'－1", "'＠SUM(1)"]);
});

function str_getcsv_all(string $csv): array
{
    $h = fopen('php://memory', 'w+');
    fwrite($h, $csv);
    rewind($h);
    $rows = [];
    while (($row = fgetcsv($h, escape: '')) !== false) {
        $rows[] = $row;
    }

    return $rows;
}

test('the 11th export in a minute is refused', function () {
    foreach (range(1, 10) as $i) {
        $this->actingAs($this->me)->get(w('/issues/export.csv'))->assertOk();
    }

    $this->actingAs($this->me)->get(w('/issues/export.csv'))->assertStatus(429);
});

test('blocked=0 and overdue=0 filter the list and the export alike', function (string $param) {
    $blocker = makeIssue($this->web, $this->admin, ['title' => 'Blocker', 'due_date' => '2020-01-01']);
    $blocked = makeIssue($this->web, $this->admin, ['title' => 'Blocked']);
    app(LinkService::class)->link($blocker->load('project'), 'blocks', $blocked->load('project'), $this->admin);

    $list = collect($this->actingAs($this->me)->get(w("/projects/WEB/issues?{$param}=0"))->viewData('page')['props']['issues']['data'])->pluck('key')->sort()->values()->all();
    $export = collect(($this->export)("?project=WEB&{$param}=0")[1])->skip(1)->pluck(0)->sort()->values()->all();
    $all = collect(($this->export)('?project=WEB')[1])->skip(1)->pluck(0)->sort()->values()->all();

    expect($list)->toBe($export)->and($list)->not->toBe($all);
})->with(['blocked', 'overdue']);
