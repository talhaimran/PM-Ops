<?php

use App\Enums\AgentLevel;
use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\ListSavedFilters;
use App\Mcp\Tools\RunSavedFilter;
use App\Models\SavedFilter;
use App\Models\User;
use App\Services\CurrentWorkspace;
use App\Services\Entitlements;
use App\Services\SavedFilterService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

// Step 4 (4-R11..R14, 4-D1): saved filters are private or shared with one project; people write, agents only read.

beforeEach(function () {
    $this->admin = User::factory()->create(['email' => 'admin@example.com']);
    $this->web = makeProject($this->admin, 'WEB');
    $this->ops = makeProject($this->admin, 'OPS');
    $this->member = addMember($this->web, User::factory()->create(['email' => 'member@example.com']), ProjectRole::Member);
    $this->viewer = addMember($this->web, User::factory()->create(['email' => 'viewer@example.com']), ProjectRole::Viewer);
    $this->webAdmin = addMember($this->web, User::factory()->create(['email' => 'webadmin@example.com']), ProjectRole::Admin);
    makeIssue($this->web, $this->admin, ['title' => 'Web bug', 'type' => 'bug']);
    makeIssue($this->web, $this->admin, ['title' => 'Web task']);
    makeIssue($this->ops, $this->admin, ['title' => 'Ops bug', 'type' => 'bug']);
});

function saveFilter(User $user, array $data = [])
{
    return test()->actingAs($user)->post(w('/saved-filters'), ['name' => 'Bugs', 'filter' => ['type' => ['bug']], 'visibility' => 'private', ...$data]);
}

test('a private filter is saved in its canonical form and only its owner sees it', function () {
    saveFilter($this->member, ['filter' => ['type' => 'bug', 'assignee' => 'me']])->assertRedirect();

    $saved = SavedFilter::sole();
    expect($saved->filter)->toEqual(['type' => ['bug'], 'assignee' => ['me']])->and($saved->project_id)->toBeNull()->and($saved->user_id)->toBe($this->member->id);
    expect(SavedFilter::visibleTo($this->member)->count())->toBe(1)
        ->and(SavedFilter::visibleTo($this->webAdmin)->count())->toBe(0)
        ->and(SavedFilter::visibleTo($this->admin)->count())->toBe(0);
});

test('a name is required and at most 60 characters, and an empty filter cannot be saved', function () {
    saveFilter($this->member, ['name' => '   '])->assertSessionHasErrors('name');
    saveFilter($this->member, ['name' => str_repeat('x', 61)])->assertSessionHasErrors('name');
    saveFilter($this->member, ['filter' => []])->assertSessionHasErrors('filter');
    saveFilter($this->member, ['filter' => ['priority' => ['nonsense']]])->assertSessionHasErrors('priority');
    saveFilter($this->member, ['name' => '  Padded  '])->assertSessionHasNoErrors();

    expect(SavedFilter::pluck('name')->all())->toBe(['Padded']);
});

test('the legacy watching=false filter is saved and runs', function () {
    saveFilter($this->member, ['filter' => ['watching' => false]])->assertSessionHasNoErrors();

    expect(SavedFilter::sole()->filter)->toEqual(['watching' => false]);
    apiAsPerson($this->member);
    $id = SavedFilter::sole()->id;
    $this->getJson("/api/v1/saved-filters/{$id}/issues")->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('meta.filter.watching', false);
});

test('sharing needs Member or Admin in that project; a Viewer or a stranger gets a 403', function () {
    saveFilter($this->viewer, ['visibility' => 'project', 'project' => 'WEB'])->assertForbidden();
    saveFilter($this->member, ['visibility' => 'project', 'project' => 'OPS'])->assertSessionHasErrors('project');
    saveFilter($this->member, ['visibility' => 'project'])->assertSessionHasErrors('project');
    expect(SavedFilter::count())->toBe(0);

    saveFilter($this->member, ['visibility' => 'project', 'project' => 'WEB'])->assertSessionHasNoErrors();
    expect(SavedFilter::sole()->project_id)->toBe($this->web->id);
    // A Viewer can still keep a private one.
    saveFilter($this->viewer)->assertSessionHasNoErrors();
    expect(SavedFilter::count())->toBe(2);
});

