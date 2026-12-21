<?php

use App\Enums\AgentRunStatus;
use App\Enums\ProjectRole;
use App\Enums\Reaction;
use App\Enums\WorkspaceRole;
use App\Models\AgentRun;
use App\Models\AuditLog;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\SavedFilter;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\CommentService;
use App\Services\GroupService;
use App\Services\IssueService;
use App\Services\LabelService;
use App\Services\LinkService;
use App\Services\ProjectExportService;
use App\Services\ProjectService;
use App\Services\ReactionService;
use App\Services\SprintService;
use App\Services\StatusService;
use App\Services\SupportSessionService;
use App\Services\VersionService;
use App\Services\WorkspaceMemberService;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

// Spec 7.15, 5-R18: a project's full JSON export for its Admins and the workspace's Owners and Admins, in every state.

beforeEach(function () {
    $this->freezeSecond();
    $this->owner = User::factory()->create(['name' => 'Olive Owner', 'email' => 'olive@example.com']);
    $this->ws = makeWorkspace($this->owner, 'acme');
    // Pat creates WEB, so Olive (workspace Owner) is not a member of it.
    $this->pat = asWorkspaceMember(tap(User::factory()->create(['name' => 'Pat Admin', 'email' => 'pat@example.com']), fn ($u) => joinWorkspace($u)));
    $this->web = app(ProjectService::class)->create($this->pat, ['key' => 'WEB', 'name' => 'Website', 'description' => 'The site']);
    $this->sam = addMember($this->web, User::factory()->create(['name' => 'Sam Smith', 'email' => 'sam@example.com']), ProjectRole::Member);
    $this->vic = addMember($this->web, User::factory()->create(['name' => 'Vic Viewer', 'email' => 'vic@example.com']), ProjectRole::Viewer);
});

function exportAs($t, User $user, string $key = 'WEB')
{
    test()->flushHeaders();
    app('auth')->forgetGuards();

    return $t->actingAs($user)->get(w("/projects/{$key}/export.zip"));
}

/** The download's export.json, decoded (asserting it is one valid JSON document). */
function exportJson($response): array
{
    return json_decode(exportZip($response)['json'], true, flags: JSON_THROW_ON_ERROR);
}

/** Every key at any depth of $data. */
function exportKeys(array $data): array
{
    return collect($data)->flatMap(fn ($v, $k) => [(string) $k, ...(is_array($v) ? exportKeys($v) : [])])->unique()->values()->all();
}

