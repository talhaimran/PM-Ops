<?php

use App\Enums\AgentLevel;
use App\Enums\Entitlement;
use App\Enums\ProjectRole;
use App\Models\Activity;
use App\Models\Attachment;
use App\Models\User;
use App\Services\AgentService;
use App\Services\AttachmentService;
use App\Services\CommentService;
use App\Services\Entitlements;
use App\Services\IssueService;
use App\Services\MembershipService;
use App\Services\ProjectService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

// Spec 7.8, 8 A1/A3 (6-R15; Review Focus 2 on REST and MCP): agents upload over REST (multipart) and MCP (base64), at the
// Write level; they download over REST, and images over MCP, after the same access check as the web.

beforeEach(function () {
    Storage::fake('attachments');
    $this->ann = User::factory()->create(['name' => 'Ann Admin', 'email' => 'ann@example.com']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->project = makeProject($this->ann, 'WEB');
    $this->bob = addMember($this->project, User::factory()->create(['name' => 'Bob Builder', 'email' => 'bob@example.com']), ProjectRole::Member);
    $this->vic = addMember($this->project, User::factory()->create(['name' => 'Vic Viewer', 'email' => 'vic@example.com']), ProjectRole::Viewer);
    $this->issue = makeIssue($this->project, $this->ann);
    [$this->bobAgent, $this->bobToken] = makeAgent($this->bob, AgentLevel::Write, name: 'bob-bot');
    $this->disk = fn () => Storage::disk('attachments')->allFiles();
    $this->restUpload = fn (string $token, $file, array $data = [], array $headers = []) => asToken($token, $headers)->post('/api/v1/issues/WEB-1/attachments', ['file' => $file, ...$data], ['Accept' => 'application/json']);
    // As a person (bob on the web), so the fixture's own via/agent don't matter.
    $this->stored = fn (string $name, string $bytes) => app(AttachmentService::class)->store($this->issue, $this->bob, UploadedFile::fake()->createWithContent($name, $bytes), $name);
});

/** One MCP tools/call over HTTP as $token's agent: the JSON-RPC result (content, isError). */
function attachMcp(string $token, string $tool, array $arguments = []): array
{
    return asToken($token, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => (object) $arguments]])
        ->assertOk()->json('result') ?? [];
}

test('a Write-level agent uploads over REST: row, file, activity as its owner\'s agent via api, and the 6-R15 shape', function () {
    $comment = app(CommentService::class)->add($this->issue, $this->bob, 'See the log');

    $response = ($this->restUpload)($this->bobToken, UploadedFile::fake()->createWithContent('build.log', 'boom'), ['comment_id' => $comment->id])->assertCreated();

    $row = Attachment::sole();
    expect($row->only(['user_id', 'agent_id', 'via', 'comment_id', 'name', 'mime', 'size']))->toEqual([
        'user_id' => $this->bob->id, 'agent_id' => $this->bobAgent->id, 'via' => 'api', 'comment_id' => $comment->id,
        'name' => 'build.log', 'mime' => 'text/plain', 'size' => 4,
    ])->and(Storage::disk('attachments')->get($row->path))->toBe('boom')
        ->and($response->json('data'))->toEqual([
            'id' => $row->id, 'name' => 'build.log', 'mime' => 'text/plain', 'size' => 4,
            'by' => ['id' => $this->bob->id, 'name' => 'Bob Builder', 'email' => 'bob@example.com'],
            'agent' => ['name' => 'bob-bot', 'owner' => 'Bob Builder'],
            'comment_id' => $comment->id, 'created_at' => $row->created_at->toJSON(),
        ]);

    $activity = Activity::where('action', 'attached')->sole();
    expect($activity->only(['user_id', 'agent_id', 'via']))->toBe(['user_id' => $this->bob->id, 'agent_id' => $this->bobAgent->id, 'via' => 'api']);
    $shown = asToken($this->bobToken)->getJson('/api/v1/issues/WEB-1/activity')->assertOk()->json('data.0');
    expect($shown['action'])->toBe('attached')->and($shown['agent'])->toBe(['name' => 'bob-bot', 'owner' => 'Bob Builder']);
});

