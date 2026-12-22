<?php

namespace App\Services;

use App\Enums\Reaction;
use App\Events\ReactionChanged;
use App\Http\Middleware\EnsureWorkspaceWritable;
use App\Models\Comment;
use App\Models\CommentReaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Spec 7.11 (3-R13): reactions on comments. A person and each of their agents react separately. Not in the activity log, no
 * notification, and the comment's version and updated_at don't move. Authorization is the caller's (CommentPolicy::react).
 */
class ReactionService
{
    public function add(Comment $comment, Reaction $emoji, User $actor): void
    {
        $agent = $actor->agent();
        // insertOrIgnore: a concurrent identical add loses to the unique key quietly; only the one that inserted announces it.
        $inserted = DB::transaction(function () use ($comment, $emoji, $actor, $agent) {
            // The project row, then the workspace row (both shared): a suspension can't commit between the check and the write (3-R16).
            EnsureWorkspaceWritable::lockProjects($comment->issue->project_id);

            return CommentReaction::insertOrIgnore([
                'comment_id' => $comment->id, 'emoji' => $emoji->value, 'reactor' => $agent ? "a{$agent->id}" : "u{$actor->id}",
                'user_id' => $actor->id, 'agent_id' => $agent?->id, 'via' => ActivityLogger::via($actor), 'created_at' => now(),
            ]);
        });
        $inserted && $this->changed($comment);
    }

    public function remove(Comment $comment, Reaction $emoji, User $actor): void
    {
        $agent = $actor->agent();
        $removed = DB::transaction(function () use ($comment, $emoji, $actor, $agent) {
            EnsureWorkspaceWritable::lockProjects($comment->issue->project_id);

            return CommentReaction::where(['comment_id' => $comment->id, 'emoji' => $emoji->value, 'reactor' => $agent ? "a{$agent->id}" : "u{$actor->id}"])->delete();
        });
        $removed && $this->changed($comment);
    }

    /**
     * Each emoji in use, in the fixed order, with its count and who reacted ("Sam", "Alex's agent").
     *
     * @return list<array{emoji: string, count: int, people: list<string>, mine: bool}>
     */
    public function summary(Comment $comment): array
    {
        $comment->loadMissing(['reactions.user', 'reactions.agent.owner']);
        // `mine`: the reader (a person, or the agent they act as) is among them; the UI's toggle.
        $viewer = auth()->user();
        $me = $viewer ? ($viewer->agent() ? "a{$viewer->agent()->id}" : "u{$viewer->id}") : null;

        return collect(Reaction::cases())->map(function (Reaction $r) use ($comment, $me) {
            $rows = $comment->reactions->where('emoji', $r->value);

            return ['emoji' => $r->value, 'count' => $rows->count(), 'people' => $rows->map(fn (CommentReaction $c) => $c->agent ? ActivityLogger::agentLabel($c->agent) : $c->user->name)->values()->all(), 'mine' => $rows->contains('reactor', $me)];
        })->filter(fn ($s) => $s['count'] > 0)->values()->all();
    }

    private function changed(Comment $comment): void
    {
        $comment->unsetRelation('reactions');
        event(new ReactionChanged($comment->id, $comment->issue_id, $comment->issue->project_id));
    }
}