test('the export has every part of the project and of an issue (5-R18)', function () {
    $issues = app(IssueService::class);
    $groups = app(GroupService::class);
    $qa = $groups->create($this->ws, $this->owner, ['name' => 'QA', 'handle' => 'qa']);
    $groups->attach($this->web, $qa, ProjectRole::Member, $this->owner);
    app(LabelService::class)->create($this->web, ['name' => 'frontend']);
    $sprint = app(SprintService::class)->create($this->web, ['name' => 'Sprint 1']);
    app(SprintService::class)->start($sprint, []);
    $this->web->agentSettings()->create(['instructions' => 'Be brief']);

    $one = makeIssue($this->web, $this->pat, ['title' => 'One', 'assignee' => 'sam@example.com', 'labels' => ['frontend'], 'group' => 'qa', 'story_points' => 3]);
    $two = makeIssue($this->web, $this->pat, ['title' => 'Two']);
    $one = $issues->update($one, $this->pat, ['status' => 'In Progress', 'story_points' => 5, 'sprint' => 'Sprint 1']);
    app(LinkService::class)->link($one, 'blocks', $two, $this->pat);
    $comment = app(CommentService::class)->add($one, $this->sam, 'Looks good');
    app(ReactionService::class)->add($comment, Reaction::ThumbsUp, $this->pat);
    [$agent] = makeAgent($this->sam);
    Comment::create(['issue_id' => $one->id, 'user_id' => $this->sam->id, 'agent_id' => $agent->id, 'body' => 'Agent note']);

    $this->freezeSecond();
    $data = exportJson(exportAs($this, $this->pat));

    // PR 70 review: not a snapshot, so the file says when it was started.
    expect(array_keys($data))->toBe(['exported_at', 'project', 'columns', 'labels', 'custom_fields', 'issue_types', 'groups', 'members', 'sprints', 'versions', 'issues'])
        ->and($data['exported_at'])->toBe(now()->toIso8601String())
        ->and($data['project'])->toMatchArray(['key' => 'WEB', 'name' => 'Website', 'description' => 'The site', 'agent_instructions' => 'Be brief', 'category' => null, 'archived_at' => null])
        ->and($data['columns'][0]['name'])->toBe('To Do')
        ->and($data['columns'][0]['statuses'][0])->toMatchArray(['name' => 'To Do', 'category' => 'to_do'])
        ->and($data['labels'][0])->toMatchArray(['name' => 'frontend'])
        ->and($data['groups'])->toBe([['name' => 'QA', 'handle' => 'qa', 'role' => 'member']])
        ->and(collect($data['members'])->firstWhere('email', 'sam@example.com'))->toBe(['name' => 'Sam Smith', 'email' => 'sam@example.com', 'role' => 'member', 'direct_role' => 'member', 'deactivated' => false])
        ->and($data['sprints'][0])->toMatchArray(['name' => 'Sprint 1', 'state' => 'active'])
        ->and(collect($data['issues'])->pluck('key')->all())->toBe(['WEB-1', 'WEB-2']);

    $issue = $data['issues'][0];
    expect($issue)->toMatchArray(['key' => 'WEB-1', 'title' => 'One', 'status' => 'In Progress', 'story_points' => 5, 'labels' => ['frontend'], 'group' => ['name' => 'QA', 'handle' => 'qa']])
        ->and($issue['assignee'])->toMatchArray(['name' => 'Sam Smith', 'email' => 'sam@example.com'])
        ->and($issue['sprint'])->toMatchArray(['name' => 'Sprint 1'])
        ->and($issue['links'])->toBe([['type' => 'blocks', 'issue' => 'WEB-2']])
        ->and($data['issues'][1]['links'])->toBe([['type' => 'is blocked by', 'issue' => 'WEB-1']])
        ->and($issue['watchers'])->toEqualCanonicalizing(['pat@example.com', 'sam@example.com'])
        ->and($issue['comments'][0])->toMatchArray(['body' => 'Looks good', 'by' => ['name' => 'Sam Smith', 'email' => 'sam@example.com'], 'agent' => null])
        ->and($issue['comments'][0]['reactions'])->toBe([['emoji' => '👍', 'by' => ['name' => 'Pat Admin', 'email' => 'pat@example.com'], 'agent' => null]])
        ->and($issue['comments'][1])->toMatchArray(['body' => 'Agent note', 'agent' => "Sam's agent"])
        ->and(collect($issue['activity'])->pluck('action')->all())->toContain('created', 'updated', 'linked')
        ->and($issue['activity'][0])->toHaveKeys(['action', 'changes', 'via', 'by', 'agent', 'created_at'])
        ->and(collect($issue['status_history'])->pluck('to')->all())->toContain('In Progress')
        ->and($issue['estimate_history'])->toContain(['unit' => 'points', 'from' => 3, 'to' => 5, 'by' => ['name' => 'Pat Admin', 'email' => 'pat@example.com'], 'agent' => null, 'via' => 'web', 'created_at' => now()->toIso8601String()])
        ->and($issue['sprint_scope_events'][0])->toMatchArray(['sprint' => 'Sprint 1', 'event' => 'joined']);
});