test('a Write-level agent uploads over MCP with base64: the same service, via mcp, and the temp file is gone', function () {
    $png = imageBytes('png');
    $temp = fn () => glob(sys_get_temp_dir().'/pm-b64*') ?: [];
    $before = $temp();

    $result = attachMcp($this->bobToken, 'attach_file', ['issue' => 'WEB-1', 'name' => 'shot.png', 'content_base64' => base64_encode($png)]);

    expect($result['isError'])->toBeFalse();
    $row = Attachment::sole();
    expect($row->only(['user_id', 'agent_id', 'via', 'name', 'mime']))->toEqual([
        'user_id' => $this->bob->id, 'agent_id' => $this->bobAgent->id, 'via' => 'mcp', 'name' => 'shot.png', 'mime' => 'image/png',
    ])->and($row->thumb_path)->not->toBeNull()
        ->and($result['content'][0]['text'])->toContain("attachment:{$row->id}")
        ->and(Activity::where('action', 'attached')->sole()->only(['agent_id', 'via']))->toBe(['agent_id' => $this->bobAgent->id, 'via' => 'mcp'])
        ->and($temp())->toBe($before);
    // The activity never holds the bytes or the base64.
    expect(json_encode(Activity::where('action', 'attached')->sole()->changes))->not->toContain(base64_encode($png));
});

test('a read-only agent and a Viewer\'s agent are refused on REST and MCP with the level message; nothing is stored', function () {
    [, $read] = makeAgent($this->ann, AgentLevel::Read);
    [, $viewers] = makeAgent($this->vic, AgentLevel::Write);
    $file = fn () => UploadedFile::fake()->createWithContent('a.txt', 'x');

    expect(($this->restUpload)($read, $file())->assertForbidden()->json('message'))->toContain('read-only')
        ->and(($this->restUpload)($viewers, $file())->assertForbidden()->json('message'))->toBe("Your role in WEB is viewer; viewers can't make changes.");
    $mcp = attachMcp($read, 'attach_file', ['issue' => 'WEB-1', 'name' => 'a.txt', 'content_base64' => base64_encode('x')]);
    expect($mcp['isError'])->toBeTrue()->and($mcp['content'][0]['text'])->toContain('read-only');

    expect(($this->disk)())->toBe([])->and(Attachment::count())->toBe(0);
});

test('base64 is measured from its length before decoding: over max_file_mb is plan_limit, over the ceiling a 422, bad base64 a 422', function () {
    // Over 1 MB by length and not valid base64 at all: only a length check (before any decode) can answer plan_limit.
    app(Entitlements::class)->set($this->ws, Entitlement::MaxFileMb, '1', 'override');
    $tooBig = str_repeat('!', (int) ceil(1_048_577 * 4 / 3) + 4);
    $plan = attachMcp($this->bobToken, 'attach_file', ['issue' => 'WEB-1', 'name' => 'big.bin', 'content_base64' => $tooBig]);
    expect($plan['isError'])->toBeTrue()->and($plan['content'][0]['text'])->toContain('Your plan allows files up to 1 MB.');

    // Exactly 1 MB decoded (padding counted off) fits.
    expect(attachMcp($this->bobToken, 'attach_file', ['issue' => 'WEB-1', 'name' => 'ok.bin', 'content_base64' => base64_encode(str_repeat('a', 1_048_576))])['isError'])->toBeFalse();

    // No entitlement: the server ceiling.
    app(Entitlements::class)->unset($this->ws, Entitlement::MaxFileMb);
    config(['pm.attachment_max_mb' => 1]);
    $ceiling = attachMcp($this->bobToken, 'attach_file', ['issue' => 'WEB-1', 'name' => 'big.bin', 'content_base64' => $tooBig]);
    expect($ceiling['isError'])->toBeTrue()->and($ceiling['content'][0]['text'])->toContain('files can be at most 1 MB');

    foreach (['data:image/png;base64,iVBORw0KGgo=', 'not base64!', '%%%%'] as $bad) {
        $invalid = attachMcp($this->bobToken, 'attach_file', ['issue' => 'WEB-1', 'name' => 'x.png', 'content_base64' => $bad]);
        expect($invalid['isError'])->toBeTrue()->and($invalid['content'][0]['text'])->toContain('content_base64 is not valid base64');
    }

    expect(Attachment::count())->toBe(1)->and(($this->disk)())->toHaveCount(1);
});

test('line-wrapped base64 is measured and decoded without its whitespace: just under the limit fits', function () {
    app(Entitlements::class)->set($this->ws, Entitlement::MaxFileMb, '1', 'override');
    $bytes = str_repeat('a', 1_048_576 - 10);
    // 76-character lines with CRLF (MIME style), a tab and a trailing newline: ~2.7% longer than the bare base64.
    $wrapped = "\t".chunk_split(base64_encode($bytes), 76, "\r\n")."\n";

    $result = attachMcp($this->bobToken, 'attach_file', ['issue' => 'WEB-1', 'name' => 'wrapped.bin', 'content_base64' => $wrapped]);

    expect($result['isError'])->toBeFalse()
        ->and(Storage::disk('attachments')->get(Attachment::sole()->path))->toBe($bytes);
});

