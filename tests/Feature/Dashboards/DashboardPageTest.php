<?php

use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Dashboard;
use App\Models\User;
use App\Services\CurrentWorkspace;
use App\Services\DashboardService;
use App\Services\Entitlements;
use App\Services\ProjectService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// 10-R13, 10-D3, PR 7: /dashboard is the person's default dashboard, /dashboards/{id} any they can open; edit controls and routes follow DashboardPolicy.

beforeEach(function () {
    $this->ann = User::factory()->create(['name' => 'Ann']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->bob = asWorkspaceMember(addMember($this->web, User::factory()->create(['name' => 'Bob']), ProjectRole::Member));
    $this->vic = asWorkspaceMember(addMember($this->web, User::factory()->create(['name' => 'Vic']), ProjectRole::Viewer));
    $this->dashboards = app(DashboardService::class);
});

test('/dashboard shows the person\'s default dashboard, and the old dashboard\'s data is in its widgets', function () {
    makeIssue($this->web, $this->ann, ['title' => 'Mine', 'assignee' => $this->ann->email]);

    $this->actingAs($this->ann)->get(w('/dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Dashboards/Show')
        ->where('dashboard.name', 'My dashboard')->where('dashboard.can_edit', true)
        ->where('widgets', fn ($widgets) => collect($widgets)->pluck('type')->take(4)->all() === ['pending_approvals', 'assigned_to_me', 'watching', 'my_mentions'])
        ->where('widgets.0.data.more', 0)
        ->where('widgets.1.data.open', 1)->where('widgets.1.data.issues.0.key', 'WEB-1')
        ->has('widgets.4', fn (Assert $w) => $w->where('type', 'sprint_progress')->where('project', 'WEB')->etc()));
    expect(Dashboard::where('user_id', $this->ann->id)->count())->toBe(1);
});

test('a dashboard opens by id for those who can see it, hidden and missing ones are the same 404', function () {
    $shared = $this->dashboards->create($this->bob, ['name' => 'Team', 'visibility' => 'project', 'project' => 'WEB']);
    $secret = $this->dashboards->create($this->ann, ['name' => 'OPS-SECRET', 'visibility' => 'project', 'project' => 'OPS']);

    $this->actingAs($this->vic)->get(w("/dashboards/{$shared->id}"))->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('Dashboards/Show')->where('dashboard.name', 'Team')->where('dashboard.project', 'WEB')
            ->where('dashboards', fn ($list) => collect($list)->pluck('name')->all() === ['Team']));
    $hidden = $this->get(w("/dashboards/{$secret->id}"))->assertNotFound()->getContent();
    $this->get(w('/dashboards/'.($secret->id + 999)))->assertNotFound();
    expect($hidden)->not->toContain('OPS-SECRET');
});

test('a viewer of a shared dashboard sees no edit controls, and every edit route refuses; they can copy it', function () {
    $shared = $this->dashboards->create($this->bob, ['name' => 'Team', 'visibility' => 'project', 'project' => 'WEB']);
    $widget = $this->dashboards->addWidget($shared, $this->bob, 'watching', []);

    $this->actingAs($this->vic)->get(w("/dashboards/{$shared->id}"))->assertInertia(fn (Assert $page) => $page->where('dashboard.can_edit', false));
    foreach ([
        ['patch', "/dashboards/{$shared->id}", ['name' => 'x']],
        ['delete', "/dashboards/{$shared->id}", []],
        ['put', "/dashboards/{$shared->id}/layout", ['widgets' => [['id' => $widget->id, 'x' => 1, 'y' => 0, 'w' => 1, 'h' => 1]]]],
        ['post', "/dashboards/{$shared->id}/widgets", ['type' => 'watching']],
        ['patch', "/dashboards/{$shared->id}/widgets/{$widget->id}", ['settings' => []]],
        ['delete', "/dashboards/{$shared->id}/widgets/{$widget->id}", []],
    ] as [$method, $path, $data]) {
        $this->{$method}(w($path), $data)->assertForbidden();
    }
    expect($widget->fresh()->only('x', 'y', 'w', 'h'))->toBe(['x' => 0, 'y' => 0, 'w' => 1, 'h' => 2])->and(Dashboard::find($shared->id))->not->toBeNull();

    $this->post(w("/dashboards/{$shared->id}/copy"))->assertSessionHasNoErrors();
    expect(Dashboard::where('user_id', $this->vic->id)->pluck('name')->all())->toBe(['Copy of Team']);
});

test('the owner and the project\'s Admin get edit controls on a shared dashboard; another Member does not', function () {
    $shared = $this->dashboards->create($this->bob, ['name' => 'Team', 'visibility' => 'project', 'project' => 'WEB']);
    $eve = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Member));

    foreach ([[$this->bob, true], [$this->ann, true], [$eve, false]] as [$user, $can]) {
        $this->actingAs($user)->get(w("/dashboards/{$shared->id}"))->assertInertia(fn (Assert $page) => $page->where('dashboard.can_edit', $can));
    }
});

