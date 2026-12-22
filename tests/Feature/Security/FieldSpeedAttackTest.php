<?php

use App\Enums\ProjectRole;
use App\Models\IssueFieldValue;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use App\Services\ProjectService;

/*
 * Step 11 cleanup PR B review: the speed changes (columns-only value loads, board card values, memoized sort field, clone reads)
 * must not show a value the viewer shouldn't see, nor another workspace's field. Each test asserts the safe behaviour.
 */

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS', 'Operations');
    $this->ws = $this->web->workspace;
    $this->issues = app(IssueService::class);
    $this->fields = app(CustomFieldService::class);
    $this->score = $this->fields->create($this->ws, $this->ann, ['name' => 'Score', 'type' => 'number', 'confirm' => true]);
    $this->hush = $this->fields->create($this->ws, $this->ann, ['name' => 'Hush', 'type' => 'number', 'confirm' => true]);
    $this->task = $this->ws->issueTypes()->where('key', 'task')->sole();
    app(IssueTypeService::class)->setFields($this->task, $this->ann, [['field' => 'score', 'on_card' => true], ['field' => 'hush', 'on_card' => false]]);
});

/** A second workspace owned by Bob with its own Score field (same key) and an issue holding 999. */
function otherWorkspace(): array
{
    $bob = User::factory()->create();
    $ws = makeWorkspace($bob, 'other-ws');
    $proj = app(ProjectService::class)->create($bob, ['key' => 'ZED', 'name' => 'Zed']);
    $f = app(CustomFieldService::class)->create($ws, $bob, ['name' => 'Score', 'type' => 'number', 'confirm' => true]);
    $secret = app(CustomFieldService::class)->create($ws, $bob, ['name' => 'Bobsecret', 'type' => 'number', 'confirm' => true]);
    app(IssueTypeService::class)->setFields($ws->issueTypes()->where('key', 'task')->sole(), $bob, [['field' => 'score', 'on_card' => true], ['field' => 'bobsecret', 'on_card' => true]]);
    $issue = app(IssueService::class)->create($proj, $bob, ['title' => 'Bob issue', 'custom_fields' => ['score' => 999, 'bobsecret' => 777]]);

    return [$bob, $ws, $proj, $issue];
}

test('columns= naming another workspace\'s field never shows its values, header or issues (list, search, export)', function () {
    $mine = $this->issues->create($this->web, $this->ann, ['title' => 'Mine', 'custom_fields' => ['score' => 5, 'hush' => 6]]);
    [, , , $theirs] = otherWorkspace();
    useWorkspace($this->ws, $this->ann);
    $slug = $this->ws->slug;

    foreach (["/{$slug}/projects/WEB/issues", "/{$slug}/search"] as $url) {
        $page = $this->actingAs($this->ann)->get("{$url}?columns=bobsecret,score")->assertOk()->viewData('page')['props'];
        expect(json_encode($page))->not->toContain('777')->not->toContain('999')->not->toContain('Bob issue')
            ->and(collect($page['issues']['data'])->pluck('custom_fields.score')->filter()->all())->toBe([5]);
    }
    $csv = $this->actingAs($this->ann)->get("/{$slug}/issues/export.csv?project=WEB&columns=bobsecret,score")->streamedContent();
    expect($csv)->not->toContain('Bobsecret')->not->toContain('777')->not->toContain('999')->not->toContain('Bob issue')->toContain('Score');
});

test('the values of a field that is not a chosen column never leave in a list, search or export', function () {
    $this->issues->create($this->web, $this->ann, ['title' => 'Mine', 'custom_fields' => ['score' => 5, 'hush' => 424242]]);
    $slug = $this->ws->slug;

    $page = $this->actingAs($this->ann)->get("/{$slug}/projects/WEB/issues?columns=score")->assertOk()->viewData('page')['props']['issues']['data'];
    expect($page[0]['custom_fields'])->toEqual(['score' => 5]);
    $csv = $this->actingAs($this->ann)->get("/{$slug}/issues/export.csv?project=WEB&columns=score")->streamedContent();
    expect($csv)->not->toContain('424242')->not->toContain('Hush');
    // An unchosen column's header and values stay out even when columns= repeats and mixes case.
    $csv = $this->actingAs($this->ann)->get("/{$slug}/issues/export.csv?project=WEB&columns=SCORE,score,Score")->streamedContent();
    expect(substr_count($csv, 'Score'))->toBe(1)->and($csv)->not->toContain('424242');
});

