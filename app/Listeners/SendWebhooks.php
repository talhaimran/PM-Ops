<?php

namespace App\Listeners;

use App\Events\ActivityRecorded;
use App\Models\Activity;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\User;
use App\Models\Webhook;
use App\Services\WebhookService;
use Throwable;

/**
 * 7-R4: one issue activity row is one webhook event. Comment edits and deletes and sprint start/complete have no activity
 * row; CommentService and SprintService emit those themselves.
 */
class SendWebhooks
{
    public function __construct(private WebhookService $webhooks) {}

    /** Runs in the request after the change committed: a failure here is reported, never turned into a 500 the client would retry. */
    public function handle(ActivityRecorded $recorded): void
    {
        try {
            $this->send($recorded->activity);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function send(Activity $activity): void
    {
        $changes = $activity->changes ?? [];
        $event = match ($activity->action) {
            'created' => 'issue.created',
            'deleted' => 'issue.deleted',
            'restored' => 'issue.restored',
            'reopened' => 'issue.reopened',
            'commented' => 'comment.added',
            'linked' => 'link.added',
            'unlinked' => 'link.removed',
            'attached' => 'attachment.added',
            // An Undo, an overwrite and an approved request are edits too.
            'updated', 'undid', 'overwrote', 'approved' => match (true) {
                isset($changes['resolution']['to']) => 'issue.resolved',
                isset($changes['status']) => 'issue.moved',
                default => 'issue.updated',
            },
            // rejected, attachment_deleted, attachment_restored (and GitHub's pr_* later): nothing.
            default => null,
        };
        // One cheap check first: most projects have no webhook, so most changes load nothing more.
        $hooked = $event && Webhook::where('active', true)->whereIn('project_id', Issue::withTrashed()->whereKey($activity->issue_id)->select('project_id'))->exists();
        $issue = $hooked ? Issue::withTrashed()->with('project')->find($activity->issue_id) : null;
        if (! $issue) {
            return;
        }
        $comment = $event === 'comment.added' && isset($changes['comment_id']) ? Comment::find($changes['comment_id']) : null;
        $actor = $activity->user_id ? User::find($activity->user_id) : null;
        $this->webhooks->emit($issue->project, $event, ['issue' => $issue, 'comment' => $comment, 'changes' => $changes, 'activity' => $activity], $actor);
    }
}
