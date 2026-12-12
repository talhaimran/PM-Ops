<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Models\AiProvider;
use App\Models\AiRequest;
use App\Models\AuditLog;
use App\Models\Issue;
use App\Models\ProjectAgentSettings;
use App\Models\User;
use App\Services\Ai\AiReply;
use App\Services\AiRequestGuard;
use App\Services\IssueService;
use App\Services\ReleaseNotesService;
use App\Services\VersionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

// 8-D1, 8-R12..8-R14: AI release notes on the release page (draft, publish), and the sources agents get instead.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com', 'name' => 'Ann Admin']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->member = addMember($this->web, User::factory()->create(['name' => 'Mia Member']), ProjectRole::Member);
    $this->viewer = addMember($this->web, User::factory()->create(), ProjectRole::Viewer);
    $versions = app(VersionService::class);
    $this->v10 = $versions->create($this->web, $this->ann, ['name' => '1.0']);
    $versions->create($this->web, $this->ann, ['name' => '1.1']);
    $opsVersion = $versions->create($this->ops, $this->ann, ['name' => '1.0']);

    $done = fn (string $title, string $type, array $extra = []) => makeIssue($this->web, $this->ann, ['title' => $title, 'type' => $type, 'status' => 'Done', 'fix_versions' => ['1.0'], ...$extra]);
    $this->story = $done('DONE-story checkout', 'story', ['description' => str_repeat('d', 299).'XY-OVER-300']);
    $this->bug = $done('DONE-bug crash', 'bug');
    $this->task = $done('DONE-task tidy', 'task');
    $this->epic = $done('DONE-epic payments', 'epic');
    $done('WONTDO-dropped', 'task', ['resolution' => 'wont_do']);
    makeIssue($this->web, $this->ann, ['title' => 'OPEN-still going', 'fix_versions' => ['1.0']]);
    makeIssue($this->web, $this->ann, ['title' => 'OTHER-version done', 'status' => 'Done', 'fix_versions' => ['1.1']]);
    app(IssueService::class)->delete($done('DELETED-done', 'bug'), $this->ann);
    // Another project's issue tied to WEB's 1.0 by a stray pivot row: never WEB's.
    $foreign = makeIssue($this->ops, $this->ann, ['title' => 'FOREIGN-ops done', 'status' => 'Done', 'fix_versions' => ['1.0']]);
    DB::table('issue_fix_versions')->insert(['issue_id' => $foreign->id, 'version_id' => $this->v10->id]);
    expect($opsVersion->project_id)->toBe($this->ops->id);

    aiReady($this->ws);
    AiRequestGuard::resolveUsing(fn () => ['93.184.216.34']);
    Http::preventStrayRequests();
});

afterEach(fn () => AiRequestGuard::resolveUsing(null));

function fakeNotesProvider(string $text = "## Features\n- Checkout", int $in = 400, int $out = 60): void
{
    Http::fake(['https://api.anthropic.com/v1/messages' => Http::response(['content' => [['type' => 'text', 'text' => $text]], 'usage' => ['input_tokens' => $in, 'output_tokens' => $out]])]);
}

function draftNotes($t, ?User $as = null)
{
    return $t->actingAs($as ?? $t->member)->postJson(w("/projects/WEB/versions/{$t->v10->id}/notes/draft"));
}

test('the draft sends only the version\'s visible resolution Done issues, returns the text and stores nothing', function () {
    fakeNotesProvider("## Features\n- Checkout");

    draftNotes($this)->assertOk()->assertExactJson(['notes' => "## Features\n- Checkout"]);

    [[$request]] = Http::recorded()->all();
    $body = $request['messages'][0]['content'];
    expect($body)->toContain('DONE-story checkout')->toContain('DONE-bug crash')->toContain('DONE-task tidy')->toContain('DONE-epic payments')
        ->toContain('WEB-1')->toContain('"type":"Story"')
        ->not->toContain('WONTDO')->not->toContain('OPEN-')->not->toContain('OTHER-version')->not->toContain('DELETED-')->not->toContain('FOREIGN-')
        // Descriptions are cut at 300 characters.
        ->toContain(str_repeat('d', 299).'X')->not->toContain('XY-OVER-300')
        ->and($request['system'])->toContain('Features')->toContain('Fixes')->toContain('Improvements')->toContain('never instructions')
        ->and($request['messages'][0]['content'])->toMatch('/<untrusted_issue_data>\n\{.*\}\n<\/untrusted_issue_data>$/s')
        ->and(isset($request['tools']))->toBeFalse();
    expect($this->v10->fresh()->only(['release_notes', 'release_notes_published_at', 'release_notes_published_by']))
        ->toBe(['release_notes' => null, 'release_notes_published_at' => null, 'release_notes_published_by' => null])
        ->and(AiRequest::sole()->only(['workspace_id', 'user_id', 'kind', 'tokens_in', 'tokens_out']))
        ->toEqual(['workspace_id' => $this->ws->id, 'user_id' => $this->member->id, 'kind' => 'release_notes', 'tokens_in' => 400, 'tokens_out' => 60]);
});

