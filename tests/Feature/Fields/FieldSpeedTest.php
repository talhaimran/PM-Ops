<?php

use App\Models\Issue;
use App\Models\IssueFieldValue;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\FieldValueService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use App\Support\FieldCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

// Step 11 cleanup B1 to B5: fewer queries and fewer rows read, counted (as FieldValueQueryCountTest), same output.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ws = $this->web->workspace;
    $this->issues = app(IssueService::class);
    foreach (range(1, 5) as $n) {
        app(CustomFieldService::class)->create($this->ws, $this->ann, ['name' => "Metric {$n}", 'type' => 'number', 'confirm' => true]);
    }
    $this->task = $this->ws->issueTypes()->where('key', 'task')->sole();
});

/** The queries (sql strings) $fn runs. */
function queriesOf(Closure $fn): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $fn();
    $log = array_column(DB::getQueryLog(), 'query');
    DB::disableQueryLog();

    return $log;
}

/** IssueFieldValue models hydrated while $fn runs. */
function hydratedValues(Closure $fn): int
{
    $n = 0;
    Event::listen('eloquent.retrieved: '.IssueFieldValue::class, function () use (&$n) {
        $n++;
    });
    $fn();

    return $n;
}

/** $count Tasks each holding a value in all 5 fields; the first $card fields show on cards. */
function filledTasks(int $count, int $card = 2): void
{
    $keys = test()->ws->customFields()->where('catalog', false)->orderBy('id')->pluck('key')->take(5);
    app(IssueTypeService::class)->setFields(test()->task, test()->ann, $keys->values()->map(fn ($k, $i) => ['field' => $k, 'on_card' => $i < $card])->all());
    foreach (range(1, $count) as $n) {
        test()->issues->create(test()->web, test()->ann, ['title' => "Issue {$n}", 'custom_fields' => $keys->mapWithKeys(fn ($k) => [$k => $n])->all()]);
    }
}

test('B1 definitions is one query, same shape: types without fields, order, archived fields left out', function () {
    $bug = $this->ws->issueTypes()->where('key', 'bug')->sole();
    app(IssueTypeService::class)->setFields($this->task, $this->ann, [['field' => 'metric_2', 'required' => true], ['field' => 'metric_1', 'on_card' => true], ['field' => 'metric_3']]);
    app(IssueTypeService::class)->setFields($bug, $this->ann, [['field' => 'severity', 'required' => true, 'default' => 'S2']]);
    app(CustomFieldService::class)->archive($this->ws->customFields()->where('key', 'metric_3')->sole(), $this->ann);

    $defs = null;
    $log = queriesOf(function () use (&$defs) {
        $defs = app(FieldValueService::class)->definitions($this->ws);
    });

    expect($log)->toHaveCount(1)
        ->and(array_keys($defs))->toBe($this->ws->issueTypes()->orderBy('id')->pluck('id')->all())
        ->and(collect($defs[$this->task->id]['fields'])->pluck('key')->all())->toBe(['metric_2', 'metric_1'])
        ->and($defs[$this->task->id]['fields'][0])->toBe(['key' => 'metric_2', 'name' => 'Metric 2', 'type' => 'number', 'help' => null, 'options' => [], 'catalog' => false,
            'fits_on_card' => true, 'takes_default' => true, 'required' => true, 'default' => null, 'on_card' => false])
        ->and($defs[$this->task->id]['fields'][1]['on_card'])->toBeTrue()
        ->and($defs[$bug->id]['fields'][0])->toMatchArray(['key' => 'severity', 'type' => 'select', 'required' => true, 'default' => 'S2', 'options' => ['S1', 'S2', 'S3', 'S4'], 'catalog' => true])
        ->and($defs[$this->task->id]['name'])->toBe('Task');
    // A type with no fields still has its entry.
    $empty = $this->ws->issueTypes()->where('key', 'epic')->sole();
    expect($defs[$empty->id]['fields'])->toBe([]);
});

test('B2 a web list and the CSV export read only the chosen columns values', function () {
    filledTasks(6);
    $list = hydratedValues(fn () => $this->actingAs($this->ann)->get(w('/projects/WEB/issues?columns=metric_1'))->assertOk());
    $search = hydratedValues(fn () => $this->actingAs($this->ann)->get(w('/search?project=WEB&columns=metric_1'))->assertOk());
    $export = hydratedValues(fn () => $this->actingAs($this->ann)->get(w('/issues/export.csv?project=WEB&columns=metric_1'))->streamedContent());
    $none = hydratedValues(fn () => $this->actingAs($this->ann)->get(w('/projects/WEB/issues'))->assertOk());

    expect($list)->toBe(6)->and($search)->toBe(6)->and($export)->toBe(6)->and($none)->toBe(0);
    // The chosen column still shows its values.
    $page = $this->actingAs($this->ann)->get(w('/projects/WEB/issues?columns=metric_1'))->viewData('page')['props']['issues']['data'];
    expect(collect($page)->pluck('custom_fields.metric_1')->all())->toEqual([6, 5, 4, 3, 2, 1]);
});

test('B2 the REST list still returns every value', function () {
    filledTasks(3);
    [, $token] = makeAgent($this->ann);
    $row = asToken($token)->getJson('/api/v1/projects/WEB/issues')->assertOk()->json('data.0.custom_fields');
    expect(array_keys($row))->toEqual(['metric_1', 'metric_2', 'metric_3', 'metric_4', 'metric_5']);
});

test('B3 the board reads only the on-card values', function () {
    filledTasks(6, card: 2);
    $read = hydratedValues(fn () => $this->actingAs($this->ann)->get(w('/projects/WEB'))->assertOk());

    expect($read)->toBe(12);
    $cards = collect($this->actingAs($this->ann)->get(w('/projects/WEB'))->viewData('page')['props']['board']['columns'])->flatMap(fn ($c) => $c['issues']);
    expect($cards)->toHaveCount(6)->and($cards->first()['card_fields'])->toHaveCount(2);
});

