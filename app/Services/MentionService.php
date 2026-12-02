<?php

namespace App\Services;

use App\Enums\WorkspaceRole;
use App\Models\Comment;
use App\Models\Group;
use App\Models\Issue;
use App\Models\Mention;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Spec 7.10 (3-R9..R11): @email mentions in comments and descriptions. Only mentions new in the text make rows and notifications;
 * a mentioned email that isn't a member of the issue's project is a warning, never a row. People only: an agent can't be mentioned.
 */
class MentionService
{
    public function __construct(private RenderedText $text, private NotificationService $notifications, private WatcherService $watchers) {}

    /**
     * $new's mentions that $old (null on a first save) didn't have. Members are told at once (never batched), auto-watch the issue
     * and get a row (Waiting on you, 3-R10). An agent's mentions are capped per hour (3-R11): over it, nothing is stored or sent.
     * 5-R12: an `@handle` names a group of the issue's workspace; each of its people who can see the issue is told the same way,
     * once even if also named by email, and their row keeps the group. Those who can't see it are one warning that only counts them.
     * With $notify false (an Undo) only the dropped half runs. A warning names only the email the writer typed. Call inside the writer's transaction; the notices go out after it commits.
     *
     * @return list<array{code: string, message: string, email?: string}>
     */
    public function sync(Issue $issue, ?Comment $comment, ?string $old, string $new, User $actor, bool $notify = true): array
    {
        $where = ['issue_id' => $issue->id, 'comment_id' => $comment?->id];
        $project = $issue->project;
        $before = $old === null ? [] : $this->text->mentions($old);
        $now = $this->text->mentions($new);
        $handlesBefore = $old === null ? [] : $this->text->groupMentions($old);
        $handles = $this->text->groupMentions($new);
        // An edit that drops a mention takes back the rows of people it no longer names (no notice either way): the issue leaves
        // their Waiting on you. A person has one row however they were named, so it stays while an email or a group they can see still names them.
        if (array_diff($before, $now) || array_diff($handlesBefore, $handles)) {
            $kept = User::whereIn('email', $now)->pluck('id')->all();
            foreach ($this->groupPeople($project, $handles) as [, $seeing]) {
                array_push($kept, ...array_map(fn (User $u) => $u->id, $seeing));
            }
            Mention::where($where)->whereNotIn('mentioned_user_id', $kept)->delete();
        }
        $added = array_values(array_diff($now, $before));
        $addedHandles = array_values(array_diff($handles, $handlesBefore));
        if ((! $added && ! $addedHandles) || ! $notify) {
            return [];
        }
        $members = $added ? $project->activeMembers()->whereIn('email', $added)->get()->keyBy(fn (User $u) => strtolower($u->email)) : collect();
        $agent = $actor->agent();
        $via = ActivityLogger::via($actor);

        $warnings = [];
        // user id => [user, the group that brought them or null]; email mentions first, so a person named both ways is told once.
        $recipients = [];
        foreach ($added as $email) {
            $user = $members[$email] ?? null;
            if (! $user) {
                $warnings[] = ['code' => 'mention_not_member', 'email' => $email, 'message' => "{$email} isn't a member of {$project->key}, so they weren't notified and can't see {$issue->key}."];

                continue;
            }
            $recipients[$user->id] ??= [$user, null];
        }
        foreach ($this->groupPeople($project, $addedHandles) as [$group, $seeing, $hidden]) {
            if ($hidden) {
                $people = $hidden === 1 ? '1 person' : "{$hidden} people";
                $warnings[] = ['code' => 'mention_group_hidden', 'message' => "{$people} in {$group->name} can't see {$project->key}, so they weren't notified."];
            }
            // shortcut: a group's people are all told in this one request (a row, an inbox item and a watch each), however many;
            // queue the notices if groups grow to hundreds and mentions slow the save.
            foreach ($seeing as $user) {
                $recipients[$user->id] ??= [$user, $group->id];
            }
        }
        $taken = $recipients ? Mention::where($where)->whereIn('mentioned_user_id', array_keys($recipients))->pluck('mentioned_user_id')->all() : [];
        $recipients = array_filter($recipients, fn (array $r) => ! $r[0]->is($actor) && ! in_array($r[0]->id, $taken));

        // 3-R11: reserve the whole batch in one atomic counter, so editing a mention out gives nothing back and two requests can't both fit.
        // Typed emails count as before; a group counts each person it would tell (5-R12).
        // shortcut: a fixed hour from the agent's first mention (RateLimiter), not a sliding one; upgrade if agents game the window edge.
        $budget = PHP_INT_MAX;
        $reserve = count($added) + count(array_filter($recipients, fn (array $r) => $r[1] !== null));
        if ($agent && $reserve > 0) {
            $limit = (int) config('pm.agent_mention_limit');
            $budget = max(0, $limit - (RateLimiter::increment("pm:agent-mentions:{$agent->id}", 3600, $reserve) - $reserve));
        }

        $limited = false;
        foreach ($recipients as [$user, $groupId]) {
            if ($budget <= 0) {
                $limited = true;

                continue;
            }
            $budget--;
            Mention::create([...$where, 'mentioned_user_id' => $user->id, 'by_user_id' => $actor->id, 'agent_id' => $agent?->id, 'via' => $via, 'group_id' => $groupId]);
            // After commit: the inbox row's workspace FK share-locks the workspace row, which must not happen under the issue lock.
            // The text is already saved by then, so a failure is reported, not thrown: the request succeeds and the other mentions still go out.
            DB::afterCommit(function () use ($user, $issue, $actor, $agent, $via) {
                try {
                    $this->notifications->notify($user, $issue, 'mention', ['action' => 'mention', 'from' => null, 'to' => null], $actor, $agent, $via, batch: false);
                } catch (\Throwable $e) {
                    report($e);
                }
            });
            $this->watchers->autoWatch($issue, $user);
        }
        if ($limited) {
            $warnings[] = ['code' => 'mention_rate_limited', 'message' => 'This agent reached its limit of '.config('pm.agent_mention_limit').' mentions an hour. The text was saved; the extra mentions notified nobody.'];
        }

        return $warnings;
    }