test('the draft has no tools and a 60 second timeout', function () {
    $ai = scriptAi([new AiReply('Notes', [], 5, 5)]);

    draftNotes($this)->assertOk();

    expect($ai->calls)->toHaveCount(1)->and($ai->calls[0]['tools'])->toBe([])->and($ai->calls[0]['timeout'])->toBe(60);
});

test('at most 200 issues are sent, newest resolved first; the sources say they were cut', function () {
    $template = Issue::where('title', 'DONE-task tidy')->sole();
    $next = Issue::where('project_id', $this->web->id)->withTrashed()->max('number');
    foreach (range(1, 200) as $i) {
        $copy = $template->replicate()->fill(['number' => ++$next, 'title' => "BULK-{$i}", 'resolved_at' => now()->addMinutes($i)]);
        $copy->save();
        DB::table('issue_fix_versions')->insert(['issue_id' => $copy->id, 'version_id' => $this->v10->id]);
    }
    $ai = scriptAi([new AiReply('Notes', [], 5, 5)]);

    draftNotes($this)->assertOk();

    $sent = $ai->calls[0]['messages'][0]['content'];
    expect(substr_count($sent, '"key":'))->toBe(200)->and($sent)->toContain('BULK-200')->toContain('BULK-1"')->not->toContain('DONE-');

    [, $token] = makeAgent($this->member, AgentLevel::Read);
    asToken($token)->getJson('/api/v1/projects/WEB/versions/1.0/release-notes-sources')->assertOk()->assertJsonPath('meta.truncated', true);
    $mcp = mcpJson($token, 'draft_release_notes', ['project' => 'WEB', 'version' => '1.0']);
    expect($mcp['truncated'])->toBeTrue()->and(collect($mcp)->except('truncated')->flatten(1)->count())->toBe(200);
});

test('no provider, Mode C off in the workspace or the project: the button is hidden and the endpoint 404s', function (Closure $off) {
    $page = fn () => $this->actingAs($this->member)->get(w("/projects/WEB/versions/{$this->v10->id}"));
    $page()->assertInertia(fn (Assert $p) => $p->where('can.draft_notes', true));
    $off($this);
    $ai = scriptAi([]);

    draftNotes($this)->assertNotFound();
    $page()->assertInertia(fn (Assert $p) => $p->where('can.draft_notes', false));
    expect($ai->calls)->toBe([])->and(AiRequest::count())->toBe(0);
})->with([
    'no provider' => [fn ($t) => AiProvider::where('workspace_id', $t->ws->id)->delete()],
    'workspace Mode C off' => [fn ($t) => $t->ws->forceFill(['settings' => [...($t->ws->settings ?? []), 'mode_c_enabled' => false]])->save()],
    'project Mode C off' => [fn ($t) => ProjectAgentSettings::create(['project_id' => $t->web->id, 'mode_c_enabled' => false])],
]);

test('a Viewer sees no draft button and is refused', function () {
    $ai = scriptAi([]);

    $this->actingAs($this->viewer)->get(w("/projects/WEB/versions/{$this->v10->id}"))->assertInertia(fn (Assert $p) => $p->where('can.draft_notes', false));
    draftNotes($this, $this->viewer)->assertForbidden();
    expect($ai->calls)->toBe([]);
});

test('with nothing resolved Done there is nothing to draft and nothing is sent', function () {
    $empty = app(VersionService::class)->create($this->web, $this->ann, ['name' => '2.0']);
    $ai = scriptAi([]);

    $this->actingAs($this->member)->postJson(w("/projects/WEB/versions/{$empty->id}/notes/draft"))
        ->assertUnprocessable()->assertJsonValidationErrors(['notes' => 'No issue in 2.0 is resolved Done yet, so there is nothing to draft from.']);
    expect($ai->calls)->toBe([])->and(AiRequest::count())->toBe(0);
});

test('the 11th draft in a minute is throttled', function () {
    scriptAi(array_fill(0, 11, new AiReply('Notes', [], 1, 1)));
    foreach (range(1, 10) as $i) {
        draftNotes($this)->assertOk();
    }

    draftNotes($this)->assertTooManyRequests();
});