test('review focus 5: nothing the requester may not see, and no credentials, reaches the export', function () {
    // OPS is a project Pat is not in.
    $ops = makeProject($this->owner, 'OPS', 'Ops');
    $hidden = makeIssue($ops, $this->owner, ['title' => 'HIDDEN-OPS-ISSUE']);
    $one = makeIssue($this->web, $this->pat, ['title' => 'One']);
    app(LinkService::class)->link($one, 'relates to', $hidden, $this->owner);
    $gone = makeIssue($this->web, $this->pat, ['title' => 'DELETED-ISSUE']);
    app(IssueService::class)->delete($gone, $this->pat);
    $deletedComment = app(CommentService::class)->add($one, $this->pat, 'DELETED-COMMENT');
    $deletedComment->delete();
    [$agent, $token] = makeAgent($this->pat);
    AgentRun::create(['workspace_id' => $this->ws->id, 'issue_id' => $one->id, 'issue_key' => 'WEB-1', 'user_id' => $this->pat->id, 'agent_id' => $agent->id,
        'role_name' => 'Instruction', 'instruction' => 'RUN-PROMPT-SECRET', 'status' => AgentRunStatus::Finished]);
    app(ApprovalService::class)->requestDone($one->setRelation('project', $this->web), $this->pat, $agent, app(StatusService::class)->resolveFor($this->web, 'Done'), 'APPROVAL-NOTE');
    SavedFilter::create(['workspace_id' => $this->ws->id, 'user_id' => $this->pat->id, 'name' => 'SAVED-FILTER', 'filter' => ['type' => ['bug']], 'visibility' => 'private']);

    $response = exportAs($this, $this->pat);
    $raw = exportZip($response)['json'];
    $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);

    foreach (['HIDDEN-OPS-ISSUE', 'OPS-1', 'DELETED-ISSUE', 'DELETED-COMMENT', 'RUN-PROMPT-SECRET', 'APPROVAL-NOTE', 'SAVED-FILTER', $token, hash('sha256', explode('|', $token)[1] ?? $token)] as $secret) {
        expect($raw)->not->toContain($secret);
    }
    expect($data['issues'][0]['links'])->toBe([])
        ->and(collect($data['issues'])->pluck('key')->all())->toBe(['WEB-1'])
        // `key` (WEB-1) is the issue key; credential-like names never appear.
        ->and(collect(exportKeys($data))->filter(fn ($k) => preg_match('/token|secret|password|api_key|apikey/i', $k))->all())->toBe([]);

    // Olive sees OPS, so for her the link is there.
    $olive = exportJson(exportAs($this, $this->owner));
    expect($olive['issues'][0]['links'])->toBe([['type' => 'relates to', 'issue' => 'OPS-1']]);
});

test('project Admins and workspace Owners and Admins export; Members, Viewers, tokens and support sessions cannot', function () {
    $admin = User::factory()->create(['email' => 'wsadmin@example.com']);
    $this->ws->addMember($admin, WorkspaceRole::Admin);

    exportAs($this, $this->pat)->assertOk()->assertDownload('WEB-export-'.now()->format('Y-m-d').'.zip');
    exportAs($this, $this->owner)->assertOk();
    exportAs($this, $admin)->assertOk();
    exportAs($this, $this->sam)->assertForbidden();
    exportAs($this, $this->vic)->assertForbidden();

    // A Sanctum token never reaches the web route.
    [, $token] = makeAgent($this->pat);
    test()->flushHeaders();
    app('auth')->forgetGuards();
    expect(asToken($token)->get(w('/projects/WEB/export.zip'))->getStatusCode())->not->toBe(200);

    // Staff in a support session as the Owner: refused (an export is a bulk copy, and they never write).
    $support = app(SupportSessionService::class);
    $url = $support->start($this->ws, $this->owner, ['name' => 'Staff', 'email' => 'staff@example.com'], 'Ticket', 30);
    test()->flushHeaders();
    app('auth')->forgetGuards();
    $this->get(parse_url($url, PHP_URL_PATH));
    $this->get(w('/projects/WEB/export.zip'))->assertForbidden();
});

test('it writes project.exported and works when the workspace is suspended or archived and when the project is archived', function () {
    makeIssue($this->web, $this->pat, ['title' => 'One']);

    exportJson(exportAs($this, $this->pat));
    $row = AuditLog::where('action', 'project.exported')->sole();
    expect($row->only(['workspace_id', 'actor_user_id']))->toBe(['workspace_id' => $this->ws->id, 'actor_user_id' => $this->pat->id])
        ->and($row->metadata)->toMatchArray(['issues' => 1]);

    $this->web->forceFill(['archived_at' => now()])->save();
    expect(exportJson(exportAs($this, $this->pat))['project']['archived_at'])->not->toBeNull();

    $this->ws->forceFill(['suspended_at' => now()])->save();
    expect(exportJson(exportAs($this, $this->pat))['issues'])->toHaveCount(1);

    $this->ws->forceFill(['suspended_at' => null, 'archived_at' => now()])->save();
    expect(exportJson(exportAs($this, $this->owner))['issues'])->toHaveCount(1);
    // In an archived workspace only Owners and Admins get through; a project Admin gets the archived page.
    exportAs($this, $this->pat)->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('Workspaces/Archived'));
    // The archived page's other routes stay closed to the Owner too.
    exportAs($this, $this->owner)->assertOk();
    $this->get(w('/projects/WEB'))->assertForbidden();

    expect(AuditLog::where('action', 'project.exported')->count())->toBe(5);
});

