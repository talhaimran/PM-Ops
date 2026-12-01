<?php

use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Enums\StatusCategory;
use App\Exceptions\PlanLimitReached;
use App\Models\AuditLog;
use App\Models\Project;
use App\Models\SavedFilter;
use App\Models\User;
use App\Services\Entitlements;
use App\Services\ProjectService;
use App\Services\StatusService;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

// Spec 7.15, 5-D6, 5-R7, 5-R8: built-in templates and "Copy setup from".

beforeEach(function () {
    Queue::fake();
    $this->owner = User::factory()->create();
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
});

/** Column name => [status names] and the project's label names. */
function setup_of(Project $p): array
{
    return [
        $p->columns()->with('statuses')->orderBy('position')->get()->mapWithKeys(fn ($c) => [$c->name => $c->statuses->pluck('name')->all()])->all(),
        $p->labels()->pluck('name')->all(),
    ];
}

test('each built-in makes its columns, statuses and labels (5-R7)', function (string $template, array $columns, array $labels) {
    $p = app(ProjectService::class)->create($this->owner, ['key' => 'NEW', 'name' => 'New', 'template' => $template]);

    [$cols, $names] = setup_of($p);
    sort($labels);
    expect($cols)->toEqual(array_combine($columns, array_map(fn ($c) => [$c], $columns)))->and($names)->toEqual($labels);
})->with([
    'scrum' => ['scrum', ['To Do', 'In Progress', 'In Review', 'Done'], ['bug', 'feature', 'tech-debt']],
    'kanban' => ['kanban', ['Backlog', 'Ready', 'In Progress', 'Done'], ['bug', 'feature']],
    'bugs' => ['bugs', ['Open', 'Triaged', 'In Progress', 'Fixed', 'Closed'], ['regression', 'crash', 'ui']],
]);

test('built-in statuses reuse a library status of the same name and category, with the right categories', function () {
    $p = app(ProjectService::class)->create($this->owner, ['key' => 'BUG', 'name' => 'Bugs', 'template' => 'bugs']);
    $byName = $p->statuses()->get()->keyBy('name');

    expect($byName['Open']->category)->toBe(StatusCategory::ToDo)
        ->and($byName['Triaged']->category)->toBe(StatusCategory::ToDo)
        ->and($byName['In Progress']->category)->toBe(StatusCategory::InProgress)
        ->and($byName['Fixed']->category)->toBe(StatusCategory::Done)
        ->and($byName['Closed']->category)->toBe(StatusCategory::Done)
        ->and($byName['In Progress']->id)->toBe($this->web->statuses()->get()->firstWhere('name', 'In Progress')->id);
});

test('no template keeps today\'s default setup', function () {
    $p = app(ProjectService::class)->create($this->owner, ['key' => 'DEF', 'name' => 'Default']);

    expect(setup_of($p))->toEqual([['To Do' => ['To Do'], 'In Progress' => ['In Progress'], 'In Review' => ['In Review'], 'Done' => ['Done']], []]);
});

test('copy_from copies columns in order with the same status ids, labels, instructions and Mode C, and nothing else', function () {
    $src = $this->web;
    $extra = app(StatusService::class)->create($this->ws, $this->owner, 'Blocked', StatusCategory::InProgress);
    $src->columns()->where('name', 'In Progress')->first()->statuses()->attach($extra->id, ['position' => 1]);
    $src->columns()->where('name', 'In Review')->update(['position' => 9]);
    $src->labels()->create(['name' => 'urgent', 'color' => '#ff0000']);
    app(ProjectService::class)->update($src, ['agent_instructions' => 'Be terse.', 'mode_c_enabled' => false]);
    $src->sprints()->forceCreate(['name' => 'S1', 'state' => 'planned']);
    SavedFilter::forceCreate(['workspace_id' => $this->ws->id, 'user_id' => $this->owner->id, 'project_id' => $src->id, 'name' => 'f', 'filter' => [], 'visibility' => 'private']);
    addMember($src, User::factory()->create(), ProjectRole::Member);

    $p = app(ProjectService::class)->create($this->owner, ['key' => 'CPY', 'name' => 'Copy', 'copy_from' => 'web']);

    $cols = fn (Project $x) => $x->columns()->with('statuses')->orderBy('position')->get()->map(fn ($c) => [$c->name, $c->statuses->pluck('id')->all()])->all();
    expect($cols($p))->toEqual($cols($src))
        ->and($p->columns()->orderBy('position')->pluck('position')->all())->toEqual([0, 1, 2, 3])
        ->and($p->labels()->first()->only(['name', 'color']))->toEqual(['name' => 'urgent', 'color' => '#ff0000'])
        ->and($p->agentSettings->instructions)->toBe('Be terse.')
        ->and($p->agentSettings->mode_c_enabled)->toBeFalse()
        ->and($p->issues()->count())->toBe(0)
        ->and($p->sprints()->count())->toBe(0)
        ->and($p->members()->pluck('users.id')->all())->toEqual([$this->owner->id])
        ->and(SavedFilter::where('project_id', $p->id)->count())->toBe(0);
});

