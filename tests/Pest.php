<?php

use App\Enums\AgentLevel;
use App\Enums\ProjectRole;
use App\Enums\WorkspaceRole;
use App\Jobs\RunAgent;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\AiProvider;
use App\Models\CustomField;
use App\Models\GithubConnection;
use App\Models\Issue;
use App\Models\Project;
use App\Models\Sprint;
use App\Models\User;
use App\Models\Webhook;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Services\AgentRunService;
use App\Services\AgentService;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiReply;
use App\Services\CurrentWorkspace;
use App\Services\InvitationService;
use App\Services\IssueService;
use App\Services\ProjectService;
use App\Services\SprintService;
use App\Services\TwoFactorService;
use App\Services\WebhookService;
use App\Services\WorkspaceService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

// Project and workspace deletes remove attachment folders by id; ids start at 1 like a dev install's, so never the real disk.
// Temp files the test made (thumbnails, export zips) are removed after it; ones that were already there (a dev server's) stay.
pest()->beforeEach(function () {
    Storage::fake('attachments');
    $this->pmTempBefore = pmTempFiles();
})
    ->afterEach(fn () => array_map('unlink', array_diff(pmTempFiles(), $this->pmTempBefore ?? [])))
    ->in('Feature');

function pmTempFiles(): array
{
    return glob(sys_get_temp_dir().'/pm-{thumb,export}*', GLOB_BRACE) ?: [];
}

// Tests that spawn real processes need committed rows, so they truncate instead of using transactions.
pest()->extend(TestCase::class)
    ->use(DatabaseTruncation::class)
    ->in('Integration');

// Migration tests leave the schema at the point they test; every Integration test starts from the latest one, and ends
// there too: the next test's truncation (in setUp, before beforeEach) reads every table of the latest schema.
pest()->beforeEach(fn () => Artisan::call('migrate', ['--force' => true]))->in('Integration');
pest()->afterEach(fn () => Artisan::call('migrate', ['--force' => true]))->in('Integration');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/** A workspace owned by $owner, made current for service calls and for the owner's web requests. */
function makeWorkspace(User $owner, string $slug): Workspace
{
    // Only Cloud allows a second workspace.
    if (Workspace::exists()) {
        config(['pm.edition' => 'cloud']);
    }

    $workspace = app(WorkspaceService::class)->create($owner, ucfirst($slug), $slug);
    // Tests run unlimited unless they set a limit; D6's Cloud defaults are tested in EntitlementEnforcementTest.
    $workspace->entitlements()->delete();

    return useWorkspace($workspace, $owner);
}

function useWorkspace(Workspace $workspace, ?User $user = null): Workspace
{
    app(CurrentWorkspace::class)->set($workspace);
    $user?->forceFill(['current_workspace_id' => $workspace->id])->save();

    return $workspace;
}

/**
 * Puts $user in the test's workspace, like a migrated install where everyone shares one: the current workspace
 * if one is set ($user joins as Member), else a new one $user owns.
 */
function joinWorkspace(User $user): Workspace
{
    $current = app(CurrentWorkspace::class);
    if (! $current->id()) {
        return makeWorkspace($user, 'ws-'.$user->id);
    }

    $workspace = $current->get();
    if (! $user->workspaceRole($workspace)) {
        $workspace->addMember($user, WorkspaceRole::Member);
    }
    if (! $user->current_workspace_id) {
        $user->forceFill(['current_workspace_id' => $workspace->id])->save();
    }

    return $workspace;
}

/** Makes $user a plain Member of the current workspace: they see only their own projects (Owners and Admins see all, spec 7.0b). */
function asWorkspaceMember(User $user): User
{
    app(CurrentWorkspace::class)->get()->members()->updateExistingPivot($user->id, ['role' => WorkspaceRole::Member->value]);

    return $user;
}

/** Creates the project in the current workspace (making one on first use), with $admin as its Admin. */
function makeProject(User $admin, string $key = 'WEB', string $name = 'Website'): Project
{
    joinWorkspace($admin);

    return app(ProjectService::class)->create($admin, ['key' => $key, 'name' => $name]);
}