test('everyone with the project sees a shared filter; others do not', function () {
    saveFilter($this->member, ['visibility' => 'project', 'project' => 'WEB']);
    $outsider = User::factory()->create();
    addMember($this->ops, $outsider, ProjectRole::Member);

    expect(SavedFilter::visibleTo($this->viewer)->count())->toBe(1)
        ->and(SavedFilter::visibleTo($this->webAdmin)->count())->toBe(1)
        ->and(SavedFilter::visibleTo($outsider)->count())->toBe(0);
});

test('the owner and the project\'s Admins edit and delete; other members cannot (4-R11)', function () {
    saveFilter($this->member, ['visibility' => 'project', 'project' => 'WEB']);
    $id = SavedFilter::sole()->id;
    $other = addMember($this->web, User::factory()->create(), ProjectRole::Member);

    $this->actingAs($other)->patch(w("/saved-filters/{$id}"), ['name' => 'Hijacked'])->assertForbidden();
    $this->actingAs($other)->delete(w("/saved-filters/{$id}"))->assertForbidden();
    $this->actingAs($this->viewer)->patch(w("/saved-filters/{$id}"), ['name' => 'Hijacked'])->assertForbidden();
    expect(SavedFilter::sole()->name)->toBe('Bugs');

    $this->actingAs($this->member)->patch(w("/saved-filters/{$id}"), ['name' => 'Renamed', 'filter' => ['priority' => ['high']]])->assertSessionHasNoErrors();
    expect(SavedFilter::sole())->name->toBe('Renamed')->filter->toEqual(['priority' => ['high']]);
    $this->actingAs($this->webAdmin)->patch(w("/saved-filters/{$id}"), ['name' => 'Admin renamed'])->assertSessionHasNoErrors();
    expect(SavedFilter::sole()->name)->toBe('Admin renamed');

    $this->actingAs($this->webAdmin)->delete(w("/saved-filters/{$id}"))->assertRedirect();
    expect(SavedFilter::count())->toBe(0);
});

test('a private filter is the owner\'s alone: even a project Admin cannot touch it, and it answers like a missing one', function () {
    saveFilter($this->member);
    $id = SavedFilter::sole()->id;

    $this->actingAs($this->webAdmin)->patch(w("/saved-filters/{$id}"), ['name' => 'x'])->assertSessionHasErrors('saved_filter');
    $this->actingAs($this->webAdmin)->delete(w("/saved-filters/{$id}"))->assertSessionHasErrors('saved_filter');
    $this->actingAs($this->webAdmin)->post(w("/saved-filters/{$id}/star"))->assertSessionHasErrors('saved_filter');
    expect(SavedFilter::sole()->name)->toBe('Bugs');
});

test('moving a shared filter to another project needs Member or Admin there too', function () {
    saveFilter($this->webAdmin, ['visibility' => 'project', 'project' => 'WEB']);
    $id = SavedFilter::sole()->id;
    addMember($this->ops, $this->webAdmin, ProjectRole::Viewer);

    $this->actingAs($this->webAdmin)->patch(w("/saved-filters/{$id}"), ['visibility' => 'project', 'project' => 'OPS'])->assertForbidden();
    expect(SavedFilter::sole()->project_id)->toBe($this->web->id);

    $this->ops->members()->updateExistingPivot($this->webAdmin->id, ['role' => ProjectRole::Member->value]);
    $this->actingAs($this->webAdmin)->patch(w("/saved-filters/{$id}"), ['visibility' => 'project', 'project' => 'OPS'])->assertSessionHasNoErrors();
    expect(SavedFilter::sole()->project_id)->toBe($this->ops->id);

    $this->actingAs($this->webAdmin)->patch(w("/saved-filters/{$id}"), ['visibility' => 'private'])->assertSessionHasNoErrors();
    expect(SavedFilter::sole()->project_id)->toBeNull();
});

