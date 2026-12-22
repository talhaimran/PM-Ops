<?php

use App\Models\Issue;
use App\Models\User;
use App\Services\IssueService;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * Step 11 cleanup C3 (item 29): a rank-only move, a backlog reorder, a delete and a restore check the archive again under
 * the project row lock. The archive lands after the request passed its policy checks, as the service's transaction begins.
 */

const ARCHIVED = 'WEB is archived. Restore it to make changes.';

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->project = makeProject($this->ann, 'WEB');
    $this->first = makeIssue($this->project, $this->ann, ['title' => 'First']);
    $this->second = makeIssue($this->project, $this->ann, ['title' => 'Second']);
    [, $this->token] = makeAgent($this->ann);
});

/** Archives WEB when the next transaction begins (the service's own, after the request's checks); true once it did. */
function archiveOnNextTransaction($t): Closure
{
    $archived = false;
    Event::listen(TransactionBeginning::class, function () use ($t, &$archived) {
        $archived || ($archived = true) && DB::table('projects')->where('id', $t->project->id)->update(['archived_at' => now()]);
    });

    return function () use (&$archived) {
        return $archived;
    };
}

test('a rank-only board move is refused when the project was archived after the request check', function () {
    $ranks = Issue::orderBy('id')->pluck('rank')->all();
    $archived = archiveOnNextTransaction($this);

    asToken($this->token)->postJson('/api/v1/issues/WEB-2/move', ['position' => 0])->assertForbidden()->assertJsonPath('message', ARCHIVED);
    expect($archived())->toBeTrue()->and(Issue::orderBy('id')->pluck('rank')->all())->toBe($ranks);
});

test('a backlog reorder is refused when the project was archived after the request check', function () {
    $ranks = Issue::orderBy('id')->pluck('rank')->all();
    $archived = archiveOnNextTransaction($this);

    asToken($this->token)->postJson('/api/v1/issues/WEB-2/rank', ['position' => 0])->assertForbidden()->assertJsonPath('message', ARCHIVED);
    expect($archived())->toBeTrue()->and(Issue::orderBy('id')->pluck('rank')->all())->toBe($ranks);
});

test('a delete is refused when the project was archived after the request check', function () {
    $archived = archiveOnNextTransaction($this);

    asToken($this->token)->deleteJson('/api/v1/issues/WEB-1', ['confirm' => true])->assertForbidden()->assertJsonPath('message', ARCHIVED);
    expect($archived())->toBeTrue()->and(Issue::count())->toBe(2);
});

test('a restore is refused when the project was archived after the request check', function () {
    app(IssueService::class)->delete($this->second, $this->ann);
    $archived = archiveOnNextTransaction($this);

    $this->actingAs($this->ann)->post(w('/issues/WEB-2/restore'))->assertForbidden();
    expect($archived())->toBeTrue()->and(Issue::onlyTrashed()->whereKey($this->second->id)->exists())->toBeTrue();
});
