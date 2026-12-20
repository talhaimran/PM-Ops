<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\Agent;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\Project;
use App\Models\Sprint;
use App\Models\User;
use App\Models\Version;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Spec 7.14 (7-R6, 7-D1): the only shape a webhook sends. Built from the database at emit time; people by name only (no email
 * address, mentions included), and only the webhook's own project: another project's issue key is never named.
 */
class WebhookPayload
{
    public const HIDDEN = "another project's issue";

    /** Changes whose value is an issue key. */
    private const KEYED = ['duplicate_of', 'shifted_by', 'cloned_from', 'epic', 'parent'];

    /**
     * An email address, in linear time (claude-security F1): the lookbehind means a match can only start at the beginning of a
     * run of local-part characters, so a long run is scanned once, not once per position. Lengths aren't capped: a capped
     * pattern would leave an over-long address in the payload unscrubbed.
     */
    private const EMAIL = '/(?<![A-Za-z0-9._%+-])[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+/';

    /**
     * `activity` in $data gives the actor's via and agent as recorded; without it they come from ActivityLogger::attribution($actor) now.
     *
     * @param  array{issue?: Issue, comment?: Comment, sprint?: Sprint, version?: Version, moved_to?: ?string, changes?: array, activity?: Activity}  $data
     */
    public static function build(Project $project, string $event, array $data, ?User $actor): array
    {
        $project->loadMissing('workspace');
        $issue = isset($data['issue']) ? Issue::withTrashed()->with(['status', 'assignee', 'reporter', 'labels', 'fixVersions', 'affectsVersions', 'sprint', 'parent.parent'])->find($data['issue']->id) : null;
        $comment = $data['comment'] ?? null;
        $sprint = $data['sprint'] ?? null;
        $version = $data['version'] ?? null;

        $payload = [
            'id' => (string) Str::ulid(),
            'event' => $event,
            'occurred_at' => now()->toIso8601String(),
            'workspace' => ['slug' => $project->workspace->slug],
            'project' => ['key' => $project->key, 'name' => $project->name],
            'issue' => $issue ? self::issue($project, $issue) : null,
            'comment' => $comment ? self::comment($comment, $event === 'comment.deleted') : null,
            'sprint' => $sprint ? ['name' => $sprint->name, 'state' => $sprint->state->value, 'start_date' => $sprint->start_date?->format('Y-m-d'), 'end_date' => $sprint->end_date?->format('Y-m-d')] : null,
            'version' => $version ? self::version($project, $version, $data['moved_to'] ?? null) : null,
            'changes' => self::changes($project, $data['changes'] ?? []),
            'actor' => self::actor($actor, $data['activity'] ?? null),
        ];

        $payload = self::withoutEmails($project, $payload);
        // Always a JSON object, even with nothing in it (after the email scrub, which doesn't walk objects).
        $payload['changes'] = (object) $payload['changes'];
        if ($payload['issue']) {
            $payload['issue']['custom_fields'] = (object) $payload['issue']['custom_fields'];
        }

        return $payload;
    }

    private static function issue(Project $project, Issue $issue): array
    {
        $key = "{$project->key}-{$issue->number}";
        $other = fn (?Issue $i) => $i ? ($i->project_id === $project->id ? "{$project->key}-{$i->number}" : self::HIDDEN) : null;

        return [
            'key' => $key,
            'title' => $issue->title,
            'type' => $issue->issueType->name,
            'status' => $issue->status->name,
            'category' => $issue->status->category->value,
            'resolution' => $issue->resolution?->value,
            'priority' => $issue->priority->value,
            'assignee' => self::person($issue->assignee),
            'reporter' => self::person($issue->reporter),
            'labels' => $issue->labels->pluck('name')->all(),
            'fix_versions' => $issue->fixVersions->pluck('name')->all(),
            'affects_versions' => $issue->affectsVersions->pluck('name')->all(),
            'estimate' => $issue->estimate(),
            'estimate_unit' => $project->estimate_unit,
            'story_points' => $issue->story_points,
            'estimate_hours' => $issue->estimate_hours,
            'due_date' => $issue->due_date?->format('Y-m-d'),
            'start_date' => $issue->start_date?->format('Y-m-d'),
            'sprint' => $issue->sprint?->name,
            'parent' => $other($issue->parent),
            // 9-D2: the nearest epic above, always in this project.
            'epic' => $other($issue->nearestEpic()),
            'description' => $issue->description,
            // 11-R13: people by name only (7-D1).
            'custom_fields' => app(FieldValueService::class)->present($issue, 'name'),
            'url' => route('issues.show', ['workspace' => $project->workspace->slug, 'key' => $key]),
            'created_at' => $issue->created_at?->toIso8601String(),
            'updated_at' => $issue->updated_at?->toIso8601String(),
            'deleted' => $issue->trashed(),
        ];
    }

