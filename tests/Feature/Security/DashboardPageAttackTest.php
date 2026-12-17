<?php

use App\Enums\ProjectRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use App\Services\DashboardService;
use App\Services\MembershipService;
use App\Services\SavedFilterService;
use Inertia\Testing\AssertableInertia as Assert;

// Step 10 PR 7 review: the dashboard pages (10-R13, 10-R14): who can open them, what the page and its live reload carry, and edits.

beforeEach(function () {
    $this->ann = User::factory()->create(['name' => 'Ann']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS', 'Ops');
    $this->bob = asWorkspaceMember(addMember($this->web, User::factory()->create(['name' => 'Bob']), ProjectRole::Member));
    $this->vic = asWorkspaceMember(addMember($this->web, User::factory()->create(['name' => 'Vic']), ProjectRole::Viewer));
    $this->dashboards = app(DashboardService::class);
});

/** A live reload of the page asking for `widgets` only, as useLiveReload sends it. */
function widgetsReload(User $user, string $path)
{
    test()->flushHeaders();
    app('auth')->forgetGuards();

    return test()->actingAs($user)->get(w($path), [
        'X-Inertia' => 'true',
        'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
        'X-Inertia-Partial-Component' => 'Dashboards/Show',
        'X-Inertia-Partial-Data' => 'widgets',
    ]);
}

test('another person\'s private dashboard answers like a missing one, even to the workspace Owner', function () {
    $private = $this->dashboards->create($this->bob, ['name' => 'BOB-PRIVATE']);

    $body = $this->actingAs($this->ann)->get(w("/dashboards/{$private->id}"))->assertNotFound()->getContent();
    expect($body)->not->toContain('BOB-PRIVATE');
});

test('a live reload carries only the widgets, and a hidden project\'s widget gives no id to subscribe to', function () {
    $shared = $this->dashboards->create($this->ann, ['name' => 'Team', 'visibility' => 'project', 'project' => 'WEB']);
    $this->dashboards->addWidget($shared, $this->ann, 'breakdown', ['project' => 'OPS']);
    $this->dashboards->addWidget($shared, $this->ann, 'breakdown', ['project' => 'WEB']);

    $json = widgetsReload($this->vic, "/dashboards/{$shared->id}")->assertOk()->json();
    expect(array_values(array_intersect(array_keys($json['props']), ['dashboard', 'dashboards', 'projects', 'saved_filters'])))->toBe([])
        ->and($json['props']['widgets'][0]['settings'])->toBeNull()
        ->and($json['props']['widgets'][0]['data'])->toBeNull()
        ->and($json['props']['widgets'][1]['settings']['project_id'])->toBe($this->web->id)
        ->and(json_encode($json['props']['widgets']))->not->toContain('"project_id":'.$this->ops->id)->not->toContain('OPS');

    // The server refuses the hidden project's channel anyway; the visible one is allowed.
    useReverbForChannelAuth();
    channelAuth($this->vic, "workspace.{$this->ws->id}.project.{$this->ops->id}")->assertForbidden();
    channelAuth($this->vic, "workspace.{$this->ws->id}.project.{$this->web->id}")->assertOk();
});

test('a live reload after losing the shared project is a 404, never the old widgets', function () {
    $shared = $this->dashboards->create($this->ann, ['name' => 'Team', 'visibility' => 'project', 'project' => 'WEB']);
    $this->dashboards->addWidget($shared, $this->ann, 'breakdown', ['project' => 'WEB']);
    widgetsReload($this->vic, "/dashboards/{$shared->id}")->assertOk();

    app(MembershipService::class)->remove($this->web, $this->vic);

    $body = widgetsReload($this->vic, "/dashboards/{$shared->id}")->assertNotFound()->getContent();
    expect($body)->not->toContain('Team');
});

test('the switcher and pickers list only what the viewer may open', function () {
    $this->dashboards->create($this->ann, ['name' => 'OPS-SHARED', 'visibility' => 'project', 'project' => 'OPS']);
    $this->dashboards->create($this->bob, ['name' => 'BOB-PRIVATE']);
    app(SavedFilterService::class)->create($this->ann, ['name' => 'ANN-PRIVATE-FILTER', 'filter' => ['type' => ['bug']]]);

    $this->actingAs($this->vic)->get(w('/dashboard'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('dashboards', fn ($list) => collect($list)->pluck('name')->all() === ['My dashboard'])
        ->where('projects', fn ($list) => collect($list)->pluck('key')->all() === ['WEB'])
        ->where('saved_filters', fn ($list) => collect($list)->pluck('name')->all() === []));
});

test('an Admin of another project gets no edit controls on a dashboard shared in WEB, and its layout route refuses', function () {
    $dan = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Member));
    addMember($this->ops, $dan, ProjectRole::Admin);
    $shared = $this->dashboards->create($this->bob, ['name' => 'Team', 'visibility' => 'project', 'project' => 'WEB']);
    $widget = $this->dashboards->addWidget($shared, $this->bob, 'watching', []);

    $this->actingAs($dan)->get(w("/dashboards/{$shared->id}"))->assertInertia(fn (Assert $page) => $page->where('dashboard.can_edit', false));
    $this->put(w("/dashboards/{$shared->id}/layout"), ['widgets' => [['id' => $widget->id, 'x' => 2, 'y' => 3, 'w' => 1, 'h' => 1]]])->assertForbidden();
    expect($widget->fresh()->only('x', 'y'))->toBe(['x' => 0, 'y' => 0]);
});

test('a layout naming only another person\'s widget moves nothing and names none of their ids', function () {
    $mine = $this->dashboards->create($this->bob, ['name' => 'Mine']);
    $mineWidget = $this->dashboards->addWidget($mine, $this->bob, 'watching', []);
    $theirs = $this->dashboards->create($this->ann, ['name' => 'Theirs']);
    $theirWidget = $this->dashboards->addWidget($theirs, $this->ann, 'watching', []);
    $spare = $this->dashboards->addWidget($theirs, $this->ann, 'my_mentions', []);

    $this->actingAs($this->bob)->from(w("/dashboards/{$mine->id}"))
        ->put(w("/dashboards/{$mine->id}/layout"), ['widgets' => [['id' => $theirWidget->id, 'x' => 2, 'y' => 7, 'w' => 1, 'h' => 1]]])
        ->assertSessionHasErrors('widgets.0.id');
    $message = session('errors')->first('widgets.0.id');
    expect($theirWidget->fresh()->only('x', 'y'))->toBe(['x' => 0, 'y' => 0])
        ->and($message)->toContain((string) $mineWidget->id)->not->toContain((string) $spare->id);
});