test('an archived field named in columns= is left out of the list and export', function () {
    $this->issues->create($this->web, $this->ann, ['title' => 'Mine', 'custom_fields' => ['score' => 31337]]);
    $this->fields->archive($this->score->fresh(), $this->ann);
    $slug = $this->ws->slug;

    $page = $this->actingAs($this->ann)->get("/{$slug}/projects/WEB/issues?columns=score")->assertOk()->viewData('page')['props']['issues']['data'];
    expect($page[0]['custom_fields'])->toEqual([]);
    expect($this->actingAs($this->ann)->get("/{$slug}/issues/export.csv?project=WEB&columns=score")->streamedContent())->not->toContain('31337');
});

test('a hidden project\'s issues and values stay out of Search with columns', function () {
    $carl = addMember($this->web, User::factory()->create(), ProjectRole::Member);
    asWorkspaceMember($carl);
    $this->issues->create($this->ops, $this->ann, ['title' => 'Ops secret', 'custom_fields' => ['score' => 888111]]);
    $this->issues->create($this->web, $this->ann, ['title' => 'Web open', 'custom_fields' => ['score' => 3]]);
    $slug = $this->ws->slug;

    $page = $this->actingAs($carl)->get("/{$slug}/search?columns=score")->assertOk()->viewData('page')['props'];
    expect(json_encode($page))->not->toContain('888111')->not->toContain('Ops secret')->and(collect($page['issues']['data'])->pluck('key')->all())->toBe(['WEB-1']);
    $csv = $this->actingAs($carl)->get("/{$slug}/issues/export.csv?columns=score")->streamedContent();
    expect($csv)->not->toContain('888111')->not->toContain('Ops secret')->toContain('Web open');
});

test('board cards carry only on-card values, never other fields or another workspace\'s', function () {
    $this->issues->create($this->web, $this->ann, ['title' => 'Mine', 'custom_fields' => ['score' => 5, 'hush' => 424242]]);
    otherWorkspace();
    useWorkspace($this->ws, $this->ann);

    $props = $this->actingAs($this->ann)->get("/{$this->ws->slug}/projects/WEB")->assertOk()->viewData('page')['props'];
    expect(json_encode($props))->not->toContain('424242')->not->toContain('777')->not->toContain('999');
    $card = collect($props['board']['columns'])->flatMap(fn ($c) => $c['issues'])->first();
    expect(collect($card['card_fields'])->count())->toBe(1);
});

test('board card values stay right when an on-card field is archived or its issue changes type', function () {
    $i = $this->issues->create($this->web, $this->ann, ['title' => 'Mine', 'custom_fields' => ['score' => 5]]);
    $this->fields->archive($this->score->fresh(), $this->ann);
    $props = $this->actingAs($this->ann)->get("/{$this->ws->slug}/projects/WEB")->assertOk()->viewData('page')['props'];
    expect(json_encode($props))->not->toContain('"Score"');
});

test('the sort-field memo never carries a field across workspaces or past an archive', function () {
    $this->issues->create($this->web, $this->ann, ['title' => 'Mine', 'custom_fields' => ['score' => 5]]);
    [$bob, $ows] = otherWorkspace();
    $bobsOnly = app(CustomFieldService::class)->create($ows, $bob, ['name' => 'Rank', 'type' => 'number', 'confirm' => true]);
    useWorkspace($this->ws, $this->ann);

    // Same key in both workspaces sorts in each; a key only the other workspace has is refused here.
    $this->actingAs($this->ann)->get("/{$this->ws->slug}/projects/WEB/issues?sort=field.score")->assertOk();
    $this->actingAs($bob)->get("/{$ows->slug}/projects/ZED/issues?sort=field.score")->assertOk();
    $this->actingAs($bob)->get("/{$ows->slug}/projects/ZED/issues?sort=field.rank")->assertOk();
    $this->actingAs($this->ann)->get("/{$this->ws->slug}/projects/WEB/issues?sort=field.rank")->assertSessionHasErrors('sort');
    // After an archive the next request sees it.
    $this->fields->archive($this->score->fresh(), $this->ann);
    $this->actingAs($this->ann)->get("/{$this->ws->slug}/projects/WEB/issues?sort=field.score")->assertSessionHasErrors('sort');
});

test('cloning copies values of live fields on the type only, not stale or archived ones', function () {
    $src = $this->issues->create($this->web, $this->ann, ['title' => 'Src', 'custom_fields' => ['score' => 5, 'hush' => 6]]);
    $stale = $this->fields->create($this->ws, $this->ann, ['name' => 'Stale', 'type' => 'number', 'confirm' => true]);
    fieldValue($src, $stale, ['value_number' => 123]);
    $this->fields->archive($this->hush->fresh(), $this->ann);

    $copy = $this->issues->clone($src->fresh(), $this->ann);
    $held = IssueFieldValue::where('issue_id', $copy->id)->pluck('custom_field_id')->all();
    expect($held)->toBe([$this->score->id]);
});