test('4-D1: the third filter is refused on a plan of two, private and shared both count, and each person has their own count', function () {
    app(Entitlements::class)->set(app(CurrentWorkspace::class)->get(), Entitlement::SavedFiltersPerUser, '2', 'override');

    saveFilter($this->member)->assertSessionHasNoErrors();
    saveFilter($this->member, ['visibility' => 'project', 'project' => 'WEB'])->assertSessionHasNoErrors();
    $this->actingAs($this->member)->from(w('/search'))->post(w('/saved-filters'), ['name' => 'Third', 'filter' => ['type' => ['bug']], 'visibility' => 'private'])
        ->assertRedirect(w('/search'))
        ->assertSessionHas('planLimit.limit', 'saved_filters_per_user')
        ->assertSessionHas('planLimit.message', 'Your plan allows 2 saved filters. Upgrade to add more.');
    expect(SavedFilter::where('user_id', $this->member->id)->count())->toBe(2);

    saveFilter($this->webAdmin)->assertSessionHasNoErrors();
    expect(SavedFilter::count())->toBe(3);

    // Deleting one makes room again.
    $this->actingAs($this->member)->delete(w('/saved-filters/'.SavedFilter::where('user_id', $this->member->id)->first()->id));
    saveFilter($this->member, ['name' => 'Third'])->assertSessionHasNoErrors();
});

test('running a shared filter adds its project, and the runner\'s own visibility applies', function () {
    // Matches bugs in WEB and OPS; shared with WEB it must show only WEB's.
    saveFilter($this->member, ['visibility' => 'project', 'project' => 'WEB']);
    $saved = SavedFilter::sole();
    $service = app(SavedFilterService::class);

    expect($service->run($saved, $this->viewer, [])->pluck('key')->all())->toBe(['WEB-1'])
        ->and($service->effectiveFilter($saved, $this->viewer))->toEqual(['project' => ['WEB'], 'type' => ['bug']]);

    // Private: the owner's visibility. member is only in WEB, admin sees both.
    saveFilter($this->admin, ['name' => 'Mine']);
    $mine = SavedFilter::where('name', 'Mine')->sole();
    expect($service->run($mine, $this->admin, [])->pluck('key')->sort()->values()->all())->toBe(['OPS-1', 'WEB-1']);
    saveFilter($this->member, ['name' => 'Mine too']);
    expect($service->run(SavedFilter::where('name', 'Mine too')->sole(), $this->member, [])->pluck('key')->all())->toBe(['WEB-1']);
});

test('stars: listed in the sidebar prop, capped at 20, and hidden when the filter becomes invisible', function () {
    saveFilter($this->member, ['name' => 'Shared bugs', 'visibility' => 'project', 'project' => 'WEB']);
    saveFilter($this->member, ['name' => 'Private bugs']);
    [$shared, $private] = [SavedFilter::where('name', 'Shared bugs')->sole(), SavedFilter::where('name', 'Private bugs')->sole()];

    $this->actingAs($this->viewer)->post(w("/saved-filters/{$shared->id}/star"))->assertRedirect();
    $this->actingAs($this->viewer)->post(w("/saved-filters/{$shared->id}/star"))->assertRedirect();
    $this->actingAs($this->viewer)->post(w("/saved-filters/{$private->id}/star"))->assertSessionHasErrors('saved_filter');
    $this->actingAs($this->member)->post(w("/saved-filters/{$private->id}/star"));

    $this->actingAs($this->viewer)->get(w('/dashboard'))->assertInertia(fn (Assert $page) => $page
        ->has('starredFilters', 1)
        ->where('starredFilters.0.name', 'Shared bugs')
        ->where('starredFilters.0.url', fn ($url) => str_contains($url, '/projects/WEB/issues?') && str_contains($url, 'type')));
    $this->actingAs($this->member)->get(w('/dashboard'))->assertInertia(fn (Assert $page) => $page
        ->has('starredFilters', 1)
        ->where('starredFilters.0.name', 'Private bugs')
        ->where('starredFilters.0.url', fn ($url) => str_contains($url, '/search?')));

    // The viewer leaves WEB: the star is hidden (and the row remains).
    $this->web->members()->detach($this->viewer->id);
    $this->actingAs($this->viewer)->get(w('/dashboard'))->assertInertia(fn (Assert $page) => $page->has('starredFilters', 0));

    $this->actingAs($this->member)->delete(w("/saved-filters/{$private->id}/star"));
    $this->actingAs($this->member)->get(w('/dashboard'))->assertInertia(fn (Assert $page) => $page->has('starredFilters', 0));
});