test('B4 cloning sub-tasks reads statuses, values and type fields once, not per child', function () {
    $keys = $this->ws->customFields()->where('catalog', false)->orderBy('id')->pluck('key')->take(5);
    $values = $keys->mapWithKeys(fn ($k) => [$k => 1])->all();
    $fields = $keys->map(fn ($k) => ['field' => $k])->all();
    foreach (['story', 'subtask'] as $type) {
        app(IssueTypeService::class)->setFields($this->ws->issueTypes()->where('key', $type)->sole(), $this->ann, $fields);
    }
    $counts = [];
    foreach ([2, 5] as $children) {
        $parent = $this->issues->create($this->web, $this->ann, ['title' => "Story {$children}", 'type' => 'story', 'custom_fields' => $values]);
        foreach (range(1, $children) as $n) {
            $this->issues->create($this->web, $this->ann, ['title' => "Child {$n}", 'type' => 'subtask', 'parent' => $parent->key, 'custom_fields' => $values]);
        }
        $log = queriesOf(fn () => $this->issues->clone($parent->fresh(), $this->ann, subtasks: true));
        // What copy() repeated per child: a values read, a type's bindings read (no lock: create() locks its own), and the project's
        // statuses, which create() is handed for a copy.
        $has = fn (string $re) => collect($log)->filter(fn ($q) => str_starts_with($q, 'select') && preg_match($re, $q) && ! str_contains($q, 'lock in share mode'))->count();
        $counts[$children] = [$has('/from `issue_field_values`|from `issue_type_fields`/'), $has('/from `statuses` inner join/')];
    }

    expect($counts[5])->toBe($counts[2]);
});

test('B5 a retype save reads the new type once', function () {
    $issue = $this->issues->create($this->web, $this->ann, ['title' => 'x']);
    $log = queriesOf(fn () => $this->issues->update($issue->fresh(), $this->ann, ['type' => 'bug', 'custom_fields' => ['severity' => 'S1'], 'confirm' => true, 'version' => $issue->version]));

    expect(collect($log)->filter(fn ($q) => preg_match('/from `issue_types` where `issue_types`\.`id` = \?/', $q))->count())->toBe(0)
        ->and(Issue::find($issue->id)->issueType->key)->toBe('bug');
});

test('B5 a field sort looks the field up once per list request', function () {
    filledTasks(2);
    $this->actingAs($this->ann)->get(w('/projects/WEB/issues'))->assertOk();
    $log = queriesOf(fn () => $this->actingAs($this->ann)->get(w('/projects/WEB/issues?sort=field.metric_1'))->assertOk());

    expect(collect($log)->filter(fn ($q) => preg_match('/from `custom_fields` where `workspace_id` = \? and `custom_fields`\.`archived_at` is null and `key` = \?/', $q))->count())->toBe(1);
});

// B6: tidies.
test('columns= with nine copies of one key counts as one column', function () {
    $key = $this->ws->customFields()->where('name', 'Metric 1')->value('key');
    $this->actingAs($this->ann)->get(w('/search?columns='.implode(',', array_fill(0, 9, $key))))->assertOk()->assertSessionDoesntHaveErrors();
    $this->actingAs($this->ann)->get(w('/search?columns='.implode(',', array_map(fn ($n) => "k{$n}", range(1, 9)))))->assertSessionHasErrors('columns');
});

test('the Add a field library lists catalog fields in catalog order and own fields last', function () {
    $keys = collect($this->actingAs($this->ann)->get(w('/settings/issue-types'))->assertOk()->viewData('page')['props']['library'])->pluck('key');
    $catalog = array_column(FieldCatalog::FIELDS, 'key');
    $own = $keys->reject(fn ($k) => in_array($k, $catalog))->values();
    expect($own)->not->toBeEmpty();
    expect($keys->take($keys->count() - $own->count())->values()->all())->toBe(array_values(array_intersect($catalog, $keys->all())));
    expect($keys->take(-$own->count())->values()->all())->toBe($own->all());
});

test('a filtered value load is never taken for a full one', function () {
    filledTasks(1);
    $issue = Issue::query()->get()->first();
    app(FieldValueService::class)->loadFor([$issue], [$this->ws->customFields()->where('key', 'metric_1')->sole()->id]);

    expect($issue->fieldValues)->toHaveCount(1)
        ->and(app(FieldValueService::class)->all($issue))->toHaveKeys(['metric_1', 'metric_2', 'metric_3', 'metric_4', 'metric_5'])
        ->and(app(FieldValueService::class)->input($issue))->toHaveCount(5);
});

test('present() after a filtered value load returns every value', function () {
    filledTasks(1);
    $issue = Issue::query()->get()->first();
    app(FieldValueService::class)->loadFor([$issue], [$this->ws->customFields()->where('key', 'metric_1')->sole()->id]);

    expect(array_keys(app(FieldValueService::class)->present($issue)))->toBe(['metric_1', 'metric_2', 'metric_3', 'metric_4', 'metric_5']);
});

test('a list looks its field columns up once', function () {
    filledTasks(2);
    $this->actingAs($this->ann)->get(w('/projects/WEB/issues'))->assertOk();
    $log = queriesOf(fn () => $this->actingAs($this->ann)->get(w('/projects/WEB/issues?columns=metric_1'))->assertOk());

    expect(collect($log)->filter(fn ($q) => preg_match('/from `custom_fields` where `workspace_id` = \? and `custom_fields`\.`archived_at` is null and `key` in/', $q))->count())->toBe(1);
});
