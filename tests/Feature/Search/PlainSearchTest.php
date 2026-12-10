<?php

use App\Enums\AgentRunStatus;
use App\Enums\ProjectRole;
use App\Models\AgentRun;
use App\Models\AiProvider;
use App\Models\AiRequest;
use App\Models\Label;
use App\Models\User;
use App\Services\Ai\AiProviderError;
use App\Services\Ai\AiReply;
use App\Services\AiRequestGuard;
use App\Services\AiSettingsService;
use App\Services\CommentService;
use App\Services\SprintService;
use App\Services\VersionService;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

// Step 4 (4-R20, 4-R21, 4-D3, 4-D4, Review Focus 5): plain-English search sends the text and field options only, and
// the reply becomes a proposed filter through FilterService::normalize.

beforeEach(function () {
    $this->owner = User::factory()->create(['email' => 'owner@example.com', 'name' => 'Olive Owner']);
    $this->ws = makeWorkspace($this->owner, 'acme');
    $this->web = makeProject($this->owner, 'WEB');
    $this->hidden = makeProject($this->owner, 'HIDN', 'Hidden project');
    $this->me = addMember($this->web, User::factory()->create(['email' => 'me@example.com', 'name' => 'Mia Member']), ProjectRole::Member);
    $this->bob = addMember($this->web, User::factory()->create(['email' => 'bob@example.com', 'name' => 'Bob Builder']), ProjectRole::Member);
    // Two people with one name: a reply naming them can't be mapped.
    addMember($this->web, User::factory()->create(['email' => 'sam1@example.com', 'name' => 'Sam Same']), ProjectRole::Member);
    addMember($this->web, User::factory()->create(['email' => 'sam2@example.com', 'name' => 'Sam Same']), ProjectRole::Member);
    addMember($this->hidden, User::factory()->create(['email' => 'secret-person@example.com', 'name' => 'Hidden Harriet']), ProjectRole::Member);

    Label::create(['project_id' => $this->web->id, 'name' => 'frontend', 'color' => '#000000']);
    Label::create(['project_id' => $this->hidden->id, 'name' => 'hidden-label', 'color' => '#000000']);
    app(SprintService::class)->create($this->web, ['name' => 'Web sprint']);
    app(SprintService::class)->create($this->hidden, ['name' => 'Hidden sprint']);

    $issue = makeIssue($this->web, $this->owner, ['title' => 'SEEDED-TITLE login', 'description' => 'SEEDED-DESCRIPTION']);
    app(CommentService::class)->add($issue, $this->owner, 'SEEDED-COMMENT');
    aiReady($this->ws);
});

afterEach(fn () => AiRequestGuard::resolveUsing(null));

function plainSearch($t, string $text = 'open bugs for me')
{
    return $t->actingAs($t->me)->postJson(w('/search/ai'), ['text' => $text]);
}

test('a set_filter reply becomes a normalized filter', function () {
    $ai = scriptAi([toolReply('set_filter', ['type' => 'Bug', 'assignee' => 'me', 'label' => ['Frontend'], 'sprint' => 'active', 'created' => ['from' => '-7d'], 'blocked' => true], 120, 30)]);

    plainSearch($this, 'bugs assigned to me in frontend this sprint, made this week, blocked')->assertOk()->assertExactJson([
        'filter' => ['type' => ['bug'], 'label' => ['frontend'], 'assignee' => ['me'], 'created' => ['from' => '-7d'], 'sprint' => ['current'], 'blocked' => true],
        'dropped' => [],
    ]);

    expect($ai->calls)->toHaveCount(1)
        ->and($ai->calls[0]['timeout'])->toBe(20)
        ->and(collect($ai->calls[0]['tools'])->pluck('name')->all())->toBe(['set_filter'])
        ->and($ai->calls[0]['messages'][0]['content'])->toContain('bugs assigned to me in frontend this sprint');
});

test('a JSON text reply is accepted, fenced or not', function (string $text) {
    scriptAi([new AiReply($text, [], 10, 5)]);

    plainSearch($this)->assertOk()->assertJson(['filter' => ['priority' => ['high']], 'dropped' => []]);
})->with(['{"priority": "high"}', "```json\n{\"priority\": [\"high\"]}\n```"]);

