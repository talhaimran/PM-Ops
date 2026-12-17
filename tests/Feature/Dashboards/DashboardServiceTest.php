<?php

use App\Enums\ProjectRole;
use App\Models\AuditLog;
use App\Models\Dashboard;
use App\Models\DashboardWidget;
use App\Models\User;
use App\Services\DashboardService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

// 10-R13: dashboards are rows written only by DashboardService; sharing follows the saved-filter rules.

beforeEach(function () {
    $this->ann = User::factory()->create();
    makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->bob = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Member));
    $this->carl = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Member));
    $this->vic = asWorkspaceMember(addMember($this->web, User::factory()->create(), ProjectRole::Viewer));
    $this->dashboards = app(DashboardService::class);
});

test('a dashboard is private by default; Members and Admins share it with a project, Viewers cannot', function () {
    $mine = $this->dashboards->create($this->bob, ['name' => '  Team  ']);
    expect($mine->name)->toBe('Team')->and($mine->visibility->value)->toBe('private')->and($mine->project_id)->toBeNull();

    $shared = $this->dashboards->create($this->bob, ['name' => 'Shared', 'visibility' => 'project', 'project' => 'web']);
    expect($shared->project_id)->toBe($this->web->id)
        ->and(AuditLog::where('action', 'dashboard.shared')->sole()->metadata)->toEqual(['project' => 'WEB']);

    expect(fn () => $this->dashboards->create($this->vic, ['name' => 'X', 'visibility' => 'project', 'project' => 'WEB']))->toThrow(AuthorizationException::class);
    // A project bob can't see answers like a missing one.
    expect(fn () => $this->dashboards->create($this->bob, ['name' => 'X', 'visibility' => 'project', 'project' => 'OPS']))->toThrow(ValidationException::class);
});

test('sharing and unsharing are audited; the owner and that project\'s Admins edit or delete a shared one, others copy it', function () {
    $d = $this->dashboards->create($this->bob, ['name' => 'Team']);
    $this->dashboards->update($d, $this->bob, ['visibility' => 'project', 'project' => 'WEB']);
    $this->dashboards->update($d->refresh(), $this->bob, ['visibility' => 'private']);
    expect(AuditLog::whereIn('action', ['dashboard.shared', 'dashboard.unshared'])->orderBy('id')->pluck('action')->all())->toBe(['dashboard.shared', 'dashboard.unshared'])
        ->and($d->refresh()->project_id)->toBeNull();
    $this->dashboards->share($d, $this->bob, $this->web);

    $widget = $this->dashboards->addWidget($d, $this->bob, 'assigned_to_me', []);
    foreach ([$this->carl, $this->vic] as $other) {
        expect(fn () => $this->dashboards->update($d, $other, ['name' => 'Mine now']))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->dashboards->addWidget($d, $other, 'watching', []))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->dashboards->removeWidget($widget, $other))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->dashboards->delete($d, $other))->toThrow(AuthorizationException::class);
    }

    $copy = $this->dashboards->copy($d, $this->carl);
    expect($copy->user_id)->toBe($this->carl->id)->and($copy->name)->toBe('Copy of Team')->and($copy->visibility->value)->toBe('private')
        ->and($copy->widgets()->pluck('type')->all())->toBe(['assigned_to_me']);

    // ann administers WEB: she may rename it and delete it.
    $this->dashboards->update($d, $this->ann, ['name' => 'Renamed']);
    expect($d->refresh()->name)->toBe('Renamed');
    $this->dashboards->delete($d, $this->ann);
    expect(Dashboard::find($d->id))->toBeNull()->and(DashboardWidget::find($widget->id))->toBeNull();
});

test('a dashboard holds at most 20 widgets', function () {
    $d = $this->dashboards->create($this->bob, ['name' => 'Full']);
    foreach (range(1, 20) as $i) {
        $this->dashboards->addWidget($d, $this->bob, 'watching', []);
    }

    expect(fn () => $this->dashboards->addWidget($d, $this->bob, 'watching', []))
        ->toThrow(ValidationException::class, 'A dashboard holds at most 20 widgets. Remove one first.');
    expect($d->widgets()->count())->toBe(20);
});