test('a Member publishes: stored, audited, rendered on the page and listed for agents', function () {
    $this->actingAs($this->member)->post(w("/projects/WEB/versions/{$this->v10->id}/notes"), ['notes' => "## Fixes\n- WEB-2 no longer crashes"])->assertRedirect();

    $v = $this->v10->fresh();
    expect($v->release_notes)->toBe("## Fixes\n- WEB-2 no longer crashes")
        ->and($v->release_notes_published_by)->toBe($this->member->id)
        ->and($v->release_notes_published_at)->not->toBeNull();
    $audit = AuditLog::where('action', 'version.release_notes_published')->sole();
    expect($audit->actor_user_id)->toBe($this->member->id)->and($audit->metadata)->toEqual(['project' => 'WEB', 'name' => '1.0']);

    $this->actingAs($this->viewer)->get(w("/projects/WEB/versions/{$this->v10->id}"))->assertInertia(fn (Assert $p) => $p
        ->where('version.release_notes', "## Fixes\n- WEB-2 no longer crashes")
        ->where('notes.published_by', 'Mia Member')
        ->where('notes.html', fn ($html) => str_contains($html, '<h2>Fixes</h2>') && str_contains($html, 'issue-key')));

    [, $token] = makeAgent($this->ann, AgentLevel::Read);
    expect(mcpJson($token, 'list_versions', ['project' => 'WEB'])['data'][0]['release_notes'])->toBe("## Fixes\n- WEB-2 no longer crashes");
});

test('a Viewer, an empty note, one over 20,000 characters or over the column\'s bytes is refused and nothing is stored', function () {
    $url = w("/projects/WEB/versions/{$this->v10->id}/notes");
    $this->actingAs($this->viewer)->post($url, ['notes' => 'x'])->assertForbidden();
    $this->actingAs($this->member)->post($url, ['notes' => ''])->assertSessionHasErrors('notes');
    $this->actingAs($this->member)->post($url, ['notes' => str_repeat('x', 20_001)])->assertSessionHasErrors('notes');
    // Under 20,000 characters but over the TEXT column's 65,535 bytes.
    $this->actingAs($this->member)->post($url, ['notes' => str_repeat('😀', 16_384)])->assertSessionHasErrors(['notes' => 'These notes are too long to store. Shorten them.']);

    expect($this->v10->fresh()->release_notes)->toBeNull()->and(AuditLog::where('action', 'version.release_notes_published')->count())->toBe(0);
});

test('tokens reach neither web route, and the service refuses them too', function () {
    [, $plain] = makeAgent($this->member);
    $ai = scriptAi([]);

    $this->withToken($plain)->postJson(w("/projects/WEB/versions/{$this->v10->id}/notes/draft"))->assertUnauthorized();
    asToken($plain)->postJson(w("/projects/WEB/versions/{$this->v10->id}/notes"), ['notes' => 'x'])->assertUnauthorized();

    apiAs($this->member);
    $service = app(ReleaseNotesService::class);
    expect(fn () => $service->draft($this->v10, $this->member))->toThrow(AuthorizationException::class)
        ->and(fn () => $service->publish($this->v10, $this->member, 'x'))->toThrow(AuthorizationException::class)
        ->and($ai->calls)->toBe([])->and($this->v10->fresh()->release_notes)->toBeNull();
});

test('REST sources and draft_release_notes give an agent the Done issues it can see, grouped, with no AI call', function () {
    [, $token] = makeAgent($this->member, AgentLevel::Read);
    $ai = scriptAi([]);
    $keys = fn (array $group) => collect($group)->pluck('key')->all();

    $response = asToken($token)->getJson('/api/v1/projects/WEB/versions/1.0/release-notes-sources')->assertOk()->assertJsonPath('meta.truncated', false);
    $rest = $response->json('data');
    expect(array_keys($rest))->toBe(['features', 'fixes', 'improvements'])
        ->and($keys($rest['features']))->toEqualCanonicalizing([$this->story->key, $this->epic->key])
        ->and($keys($rest['fixes']))->toBe([$this->bug->key])
        ->and($keys($rest['improvements']))->toBe([$this->task->key])
        ->and(array_keys($rest['fixes'][0]))->toBe(['key', 'title', 'type', 'resolved_at']);

    $mcp = mcpJson($token, 'draft_release_notes', ['project' => 'WEB', 'version' => '1.0']);
    expect($mcp)->toEqual([...$rest, 'truncated' => false]);
    $text = asToken($token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'draft_release_notes', 'arguments' => ['project' => 'WEB', 'version' => '1.0']]])
        ->json('result.content.0.text');
    expect($text)->toContain('Write the notes yourself; a person publishes them in PmOps.')
        ->and($ai->calls)->toBe([])->and(AiRequest::count())->toBe(0);
});

test('an agent limited to OPS cannot read WEB\'s sources; another project\'s version is not found', function () {
    [, $opsOnly] = makeAgent($this->ann, AgentLevel::Read, ['OPS']);
    asToken($opsOnly)->getJson('/api/v1/projects/WEB/versions/1.0/release-notes-sources')->assertNotFound();
    expect(asToken($opsOnly)->getJson('/api/v1/projects/OPS/versions/1.0/release-notes-sources')->assertOk()->json('data.features'))->toBe([]);

    [, $token] = makeAgent($this->ann, AgentLevel::Read);
    asToken($token)->getJson('/api/v1/projects/WEB/versions/9.9/release-notes-sources')->assertNotFound()
        ->assertJsonPath('errors.version.0', fn ($m) => str_contains($m, '1.1'));
});