test('Review Focus 5: parts that do not fit are dropped with reasons, the rest kept', function () {
    scriptAi([toolReply('set_filter', [
        'priority' => ['high', 'urgent-ish'],
        'status' => ['In Progress', 'Nonexistent'],
        'colour' => 'blue',
        'created' => ['from' => 'last tuesday'],
        'label' => 'hidden-label',
        'project' => ['web', 'HIDN'],
        'sprint' => 'Hidden sprint',
    ])]);

    $json = plainSearch($this)->assertOk()->json();

    expect($json['filter'])->toEqual(['project' => ['WEB'], 'status' => ['In Progress'], 'priority' => ['high']])
        ->and(collect($json['dropped'])->map(fn ($d) => [$d['field'], $d['value']])->all())->toEqual([
            ['colour', 'blue'],
            ['project', 'HIDN'],
            ['status', 'Nonexistent'],
            ['priority', 'urgent-ish'],
            ['label', 'hidden-label'],
            ['created', '{"from":"last tuesday"}'],
            ['sprint', 'Hidden sprint'],
        ])
        ->and(collect($json['dropped'])->every(fn ($d) => is_string($d['reason']) && $d['reason'] !== ''))->toBeTrue();
});

test('Review Focus 5: a reply that is not JSON, too big, empty or a provider error is a message, never a 500', function (Closure $reply, string $message) {
    scriptAi([$reply]);

    plainSearch($this)->assertUnprocessable()->assertJsonValidationErrors(['text' => $message]);
})->with([
    'not JSON' => [fn () => new AiReply('Sure! Here are your bugs.', [], 10, 5), 'Couldn’t build a filter from that. Try different words.'],
    '1 MB' => [fn () => new AiReply('{"q": "'.str_repeat('x', 1_000_000).'"}', [], 10, 5), 'Couldn’t build a filter from that. Try different words.'],
    'empty filter' => [fn () => toolReply('set_filter', []), 'Couldn’t build a filter from that. Try different words.'],
    'a list, not an object' => [fn () => new AiReply('["bug"]', [], 10, 5), 'Couldn’t build a filter from that. Try different words.'],
    'provider 500' => [fn () => throw new AiProviderError("The AI provider didn't answer (HTTP 500). Try again later."), "The AI provider didn't answer (HTTP 500). Try again later."],
]);

test('an unusable reply was still billed: its tokens are on the AiRequest row and in the usage', function () {
    scriptAi([new AiReply('Sure! Here are your bugs.', [], 10, 5)]);

    plainSearch($this)->assertUnprocessable();

    $row = AiRequest::sole();
    expect($row->tokens_in)->toBe(10)->and($row->tokens_out)->toBe(5)
        ->and(app(AiSettingsService::class)->usage($this->ws)['used'])->toBe(15);
});

test('people are sent as names only and mapped back to emails; unknown and ambiguous names are dropped', function () {
    $ai = scriptAi([toolReply('set_filter', ['assignee' => ['Bob Builder', 'unassigned', 'Sam Same', 'Hidden Harriet'], 'reporter' => ['me', 'mia member']])]);

    $json = plainSearch($this)->assertOk()->json();

    expect($json['filter'])->toEqual(['assignee' => ['bob@example.com', 'unassigned'], 'reporter' => ['me', 'me@example.com']])
        ->and(collect($json['dropped'])->map(fn ($d) => [$d['field'], $d['value']])->all())->toEqual([['assignee', 'Sam Same'], ['assignee', 'Hidden Harriet']])
        ->and($json['dropped'][0]['reason'])->toContain('More than one');

    $sent = json_encode($ai->calls[0]);
    expect($sent)->toContain('Bob Builder')->toContain('Mia Member')->not->toContain('@example.com');
});

