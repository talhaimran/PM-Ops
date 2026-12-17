<?php

use App\Enums\ProjectRole;
use App\Models\Dashboard;
use App\Models\Project;
use App\Models\User;
use App\Services\DashboardService;
use Carbon\CarbonImmutable;

// 10-D3, 10-R13: the default personal dashboard, made lazily, once, and again for a person who has none.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->dashboards = app(DashboardService::class);
});

test('10-D3: approvals, assigned to me, watching, my mentions, then the three most recently active projects', function () {
    foreach (['AAA', 'BBB', 'CCC', 'DDD'] as $i => $key) {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00:00', 'UTC')->addDays([2, 0, 3, 1][$i]));
        $project = makeProject($this->ann, $key);
        makeIssue($project, $this->ann);
    }
    // ann can see EEE (Owner) but isn't in it: not "her" project.
    $other = User::factory()->create();
    $eee = makeProject($other, 'EEE');
    $this->travelTo(CarbonImmutable::parse('2026-12-09 10:00:00', 'UTC'));
    makeIssue($eee, $other);
    Project::where('key', 'DDD')->update(['sprints_enabled' => false]);

    $d = $this->dashboards->ensureDefault($this->ann, $this->ws);

    expect($d->name)->toBe('My dashboard')->and($d->visibility->value)->toBe('private')
        ->and($d->widgets()->orderBy('y')->orderBy('x')->get()->map(fn ($w) => [$w->type, $w->settings, $w->x, $w->y, $w->w, $w->h])->all())->toEqual([
            ['pending_approvals', [], 0, 0, 3, 1],
            ['assigned_to_me', [], 0, 1, 2, 2],
            ['watching', [], 2, 1, 1, 2],
            ['my_mentions', [], 0, 3, 1, 2],
            ['sprint_progress', ['project_id' => Project::where('key', 'CCC')->value('id')], 1, 3, 1, 2],
            ['sprint_progress', ['project_id' => Project::where('key', 'AAA')->value('id')], 2, 3, 1, 2],
            ['breakdown', ['project_id' => Project::where('key', 'DDD')->value('id'), 'by' => 'status', 'chart' => 'pie'], 0, 5, 1, 2],
        ]);
});

test('it is made once (a second visit, another tab), not when the person owns one, and again after they deleted theirs', function () {
    $first = $this->dashboards->ensureDefault($this->ann, $this->ws);
    expect($this->dashboards->ensureDefault($this->ann, $this->ws)->id)->toBe($first->id)
        ->and(Dashboard::count())->toBe(1);

    $this->dashboards->delete($first, $this->ann);
    $mine = $this->dashboards->create($this->ann, ['name' => 'Mine']);
    expect($this->dashboards->ensureDefault($this->ann, $this->ws)->id)->toBe($mine->id);

    $this->dashboards->delete($mine, $this->ann);
    expect($this->dashboards->ensureDefault($this->ann, $this->ws)->name)->toBe('My dashboard')->and(Dashboard::count())->toBe(1);
});

test('a dashboard someone shared with the person is not theirs: they still get their own default', function () {
    $web = makeProject($this->ann, 'WEB');
    $bob = asWorkspaceMember(addMember($web, User::factory()->create(), ProjectRole::Member));
    $this->dashboards->create($this->ann, ['name' => 'Shared', 'visibility' => 'project', 'project' => 'WEB']);

    expect($this->dashboards->ensureDefault($bob, $this->ws)->user_id)->toBe($bob->id);
});

test('an agent asking for its owner\'s default gets the layout without anything being written', function () {
    makeProject($this->ann, 'WEB');
    $user = apiAs($this->ann);

    $d = $this->dashboards->defaultFor($user, $this->ws);
    expect($d->exists)->toBeFalse()->and($d->widgets->pluck('type')->all())->toContain('pending_approvals')
        ->and(Dashboard::count())->toBe(0);
});