test('the archived workspace page lists export links for Owners and Admins only', function () {
    makeProject($this->owner, 'OPS', 'Ops');
    $this->ws->forceFill(['archived_at' => now()])->save();

    exportAs($this, $this->owner);
    $this->get(w('/dashboard'))->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('Workspaces/Archived')
        ->where('exports', [
            ['key' => 'OPS', 'name' => 'Ops', 'url' => route('projects.export', ['workspace' => 'acme', 'project' => 'OPS'])],
            ['key' => 'WEB', 'name' => 'Website', 'url' => route('projects.export', ['workspace' => 'acme', 'project' => 'WEB'])],
        ]));

    test()->flushHeaders();
    app('auth')->forgetGuards();
    $this->actingAs($this->pat)->get(w('/dashboard'))->assertInertia(fn (Assert $page) => $page->where('exports', []));
});

test('project settings offer Export to those allowed', function () {
    $this->actingAs($this->pat)->get(w('/projects/WEB/settings'))->assertInertia(fn (Assert $page) => $page->where('can.export', true));
    test()->flushHeaders();
    app('auth')->forgetGuards();
    $this->actingAs($this->sam)->get(w('/projects/WEB/settings'))->assertInertia(fn (Assert $page) => $page->where('can.export', false));
});

test('deactivated members stay in the export, marked', function () {
    app(WorkspaceMemberService::class)->deactivate($this->ws, $this->owner, $this->sam);

    $members = collect(exportJson(exportAs($this, $this->pat))['members']);
    expect($members->firstWhere('email', 'sam@example.com')['deactivated'])->toBeTrue()
        ->and($members->firstWhere('email', 'pat@example.com')['deactivated'])->toBeFalse();
});

test('review focus 5: 1,500 issues stream in chunks without loading them all', function () {
    $first = makeIssue($this->web, $this->pat, ['title' => 'Template']);
    $row = collect(DB::table('issues')->where('id', $first->id)->first())->except(['id'])->all();
    foreach (array_chunk(range(2, 1500), 500) as $numbers) {
        DB::table('issues')->insert(array_map(fn ($n) => [...$row, 'number' => $n, 'title' => str_repeat("Issue {$n} ", 20), 'rank' => $n], $numbers));
    }
    $service = app(ProjectExportService::class);
    $this->actingAs($this->pat);

    // Per run: issue pages read (the lazyById selects, the only issue queries with a limit), issues written, peak growth.
    $pages = 0;
    DB::listen(function ($q) use (&$pages) {
        $pages += (int) (str_starts_with($q->sql, 'select * from `issues`') && str_contains($q->sql, ' limit '));
    });
    $run = function (int $chunk) use ($service, &$pages) {
        config(['pm.export_chunk' => $chunk]);
        $pages = 0;
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $issues = 0;
        foreach ($service->stream($this->web->fresh(), $this->pat) as $part) {
            $issues += substr_count($part, '"key":"WEB-');
        }
        $peak = memory_get_peak_usage() - $before;

        return [$pages, $issues, $peak];
    };

    [$pages100, $issues100, $peak100] = $run(100);
    [$pages500, $issues500] = $run(500);

    // 15 full pages and the empty one that ends it; reading grows with the chunk, not the project.
    expect([$pages100, $issues100])->toBe([16, 1500])
        ->and([$pages500, $issues500])->toBe([4, 1500])
        // Loose: a chunk of 100 measured about 1 MB here; all 1,500 at once about 17 MB.
        ->and($peak100)->toBeLessThan(8 * 1024 * 1024);
});

