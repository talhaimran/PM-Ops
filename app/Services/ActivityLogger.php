<?php

namespace App\Services;

use App\Events\ActivityRecorded;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\AgentRun;
use App\Models\ApprovalRequest;
use App\Models\Issue;
use App\Models\User;
use App\Support\HistoryWindow;
use Illuminate\Support\Arr;
use Laravel\Sanctum\PersonalAccessToken;

class ActivityLogger
{
    public const CHANGES_CAP = 200;

    /** Container key set by the MCP server so activity records "mcp" instead of "api". */
    public const VIA_BINDING = 'pm.via';

    /** Container key set while a person decides an approval request, so the entry links the agent and the request. */
    private const APPROVAL_BINDING = 'pm.approval';

    /** Container key set while an in-app agent run works (B-R1): its starter acts as the run's agent. */
    public const RUN_BINDING = 'pm.run';

    /** Container key set while a person applies a run's changes (B-R7): the rows stay theirs but name the run and its agent. */
    private const APPLY_BINDING = 'pm.run_apply';

    /** @param array<string, array{from: mixed, to: mixed}>|null $changes */
    public function log(Issue $issue, ?User $user, string $action, ?array $changes = null): Activity
    {
        $approval = self::approval();
        if ($approval) {
            // shortcut: the request link lives in `changes` (no activities column in step A); move it to a column with agent_run_id (step B).
            $changes = [...($changes ?? []), 'approval_request' => ['id' => $approval->id, 'to' => $approval->action['to_status']]];
        }

        $activity = $issue->activities()->create([
            'action' => $action,
            'changes' => $changes,
            // The issue's version after this change (spec 7.11), so changesSince() is one query.
            'issue_version' => $issue->version,
            // An OAuth token has no name of its own: it is the agent's.
            'token_name' => self::token($user)?->name ?? $user?->agent()?->name,
            ...self::attribution($user),
            'agent_run_id' => self::run($user)?->id ?? self::applying()?->id,
        ]);
        // 7-R5: the webhook outbox rows go in this transaction (dispatched after commit); never fails the change. Resolved
        // here, not injected: most callers of the logger never need it.
        app(WebhookService::class)->fromActivity($activity, $issue, $user);
        // 3-R1: after commit, so a rolled-back change emits nothing.
        event(new ActivityRecorded($activity));

        return $activity;
    }

    /**
     * Spec 7.11: what changed on $issue after $version, one entry per field: the value it had first, the value it has
     * now, and who made that last change ("{Owner}'s agent" when an agent did). Only $issue's own rows are read, and only
     * what $viewer may see (hideUnseenOriginals). 10-R7: rows before the history window are left out like older ones
     * (`$truncated`), so a caller never takes a hidden change as no change.
     *
     * @return list<array{field: string, from: mixed, to: mixed, by: ?string, agent: ?string, via: string, at: string}>
     */
    public function changesSince(Issue $issue, int $version, User $viewer, ?bool &$truncated = null): array
    {
        $changes = [];
        // Only the newest CHANGES_CAP rows are read; $truncated says older ones were left out, so a field's `from` is then
        // its value before the oldest row read. The conflict itself is decided by the version, never by this list.
        $rows = $issue->activities()->with(['user', 'agent.owner'])->where('issue_version', '>', $version)->whereNotNull('changes')
            // Links aren't fields of the issue (and name another issue the reader may not see, 2-D2); files aren't either.
            ->whereNotIn('action', ['linked', 'unlinked', 'attached', 'attachment_deleted', 'attachment_restored', 'pr_opened', 'pr_merged', 'pr_closed'])
            ->orderByDesc('id')->limit(self::CHANGES_CAP + 1)->get();
        $start = HistoryWindow::start($issue->loadMissing('project.workspace')->project->workspace);
        $truncated = $rows->count() > self::CHANGES_CAP || ($start && $rows->contains(fn (Activity $a) => $a->created_at->lt($start)));
        $rows = $rows->take(self::CHANGES_CAP)->reject(fn (Activity $a) => $start && $a->created_at->lt($start))->reverse();
        self::hideUnseenOriginals($rows, $viewer);
        foreach ($rows as $row) {
            // approval_request is the link to an agent's request (A2), not a field; a person decided it, so no agent acted.
            $approval = isset($row->changes['approval_request']);
            foreach (collect($row->changes)->except(['approval_request', 'comment_id']) as $field => $change) {
                $from = isset($changes[$field]) ? $changes[$field]['from'] : $change['from'];
                // Moved to the end, so the last entry is always the newest change (the dialog's "Changed by").
                unset($changes[$field]);
                $changes[$field] = [
                    'field' => $field,
                    'from' => $from,
                    'to' => $change['to'],
                    'by' => $row->user?->name,
                    'agent' => $row->agent && ! $approval ? self::agentLabel($row->agent) : null,
                    'via' => $row->via,
                    'at' => $row->created_at->toIso8601String(),
                ];
            }
        }

        return array_values($changes);
    }