function addMember(Project $project, User $user, ProjectRole $role): User
{
    if (! $user->workspaceRole($project->workspace)) {
        $project->workspace->addMember($user, WorkspaceRole::Member);
    }
    if (! $user->current_workspace_id) {
        $user->forceFill(['current_workspace_id' => $project->workspace_id])->save();
    }
    $project->members()->attach($user, ['role' => $role->value, 'direct_role' => $role->value]);

    return $user;
}

/** A pending invitation to $project, as a project admin sends it. */
function makeInvitation(Project $project, User $inviter, string $email, string $role): WorkspaceInvitation
{
    return app(InvitationService::class)->invite($project->workspace, $inviter, $email, WorkspaceRole::Member, $project, ProjectRole::from($role));
}

/** E10: a web path inside the test's workspace, e.g. w('/projects/WEB') → '/ws-1/projects/WEB'. */
function w(string $path): string
{
    $current = app(CurrentWorkspace::class);

    return '/'.($current->id() ? $current->get() : Workspace::orderBy('id')->firstOrFail())->slug.$path;
}

/** A fixture issue, made by $reporter as a person even after apiAs($reporter) (agents can't create in Done, A-L6). */
function makeIssue(Project $project, User $reporter, array $data = []): Issue
{
    return app(IssueService::class)->create($project, (clone $reporter)->withAccessToken(null), ['title' => 'Issue', ...$data]);
}

/** A webhook on $project saved by $admin through the service (every event unless $data says otherwise). @return array{webhook: Webhook, secret: string} */
function makeWebhook(Project $project, User $admin, array $data = []): array
{
    return app(WebhookService::class)->create($project, $admin, ['url' => 'https://hooks.example.com/pm', 'events' => Webhook::EVENTS, ...$data]);
}

/** A GitHub connection on $project made directly (no verify call); its secret is 'gh-secret-{project id}'. */
function makeGithubConnection(Project $project, string $repo = 'acme/web'): GithubConnection
{
    return GithubConnection::create([
        'project_id' => $project->id, 'repo' => $repo, 'hook_id' => (string) Str::uuid(),
        'token' => 'github_pat_test_token_'.$project->id, 'webhook_secret' => 'gh-secret-'.$project->id,
    ]);
}

/** A GitHub delivery to $connection's URL, signed with its secret (or $secret); $payload gets repository.full_name unless it's a string. */
function githubPost(GithubConnection $connection, string $event, array|string $payload = [], array $server = [], ?string $secret = null)
{
    $raw = is_string($payload) ? $payload : json_encode(['repository' => ['full_name' => $connection->repo], ...$payload]);

    return test()->call('POST', "/github/webhook/{$connection->hook_id}", [], [], [], [
        'CONTENT_TYPE' => 'application/json', 'HTTP_X_GITHUB_EVENT' => $event, 'HTTP_X_GITHUB_DELIVERY' => (string) Str::uuid(),
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $raw, $secret ?? $connection->webhook_secret), ...$server,
    ], $raw);
}

/**
 * An agent of $owner in the current workspace (made through AgentService, so audited like a real one).
 *
 * @param  list<string>  $projects  project keys; empty = all of the owner's
 * @return array{0: Agent, 1: string} the agent and its plain token
 */
function makeAgent(User $owner, AgentLevel $level = AgentLevel::Delete, array $projects = [], ?string $name = null): array
{
    return app(AgentService::class)->create($owner, ['name' => $name ?? 'agent '.(Agent::max('id') + 1), 'level' => $level->value, 'projects' => $projects]);
}

/** Authenticate as a new agent of $user (Delete level by default: everything $user's role allows). */
function apiAs(User $user, AgentLevel $level = AgentLevel::Delete, array $projects = []): User
{
    if (! $user->workspaces()->exists()) {
        joinWorkspace($user);
    }
    [$agent] = makeAgent($user, $level, $projects);
    $user->withAccessToken($agent->token()->sole());
    app('auth')->guard('sanctum')->setUser($user);
    app('auth')->shouldUse('sanctum');

    return $user;
}

