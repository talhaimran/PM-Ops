<?php

use App\Enums\ProjectRole;
use App\Enums\WorkspaceRole;
use App\Models\InboxItem;
use App\Models\User;
use App\Services\NotificationService;
use App\Services\ProjectService;
use App\Services\WorkspaceMemberService;

// PR 79 review: a "webhook turned off" notice shows only while its reader is still an active Admin of that project.

beforeEach(function () {
    $this->ann = User::factory()->create();
    $this->project = makeProject($this->ann, 'WEB');
    $this->bob = addMember($this->project, User::factory()->create(), ProjectRole::Admin);
    $hook = makeWebhook($this->project, $this->ann)['webhook'];
    app(NotificationService::class)->webhookDisabled($hook->forceFill(['disabled_reason' => 'failures'])->load('project'));
    $this->seen = function (): array {
        $count = InboxItem::visibleTo($this->bob, $this->project->workspace_id)->count();
        $response = $this->actingAs($this->bob)->get(w('/notifications'));
        // A deactivated person can't open the workspace at all.
        if ($response->status() === 404) {
            return [0, $count, 0, ''];
        }
        $page = $response->assertOk()->viewData('page')['props'];

        return [count($page['items']['data']), $count, $page['unread_notifications'], json_encode($page)];
    };
});

test('an Admin sees the notice with its link, and it is counted', function () {
    [$items, $count, $unread, $json] = ($this->seen)();

    expect([$items, $count, $unread])->toBe([1, 1, 1])->and($json)->toContain('webhooks')->toContain('hooks.example.com');
});

test('after being made a Member, removed from the project or deactivated it is gone, uncounted and leaks nothing', function (Closure $lose, Closure $regain) {
    $lose($this);
    [$items, $count, $unread, $json] = ($this->seen)();
    expect([$items, $count, $unread])->toBe([0, 0, 0])->and($json)->not->toContain('hooks.example.com')->not->toContain('projects\/WEB');

    $regain($this);
    expect(($this->seen)()[0])->toBe(1);
})->with([
    'made a Member' => [
        fn ($t) => $t->project->members()->updateExistingPivot($t->bob->id, ['role' => 'member', 'direct_role' => 'member']),
        fn ($t) => $t->project->members()->updateExistingPivot($t->bob->id, ['role' => 'admin', 'direct_role' => 'admin']),
    ],
    'removed' => [
        fn ($t) => $t->project->members()->detach($t->bob->id),
        fn ($t) => $t->project->members()->attach($t->bob->id, ['role' => 'admin', 'direct_role' => 'admin']),
    ],
    'archived' => [
        fn ($t) => app(ProjectService::class)->archive($t->project, $t->ann),
        fn ($t) => app(ProjectService::class)->restore($t->project, $t->ann),
    ],
    'deactivated' => [
        fn ($t) => app(WorkspaceMemberService::class)->deactivate($t->project->workspace, $t->ann, $t->bob),
        fn ($t) => app(WorkspaceMemberService::class)->reactivate($t->project->workspace, $t->ann, $t->bob),
    ],
]);

test('a project with the same key in another workspace never makes it visible', function () {
    $this->project->members()->detach($this->bob->id);
    // Bob administers WEB in a second workspace; the notice is about the first one's WEB.
    $other = User::factory()->create();
    config(['pm.edition' => 'cloud']);
    $second = makeWorkspace($other, 'second');
    $web = makeProject($other, 'WEB');
    $second->addMember($this->bob, WorkspaceRole::Member);
    $web->members()->attach($this->bob->id, ['role' => 'admin', 'direct_role' => 'admin']);

    expect(InboxItem::visibleTo($this->bob, $this->project->workspace_id)->count())->toBe(0)
        ->and(InboxItem::where('event', 'webhook_disabled')->where('user_id', $this->bob->id)->count())->toBe(1);
});