    /**
     * 2-D2: drop each `duplicate_of`, `shifted_by` and `parent` change naming an issue $viewer can't see (an Initiative may sit in
     * another project, 9-R7), in place, with one query for all $rows.
     * Redacted rather than hidden: the same row holds the status, resolution or date changes, which the reader may see.
     * Keys are matched as stored, so one whose project was renamed since is dropped too.
     *
     * @param  iterable<Activity>  $rows
     */
    public static function hideUnseenOriginals(iterable $rows, User $viewer): void
    {
        $named = collect($rows)->flatMap(fn (Activity $a) => collect(['duplicate_of', 'shifted_by', 'parent'])
            ->crossJoin(['from', 'to'])->filter(fn ($f) => isset($a->changes[$f[0]][$f[1]]))->map(fn ($f) => [$a, ...$f]));
        $seen = Issue::visibleKeys($viewer, $named->map(fn ($n) => $n[0]->changes[$n[1]][$n[2]]));
        foreach ($named as [$a, $field, $side]) {
            if (isset($a->changes[$field][$side]) && ! $seen->contains(strtoupper((string) $a->changes[$field][$side]))) {
                $a->changes = Arr::except($a->changes, $field);
            }
        }
    }

    /** "Alex's agent": the owner's first name, as the UI's AgentLabel shows it (spec 5.1). */
    public static function agentLabel(Agent $agent): string
    {
        return $agent->owner ? strtok($agent->owner->name, ' ')."'s agent" : $agent->name;
    }

    /** "Sam moved WEB-1 to Done" or "Sam's agent changed title, priority on WEB-1": changesSince() in one line. */
    public static function describe(array $changes, string $key): string
    {
        $last = end($changes);
        $who = $last ? ($last['agent'] ?? $last['by'] ?? 'Someone') : 'Someone';
        $status = collect($changes)->firstWhere('field', 'status');

        return match (true) {
            ! $changes => "{$key} changed",
            $status !== null => "{$who} moved {$key} to {$status['to']}",
            // Field names as the activity log shows them ("story points").
            default => "{$who} changed ".collect($changes)->pluck('field')->map(fn ($f) => str_replace('_', ' ', $f))->implode(', ')." on {$key}",
        };
    }

    /** Who, which agent and how: the one source for activity and history rows. */
    public static function attribution(?User $user): array
    {
        // No agent_run_id: the history tables have none. Activity, audit and inbox rows add it from run().
        return ['user_id' => $user?->id, 'agent_id' => self::approval()?->agent_id ?? self::applying()?->agent_id ?? $user?->agent()?->id, 'via' => self::via($user)];
    }

    /** The run being worked, when $user is its starter (or, with no $user, any bound run). */
    public static function run(?User $user = null): ?AgentRun
    {
        $run = app()->bound(self::RUN_BINDING) ? app(self::RUN_BINDING) : null;

        return $run && ($user === null || $run->user_id === $user->id) ? $run : null;
    }

    /** B-R1: run $work as $run's agent, so every row it writes names the agent and the run. The previous binding comes back after. */
    public static function forRun(AgentRun $run, callable $work): mixed
    {
        $previous = self::run();
        app()->instance(self::RUN_BINDING, $run);
        try {
            return $work();
        } finally {
            $previous ? app()->instance(self::RUN_BINDING, $previous) : app()->forgetInstance(self::RUN_BINDING);
        }
    }

    /** B-R7: run $apply with its rows made by the person applying, linked to $run and its agent (via stays theirs). The previous binding comes back after. */
    public static function forRunApply(AgentRun $run, callable $apply): mixed
    {
        $previous = self::applying();
        app()->instance(self::APPLY_BINDING, $run);
        try {
            return $apply();
        } finally {
            $previous ? app()->instance(self::APPLY_BINDING, $previous) : app()->forgetInstance(self::APPLY_BINDING);
        }
    }

    private static function applying(): ?AgentRun
    {
        return app()->bound(self::APPLY_BINDING) ? app(self::APPLY_BINDING) : null;
    }

    private static function approval(): ?ApprovalRequest
    {
        return app()->bound(self::APPROVAL_BINDING) ? app(self::APPROVAL_BINDING) : null;
    }

    /** Run $decide with its activity entries made by the decider but linked to the request and the agent that asked (A2). */
    public static function forApproval(ApprovalRequest $approval, callable $decide): mixed
    {
        app()->instance(self::APPROVAL_BINDING, $approval);
        try {
            return $decide();
        } finally {
            app()->forgetInstance(self::APPROVAL_BINDING);
        }
    }

    /** How the change came in: agent_run (an in-app run), mcp (set by the MCP server), api (a bearer token), else web. AuditLogger uses it too. */
    public static function via(?User $user): string
    {
        if (self::run($user)) {
            return 'agent_run';
        }

        return app()->bound(self::VIA_BINDING) ? app(self::VIA_BINDING) : ($user?->viaToken() ? 'api' : 'web');
    }

    public static function token(?User $user): ?PersonalAccessToken
    {
        $token = $user?->currentAccessToken();

        return $token instanceof PersonalAccessToken ? $token : null;
    }
}
