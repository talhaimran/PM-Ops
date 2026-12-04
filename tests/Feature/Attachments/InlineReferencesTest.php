<?php

use App\Models\User;
use App\Services\AttachmentService;
use App\Services\CommentService;
use App\Services\IssueService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

// Spec 7.8 (6-R10, 6-D5; Review Focus 4): `attachment:ID` turns into a signed link only for the issue's own files.

beforeEach(function () {
    Storage::fake('attachments');
    $this->ann = User::factory()->create(['email' => 'ann@example.com']);
    $this->ws = makeWorkspace($this->ann, 'acme');
    $this->project = makeProject($this->ann, 'WEB');
    $this->issue = makeIssue($this->project, $this->ann);
    $this->attach = fn ($issue, string $name, string $bytes) => app(AttachmentService::class)->store($issue, $this->ann, UploadedFile::fake()->createWithContent($name, $bytes), $name);
    $this->page = fn () => $this->actingAs($this->ann)->get(w('/issues/WEB-1'))->assertOk()->viewData('page')['props']['issue'];
});

test('this issue\'s image renders as a lazy signed <img>, a file as a signed link; both URLs work', function () {
    $image = ($this->attach)($this->issue, 'shot.png', imageBytes('png'));
    $file = ($this->attach)($this->issue, 'notes.txt', 'hello');
    app(IssueService::class)->update($this->issue, $this->ann, ['description' => "![The shot](attachment:{$image->id})\n\n[notes](attachment:{$file->id}) and ![as image](attachment:{$file->id})"]);
    app(CommentService::class)->add($this->issue, $this->ann, "Again ![](attachment:{$image->id})");

    $issue = ($this->page)();
    $doc = new DOMDocument;
    @$doc->loadHTML('<?xml encoding="UTF-8"><body>'.$issue['description_html'].'</body>');
    $img = $doc->getElementsByTagName('img')->item(0);
    $links = $doc->getElementsByTagName('a');

    expect($doc->getElementsByTagName('img')->length)->toBe(1)
        ->and($img->getAttribute('alt'))->toBe('The shot')->and($img->getAttribute('loading'))->toBe('lazy')
        ->and($img->getAttribute('src'))->toStartWith("/acme/attachments/{$image->id}?")->toContain('signature=')
        // A non-image referenced as an image becomes a link to the file.
        ->and($links->length)->toBe(2)
        ->and($links->item(0)->textContent)->toBe('notes')->and($links->item(1)->textContent)->toBe('as image')
        ->and($links->item(1)->getAttribute('href'))->toStartWith("/acme/attachments/{$file->id}?")
        ->and($issue['comments'][0]['body_html'])->toContain("/acme/attachments/{$image->id}?");

    $this->get($img->getAttribute('src'))->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->get($links->item(0)->getAttribute('href'))->assertOk();
});

test('Review Focus 4: references to anything but this issue\'s live files say "Attachment unavailable"; other images become plain links', function () {
    $otherIssue = makeIssue($this->project, $this->ann, ['title' => 'Other']);
    $sibling = ($this->attach)($otherIssue, 'sibling.png', imageBytes('png'));
    $otherProject = ($this->attach)(makeIssue(makeProject($this->ann, 'OPS'), $this->ann), 'ops.png', imageBytes('png'));
    $deleted = ($this->attach)($this->issue, 'gone.png', imageBytes('png'));
    $deleted->delete();
    $eve = User::factory()->create();
    makeWorkspace($eve, 'elsewhere');
    $foreign = ($this->attach)(makeIssue(makeProject($eve, 'EVE'), $eve), 'eve.png', imageBytes('png'));
    useWorkspace($this->ws, $this->ann);

    $refs = collect([$sibling, $otherProject, $deleted, $foreign])->map(fn ($a) => "![x](attachment:{$a->id})")->implode("\n\n");
    app(IssueService::class)->update($this->issue, $this->ann, ['description' => $refs."\n\n[bad](attachment:abc) ![bad](attachment:12x) ![p.png](https://x.test/p.png) ![](https://x.test/q.png)"]);

    $html = ($this->page)()['description_html'];
    expect(substr_count($html, 'Attachment unavailable'))->toBe(6)
        ->and($html)->not->toContain('signature=')->and($html)->not->toContain('<img')
        ->and($html)->toContain('<a href="https://x.test/p.png" rel="noopener noreferrer nofollow">p.png ↗</a>')
        ->and($html)->toContain('<a href="https://x.test/q.png" rel="noopener noreferrer nofollow">https://x.test/q.png ↗</a>');
});

test('an image inside a link stays one link; raw HTML images stay stripped', function () {
    app(IssueService::class)->update($this->issue, $this->ann, ['description' => '[![logo](https://x.test/l.png)](https://x.test) <img src="attachment:1">']);

    $html = ($this->page)()['description_html'];
    expect(substr_count($html, '<a '))->toBe(1)->and($html)->toContain('logo ↗')->and($html)->not->toContain('<img');
});
