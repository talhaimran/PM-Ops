<?php

use App\Enums\ProjectRole;
use App\Models\Issue;
use App\Models\User;
use App\Services\AiRequestGuard;
use App\Services\CustomFieldService;
use App\Services\IssueService;
use App\Services\IssueTypeService;
use App\Services\ProjectService;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

// Step 11 PR 4 (Review Focus 2): field filters, sorts, columns, exports, plain-English search and the option-removal
// refusal never show or count what the reader can't see.

beforeEach(function () {
    $this->ann = User::factory()->create(['email' => 'ann@example.com', 'name' => 'Ann']);
    $this->web = makeProject($this->ann, 'WEB');
    $this->ops = makeProject($this->ann, 'OPS');
    $this->ws = $this->web->workspace;
    // Pat administers WEB and can't see OPS.
    $this->pat = asWorkspaceMember(addMember($this->web, User::factory()->create(['email' => 'pat@example.com', 'name' => 'Pat']), ProjectRole::Admin));
    $this->secret = addMember($this->ops, User::factory()->create(['email' => 'secret@example.com', 'name' => 'Secret Sam']), ProjectRole::Member);
    app(IssueTypeService::class)->setFields($this->ws->issueTypes()->where('key', 'bug')->sole(), $this->ann, [['field' => 'severity'], ['field' => 'reviewer'], ['field' => 'customer']]);
    makeIssue($this->web, $this->ann, ['type' => 'bug', 'title' => 'Web bug', 'custom_fields' => ['severity' => 'S4']]);
    foreach (range(1, 3) as $n) {
        makeIssue($this->ops, $this->ann, ['type' => 'bug', 'title' => "OPS-SECRET {$n}", 'custom_fields' => ['severity' => 'S4', 'reviewer' => 'secret@example.com', 'customer' => 'SECRET-CUSTOMER']]);
    }
});

afterEach(fn () => AiRequestGuard::resolveUsing(null));

test('a filter, a sort, field columns and the CSV export never reach a hidden project', function () {
    apiAs($this->pat);
    $this->getJson('/api/v1/issues?'.http_build_query(['custom_fields' => ['severity' => 'S4'], 'sort' => 'field.severity']))->assertOk()
        ->assertJsonPath('meta.total', 1)->assertDontSee('OPS-SECRET');
    $this->getJson('/api/v1/issues?'.http_build_query(['custom_fields' => ['reviewer' => 'secret@example.com']]))->assertOk()->assertJsonPath('meta.total', 0);
    // Naming the hidden project gives nothing either.
    $this->getJson('/api/v1/issues?'.http_build_query(['project' => ['OPS'], 'custom_fields' => ['severity' => 'S4']]))->assertOk()->assertJsonPath('meta.total', 0);

    $this->actingAs($this->pat)->get(w('/search?columns=severity,reviewer,customer'))->assertOk()->assertDontSee('SECRET');
    $response = $this->actingAs($this->pat)->get(w('/issues/export.csv?columns=severity,reviewer,customer'))->assertOk();
    $csv = $response->baseResponse instanceof StreamedResponse ? $response->streamedContent() : $response->getContent();
    expect($csv)->not->toContain('SECRET')->and(substr_count($csv, "\n"))->toBe(2);
});

test('11-R8: removing a used option links to the list filtered to it; a project Admin is refused without OPS named', function () {
    try {
        app(CustomFieldService::class)->update(field($this->ws, 'severity'), $this->ann, ['options' => ['S1', 'S2', 'S3']]);
        $this->fail('Not refused');
    } catch (ValidationException $e) {
        $errors = $e->errors();
    }
    expect($errors['options'])->toBe(['S4 is used by 4 issues. Change them first.'])
        ->and($errors['options_link'])->toBe(['/'.$this->ws->slug.'/search?'.http_build_query(['custom_fields' => ['severity' => ['S4']]])]);

    // Pat administers WEB only: the values in OPS make it a workspace Admin's change (11-R5), and OPS isn't named.
    $this->actingAs($this->pat)->patch(w('/settings/fields/'.field($this->ws, 'severity')->id), ['options' => ['S1', 'S2', 'S3']])
        ->assertForbidden()->assertDontSee('OPS');
});

test('11-R8: deleted issues holding the option are counted apart and say when they go; the link needs a live one', function () {
    $refusal = function () {
        try {
            app(CustomFieldService::class)->update(field($this->ws, 'severity'), $this->ann, ['options' => ['S1', 'S2', 'S3']]);
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('Not refused');
    };
    $issues = app(IssueService::class);
    $issues->delete(Issue::where('title', 'Web bug')->sole(), $this->ann);
    $errors = $refusal();
    expect($errors['options'])->toBe(['S4 is used by 3 issues and 1 deleted issue. Change them first. Deleted issues are removed for good 30 days after deletion.'])
        ->and($errors)->toHaveKey('options_link');

    Issue::where('title', 'like', 'OPS-SECRET%')->get()->each(fn ($i) => $issues->delete($i, $this->ann));
    expect($refusal())->toBe(['options' => ['S4 is used by 4 deleted issues. Change them first. Deleted issues are removed for good 30 days after deletion.']]);
});

test('11-R8: issues in archived projects are counted apart with the way to change them; the link needs an issue Search lists', function () {
    $refusal = function () {
        try {
            app(CustomFieldService::class)->update(field($this->ws, 'severity'), $this->ann, ['options' => ['S1', 'S2', 'S3']]);
        } catch (ValidationException $e) {
            return $e->errors();
        }
        $this->fail('Not refused');
    };
    app(ProjectService::class)->archive($this->ops, $this->ann);
    $errors = $refusal();
    expect($errors['options'])->toBe(['S4 is used by 1 issue and 3 issues in archived projects. Change them first. Restore an archived project to change its issues.'])
        ->and($errors)->toHaveKey('options_link');

    app(IssueService::class)->delete(Issue::where('title', 'Web bug')->sole(), $this->ann);
    expect($refusal())->toBe(['options' => [
        'S4 is used by 1 deleted issue and 3 issues in archived projects. Change them first. Deleted issues are removed for good 30 days after deletion. Restore an archived project to change its issues.',
    ]]);
});

test('plain-English search sends field names and option names only: no values, emails or issue text', function () {
    aiReady($this->ws);
    $ai = scriptAi([toolReply('set_filter', ['custom_fields' => ['Severity' => ['s4', 'S9'], 'Reviewer' => 'Pat', 'Nope' => 'x', 'Customer' => 'Acme']])]);

    $response = $this->actingAs($this->pat)->postJson(w('/search/ai'), ['text' => 'S4 bugs reviewed by Pat'])->assertOk();
    $prompt = $ai->calls[0]['messages'][0]['content'];
    expect($prompt)->toContain('<untrusted_issue_data>')->toContain('Severity')->toContain('S4')
        ->not->toContain('SECRET')->not->toContain('@example.com')->not->toContain('Web bug');
    expect(json_encode($ai->calls[0]['tools']))->toContain('custom_fields');

    expect($response->json('filter'))->toEqual(['custom_fields' => ['reviewer' => ['pat@example.com'], 'severity' => ['S4']]])
        ->and(collect($response->json('dropped'))->pluck('reason', 'value')->all())->toEqual([
            'S9' => 'Not an option of Severity.',
            'x' => 'Not a field in your workspace.',
            'Acme' => "Customer can't be a filter: it's a short text field. Filters take select, multi-select, user, date, number and checkbox fields.",
        ]);
});