/**
 * Authenticate as $user with no token, like a first-party session call to the API: what people (not agents) may do
 * on REST and MCP, e.g. project settings (A-D2).
 */
function apiAsPerson(User $user): User
{
    if (! $user->workspaces()->exists()) {
        joinWorkspace($user);
    }
    $user->withAccessToken(null);
    app('auth')->guard('sanctum')->setUser($user);
    app('auth')->shouldUse('sanctum');

    return $user;
}

/** A fresh request with only $token as credentials: withHeader/withToken persist and Sanctum caches the user within a test. */
function asToken(string $token, array $headers = [])
{
    test()->flushHeaders();
    app('auth')->forgetGuards();

    return test()->withToken($token)->withHeaders($headers);
}

/** Calls an MCP tool over HTTP as $token's agent; returns the JSON part of its text (after the summary line). */
function mcpJson(string $token, string $tool, array $arguments = []): array
{
    $text = asToken($token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]])
        ->assertOk()->json('result.content.0.text');

    return json_decode(substr($text, strpos($text, "\n\n") + 2), true, flags: JSON_THROW_ON_ERROR) ?? [];
}

/** The current code for $user's secret. Fortify refuses a code twice in its window, so tests clear its cache between uses. */
function otp(User $user): string
{
    return (new Google2FA)->getCurrentOtp(Fortify::currentEncrypter()->decrypt($user->fresh()->two_factor_secret));
}

/** @return list<string> the recovery codes */
function enableTwoFactor(User $user): array
{
    app(TwoFactorService::class)->enable($user);
    $codes = app(TwoFactorService::class)->confirm($user->fresh(), otp($user));
    Cache::flush();

    return $codes;
}

/** A redirect URI the default PM_MCP_REDIRECT_DOMAINS allows (claude.ai's connector callback). */
const OAUTH_REDIRECT = 'https://claude.ai/api/mcp/auth_callback';

/** Registers an MCP client through laravel/mcp's dynamic client registration, as Claude Desktop does; returns its id. */
function oauthClient(string $name = 'Claude Desktop', string $redirect = OAUTH_REDIRECT): string
{
    return test()->postJson('/oauth/register', ['client_name' => $name, 'redirect_uris' => [$redirect]])->assertCreated()->json('client_id');
}

/** @return array{0: string, 1: string} a PKCE verifier and its S256 challenge */
function pkce(): array
{
    $verifier = Str::random(64);

    return [$verifier, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
}

/** The authorization request a client sends, with S256 PKCE unless $query overrides it. */
function oauthAuthorizeUrl(string $clientId, string $challenge, array $query = []): string
{
    return '/oauth/authorize?'.http_build_query([
        'client_id' => $clientId, 'redirect_uri' => OAUTH_REDIRECT, 'response_type' => 'code',
        'scope' => 'mcp:use', 'state' => 'state-123', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256', ...$query,
    ]);
}

/** $user opens the consent screen for $clientId and approves it as $agent (an agent id or 'new'); returns the code. */
function oauthCode(User $user, string $clientId, int|string $agent, string $challenge): string
{
    $authToken = test()->actingAs($user)->get(oauthAuthorizeUrl($clientId, $challenge))->assertOk()->viewData('page')['props']['authToken'];
    $location = test()->post('/oauth/authorize', ['auth_token' => $authToken, 'agent' => $agent])->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    return $query['code'];
}

/** The token endpoint's answer to exchanging $code. */
function oauthExchange(string $clientId, string $code, string $verifier)
{
    test()->flushHeaders();
    app('auth')->forgetGuards();

    return test()->postJson('/oauth/token', [
        'grant_type' => 'authorization_code', 'client_id' => $clientId, 'redirect_uri' => OAUTH_REDIRECT,
        'code_verifier' => $verifier, 'code' => $code,
    ]);
}

/**
 * The whole flow: register a client, consent as $user choosing $agent, exchange the code.
 *
 * @return array{access_token: string, refresh_token: string, client_id: string}
 */
function oauthConnect(User $user, int|string $agent, string $clientName = 'Claude Desktop'): array
{
    $clientId = oauthClient($clientName);
    [$verifier, $challenge] = pkce();
    $tokens = oauthExchange($clientId, oauthCode($user, $clientId, $agent, $challenge), $verifier)->assertOk()->json();

    return [...$tokens, 'client_id' => $clientId];
}

/** Channel auth runs on the Reverb broadcaster (phpunit.xml sets the null one, which checks nothing); the channels are registered again on it. */
function useReverbForChannelAuth(): void
{
    config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.key' => 'test-key', 'broadcasting.connections.reverb.secret' => 'test-secret', 'broadcasting.connections.reverb.app_id' => '1']);
    Broadcast::forgetDrivers();
    require base_path('routes/channels.php');
}

/** $user's session asks to subscribe to the private $channel (the name without "private-"). */
function channelAuth(User $user, string $channel)
{
    test()->flushHeaders();
    app('auth')->forgetGuards();

    return test()->actingAs($user)->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => "private-{$channel}"]);
}