test('an export in an archived workspace still needs a sign-in method the workspace allows (spec 7.0f)', function () {
    makeIssue($this->web, $this->pat, ['title' => 'One']);
    $this->ws->forceFill(['archived_at' => now(), 'settings' => [...$this->ws->settings ?? [], 'sign_in_methods' => ['google']]])->save();

    $response = $this->actingAs($this->owner)->withSession(['auth.method' => 'password'])->get(w('/projects/WEB/export.zip'));

    $response->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('Workspaces/NoAccess'));
    expect($response->headers->get('Content-Disposition'))->toBeNull()
        ->and(AuditLog::where('action', 'project.exported')->exists())->toBeFalse();
});

test('the export ignores ?fields=: every issue field is always there', function () {
    makeIssue($this->web, $this->pat, ['title' => 'One']);

    $this->actingAs($this->pat);
    $issue = exportJson($this->get(w('/projects/WEB/export.zip?fields=title')))['issues'][0];

    expect($issue)->toHaveKeys(['key', 'title', 'description', 'status', 'assignee', 'labels', 'comments', 'activity', 'links']);
});

test('the export lists every version, with or without issues, and its release details (7.15, 8-R16)', function () {
    $versions = app(VersionService::class);
    $v1 = $versions->create($this->web, $this->pat, ['name' => 'v1.0', 'description' => 'First', 'start_date' => '2026-11-01', 'release_date' => '2026-12-01']);
    $versions->create($this->web, $this->pat, ['name' => 'v2.0']);
    $v1->forceFill(['status' => 'released', 'released_at' => now(), 'release_notes' => '## Notes', 'release_notes_published_at' => now(), 'release_notes_published_by' => $this->pat->id])->save();
    makeIssue($this->web, $this->pat, ['title' => 'One', 'fix_versions' => ['v1.0']]);

    $data = exportJson(exportAs($this, $this->pat));

    expect($data['versions'])->toBe([
        ['name' => 'v1.0', 'description' => 'First', 'status' => 'released', 'start_date' => '2026-11-01', 'release_date' => '2026-12-01',
            'released_at' => now()->toIso8601String(), 'release_notes' => '## Notes', 'release_notes_published_at' => now()->toIso8601String(),
            'release_notes_published_by' => ['name' => 'Pat Admin', 'email' => 'pat@example.com']],
        ['name' => 'v2.0', 'description' => null, 'status' => 'unreleased', 'start_date' => null, 'release_date' => null,
            'released_at' => null, 'release_notes' => null, 'release_notes_published_at' => null, 'release_notes_published_by' => null],
    ])->and($data['issues'][0]['fix_versions'])->toBe(['v1.0']);
});

test('m2: each issue exports its version and parent joins, and a parent the requester cannot see is null', function () {
    app(VersionService::class)->create($this->web, $this->pat, ['name' => '1.0']);
    $epic = makeIssue($this->web, $this->pat, ['title' => 'Epic', 'type' => 'epic']);
    $one = makeIssue($this->web, $this->pat, ['title' => 'One', 'fix_versions' => ['1.0'], 'parent' => $epic->key]);
    $ops = makeProject($this->owner, 'OPS', 'Ops');
    $hidden = makeIssue($ops, $this->owner, ['title' => 'Hidden initiative', 'type' => 'initiative']);
    DB::table('issue_scope_events')->insert(['issue_id' => $one->id, 'scope' => 'parent', 'scope_id' => $hidden->id, 'event' => 'joined', 'via' => 'web', 'created_at' => now()]);

    $events = collect(exportJson(exportAs($this, $this->pat))['issues'])->firstWhere('key', $one->key)['scope_events'];
    expect(collect($events)->map(fn ($e) => [$e['scope'], $e['target'], $e['event']])->all())->toEqualCanonicalizing([
        ['version', '1.0', 'joined'], ['parent', $epic->key, 'joined'], ['parent', null, 'joined'],
    ])->and($events[0])->toHaveKeys(['by', 'agent', 'via', 'created_at']);

    $raw = exportZip(exportAs($this, $this->pat))['json'];
    expect($raw)->not->toContain('OPS-1');
});
