<?php

use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Models\Dashboard;
use App\Models\User;
use App\Services\CurrentWorkspace;
use App\Services\DashboardService;
use App\Services\Entitlements;

// Spec 4, 10-R13: dashboards_per_user (1 on Free) counts every dashboard a person owns, private or shared; create and copy check it.

beforeEach(function () {
    $this->ann = User::factory()->create();
    makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->bob = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Member));
    app(Entitlements::class)->set(app(CurrentWorkspace::class)->get(), Entitlement::DashboardsPerUser, '1', 'override');
});

test('Free: the second dashboard is refused with the plan-limit dialog, on create and on copy', function () {
    $this->actingAs($this->bob)->post(w('/dashboards'), ['name' => 'First', 'visibility' => 'project', 'project' => 'WEB'])->assertSessionHasNoErrors();

    $this->actingAs($this->bob)->from(w('/dashboard'))->post(w('/dashboards'), ['name' => 'Second'])
        ->assertRedirect(w('/dashboard'))
        ->assertSessionHas('planLimit.limit', 'dashboards_per_user')
        ->assertSessionHas('planLimit.message', 'Your plan allows 1 dashboard. Upgrade to add more.');

    $annDashboard = app(DashboardService::class)->create($this->ann, ['name' => 'Ann shared', 'visibility' => 'project', 'project' => 'WEB']);
    $this->actingAs($this->bob)->from(w('/dashboard'))->post(w("/dashboards/{$annDashboard->id}/copy"))
        ->assertSessionHas('planLimit.limit', 'dashboards_per_user');
    expect(Dashboard::where('user_id', $this->bob->id)->count())->toBe(1);

    // Deleting one makes room again; then the copy works.
    $this->actingAs($this->bob)->delete(w('/dashboards/'.Dashboard::where('user_id', $this->bob->id)->value('id')))->assertSessionHasNoErrors();
    $this->actingAs($this->bob)->post(w("/dashboards/{$annDashboard->id}/copy"))->assertSessionHasNoErrors();
    expect(Dashboard::where('user_id', $this->bob->id)->pluck('name')->all())->toBe(['Copy of Ann shared']);
});

test('the default dashboard counts as the person\'s one', function () {
    app(DashboardService::class)->ensureDefault($this->bob, $this->web->workspace);

    $this->actingAs($this->bob)->post(w('/dashboards'), ['name' => 'Second'])->assertSessionHas('planLimit.limit', 'dashboards_per_user');
});
