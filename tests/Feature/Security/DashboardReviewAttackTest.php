<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Models\Dashboard;
use App\Models\DashboardWidget;
use App\Models\User;
use App\Services\CommentService;
use App\Services\DashboardService;
use App\Services\ProjectService;
use App\Services\SavedFilterService;
use App\Services\SupportSessionService;
use App\Services\VersionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

// Step 10 PR 6 review: attack paths on dashboards beyond DashboardAttackTest (10-R13, 10-R14, 10-R15).

beforeEach(function () {
    $this->ann = User::factory()->create(['name' => 'Ann']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS', 'Ops');
    $this->bob = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Member));
    $this->carl = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Member));
    $this->vic = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Viewer));
    $this->dashboards = app(DashboardService::class);
});

test('a suspended workspace refuses every dashboard write on the web and writes nothing', function () {
    $mine = $this->dashboards->create($this->bob, ['name' => 'Mine']);
    $widget = $this->dashboards->addWidget($mine, $this->bob, 'watching', []);
    $this->ws->forceFill(['suspended_at' => now()])->save();
    $before = [Dashboard::count(), DashboardWidget::count()];

    $this->actingAs($this->bob)->post(w('/dashboards'), ['name' => 'New'])->assertSessionHas('warning');
    $this->actingAs($this->bob)->post(w("/dashboards/{$mine->id}/copy"))->assertSessionHas('warning');
    $this->actingAs($this->bob)->patch(w("/dashboards/{$mine->id}"), ['name' => 'Renamed'])->assertSessionHas('warning');
    $this->actingAs($this->bob)->post(w("/dashboards/{$mine->id}/widgets"), ['type' => 'my_mentions'])->assertSessionHas('warning');
    $this->actingAs($this->bob)->put(w("/dashboards/{$mine->id}/layout"), ['widgets' => [['id' => $widget->id, 'x' => 2, 'y' => 5, 'w' => 1, 'h' => 1]]])->assertSessionHas('warning');
    $this->actingAs($this->bob)->delete(w("/dashboards/{$mine->id}"))->assertSessionHas('warning');

    expect([Dashboard::count(), DashboardWidget::count()])->toBe($before)
        ->and($mine->fresh()->name)->toBe('Mine')->and([$widget->fresh()->x, $widget->fresh()->y])->toBe([0, 0]);
});

test('a dashboard can\'t be shared into an archived project, on create or on update', function () {
    $mine = $this->dashboards->create($this->bob, ['name' => 'Mine']);
    app(ProjectService::class)->archive($this->web, $this->ann);

    $this->actingAs($this->bob)->post(w('/dashboards'), ['name' => 'X', 'visibility' => 'project', 'project' => 'WEB'])->assertForbidden();
    $this->actingAs($this->bob)->patch(w("/dashboards/{$mine->id}"), ['visibility' => 'project', 'project' => 'WEB'])->assertForbidden();

    expect(Dashboard::where('visibility', 'project')->count())->toBe(0)->and($mine->fresh()->project_id)->toBeNull();
});

test('a project Member who doesn\'t own a shared dashboard can\'t change it on the web', function () {
    $shared = $this->dashboards->create($this->bob, ['name' => 'Team', 'visibility' => 'project', 'project' => 'WEB']);
    $widget = $this->dashboards->addWidget($shared, $this->bob, 'watching', []);

    $this->actingAs($this->carl)->patch(w("/dashboards/{$shared->id}"), ['name' => 'Carl\'s now'])->assertForbidden();
    $this->actingAs($this->carl)->patch(w("/dashboards/{$shared->id}"), ['visibility' => 'private'])->assertForbidden();
    $this->actingAs($this->carl)->put(w("/dashboards/{$shared->id}/layout"), ['widgets' => [['id' => $widget->id, 'x' => 2, 'y' => 5, 'w' => 1, 'h' => 1]]])->assertForbidden();
    $this->actingAs($this->carl)->delete(w("/dashboards/{$shared->id}/widgets/{$widget->id}"))->assertForbidden();
    $this->actingAs($this->carl)->delete(w("/dashboards/{$shared->id}"))->assertForbidden();

    expect($shared->fresh()->only(['name', 'project_id']))->toBe(['name' => 'Team', 'project_id' => $this->web->id])
        ->and(DashboardWidget::find($widget->id)->x)->toBe(0);
});

test('a widget can\'t point at someone else\'s private saved filter, and the refusal doesn\'t name it', function () {
    $secret = app(SavedFilterService::class)->create($this->ann, ['name' => 'OPS-SECRET filter', 'filter' => ['type' => ['bug']]]);
    $mine = $this->dashboards->create($this->bob, ['name' => 'Mine']);

    $this->actingAs($this->bob)->post(w("/dashboards/{$mine->id}/widgets"), ['type' => 'saved_filter', 'settings' => ['saved_filter' => $secret->id]])
        ->assertSessionHasErrors();
    expect(json_encode(session('errors')->getMessages()))->not->toContain('OPS-SECRET')
        ->and($mine->widgets()->count())->toBe(0);
});