    /** 8-R11: counts over this project's live issues with it as a fix version; no issue keys, no notes, no people. */
    private static function version(Project $project, Version $version, ?string $movedTo): array
    {
        $issues = fn () => Issue::where('issues.project_id', $project->id)->whereHas('fixVersions', fn ($v) => $v->whereKey($version->id));

        return [
            'name' => $version->name,
            'description' => $version->description,
            'status' => $version->status->value,
            'start_date' => $version->start_date?->format('Y-m-d'),
            'release_date' => $version->release_date?->format('Y-m-d'),
            'released_at' => $version->released_at?->toIso8601String(),
            'issues' => ['total' => $issues()->count(), 'resolved' => $issues()->whereNotNull('issues.resolution')->count(), 'open' => $issues()->open()->count()],
            'open_issues_moved_to' => $movedTo,
        ];
    }

    /** A deleted comment's body is never sent. */
    private static function comment(Comment $comment, bool $deleted): array
    {
        $comment->loadMissing('author');

        return [
            'id' => $comment->id,
            ...($deleted ? [] : ['body' => $comment->body]),
            'author' => self::person($comment->author),
            'agent' => $comment->agent_id !== null,
        ];
    }

    /** The activity row's changes minus the internal links; another project's issue keys become HIDDEN. */
    private static function changes(Project $project, array $changes): array
    {
        $ours = fn ($key) => $key === null || str_starts_with(strtoupper((string) $key), strtoupper($project->key).'-');
        $changes = Arr::except($changes, ['approval_request', 'comment_id']);
        foreach (self::KEYED as $field) {
            foreach (['from', 'to'] as $side) {
                if (isset($changes[$field][$side]) && ! $ours($changes[$field][$side])) {
                    $changes[$field][$side] = self::HIDDEN;
                }
            }
        }
        if (isset($changes['link'])) {
            // "blocks OPS-3": the other issue is named only when it is this project's.
            $other = Issue::withTrashed()->find($changes['link']['issue_id'] ?? 0);
            $hide = fn (?string $text) => $text === null || $other?->project_id === $project->id ? $text : preg_replace('/\S+$/', self::HIDDEN, $text);
            $changes['link'] = ['from' => $hide($changes['link']['from'] ?? null), 'to' => $hide($changes['link']['to'] ?? null)];
        }

        return $changes;
    }

    /** A person's change, or an agent's (its owner's name, agent: true and its label); a person deciding an agent's request is the person's. */
    private static function actor(?User $actor, ?Activity $activity): array
    {
        $agentId = $activity ? (isset($activity->changes['approval_request']) ? null : $activity->agent_id) : ActivityLogger::attribution($actor)['agent_id'];
        $agent = $agentId ? Agent::with('owner')->find($agentId) : null;

        return [
            'name' => $actor?->name,
            'via' => $activity?->via ?? ($actor ? ActivityLogger::via($actor) : 'system'),
            'agent' => $agent !== null,
            'agent_name' => $agent ? ActivityLogger::agentLabel($agent) : null,
        ];
    }

    private static function person(?User $user): ?array
    {
        return $user ? ['name' => $user->name] : null;
    }

    /**
     * 7-D1: no email address anywhere in the payload. A member of $project's workspace (an assignee change, an @mention)
     * becomes their name; every other address becomes [email], so nothing about another workspace's people is ever looked up or sent.
     */
    private static function withoutEmails(Project $project, array $payload): array
    {
        // Per string field, and only those with an @: never one scan over the whole JSON.
        $found = [];
        array_walk_recursive($payload, function ($value) use (&$found) {
            if (is_string($value) && str_contains($value, '@') && preg_match_all(self::EMAIL, $value, $m)) {
                array_push($found, ...$m[0]);
            }
        });
        $emails = array_values(array_unique(array_map('strtolower', $found)));
        if (! $emails) {
            return $payload;
        }
        $names = $project->workspace->allMembers()->whereIn('users.email', $emails)->pluck('users.name', 'users.email')
            ->mapWithKeys(fn ($name, $email) => [strtolower($email) => $name]);
        array_walk_recursive($payload, function (&$value) use ($names) {
            if (is_string($value) && str_contains($value, '@')) {
                $value = preg_replace_callback(self::EMAIL, fn ($m) => $names[strtolower($m[0])] ?? '[email]', $value);
            }
        });

        return $payload;
    }
}