test('at most 20 stars', function () {
    $service = app(SavedFilterService::class);
    foreach (range(1, 21) as $n) {
        $filter = $service->create($this->member, ['name' => "F{$n}", 'filter' => ['type' => ['bug']], 'visibility' => 'private']);
        $n <= 20 ? $service->star($filter, $this->member) : null;
    }
    $this->actingAs($this->member)->post(w('/saved-filters/'.SavedFilter::where('name', 'F21')->value('id').'/star'))->assertSessionHasErrors('star');
    expect(DB::table('saved_filter_stars')->where('user_id', $this->member->id)->count())->toBe(20);
});

test('deleting a filter removes its stars', function () {
    saveFilter($this->member);
    $saved = SavedFilter::sole();
    $this->actingAs($this->member)->post(w("/saved-filters/{$saved->id}/star"));
    expect(DB::table('saved_filter_stars')->count())->toBe(1);

    $this->actingAs($this->member)->delete(w("/saved-filters/{$saved->id}"));
    expect(DB::table('saved_filter_stars')->count())->toBe(0);
});

test('the pages get the saved filters menu: own private ones, and shared ones (the board only this project\'s)', function () {
    saveFilter($this->member, ['name' => 'Mine']);
    saveFilter($this->webAdmin, ['name' => 'Their private']);
    saveFilter($this->webAdmin, ['name' => 'Web shared', 'visibility' => 'project', 'project' => 'WEB']);
    saveFilter($this->admin, ['name' => 'Ops shared', 'visibility' => 'project', 'project' => 'OPS']);
    addMember($this->ops, $this->member, ProjectRole::Member);

    $names = fn ($page) => collect($page->toArray()['props']['saved_filters'])->pluck('name')->sort()->values()->all();
    $this->actingAs($this->member)->get(w('/search'))->assertInertia(fn (Assert $page) => expect($names($page))->toBe(['Mine', 'Ops shared', 'Web shared']));
    $this->actingAs($this->member)->get(w('/projects/WEB'))->assertInertia(fn (Assert $page) => expect($names($page))->toBe(['Mine', 'Web shared']));
    $this->actingAs($this->member)->get(w('/projects/WEB/issues'))->assertInertia(fn (Assert $page) => expect($names($page))->toBe(['Mine', 'Web shared']));
    $this->actingAs($this->member)->get(w('/search'))->assertInertia(fn (Assert $page) => $page
        ->where('saved_filters.0.can_manage', true)->where('saved_filters.1.can_manage', false)->etc());
});