test('get_issue and REST GET /issues/{key} carry the non-deleted attachments only', function () {
    $kept = ($this->stored)('keep.txt', 'kept');
    $gone = ($this->stored)('gone.txt', 'g');
    app(AttachmentService::class)->delete($gone, $this->bob);

    $rest = asToken($this->bobToken)->getJson('/api/v1/issues/WEB-1')->assertOk()->json('data.attachments');
    $mcp = mcpJson($this->bobToken, 'get_issue', ['issue' => 'WEB-1'])['attachments'];
    expect($rest)->toBe($mcp)->toHaveCount(1)
        ->and($rest[0])->toMatchArray(['id' => $kept->id, 'name' => 'keep.txt', 'mime' => 'text/plain', 'size' => 4, 'agent' => null, 'comment_id' => null])
        ->and($rest[0]['by']['email'])->toBe('bob@example.com');
});

test('get_attachment returns an image as MCP image content and points other files at REST', function () {
    $png = ($this->stored)('shot.png', imageBytes('png'));
    $pdf = ($this->stored)('spec.pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n");

    $image = attachMcp($this->bobToken, 'get_attachment', ['id' => $png->id]);
    expect($image['isError'])->toBeFalse()
        ->and(collect($image['content'])->firstWhere('type', 'image'))->toBe(['type' => 'image', 'data' => base64_encode(Storage::disk('attachments')->get($png->path)), 'mimeType' => 'image/png']);

    $other = attachMcp($this->bobToken, 'get_attachment', ['id' => $pdf->id]);
    expect($other['isError'])->toBeTrue()->and($other['content'][0]['text'])->toContain("GET /api/v1/attachments/{$pdf->id}");
});

test('get_attachment sends an image over 5 MB as its 480 px preview, never reading the full file', function () {
    $big = ($this->stored)('photo.png', imageBytes('png', 600, 300));
    // A 12 MB image as far as the row says; the full file is gone, so reading it would fail the call.
    $big->forceFill(['size' => 12 * 1_048_576])->save();
    Storage::disk('attachments')->delete($big->path);

    $result = attachMcp($this->bobToken, 'get_attachment', ['id' => $big->id]);
    expect($result['isError'])->toBeFalse()
        ->and(collect($result['content'])->firstWhere('type', 'image'))->toBe(['type' => 'image', 'data' => base64_encode(Storage::disk('attachments')->get($big->thumb_path)), 'mimeType' => 'image/webp'])
        ->and($result['content'][0]['text'])->toContain("photo.png is 12 MB; this is a 480 px preview. Download the full image over REST: GET /api/v1/attachments/{$big->id} with your token.");

    // No thumbnail: the REST pointer, never the full file.
    $big->forceFill(['thumb_path' => null])->save();
    $none = attachMcp($this->bobToken, 'get_attachment', ['id' => $big->id]);
    expect($none['isError'])->toBeTrue()->and($none['content'][0]['text'])->toContain("GET /api/v1/attachments/{$big->id}");

    // Exactly 5 MB still comes in full.
    $small = ($this->stored)('small.png', imageBytes('png'));
    $small->forceFill(['size' => 5 * 1_048_576])->save();
    expect(collect(attachMcp($this->bobToken, 'get_attachment', ['id' => $small->id])['content'])->firstWhere('type', 'image'))
        ->toBe(['type' => 'image', 'data' => base64_encode(Storage::disk('attachments')->get($small->path)), 'mimeType' => 'image/png']);
});

test('REST download: the bytes with the web\'s headers, for a Viewer\'s read-only agent and on an archived project', function () {
    $txt = ($this->stored)('notes.txt', 'hello');
    [, $viewers] = makeAgent($this->vic, AgentLevel::Read);

    $response = asToken($viewers)->get("/api/v1/attachments/{$txt->id}")->assertOk();
    expect($response->streamedContent())->toBe('hello')
        ->and($response->headers->get('Content-Type'))->toBe('application/octet-stream')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; sandbox");

    app(ProjectService::class)->archive($this->project, $this->ann);
    asToken($viewers)->get("/api/v1/attachments/{$txt->id}")->assertOk();
    $png = Attachment::create([...$txt->only(['workspace_id', 'issue_id', 'user_id', 'via', 'path']), 'name' => 'x.png', 'mime' => 'image/png', 'size' => 5]);
    expect(attachMcp($viewers, 'get_attachment', ['id' => $png->id])['isError'])->toBeFalse();
});

test('Review Focus 2 on REST and MCP: paused, revoked, removed from the project, deleted issue or attachment', function () {
    $png = ($this->stored)('shot.png', imageBytes('png'));
    $get = fn (string $token) => asToken($token)->getJson("/api/v1/attachments/{$png->id}");
    $mcp = fn (string $token) => attachMcp($token, 'get_attachment', ['id' => $png->id]);
    $notFound = "Attachment {$png->id} was not found. Get the issue to see its attachments.";

    app(AgentService::class)->pause($this->bobAgent, $this->bob);
    $get($this->bobToken)->assertForbidden()->assertJsonPath('error', 'agent_paused');
    asToken($this->bobToken, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_attachment', 'arguments' => ['id' => $png->id]]])
        ->assertForbidden()->assertJsonPath('error', 'agent_paused');
    app(AgentService::class)->resume($this->bobAgent, $this->bob);
    $get($this->bobToken)->assertOk();

    // Deleted attachment, then its issue deleted: 404 with the same message as a missing id.
    app(AttachmentService::class)->delete($png, $this->bob);
    expect($get($this->bobToken)->assertNotFound()->json('message'))->toBe($notFound)
        ->and($mcp($this->bobToken)['content'][0]['text'])->toContain($notFound);
    app(AttachmentService::class)->restore($png, $this->bob);
    app(IssueService::class)->delete($this->issue, $this->ann);
    $get($this->bobToken)->assertNotFound();
    expect($mcp($this->bobToken)['isError'])->toBeTrue();
    app(IssueService::class)->restore($this->issue->fresh(), $this->ann);
    $get($this->bobToken)->assertOk();

    // The owner removed from the project: their agent sees nothing there.
    app(MembershipService::class)->remove($this->project, $this->bob);
    expect($get($this->bobToken)->assertNotFound()->json('message'))->toBe($notFound)
        ->and($mcp($this->bobToken)['content'][0]['text'])->toContain($notFound);

    [$annAgent, $annToken] = makeAgent($this->ann, AgentLevel::Write);
    app(AgentService::class)->revoke($annAgent, $this->ann);
    $get($annToken)->assertUnauthorized();
});

test('a suspended workspace refuses attach_file but still serves get_attachment and the REST download', function () {
    $png = ($this->stored)('shot.png', imageBytes('png'));
    $this->ws->forceFill(['suspended_at' => now()])->save();

    asToken($this->bobToken, ['Accept' => 'application/json, text/event-stream'])
        ->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'attach_file', 'arguments' => ['issue' => 'WEB-1', 'name' => 'a.txt', 'content_base64' => base64_encode('x')]]])
        ->assertJsonPath('result.isError', true)->assertSee('workspace_suspended');
    ($this->restUpload)($this->bobToken, UploadedFile::fake()->createWithContent('a.txt', 'x'))->assertForbidden()->assertJsonPath('error', 'workspace_suspended');

    expect(attachMcp($this->bobToken, 'get_attachment', ['id' => $png->id])['isError'])->toBeFalse();
    asToken($this->bobToken)->get("/api/v1/attachments/{$png->id}")->assertOk();
    expect(Attachment::count())->toBe(1);
});