    /**
     * 5-R12: for each group of $project's workspace named by $handles (another workspace's handle names nothing), its people
     * who can see $project (its members, and workspace Owners and Admins, who see every project) and how many can't.
     * People come through the workspace's members, so someone who left the workspace is neither told nor counted.
     *
     * @param  list<string>  $handles
     * @return list<array{0: Group, 1: list<User>, 2: int}>
     */
    private function groupPeople(Project $project, array $handles): array
    {
        if (! $handles) {
            return [];
        }
        $workspace = $project->loadMissing('workspace')->workspace;
        $out = [];
        foreach (Group::where('workspace_id', $workspace->id)->whereIn('handle', $handles)->get()->sortBy(fn (Group $g) => array_search($g->handle, $handles, true)) as $group) {
            $people = $workspace->members()->whereIn('users.id', DB::table('group_user')->where('group_id', $group->id)->select('user_id'))->orderBy('users.id')->get();
            $onProject = DB::table('project_user')->where('project_id', $project->id)->whereIn('user_id', $people->modelKeys())->pluck('user_id')->all();
            $seeing = $people->filter(fn (User $u) => in_array($u->id, $onProject) || in_array($u->pivot->role, [WorkspaceRole::Owner->value, WorkspaceRole::Admin->value], true));
            $out[] = [$group, $seeing->values()->all(), $people->count() - $seeing->count()];
        }

        return $out;
    }

    /**
     * 3-R10: which of $issueIds hold a mention of $user they haven't answered, that is, no comment of theirs on the issue since.
     * A mention in a deleted comment doesn't count. shortcut: compared by second, a comment in the same second as the mention answers it.
     *
     * @param  Collection<int, int>  $issueIds
     * @return Collection<int, int>
     */
    public function unanswered(User $user, Collection $issueIds): Collection
    {
        return Mention::where('mentioned_user_id', $user->id)->whereIn('issue_id', $issueIds)
            ->where(fn ($q) => $q->whereNull('comment_id')->orWhereIn('comment_id', Comment::select('id')))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('comments')->whereColumn('comments.issue_id', 'mentions.issue_id')
                ->where('comments.user_id', $user->id)->whereNull('comments.deleted_at')->whereColumn('comments.created_at', '>=', 'mentions.created_at'))
            ->distinct()->pluck('issue_id');
    }
}