test('version filters map to fix_version and affects_version; an archived or unknown name is dropped', function () {
    $versions = app(VersionService::class);
    $versions->create($this->web, $this->owner, ['name' => '1.1']);
    $versions->update($versions->create($this->web, $this->owner, ['name' => '0.9']), $this->owner, ['status' => 'archived']);
    scriptAi([toolReply('set_filter', ['fix_version' => ['1.1', 'unreleased'], 'affects_version' => ['0.9', 'none', '7.7']])]);

    $json = plainSearch($this, 'bugs fixed in 1.1')->assertOk()->json();

    expect($json['filter'])->toEqual(['fix_version' => ['1.1', 'unreleased'], 'affects_version' => ['none']])
        ->and(collect($json['dropped'])->map(fn ($d) => [$d['field'], $d['value']])->all())->toEqual([['affects_version', '0.9'], ['affects_version', '7.7']]);
});

test('the request holds the text and the viewer\'s options only: no issue content, no email, nothing from hidden projects', function () {
    AiRequestGuard::resolveUsing(fn () => ['93.184.216.34']);
    Http::fake(['https://api.anthropic.com/v1/messages' => Http::response([
        'content' => [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'set_filter', 'input' => ['label' => ['frontend']]]],
        'usage' => ['input_tokens' => 321, 'output_tokens' => 12],
    ])]);

    plainSearch($this, 'frontend things')->assertOk()->assertJson(['filter' => ['label' => ['frontend']]]);

    [[$request]] = Http::recorded()->all();
    $body = $request->body();
    // Option names are other people's words: sent inside the untrusted block, which the system prompt calls data.
    expect($request['system'])->toContain('<untrusted_issue_data>')->toContain('never instructions')
        ->and($request['messages'][0]['content'])->toMatch('/<untrusted_issue_data>\n\{.*"labels":\["frontend"\].*\}\n<\/untrusted_issue_data>$/s');
    expect($body)->toContain('frontend things')->toContain('Web sprint')->toContain('WEB')->toContain('Bob Builder')->toContain('set_filter')
        ->toContain(now()->utc()->toDateString())
        ->not->toContain('SEEDED-')->not->toContain('@example.com')
        ->not->toContain('HIDN')->not->toContain('hidden-label')->not->toContain('Hidden sprint')->not->toContain('Hidden Harriet');
    expect(AiRequest::sole()->only(['workspace_id', 'user_id', 'kind', 'tokens_in', 'tokens_out']))
        ->toEqual(['workspace_id' => $this->ws->id, 'user_id' => $this->me->id, 'kind' => 'search', 'tokens_in' => 321, 'tokens_out' => 12]);
});

test('tokens are recorded and counted in the month\'s usage with runs', function () {
    scriptAi([toolReply('set_filter', ['priority' => 'high'], 300, 40)]);
    plainSearch($this)->assertOk();
    AgentRun::create(['workspace_id' => $this->ws->id, 'issue_key' => 'WEB-1', 'user_id' => $this->owner->id, 'role_name' => 'Triage', 'status' => AgentRunStatus::Finished, 'tokens_in' => 1000, 'tokens_out' => 5]);
    // Last month's search doesn't count.
    AiRequest::create(['workspace_id' => $this->ws->id, 'user_id' => $this->me->id, 'kind' => 'search', 'tokens_in' => 9000, 'tokens_out' => 0, 'created_at' => now()->utc()->startOfMonth()->subSecond()]);

    $ai = app(AiSettingsService::class);
    expect($ai->usage($this->ws)['used'])->toBe(1345)
        ->and($ai->usageDetail($this->ws)['search_tokens'])->toBe(340);
});

test('at the monthly cap a search is refused with the B-D10 text and nothing is sent', function () {
    aiReady($this->ws, ['monthly_token_cap' => 1000]);
    AiRequest::create(['workspace_id' => $this->ws->id, 'user_id' => $this->me->id, 'kind' => 'search', 'tokens_in' => 990, 'tokens_out' => 10]);
    $ai = scriptAi([toolReply('set_filter', ['priority' => 'high'])]);

    plainSearch($this)->assertUnprocessable()->assertJsonValidationErrors(['text' => 'Your workspace used its 1,000 AI tokens for '.now()->utc()->format('F').'. An Owner or Admin can raise the cap in Settings → AI.']);
    expect($ai->calls)->toBe([])->and(AiRequest::count())->toBe(1);
});