test('an Idempotency-Key replay of an upload returns the first response and stores one file; another file with that key is refused', function () {
    $headers = ['Idempotency-Key' => 'upload-1'];
    $first = ($this->restUpload)($this->bobToken, UploadedFile::fake()->createWithContent('a.txt', 'first'), [], $headers)->assertCreated();
    $again = ($this->restUpload)($this->bobToken, UploadedFile::fake()->createWithContent('a.txt', 'first'), [], $headers)->assertCreated();

    expect($again->headers->get('Idempotent-Replayed'))->toBe('true')
        ->and($again->json())->toBe($first->json())
        ->and(Attachment::count())->toBe(1)->and(($this->disk)())->toHaveCount(1);

    ($this->restUpload)($this->bobToken, UploadedFile::fake()->createWithContent('a.txt', 'other'), [], $headers)
        ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'already used with a different request body'));
    ($this->restUpload)($this->bobToken, UploadedFile::fake()->createWithContent('a.txt', 'first'), ['comment_id' => 1], $headers)->assertUnprocessable();
    // The same bytes under another name: another request, not a replay.
    ($this->restUpload)($this->bobToken, UploadedFile::fake()->createWithContent('b.txt', 'first'), [], $headers)
        ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'already used with a different request body'));
    expect(Attachment::count())->toBe(1);
});

test('an upload PHP rejected (over upload_max_filesize) with an Idempotency-Key reaches the validation 422, not a 500', function () {
    $rejected = new UploadedFile('/nonexistent/php-upload', 'huge.bin', null, UPLOAD_ERR_INI_SIZE, true);

    ($this->restUpload)($this->bobToken, $rejected, [], ['Idempotency-Key' => 'upload-2'])
        ->assertUnprocessable()->assertJsonValidationErrors('file');
    expect(Attachment::count())->toBe(0);
});
