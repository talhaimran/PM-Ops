<?php

use App\Enums\ProjectRole;
use App\Mcp\Servers\PmServer;
use App\Mcp\Tools\SearchIssues;
use App\Models\Agent;
use App\Models\IssueFieldValue;
use App\Models\User;
use App\Services\CustomFieldService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

// Step 11 PR 2 (Review Focus 2 and 3): values never leak past what a reader may see, another workspace's field or person
// never resolves, and long text reaches the page only through RenderedText.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com', 'name' => 'Ann']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->ws = $this->web->workspace;
    $this->bob = addMember($this->web, User::factory()->create(['email' => 'bob@example.com', 'name' => 'Bob']), ProjectRole::Member);
    asWorkspaceMember($this->bob);
    app(IssueTypeService::class)->setFields($this->ws->issueTypes()->where('key', 'bug')->sole(), $this->ann,
        [['field' => 'severity'], ['field' => 'root_cause'], ['field' => 'reviewer'], ['field' => 'customer']]);
    $this->issues = app(IssueService::class);
    $this->webBug = makeIssue($this->web, $this->ann, ['title' => 'Web bug', 'type' => 'bug', 'custom_fields' => ['severity' => 'S1', 'customer' => 'Visible Co']]);
    $this->opsBug = makeIssue($this->ops, $this->ann, ['title' => 'Ops bug', 'type' => 'bug', 'custom_fields' => ['severity' => 'S1', 'customer' => 'HIDDEN-CUSTOMER']]);
});

test('another workspace\'s field key answers like a key that doesn\'t exist; its people never resolve', function () {
    $other = User::factory()->create(['email' => 'other@example.com']);
    $b = makeWorkspace($other, 'bravo');
    app(CustomFieldService::class)->create($b, $other, ['name' => 'Bravo secret', 'type' => 'short_text']);
    useWorkspace($this->ws, $this->ann);

    $answer = function (string $key) {
        try {
            $this->issues->update($this->webBug->fresh(), $this->ann, ['custom_fields' => [$key => 'x']]);
        } catch (ValidationException $e) {
            return str_replace($key, '§', json_encode($e->errors()));
        }
    };
    expect($answer('bravo_secret'))->toBe($answer('no_such_key'))->not->toContain('Bravo')
        ->and(fn () => $this->issues->update($this->webBug->fresh(), $this->ann, ['custom_fields' => ['reviewer' => 'other@example.com']]))
        ->toThrow(ValidationException::class, 'other@example.com is not a member of WEB.');
});

test('values reach a reader only through issues they can see: REST lists, search_issues and get_issue', function () {
    [, $token] = makeAgent($this->bob);
    $list = asToken($token)->getJson('/api/v1/issues?per_page=100')->assertOk();
    expect($list->json('data.*.key'))->toBe(['WEB-1'])->and($list->getContent())->not->toContain('HIDDEN-CUSTOMER');
    asToken($token)->getJson('/api/v1/issues/OPS-1')->assertNotFound();

    Auth::setUser($this->bob->fresh()->withAccessToken(Agent::where('owner_user_id', $this->bob->id)->sole()->token()->sole()));
    $text = (fn () => json_encode($this->content()))->call(PmServer::tool(SearchIssues::class, ['filter' => ['q' => 'bug']]));
    expect($text)->not->toContain('HIDDEN-CUSTOMER')->not->toContain('OPS-1');
});

test('a long text field renders through RenderedText on the issue page and the drawer: no script, no javascript: link', function () {
    $this->issues->update($this->webBug->fresh(), $this->ann, ['custom_fields' => ['root_cause' => "**bold** [x](javascript:alert(1)) <img src=x onerror=alert(1)>\n\n<script>alert(1)</script>\n\n![i](https://evil.example/p.png)"]]);
    $check = fn (string $html) => expect($html)->toContain('<strong>bold</strong>')->not->toContain('<script')->not->toContain('javascript:')->not->toContain('<img')->not->toContain('onerror');

    $this->actingAs($this->ann)->get(w('/issues/WEB-1'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('issue.custom_fields.root_cause', fn ($raw) => str_contains($raw, '<script>'))
        ->where('issue.custom_fields_html.root_cause', fn ($html) => (bool) $check($html)));
    $this->get(w('/projects/WEB?issue=WEB-1'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('peek.issue.custom_fields_html.root_cause', fn ($html) => (bool) $check($html)));
});

test('option removal by someone who can\'t see OPS: refused without naming OPS or counting its issues', function () {
    // A project Admin of WEB only: the policy (11-R5) refuses, naming no project.
    $this->web->members()->updateExistingPivot($this->bob->id, ['role' => ProjectRole::Admin->value, 'direct_role' => ProjectRole::Admin->value]);
    $severity = field($this->ws, 'severity');
    expect(fn () => app(CustomFieldService::class)->update($severity, $this->bob, ['options' => ['S2', 'S3', 'S4']]))
        ->toThrow(AuthorizationException::class, "Ask a workspace Admin: Severity is used in projects you don't administer.");

    // The service's own wording, for a reader who sees WEB but not OPS (the policy above keeps people out of it today,
    // so it is reached directly): the visible count, then only that others exist.
    $unused = fn (array $removed) => (fn () => $this->ensureOptionsUnused($severity, $removed, test()->bob))->call(app(CustomFieldService::class));
    expect(fn () => $unused([1]))->toThrow(ValidationException::class, "S1 is used by 1 issue, and others in projects you can't see. Change them first.");
    $this->issues->update($this->webBug->fresh(), $this->ann, ['custom_fields' => ['severity' => 'S3']]);
    $this->issues->update($this->opsBug->fresh(), $this->ann, ['custom_fields' => ['severity' => 'S2']]);
    expect(fn () => $unused([2]))->toThrow(ValidationException::class, "S2 is used by issues in projects you can't see. Change them first.")
        ->and(IssueFieldValue::where('custom_field_id', $severity->id)->count())->toBe(2);
});
