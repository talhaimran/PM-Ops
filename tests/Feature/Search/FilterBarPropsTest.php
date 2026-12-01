<?php

use App\Enums\ProjectRole;
use App\Models\Label;
use App\Models\User;
use App\Services\ColumnService;
use App\Services\SprintService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// Step 4 (4-R10): the board, the project list and Search take the filter model and give the filter bar its options.

beforeEach(function () {
    $this->admin = User::factory()->create(['email' => 'admin@example.com']);
    $this->web = makeProject($this->admin, 'WEB');
    $this->ops = makeProject($this->admin, 'OPS');
    $this->me = addMember($this->web, User::factory()->create(['email' => 'me@example.com', 'name' => 'Me Member']), ProjectRole::Member);

    Label::create(['project_id' => $this->web->id, 'name' => 'frontend', 'color' => '#000000']);
    Label::create(['project_id' => $this->ops->id, 'name' => 'ops-secret', 'color' => '#000000']);
    app(SprintService::class)->create($this->web, ['name' => 'Web sprint']);
    app(SprintService::class)->create($this->ops, ['name' => 'Ops secret sprint']);
    app(ColumnService::class)->create($this->ops, $this->admin, ['name' => 'Ops QA']);
    addMember($this->ops, User::factory()->create(['email' => 'ops-only@example.com']), ProjectRole::Member);
});

test('the three pages get the filter normalized, the sort and the options', function (string $path, string $component) {
    $this->actingAs($this->me)->get(w($path.'?assignee=me&type=bug&sprint=active&sort=-updated&watching=true'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component($component)
            ->where('filter.assignee', ['me'])
            ->where('filter.type', ['bug'])
            ->where('filter.sprint', ['current'])
            ->where('filter.watcher', ['me'])
            ->has('filter_options.types')
            ->has('filter_options.priorities')
            ->has('filter_options.categories')
            ->has('filter_options.resolutions'));
})->with([['/projects/WEB', 'Projects/Board'], ['/projects/WEB/issues', 'Projects/Issues'], ['/search', 'Search']]);

test('the list and Search pass the chosen sort', function (string $path) {
    $this->actingAs($this->me)->get(w($path.'?sort=-updated'))->assertInertia(fn (Assert $page) => $page->where('sort', '-updated'));
})->with(['/projects/WEB/issues', '/search']);

test('an empty filter reaches the page as an object', function () {
    $props = $this->actingAs($this->me)->get(w('/search'))->viewData('page')['props'];

    expect($props['filter'])->toBeObject()->and($props['sort'])->toBeNull();
});

test('options hold only what the viewer can see', function (string $path) {
    $options = $this->actingAs($this->me)->get(w($path))->assertOk()->viewData('page')['props']['filter_options'];

    expect($options['labels'])->toBe(['frontend'])
        ->and($options['sprints'])->toBe(['Web sprint'])
        ->and(collect($options['members'])->pluck('email')->sort()->values()->all())->toBe(['admin@example.com', 'me@example.com'])
        ->and($options['statuses'])->not->toContain('Ops QA')
        ->and(json_encode($options))->not->toContain('ops-secret')->not->toContain('OPS');
})->with(['/projects/WEB', '/projects/WEB/issues', '/search']);

test('only Search offers the projects, and the Owner sees all of them there', function () {
    $search = fn ($user) => $this->actingAs($user)->get(w('/search'))->viewData('page')['props']['filter_options'];

    expect($search($this->me)['projects'])->toBe(['WEB'])
        ->and($search($this->admin)['projects'])->toBe(['OPS', 'WEB'])
        ->and($this->actingAs($this->me)->get(w('/projects/WEB'))->viewData('page')['props']['filter_options']['projects'])->toBe([]);
});

test('each list is capped', function () {
    Label::insert(collect(range(1, 250))->map(fn ($i) => ['project_id' => $this->web->id, 'name' => sprintf('label-%03d', $i), 'color' => '#000000'])->all());

    $labels = $this->actingAs($this->me)->get(w('/search'))->viewData('page')['props']['filter_options']['labels'];

    expect($labels)->toHaveCount(200);
});

test('final review: a key redirects only from the layout search (go), not from the filter bar box', function () {
    makeIssue($this->web, $this->admin, ['title' => 'First']);

    $this->actingAs($this->me)->get(w('/search?q=WEB-1&go=1'))->assertRedirect(w('/issues/WEB-1'));
    $this->actingAs($this->me)->get(w('/search?q=WEB-1'))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Search')->where('filter.q', 'WEB-1')->has('issues.data', 1)->missing('filter.go'));
});

test('final review: Search says whether you can bulk edit, and the pages share the real cap', function () {
    $viewer = addMember($this->web, User::factory()->create(['email' => 'view@example.com']), ProjectRole::Viewer);
    config(['pm.bulk_limit' => 7]);

    $this->actingAs($viewer)->get(w('/search'))->assertInertia(fn (Assert $page) => $page->where('can.bulk', false)->where('bulkLimit', 7));
    $this->actingAs($this->me)->get(w('/search'))->assertInertia(fn (Assert $page) => $page->where('can.bulk', true));
});

test('final review re-review: can.bulk costs the same queries however many projects you are in', function () {
    $viewer = addMember($this->web, User::factory()->create(['email' => 'many@example.com']), ProjectRole::Viewer);
    $count = function () use ($viewer) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($viewer)->get(w('/search'))->assertInertia(fn (Assert $page) => $page->where('can.bulk', false));
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $count(); // the first request warms caches
    $one = $count();
    foreach (range(1, 5) as $i) {
        addMember(makeProject($this->admin, "VX{$i}", "Viewer {$i}"), $viewer, ProjectRole::Viewer);
    }

    expect($count())->toBe($one);
});