test('REST: list and run show the owner\'s private filters and the shared ones in the token\'s projects (4-R14)', function () {
    saveFilter($this->member, ['name' => 'Mine']);
    saveFilter($this->webAdmin, ['name' => 'Their private']);
    saveFilter($this->webAdmin, ['name' => 'Web shared', 'visibility' => 'project', 'project' => 'WEB']);
    $mine = SavedFilter::where('name', 'Mine')->value('id');
    $theirs = SavedFilter::where('name', 'Their private')->value('id');
    $shared = SavedFilter::where('name', 'Web shared')->value('id');
    $this->flushSession();

    apiAs($this->member, AgentLevel::Read);
    $this->getJson('/api/v1/saved-filters')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.name', 'Mine')->assertJsonPath('data.1.name', 'Web shared');
    $this->getJson("/api/v1/saved-filters/{$mine}/issues")->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.key', 'WEB-1');
    $this->getJson("/api/v1/saved-filters/{$shared}/issues?fields=title")->assertOk()->assertJsonPath('meta.filter.project', ['WEB'])->assertJsonPath('data.0.title', 'Web bug');
    $this->getJson("/api/v1/saved-filters/{$theirs}/issues")->assertNotFound()->assertSee('Saved filters you can run');
    $this->getJson('/api/v1/saved-filters/999999/issues')->assertNotFound();
    // Creating and editing are for people in the web app.
    $this->postJson('/api/v1/saved-filters', ['name' => 'x', 'filter' => ['type' => ['bug']], 'visibility' => 'private'])->assertStatus(405);
    // No route deletes over REST: the row is still there afterwards.
    $this->deleteJson("/api/v1/saved-filters/{$mine}");
    expect(SavedFilter::whereKey($mine)->exists())->toBeTrue();
});

test('a token scoped to other projects does not see a filter shared with WEB', function () {
    saveFilter($this->member, ['name' => 'Web shared', 'visibility' => 'project', 'project' => 'WEB']);
    $id = SavedFilter::sole()->id;
    addMember($this->ops, $this->member, ProjectRole::Member);
    $this->flushSession();

    apiAs($this->member, AgentLevel::Read, ['OPS']);
    $this->getJson('/api/v1/saved-filters')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/api/v1/saved-filters/{$id}/issues")->assertNotFound();
});

test('MCP: list_saved_filters and run_saved_filter are read-only and follow 4-R14', function () {
    saveFilter($this->member, ['name' => 'Mine']);
    saveFilter($this->webAdmin, ['name' => 'Their private']);
    saveFilter($this->webAdmin, ['name' => 'Web shared', 'visibility' => 'project', 'project' => 'WEB']);
    $mine = SavedFilter::where('name', 'Mine')->value('id');
    $theirs = SavedFilter::where('name', 'Their private')->value('id');

    apiAs($this->member, AgentLevel::Read);
    PmServer::tool(ListSavedFilters::class)->assertOk()->assertSee(['Mine', 'Web shared'])->assertDontSee('Their private');
    PmServer::tool(RunSavedFilter::class, ['id' => $mine])->assertOk()->assertSee(['Showing 1 of 1', 'WEB-1', '"filter":{"type":["bug"]}'])->assertDontSee('OPS-1');
    PmServer::tool(RunSavedFilter::class, ['id' => $theirs])->assertHasErrors(['Saved filters you can run']);
    PmServer::tool(RunSavedFilter::class, ['id' => $mine, 'fields' => 'title'])->assertOk()->assertSee('Web bug');
    expect((new ReflectionClass(ListSavedFilters::class))->getAttributes(IsReadOnly::class))->toHaveCount(1)
        ->and((new ReflectionClass(RunSavedFilter::class))->getAttributes(IsReadOnly::class))->toHaveCount(1);
});

test('an owner who lost the project can still delete their shared filter, so it stops counting; others still cannot find it', function () {
    saveFilter($this->member, ['visibility' => 'project', 'project' => 'WEB']);
    $id = SavedFilter::sole()->id;
    $this->web->members()->detach($this->member->id);

    expect(SavedFilter::visibleTo($this->member)->count())->toBe(0);
    $this->actingAs($this->member)->post(w("/saved-filters/{$id}/star"))->assertSessionHasErrors('saved_filter');
    $this->actingAs($this->member)->patch(w("/saved-filters/{$id}"), ['name' => 'Renamed'])->assertSessionHasErrors('saved_filter');
    expect(SavedFilter::sole()->name)->toBe('Bugs');
    $this->actingAs($this->member)->delete(w("/saved-filters/{$id}"))->assertSessionHasNoErrors();
    expect(SavedFilter::count())->toBe(0);
});