/** The service token tests enable the internal admin API with (3-R18). */
const INTERNAL_TOKEN = 'internal-test-token';

/** A call to the internal admin API with $token; writes carry a fresh Idempotency-Key unless $key is given ('' sends none). */
function internalApi(string $method, string $uri, array $data = [], ?string $key = null, string $token = INTERNAL_TOKEN)
{
    test()->flushHeaders();
    app('auth')->forgetGuards();
    $headers = $token === '' ? [] : ['Authorization' => "Bearer {$token}"];
    if ($method !== 'GET' && $key !== '') {
        $headers['Idempotency-Key'] = $key ?? (string) Str::uuid();
    }

    return test()->withHeaders($headers)->json($method, '/internal/v1/'.$uri, $data);
}

/** Step B: a usable AI provider for $workspace (Anthropic, a stored test key), so Mode C can run. */
function aiReady(Workspace $workspace, array $attributes = []): AiProvider
{
    return AiProvider::updateOrCreate(['workspace_id' => $workspace->id], ['provider' => 'anthropic', 'model' => 'test-model', 'key' => 'sk-RUN-SECRET', ...$attributes]);
}

/**
 * Step B: binds a scripted AiClient. Each chat() takes the next item: an AiReply, or a Closure returning one (to act
 * mid-run). The script running out ends the run with "Done.". `calls` keeps what each chat() was sent.
 */
function scriptAi(array $script): AiClient
{
    $fake = new class($script) extends AiClient
    {
        public array $calls = [];

        public function __construct(public array $script) {}

        public function chat(Workspace $workspace, string $system, array $messages, array $tools, int $timeout): AiReply
        {
            $this->calls[] = compact('system', 'messages', 'tools', 'timeout');
            $next = array_shift($this->script) ?? new AiReply('Done.', [], 1, 1);

            return $next instanceof Closure ? $next() : $next;
        }
    };
    app()->instance(AiClient::class, $fake);

    return $fake;
}

/** A provider reply asking for one tool call. */
function toolReply(string $name, array $args, int $in = 100, int $out = 20, ?string $id = null): AiReply
{
    return new AiReply(null, [['id' => $id ?? 'call_'.Str::random(6), 'name' => $name, 'args' => $args]], $in, $out);
}

/** Runs a queued agent run's job now, as the worker would, and returns the run as stored. */
function runAgentNow(AgentRun $run): AgentRun
{
    (new RunAgent($run->id, (int) Workspace::findOrFail($run->workspace_id)->setting('run_timeout_seconds')))->handle(app(AgentRunService::class));

    return $run->fresh();
}

/** Step 6: an image made by GD, as bytes: jpeg, png (with alpha), gif, webp or bmp; one colour per half, so rotation shows. */
function imageBytes(string $type, int $width = 40, int $height = 20): string
{
    $img = imagecreatetruecolor($width, $height);
    imagealphablending($img, false);
    imagesavealpha($img, true);
    imagefilledrectangle($img, 0, 0, intdiv($width, 2), $height, imagecolorallocatealpha($img, 200, 30, 30, 0));
    imagefilledrectangle($img, intdiv($width, 2) + 1, 0, $width, $height, imagecolorallocatealpha($img, 30, 30, 200, 60));
    ob_start();
    match ($type) {
        'jpeg' => imagejpeg($img), 'png' => imagepng($img), 'gif' => imagegif($img), 'webp' => imagewebp($img), 'bmp' => imagebmp($img),
    };

    return ob_get_clean();
}