test('a version widget shows only its own project\'s version, even if its stored id points elsewhere', function () {
    makeIssue($this->web, $this->ann);
    app(VersionService::class)->create($this->web, $this->ann, ['name' => '1.0']);
    $opsVersion = app(VersionService::class)->create($this->ops, $this->ann, ['name' => 'OPS-SECRET release']);
    $d = $this->dashboards->create($this->ann, ['name' => 'Team', 'visibility' => 'project', 'project' => 'WEB']);

    // At add time the name is looked up in the widget's project only.
    expect(fn () => $this->dashboards->addWidget($d, $this->ann, 'version_progress', ['project' => 'WEB', 'version' => 'OPS-SECRET release']))
        ->toThrow(ValidationException::class);

    $widget = $this->dashboards->addWidget($d, $this->ann, 'version_progress', ['project' => 'WEB', 'version' => '1.0']);
    DB::table('dashboard_widgets')->where('id', $widget->id)->update(['settings' => json_encode(['project_id' => $this->web->id, 'version_id' => $opsVersion->id])]);

    $out = $this->dashboards->widgetData($widget->refresh(), $this->vic);
    expect($out['data'])->toBeNull()->and($out['unavailable'])->toBe("This widget's version is no longer in WEB.")
        ->and(json_encode($this->dashboards->widgets($d, $this->vic)))->not->toContain('OPS-SECRET');
});

test('my mentions drop an issue once the viewer loses access to its project', function () {
    $issue = makeIssue($this->web, $this->ann, ['title' => 'WEB-SECRET issue']);
    app(CommentService::class)->add($issue, $this->ann, "Hi @{$this->carl->email}");
    $d = $this->dashboards->create($this->carl, ['name' => 'Mine']);
    $widget = $this->dashboards->addWidget($d, $this->carl, 'my_mentions', []);
    expect(collect($this->dashboards->widgetData($widget, $this->carl)['data'])->pluck('issue.key')->all())->toBe(['WEB-1']);

    DB::table('project_user')->where('project_id', $this->web->id)->where('user_id', $this->carl->id)->delete();

    $out = $this->dashboards->widgetData($widget->refresh(), $this->carl->fresh());
    expect($out['data'])->toBe([])->and(json_encode($out))->not->toContain('WEB-SECRET');
});

test('the delete path for your own dashboards stays inside the current workspace', function () {
    $other = makeWorkspace($this->bob, 'other');
    $elsewhere = $this->dashboards->create($this->bob, ['name' => 'Other workspace']);
    expect($elsewhere->workspace_id)->toBe($other->id);
    useWorkspace($this->ws, $this->bob);

    $this->actingAs($this->bob)->from(w('/dashboard'))->delete(w("/dashboards/{$elsewhere->id}"))->assertSessionHasErrors('dashboard');

    expect(Dashboard::find($elsewhere->id))->not->toBeNull();
});

test('a copy of a shared dashboard keeps no readable trace of a project the copier can\'t see', function () {
    $shared = $this->dashboards->create($this->ann, ['name' => 'Team', 'visibility' => 'project', 'project' => 'WEB']);
    $this->dashboards->addWidget($shared, $this->ann, 'breakdown', ['project' => 'OPS']);
    $copy = $this->dashboards->copy($shared, $this->carl);

    $out = $this->dashboards->widgets($copy, $this->carl);
    expect($out[0])->toMatchArray(['data' => null, 'settings' => null, 'project' => null, 'unavailable' => "You can't see this widget's project."])
        ->and(json_encode($out))->not->toContain('"project_id"');

    // And an agent of carl reads the same over REST.
    [, $token] = makeAgent($this->carl, AgentLevel::Read);
    $rest = asToken($token)->getJson("/api/v1/dashboards/{$copy->id}")->assertOk()->json('data.widgets.0');
    expect($rest['settings'])->toBeNull()->and($rest['data'])->toBeNull();
});

test('opening /dashboard with none yet writes nothing in a suspended workspace or a support session', function () {
    // The unsaved default's widgets need distinct ids: the grid keys cells and React rows by id, so equal ids stack them.
    $distinct = fn ($widgets) => count($widgets) > 1 && collect($widgets)->pluck('id')->filter()->unique()->count() === count($widgets)
        && collect($widgets)->map(fn ($w) => "{$w['x']}:{$w['y']}")->unique()->count() === count($widgets);
    $this->ws->forceFill(['suspended_at' => now()])->save();
    $this->actingAs($this->bob)->get(w('/dashboard'))->assertOk()
        ->assertInertia(fn ($p) => $p->where('dashboard.id', null)->where('dashboard.can_edit', false)->where('widgets', $distinct));
    expect(Dashboard::count())->toBe(0)->and(DashboardWidget::count())->toBe(0);

    $this->ws->forceFill(['suspended_at' => null])->save();
    $url = app(SupportSessionService::class)->start($this->ws, $this->bob, ['name' => 'Staff', 'email' => 'staff@example.com'], 'Ticket', 30);
    test()->flushHeaders();
    app('auth')->forgetGuards();
    $this->get(parse_url($url, PHP_URL_PATH));
    $this->get(w('/dashboard'))->assertOk()->assertInertia(fn ($p) => $p->where('dashboard.can_edit', false)->where('widgets', $distinct));
    expect(Dashboard::count())->toBe(0);
});