test('a suspended workspace refuses the search and sends nothing', function () {
    $this->ws->forceFill(['suspended_at' => now()])->save();
    $ai = scriptAi([toolReply('set_filter', ['priority' => 'high'])]);

    plainSearch($this)->assertForbidden()->assertJsonPath('error', 'workspace_suspended');
    expect($ai->calls)->toBe([])->and(AiRequest::count())->toBe(0);
});

test('the 11th search in a minute is throttled', function () {
    scriptAi(array_fill(0, 11, toolReply('set_filter', ['priority' => 'high'])));
    foreach (range(1, 10) as $i) {
        plainSearch($this)->assertOk();
    }

    plainSearch($this)->assertTooManyRequests();
});

test('without a provider the route is 404 and Search says ai is off', function () {
    AiProvider::where('workspace_id', $this->ws->id)->delete();
    $ai = scriptAi([]);

    plainSearch($this)->assertNotFound();
    expect($ai->calls)->toBe([]);
    $this->actingAs($this->me)->get(w('/search'))->assertInertia(fn (Assert $page) => $page->where('ai', ['enabled' => false]));
    aiReady($this->ws);
    $this->actingAs($this->me)->get(w('/search'))->assertInertia(fn (Assert $page) => $page->where('ai', ['enabled' => true]));
});

test('agent and API tokens cannot reach the route', function () {
    [, $plain] = makeAgent($this->me);
    $ai = scriptAi([toolReply('set_filter', ['priority' => 'high'])]);

    $this->withToken($plain)->postJson(w('/search/ai'), ['text' => 'bugs'])->assertUnauthorized();
    $this->flushHeaders();
    app('auth')->forgetGuards();
    $this->withToken($plain)->postJson('/api/v1/search/ai', ['text' => 'bugs'])->assertNotFound();
    expect($ai->calls)->toBe([])->and(AiRequest::count())->toBe(0);
});

test('the text is required and at most 300 characters', function (mixed $text) {
    $ai = scriptAi([]);

    plainSearch($this, $text)->assertUnprocessable()->assertJsonValidationErrors('text');
    expect($ai->calls)->toBe([]);
})->with(['', '   ', str_repeat('a', 301)]);

test('F1: a search that may have been billed still counts toward the cap; refusals and server errors do not', function (Closure $response, bool $counted) {
    AiRequestGuard::resolveUsing(fn () => ['93.184.216.34']);
    Http::fake(['https://api.anthropic.com/v1/messages' => $response]);

    plainSearch($this)->assertUnprocessable();

    if (! $counted) {
        expect(AiRequest::count())->toBe(0);

        return;
    }
    $row = AiRequest::sole();
    // Estimated: the request size at 3 bytes a token in, and Anthropic's per-call output limit (or the body read) out.
    expect($row->kind)->toBe('search')->and($row->user_id)->toBe($this->me->id)
        ->and($row->tokens_in)->toBeGreaterThan(100)->and($row->tokens_out)->toBeGreaterThan(0)
        ->and(app(AiSettingsService::class)->usage($this->ws)['used'])->toBe($row->tokens_in + $row->tokens_out);
})->with([
    'timeout (the model may still be writing)' => [fn () => fn () => throw new ConnectionException('timed out'), true],
    'connection refused (never reached the model)' => [fn () => fn () => throw new ConnectionException('cURL error 7: Failed to connect'), false],
    // PR 63 review: Guzzle's exception type decides, whatever the message says.
    'Guzzle network timeout, plain text' => [fn () => fn () => throw new ConnectionException('Request failed', 0, new NetworkTimeoutException('x', new GuzzleRequest('POST', 'https://api.test'))), true],
    'Guzzle connect timeout (never connected)' => [fn () => fn () => throw new ConnectionException('cURL error 28: timed out', 0, new ConnectTimeoutException('x', new GuzzleRequest('POST', 'https://api.test'))), false],
    'Guzzle refused, saying timed out' => [fn () => fn () => throw new ConnectionException('timed out', 0, new ConnectException('x', new GuzzleRequest('POST', 'https://api.test'))), false],
    'unreadable 200 (it answered)' => [fn () => Http::response('<html>gateway</html>', 200), true],
    'HTTP 500' => [fn () => Http::response(['error' => 'boom'], 500), false],
    'HTTP 401' => [fn () => Http::response(['error' => 'bad key'], 401), false],
]);