test('copy_from accepts an archived source named by key', function () {
    app(ProjectService::class)->archive($this->web, $this->owner);

    $p = app(ProjectService::class)->create($this->owner, ['key' => 'CPY', 'name' => 'Copy', 'copy_from' => 'WEB']);

    expect($p->columns()->count())->toBe(4)->and($p->isWritable())->toBeTrue();
});

test('audit metadata names the template or the source (5-R8)', function () {
    app(ProjectService::class)->create($this->owner, ['key' => 'AAA', 'name' => 'A', 'template' => 'kanban']);
    app(ProjectService::class)->create($this->owner, ['key' => 'BBB', 'name' => 'B', 'copy_from' => 'WEB']);
    app(ProjectService::class)->create($this->owner, ['key' => 'CCC', 'name' => 'C']);

    $meta = fn ($k) => AuditLog::where('action', 'project.created')->latest('id')->get()->first(fn ($a) => ($a->metadata['name'] ?? null) === $k)->metadata;
    expect($meta('A'))->toEqual(['name' => 'A', 'template' => 'kanban'])
        ->and($meta('B'))->toEqual(['name' => 'B', 'copied_from' => 'WEB'])
        ->and($meta('C'))->toEqual(['name' => 'C']);
});

test('a source the creator cannot see is a 404 listing only visible projects', function () {
    $other = User::factory()->create();
    $hidden = makeProject($other, 'SECRET');
    $member = addMember($this->web, User::factory()->create(), ProjectRole::Member);

    try {
        app(ProjectService::class)->create($member, ['key' => 'CPY', 'name' => 'Copy', 'copy_from' => 'SECRET']);
        $this->fail('expected 404');
    } catch (ValidationException $e) {
        expect($e->status)->toBe(404)->and(json_encode($e->errors()))->toContain('WEB')->and(substr_count(json_encode($e->errors()), 'SECRET'))->toBe(1);
    }
    expect(Project::where('key', 'CPY')->exists())->toBeFalse();
});

test('a project of another workspace is a 404 through the web route', function () {
    $other = User::factory()->create();
    $b = makeWorkspace($other, 'beta');
    useWorkspace($b, $other);
    makeProject($other, 'BETA');
    useWorkspace($this->ws, $this->owner);

    $this->actingAs($this->owner)->postJson(w('/projects'), ['key' => 'CPY', 'name' => 'Copy', 'copy_from' => 'BETA'])->assertNotFound();
    expect(Project::where('key', 'CPY')->exists())->toBeFalse();
});

test('template and copy_from together is a 422; an unknown template too', function () {
    $this->actingAs($this->owner);
    $this->postJson(w('/projects'), ['key' => 'CPY', 'name' => 'Copy', 'template' => 'kanban', 'copy_from' => 'WEB'])->assertStatus(422);
    $this->postJson(w('/projects'), ['key' => 'CPY', 'name' => 'Copy', 'template' => 'nope'])->assertStatus(422);
    expect(fn () => app(ProjectService::class)->create($this->owner, ['key' => 'CPY', 'name' => 'Copy', 'template' => 'kanban', 'copy_from' => 'WEB']))->toThrow(ValidationException::class);
});

test('the web route creates from a template, and REST ignores the template field', function () {
    $this->actingAs($this->owner)->post(w('/projects'), ['key' => 'KAN', 'name' => 'Kan', 'template' => 'kanban'])->assertRedirect();
    expect(Project::where('key', 'KAN')->first()->columns()->pluck('name')->all())->toEqual(['Backlog', 'Ready', 'In Progress', 'Done']);

    $this->postJson('/api/v1/projects', ['key' => 'API', 'name' => 'Api', 'template' => 'kanban'])->assertCreated();
    expect(Project::where('key', 'API')->first()->columns()->pluck('name')->all())->toEqual(['To Do', 'In Progress', 'In Review', 'Done']);
});

test('a template or copy create still hits the project plan limit', function () {
    app(Entitlements::class)->set($this->ws, Entitlement::Projects, 1, 'override');

    expect(fn () => app(ProjectService::class)->create($this->owner, ['key' => 'AAA', 'name' => 'A', 'template' => 'scrum']))->toThrow(PlanLimitReached::class)
        ->and(fn () => app(ProjectService::class)->create($this->owner, ['key' => 'BBB', 'name' => 'B', 'copy_from' => 'WEB']))->toThrow(PlanLimitReached::class);
});

test('the create page offers the non-archived projects to copy from', function () {
    $old = makeProject($this->owner, 'OLD');
    app(ProjectService::class)->archive($old, $this->owner);

    $this->actingAs($this->owner)->get(w('/projects'))->assertInertia(fn ($page) => $page->where('copyable', fn ($c) => collect($c)->pluck('key')->all() === ['WEB']));
});