test('a layout naming another dashboard\'s widget is refused and saves nothing', function () {
    $mine = $this->dashboards->create($this->bob, ['name' => 'Mine']);
    $mineWidget = $this->dashboards->addWidget($mine, $this->bob, 'watching', []);
    $other = $this->dashboards->create($this->ann, ['name' => 'Other']);
    $otherWidget = $this->dashboards->addWidget($other, $this->ann, 'watching', []);

    $this->actingAs($this->bob)->from(w("/dashboards/{$mine->id}"))->put(w("/dashboards/{$mine->id}/layout"), ['widgets' => [
        ['id' => $mineWidget->id, 'x' => 1, 'y' => 0, 'w' => 1, 'h' => 1],
        ['id' => $otherWidget->id, 'x' => 2, 'y' => 0, 'w' => 1, 'h' => 1],
    ]])->assertSessionHasErrors('widgets.1.id');
    expect($mineWidget->fresh()->x)->toBe(0)->and($otherWidget->fresh()->x)->toBe(0);
});

test('a widget the viewer can\'t see arrives with its message and no data or settings', function () {
    $d = $this->dashboards->create($this->ann, ['name' => 'Mixed', 'visibility' => 'project', 'project' => 'WEB']);
    $this->dashboards->addWidget($d, $this->ann, 'breakdown', ['project' => 'OPS']);

    $this->actingAs($this->vic)->get(w("/dashboards/{$d->id}"))->assertInertia(fn (Assert $page) => $page
        ->where('widgets.0.unavailable', "You can't see this widget's project.")->where('widgets.0.data', null)->where('widgets.0.settings', null));
});

test('the plan-limit dialog gets its data on the page after a refused create', function () {
    app(Entitlements::class)->set(app(CurrentWorkspace::class)->get(), Entitlement::DashboardsPerUser, '1', 'override');
    $this->dashboards->ensureDefault($this->bob, $this->ws);

    $this->actingAs($this->bob)->from(w('/dashboard'))->post(w('/dashboards'), ['name' => 'Second'])->assertRedirect(w('/dashboard'));
    $this->get(w('/dashboard'))->assertInertia(fn (Assert $page) => $page->where('flash.planLimit.limit', 'dashboards_per_user'));
});

test('a new dashboard opens at once, and deleting the open one goes back to /dashboard', function () {
    $this->actingAs($this->bob)->post(w('/dashboards'), ['name' => 'Fresh']);
    $id = Dashboard::where('name', 'Fresh')->value('id');
    expect($id)->not->toBeNull();
    $this->actingAs($this->bob)->get(w("/dashboards/{$id}"))->assertOk();
    $this->delete(w("/dashboards/{$id}"))->assertRedirect(w('/dashboard'));
});

test('a visit with a dashboard already reads it without the workspace row lock; a live reload never makes the default', function () {
    $this->dashboards->ensureDefault($this->bob, $this->ws);
    $locks = [];
    DB::listen(function ($q) use (&$locks) {
        if (str_contains($q->sql, 'for update')) {
            $locks[] = $q->sql;
        }
    });
    $this->actingAs($this->bob)->get(w('/dashboard'))->assertOk();
    expect(collect($locks)->filter(fn ($sql) => str_contains($sql, '`workspaces`')))->toBeEmpty();

    // No dashboard (deleted in another tab): the partial reload asks for a full visit instead of writing one.
    Dashboard::where('user_id', $this->bob->id)->delete();
    $this->get(w('/dashboard'), [
        'X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'Dashboards/Show', 'X-Inertia-Partial-Data' => 'widgets',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
    ])->assertStatus(409)->assertHeader('X-Inertia-Location');
    expect(Dashboard::where('user_id', $this->bob->id)->count())->toBe(0);
    $this->get(w('/dashboard'))->assertOk();
    expect(Dashboard::where('user_id', $this->bob->id)->count())->toBe(1);
});

test('the pickers always offer what the dashboard already names (even archived), and never what the viewer can\'t see', function () {
    $d = $this->dashboards->create($this->ann, ['name' => 'Team', 'visibility' => 'project', 'project' => 'WEB']);
    $this->dashboards->addWidget($d, $this->ann, 'breakdown', ['project' => 'OPS']);
    $keys = fn ($user) => collect($this->actingAs($user)->get(w("/dashboards/{$d->id}"))->viewData('page')['props']['projects'])->pluck('key')->all();
    expect($keys($this->vic))->toBe(['WEB']);

    app(ProjectService::class)->archive($this->web, $this->ann);

    expect($keys($this->ann))->toContain('WEB', 'OPS');
});