test('widget settings are checked per type, and a project or saved filter must be one the editor can see', function () {
    $d = $this->dashboards->create($this->bob, ['name' => 'Team']);

    expect(fn () => $this->dashboards->addWidget($d, $this->bob, 'nope', []))->toThrow(ValidationException::class)
        ->and(fn () => $this->dashboards->addWidget($d, $this->bob, 'breakdown', []))->toThrow(ValidationException::class)
        ->and(fn () => $this->dashboards->addWidget($d, $this->bob, 'breakdown', ['project' => 'WEB', 'by' => 'mood']))->toThrow(ValidationException::class)
        ->and(fn () => $this->dashboards->addWidget($d, $this->bob, 'breakdown', ['project' => 'OPS']))->toThrow(ValidationException::class, 'OPS')
        ->and(fn () => $this->dashboards->addWidget($d, $this->bob, 'saved_filter', ['saved_filter' => 999999]))->toThrow(ValidationException::class)
        ->and(fn () => $this->dashboards->addWidget($d, $this->bob, 'created_vs_resolved', ['project' => 'WEB', 'days' => 400]))->toThrow(ValidationException::class);

    $w = $this->dashboards->addWidget($d, $this->bob, 'breakdown', ['project' => 'web', 'by' => 'priority', 'chart' => 'bar', 'junk' => 1]);
    expect($w->settings)->toEqual(['project_id' => $this->web->id, 'by' => 'priority', 'chart' => 'bar'])
        ->and([$w->x, $w->y, $w->w, $w->h])->toBe([0, 0, 1, 2]);
    $next = $this->dashboards->addWidget($d, $this->bob, 'assigned_to_me', ['project' => 'WEB']);
    expect($next->settings)->toEqual([])->and($next->y)->toBe(2);

    $this->dashboards->updateWidget($w, $this->bob, ['settings' => ['project' => 'WEB', 'by' => 'assignee']]);
    expect($w->refresh()->settings)->toEqual(['project_id' => $this->web->id, 'by' => 'assignee', 'chart' => 'pie']);
});

test('the layout moves and resizes this dashboard\'s widgets only, inside three columns', function () {
    $d = $this->dashboards->create($this->bob, ['name' => 'Team']);
    $a = $this->dashboards->addWidget($d, $this->bob, 'watching', []);
    $b = $this->dashboards->addWidget($d, $this->bob, 'assigned_to_me', []);
    $other = $this->dashboards->addWidget($this->dashboards->create($this->bob, ['name' => 'Other']), $this->bob, 'watching', []);

    $this->dashboards->saveLayout($d, $this->bob, [['id' => $a->id, 'x' => 1, 'y' => 0, 'w' => 2, 'h' => 3], ['id' => $b->id, 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1]]);
    expect([$a->refresh()->x, $a->y, $a->w, $a->h])->toBe([1, 0, 2, 3])->and([$b->refresh()->x, $b->w, $b->h])->toBe([0, 1, 1]);

    expect(fn () => $this->dashboards->saveLayout($d, $this->bob, [['id' => $other->id, 'x' => 0, 'y' => 0, 'w' => 1, 'h' => 1]]))->toThrow(ValidationException::class)
        ->and(fn () => $this->dashboards->saveLayout($d, $this->bob, [['id' => $a->id, 'x' => 2, 'y' => 0, 'w' => 2, 'h' => 1]]))->toThrow(ValidationException::class, 'three columns');
    expect([$other->refresh()->x, $a->refresh()->x])->toBe([0, 1]);
});

test('forUser lists own private and shared-in-my-projects dashboards; find answers a hidden one like a missing one', function () {
    $mine = $this->dashboards->create($this->bob, ['name' => 'Bob private']);
    $shared = $this->dashboards->create($this->bob, ['name' => 'Bob shared', 'visibility' => 'project', 'project' => 'WEB']);
    $opsShared = $this->dashboards->create($this->ann, ['name' => 'Ops', 'visibility' => 'project', 'project' => 'OPS']);
    $annPrivate = $this->dashboards->create($this->ann, ['name' => 'Ann private']);

    expect($this->dashboards->forUser($this->carl)->pluck('name')->all())->toBe(['Bob shared'])
        ->and($this->dashboards->forUser($this->bob)->pluck('name')->all())->toBe(['Bob private', 'Bob shared']);
    expect(fn () => $this->dashboards->find($this->carl, $mine->id))->toThrow(ValidationException::class, 'Bob shared')
        ->and(fn () => $this->dashboards->find($this->carl, $opsShared->id))->toThrow(ValidationException::class)
        ->and(fn () => $this->dashboards->find($this->bob, $annPrivate->id))->toThrow(ValidationException::class);
    expect($this->dashboards->find($this->carl, $shared->id)->id)->toBe($shared->id);
});

test('M1: a refused share changes nothing, the name included', function () {
    $d = $this->dashboards->create($this->bob, ['name' => 'Team']);

    expect(fn () => $this->dashboards->update($d, $this->bob, ['name' => 'Renamed', 'visibility' => 'project', 'project' => 'OPS']))->toThrow(ValidationException::class);
    $this->ops->members()->attach($this->bob, ['role' => ProjectRole::Viewer->value, 'direct_role' => ProjectRole::Viewer->value]);
    expect(fn () => $this->dashboards->update($d, $this->bob, ['name' => 'Renamed', 'visibility' => 'project', 'project' => 'OPS']))->toThrow(AuthorizationException::class);

    expect($d->fresh()->only(['name', 'project_id']))->toBe(['name' => 'Team', 'project_id' => null])
        ->and(AuditLog::where('action', 'like', 'dashboard.%')->count())->toBe(0);
    $this->dashboards->update($d, $this->bob, ['name' => 'Renamed', 'visibility' => 'project', 'project' => 'WEB']);
    expect($d->fresh()->only(['name', 'project_id']))->toBe(['name' => 'Renamed', 'project_id' => $this->web->id]);
});
