<?php

use App\Models\Issue;
use App\Models\User;
use App\Services\CommentService;
use App\Services\IssueService;

// 4-R6/R7: MATCH sees only committed rows, so this runs with DatabaseTruncation.

beforeEach(function () {
    $this->me = User::factory()->create(['email' => 'me@example.com']);
    $this->web = makeProject($this->me, 'WEB');
    $this->search = fn (array $params) => app(IssueService::class)->list($this->me, null, $params)->getCollection()->map(fn ($i) => $i->key)->all();
    $comments = app(CommentService::class);
    makeIssue($this->web, $this->me, ['title' => 'Checkout page', 'description' => 'The payment widget overflows on small screens.']);
    makeIssue($this->web, $this->me, ['title' => 'Profile settings']);
    $comments->add(Issue::where('number', 2)->sole(), $this->me, 'Customers report the avatar uploader freezes.');
    makeIssue($this->web, $this->me, ['title' => 'Archive old data']);
    $comments->delete($comments->add(Issue::where('number', 3)->sole(), $this->me, 'The uploader again, but deleted.'));
    makeIssue($this->web, $this->me, ['title' => 'Login crash', 'description' => 'Crash after login with SSO.']);
    $comments->add(Issue::where('number', 4)->sole(), $this->me, 'Still a crash for me.');
    makeIssue($this->web, $this->me, ['title' => 'Email digest', 'description' => 'Digest mentions a crash when empty.']);
    makeIssue($this->web, $this->me, ['title' => 'To do list cleanup']);
    makeIssue($this->web, $this->me, ['title' => 'Web form', 'description' => 'The web signup form.']);
    $comments->add(Issue::where('number', 1)->sole(), $this->me, 'Seen on the website too.');
});

test('an issue key finds that issue only, not text with words like the project key', function () {
    expect(($this->search)(['q' => 'WEB-2']))->toBe(['WEB-2'])
        ->and(($this->search)(['q' => 'web-7']))->toBe(['WEB-7'])
        ->and(($this->search)(['q' => 'web']))->toBe(['WEB-7', 'WEB-1']);
});

test('a word only in the description or only in a live comment matches; a deleted comment does not', function () {
    expect(($this->search)(['q' => 'payment']))->toBe(['WEB-1'])
        ->and(($this->search)(['q' => 'uploader']))->toBe(['WEB-2'])
        ->and(($this->search)(['q' => 'avatar freezes']))->toBe(['WEB-2']);
});

test('words match as prefixes', function () {
    expect(($this->search)(['q' => 'logi']))->toBe(['WEB-4'])
        ->and(($this->search)(['q' => 'overflo']))->toBe(['WEB-1']);
});

test('with q and no sort, relevance first (title and comment hits before description-only), then newest; a sort wins', function () {
    expect(($this->search)(['q' => 'crash']))->toBe(['WEB-4', 'WEB-5'])
        ->and(($this->search)(['q' => 'crash', 'sort' => 'key']))->toBe(['WEB-4', 'WEB-5'])
        ->and(($this->search)(['q' => 'crash', 'sort' => '-key']))->toBe(['WEB-5', 'WEB-4']);
});

test('Review Focus 2: operators and stopwords never break the query; titles still match by LIKE', function () {
    foreach (['"+-login* (crash)"', '@~<>', '+', '"', '*', 'a', 'to do', '()', 'login -crash', 'cr*sh'] as $q) {
        expect(fn () => ($this->search)(['q' => $q]))->not->toThrow(Throwable::class);
    }
    expect(($this->search)(['q' => 'to do']))->toBe(['WEB-6'])
        ->and(($this->search)(['q' => 'a']))->toContain('WEB-1', 'WEB-3')
        ->and(($this->search)(['q' => '"+-login* (crash)"']))->toBe(['WEB-4'])
        ->and(($this->search)(['q' => 'login -crash']))->toBe(['WEB-4'])
        // A stopword of 3+ letters next to a real word.
        ->and(($this->search)(['q' => 'the payment']))->toBe(['WEB-1'])
        ->and(($this->search)(['q' => 'about payment']))->toBe(['WEB-1']);
});