test('partial edits: rename only keeps the filter, replacing the filter keeps the name', function () {
    saveFilter($this->member, ['visibility' => 'project', 'project' => 'WEB']);
    $id = SavedFilter::sole()->id;

    $this->actingAs($this->member)->patch(w("/saved-filters/{$id}"), ['name' => 'Renamed', 'visibility' => 'project', 'project' => 'WEB'])->assertSessionHasNoErrors();
    expect(SavedFilter::sole())->name->toBe('Renamed')->filter->toEqual(['type' => ['bug']])->project_id->toBe($this->web->id);

    $this->actingAs($this->webAdmin)->patch(w("/saved-filters/{$id}"), ['filter' => ['priority' => ['high']]])->assertSessionHasNoErrors();
    expect(SavedFilter::sole())->name->toBe('Renamed')->filter->toEqual(['priority' => ['high']]);

    $this->actingAs($this->viewer)->patch(w("/saved-filters/{$id}"), ['name' => 'x'])->assertForbidden();
});

test('stars on filters you can no longer see do not count toward the 20 (PR 60 review)', function () {
    $service = app(SavedFilterService::class);
    foreach (range(1, 20) as $n) {
        $service->star($service->create($this->member, ['name' => "W{$n}", 'filter' => ['type' => ['bug']], 'visibility' => 'project', 'project' => 'WEB']), $this->viewer);
    }
    $this->web->members()->detach($this->viewer->id);

    $mine = $service->create($this->viewer, ['name' => 'Mine', 'filter' => ['type' => ['bug']], 'visibility' => 'private']);
    $this->actingAs($this->viewer)->post(w("/saved-filters/{$mine->id}/star"))->assertSessionHasNoErrors();
    expect($service->starred($this->viewer))->toHaveCount(1);
});

test('a shared filter re-checks project access when it runs, and its project wins over a stored one (PR 60 review)', function () {
    saveFilter($this->member, ['visibility' => 'project', 'project' => 'WEB']);
    $saved = SavedFilter::sole();
    $service = app(SavedFilterService::class);

    // A stored project other than the shared one never widens it.
    DB::table('saved_filters')->where('id', $saved->id)->update(['filter' => json_encode(['type' => ['bug'], 'project' => ['OPS']])]);
    expect($service->run($saved->fresh(), $this->admin, [])->pluck('key')->all())->toBe(['WEB-1']);

    // Found while a member, access lost before it runs: nothing comes back.
    $found = $service->find($this->viewer, $saved->id);
    $this->web->members()->detach($this->viewer->id);
    expect($service->run($found, $this->viewer, [])->total())->toBe(0);
});

test('final review: a project filter needs a project, and only private or project visibility exists', function () {
    saveFilter($this->member, ['visibility' => 'project'])->assertSessionHasErrors('project');
    saveFilter($this->member, ['visibility' => 'public'])->assertSessionHasErrors('visibility');

    expect(SavedFilter::count())->toBe(0);
});

test('final review: MCP list_saved_filters and run_saved_filter hide a WEB-shared filter from a token scoped to OPS', function () {
    saveFilter($this->member, ['name' => 'Web shared', 'visibility' => 'project', 'project' => 'WEB']);
    $id = SavedFilter::sole()->id;
    addMember($this->ops, $this->member, ProjectRole::Member);
    $this->flushSession();

    apiAs($this->member, AgentLevel::Read, ['OPS']);
    PmServer::tool(ListSavedFilters::class)->assertOk()->assertDontSee('Web shared');
    PmServer::tool(RunSavedFilter::class, ['id' => $id])->assertHasErrors(['no saved filters yet']);
});

test('final review: saving a project filter locks the project row before the workspace row', function () {
    $locks = [];
    DB::listen(function ($q) use (&$locks) {
        if (str_contains($q->sql, 'for update') && preg_match('/from `(projects|workspaces)`/', $q->sql, $m)) {
            $locks[] = $m[1];
        }
    });

    saveFilter($this->webAdmin, ['visibility' => 'project', 'project' => 'WEB'])->assertRedirect();

    expect(array_values(array_unique($locks)))->toBe(['projects', 'workspaces']);
});