/**
 * The download read back: `export.json` as sent and every other entry by name. Sending the response removes its temp file,
 * so the bytes go through a copy.
 *
 * @return array{json: string, files: array<string, string>}
 */
function exportZip($response): array
{
    $response->assertOk();
    $path = $response->baseResponse->getFile()->getPathname();
    ob_start();
    $response->baseResponse->sendContent();
    $bytes = ob_get_clean();
    expect(file_exists($path))->toBeFalse();

    $copy = tempnam(sys_get_temp_dir(), 'pm-test');
    file_put_contents($copy, $bytes);
    $zip = new ZipArchive;
    expect($zip->open($copy))->toBeTrue();
    $files = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $files[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
    }
    $zip->close();
    unlink($copy);
    $json = $files['export.json'];
    unset($files['export.json']);

    return ['json' => $json, 'files' => $files];
}

/**
 * 10-R5 report fixture (hand-computed in BurndownTest and SprintReportTest): sprint S1 in $project, ending 2026-12-05.
 * Before the start (1 Dec 09:00) WEB-1 3 pts, WEB-2 5, WEB-3 2 join; started 1 Dec 10:00; WEB-2 re-estimated to 8 on
 * 2 Dec 12:00; WEB-1 Done 3 Dec 09:00; WEB-4 (1 pt) added 3 Dec 15:00; WEB-3 removed 4 Dec 08:00; WEB-2 Done as Won't do
 * 4 Dec 12:00; completed 5 Dec 18:00 (WEB-4, open, moved to the backlog). Leaves the clock at 6 Dec 09:00.
 */
function reportSprintFixture(Project $project, User $by): Sprint
{
    $at = fn (string $time) => test()->travelTo(CarbonImmutable::parse($time, 'UTC'));
    $issues = app(IssueService::class);
    $edit = fn (int $n, array $data) => $issues->update($issues->resolve($by, "{$project->key}-{$n}"), $by, $data);
    $sprints = app(SprintService::class);

    $at('2026-12-01 09:00:00');
    $sprint = $sprints->create($project, ['name' => 'S1', 'end_date' => '2026-12-05']);
    foreach ([3, 5, 2] as $points) {
        makeIssue($project, $by, ['sprint' => 'S1', 'story_points' => $points]);
    }
    $at('2026-12-01 10:00:00');
    $sprints->start($sprint, ['end_date' => '2026-12-05'], $by);
    $at('2026-12-02 12:00:00');
    $edit(2, ['story_points' => 8]);
    $at('2026-12-03 09:00:00');
    $edit(1, ['status' => 'Done']);
    $at('2026-12-03 15:00:00');
    makeIssue($project, $by, ['sprint' => 'S1', 'story_points' => 1]);
    $at('2026-12-04 08:00:00');
    $edit(3, ['sprint' => null]);
    $at('2026-12-04 12:00:00');
    $edit(2, ['status' => 'Done', 'resolution' => 'wont_do']);
    $at('2026-12-05 18:00:00');
    $sprints->complete($sprint->refresh(), $by, 'backlog');
    $at('2026-12-06 09:00:00');

    return $sprint->refresh();
}

/** Step 11: $workspace's field by key (catalog keys like 'severity'). */
function field(Workspace $workspace, string $key): CustomField
{
    return CustomField::where('workspace_id', $workspace->id)->where('key', $key)->sole();
}

/** Step 11 PR 1: a raw value row, standing in for PR 2's FieldValueService (e.g. ['value_number' => option id]). */
function fieldValue(Issue $issue, CustomField $field, array $value, int $seq = 0): void
{
    DB::table('issue_field_values')->insert(['issue_id' => $issue->id, 'custom_field_id' => $field->id, 'seq' => $seq, ...$value]);
}
