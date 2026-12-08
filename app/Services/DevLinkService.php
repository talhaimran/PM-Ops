<?php

namespace App\Services;

use App\Jobs\RefreshPrChecks;
use App\Models\DevLink;
use App\Models\GithubConnection;
use App\Models\Issue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Spec 7.14 (7-D2, 7-R17, 7-R18): the only writer of dev_links. Links only keys of the connection's own project to its live
 * issues; builds every URL itself (never from the payload). The payload is untrusted: every field is type-checked here,
 * since GithubWebhookController checks only the signature and the repo.
 */
class DevLinkService
{
    public function __construct(private ActivityLogger $activity) {}

    public function handle(GithubConnection $connection, string $event, array $payload): void
    {
        $connection->loadMissing('project');
        match ($event) {
            'push' => $this->push($connection, $payload),
            // Tags aren't linked.
            'create' => ($payload['ref_type'] ?? null) === 'branch' ? $this->write($connection, [$this->branch($connection, self::text($payload['ref'] ?? null), null)]) : null,
            'delete' => ($payload['ref_type'] ?? null) === 'branch' && is_string($payload['ref'] ?? null)
                ? DB::table('dev_links')->where('github_connection_id', $connection->id)->where('type', 'branch')->where('external_id', "{$connection->repo}:{$payload['ref']}")->delete()
                : null,
            'pull_request' => $this->pullRequest($connection, $payload),
            'check_suite', 'check_run', 'status' => $this->checks($connection, $event, $payload),
            default => null,
        };
    }

    /** The connection's open and draft PR rows whose head is $sha (RefreshPrChecks reads and sets them). */
    public static function openPrs(GithubConnection $connection, string $sha): Builder
    {
        return DevLink::where('github_connection_id', $connection->id)->where('type', 'pr')->whereIn('state', ['open', 'draft'])->where('sha', $sha);
    }

    public function setCheckStatus(GithubConnection $connection, string $sha, ?string $status): void
    {
        self::openPrs($connection, $sha)->update(['check_status' => $status, 'updated_at' => now()]);
    }

    private function push(GithubConnection $connection, array $payload): void
    {
        $ref = self::text($payload['ref'] ?? null) ?? '';
        // Tags aren't linked; a deleted branch is the `delete` event's.
        if (! str_starts_with($ref, 'refs/heads/') || ! empty($payload['deleted'])) {
            return;
        }
        $items = [$this->branch($connection, substr($ref, 11), self::time(Arr::get($payload, 'head_commit.timestamp')))];
        foreach (is_array($payload['commits'] ?? null) ? $payload['commits'] : [] as $commit) {
            $sha = self::sha($commit['id'] ?? null);
            $message = self::text($commit['message'] ?? null);
            if ($sha === null || $message === null) {
                continue;
            }
            $items[] = [$this->numbers($connection, $message, false), [
                'type' => 'commit', 'external_id' => "{$connection->repo}@{$sha}", 'title' => Str::limit(rtrim(Str::before($message, "\n"), "\r"), 200, ''),
                'state' => null, 'sha' => $sha, 'url' => "https://github.com/{$connection->repo}/commit/{$sha}", 'source_updated_at' => self::time($commit['timestamp'] ?? null),
            ], false];
        }
        $this->write($connection, $items);
    }

    private function pullRequest(GithubConnection $connection, array $payload): void
    {
        $pr = $payload['pull_request'] ?? null;
        $number = is_array($pr) ? ($pr['number'] ?? null) : null;
        if (! is_int($number) || $number < 1) {
            return;
        }
        $title = self::text($pr['title'] ?? null) ?? '';
        $state = match (true) {
            ! empty($pr['merged']) => 'merged',
            ($pr['state'] ?? null) === 'closed' => 'closed',
            ! empty($pr['draft']) => 'draft',
            default => 'open',
        };
        $action = $payload['action'] ?? null;
        $numbers = array_values(array_unique([
            ...$this->numbers($connection, $title, false),
            ...$this->numbers($connection, self::text($pr['body'] ?? null) ?? '', false),
            ...$this->numbers($connection, self::text(Arr::get($pr, 'head.ref')) ?? '', true),
        ]));
        $this->write($connection, [[$numbers, [
            'type' => 'pr', 'external_id' => "{$connection->repo}#{$number}", 'title' => Str::limit($title, 255, ''), 'state' => $state,
            'sha' => self::sha(Arr::get($pr, 'head.sha')), 'url' => "https://github.com/{$connection->repo}/pull/{$number}",
            'source_updated_at' => self::time($pr['updated_at'] ?? null),
            // A new head: its checks are unknown until the next check event.
            ...($action === 'synchronize' ? ['check_status' => null] : []),
        ], in_array($action, ['opened', 'reopened', 'closed'], true) ? "#{$number} {$title}" : false]]);
    }

    private function checks(GithubConnection $connection, string $event, array $payload): void
    {
        $sha = self::sha(match ($event) {
            'check_suite' => Arr::get($payload, 'check_suite.head_sha'),
            'check_run' => Arr::get($payload, 'check_run.head_sha'),
            default => $payload['sha'] ?? null,
        });
        if ($sha !== null) {
            RefreshPrChecks::dispatch($connection->id, $sha);
        }
    }

    /** @return array{list<int>, array<string, mixed>, false} a branch's item, or none when it doesn't fit the columns */
    private function branch(GithubConnection $connection, ?string $branch, ?Carbon $at): array
    {
        $id = "{$connection->repo}:{$branch}";
        $url = "https://github.com/{$connection->repo}/tree/".rawurlencode((string) $branch);
        if ($branch === null || $branch === '' || mb_strlen($id) > 255 || strlen($url) > 500) {
            return [[], [], false];
        }

        return [$this->numbers($connection, $branch, true), [
            'type' => 'branch', 'external_id' => $id, 'title' => $branch, 'state' => null, 'sha' => null, 'url' => $url, 'source_updated_at' => $at ?? now(),
        ], false];
    }

    /**
     * One transaction for the delivery, as GitHub (via github, no user). Items are [issue numbers, row, PR activity text or false];
     * at most pm.github_max_links issue-item rows, the rest ignored.
     * shortcut: a key removed from a PR title later doesn't unlink; unlink on edit if people ask.
     *
     * @param  list<array{list<int>, array<string, mixed>, string|false}>  $items
     */
    private function write(GithubConnection $connection, array $items): void
    {
        $numbers = array_unique(array_merge(...array_column($items, 0)));
        if (! $numbers) {
            return;
        }
        // Live issues of the connection's own project only (7-D2); SoftDeletes leaves deleted ones out.
        $issues = Issue::where('project_id', $connection->project_id)->whereIn('number', $numbers)->get()->keyBy('number');
        $budget = (int) config('pm.github_max_links');
        $previous = app()->bound(ActivityLogger::VIA_BINDING) ? app(ActivityLogger::VIA_BINDING) : null;
        app()->instance(ActivityLogger::VIA_BINDING, 'github');
        try {
            DB::transaction(function () use ($connection, $items, $issues, &$budget) {
                foreach ($items as [$numbers, $row, $activity]) {
                    foreach ($numbers as $number) {
                        if (! ($issue = $issues[$number] ?? null)) {
                            continue;
                        }
                        if ($budget-- <= 0) {
                            return;
                        }
                        $this->upsert($connection, $issue->setRelation('project', $connection->project), $row, $activity);
                    }
                }
            });
        } finally {
            $previous !== null ? app()->instance(ActivityLogger::VIA_BINDING, $previous) : app()->forgetInstance(ActivityLogger::VIA_BINDING);
        }
    }

    /**
     * insertOrIgnore, then update only when the stored row is no newer than this event, so a replayed or late event never
     * overwrites a newer one. A PR's opened, merged or closed writes an activity row when its state moves into that group.
     */
    private function upsert(GithubConnection $connection, Issue $issue, array $row, string|false $activity): void
    {
        $key = ['issue_id' => $issue->id, 'type' => $row['type'], 'external_id' => $row['external_id']];
        $now = now();
        $before = null;
        $applied = DB::table('dev_links')->insertOrIgnore([...$row, ...$key, 'github_connection_id' => $connection->id, 'created_at' => $now, 'updated_at' => $now]) > 0;
        if (! $applied) {
            $before = DB::table('dev_links')->where($key)->lockForUpdate()->value('state');
            $applied = DB::table('dev_links')->where($key)
                ->where(fn ($q) => $q->whereNull('source_updated_at')->orWhere('source_updated_at', '<=', $row['source_updated_at']))
                ->update([...$row, 'github_connection_id' => $connection->id, 'updated_at' => $now]) > 0;
        }
        $group = fn (?string $state) => in_array($state, ['open', 'draft'], true) ? 'pr_opened' : ($state ? "pr_{$state}" : null);
        if ($activity !== false && $applied && $group($before) !== $group($row['state'])) {
            // Never a status change or a version bump; NotifyOnActivity and WebhookService ignore pr_* actions.
            $this->activity->log($issue, null, $group($row['state']), ['pr' => ['from' => null, 'to' => Str::limit($activity, 255, '')]]);
        }
    }

    /**
     * 7-R17: this project's issue numbers in $text, at most 50. Branches match case-insensitively at a word edge
     * (feature/web-12-login); commit messages and PR text need the uppercase key.
     *
     * @return list<int>
     */
    private function numbers(GithubConnection $connection, string $text, bool $branch): array
    {
        $key = preg_quote($connection->project->key, '/');
        preg_match_all($branch ? "/(?<![A-Za-z0-9]){$key}-(\d{1,9})(?!\d)/i" : "/(?<![\w-]){$key}-(\d{1,9})(?!\w)/", $text, $m);

        // shortcut: 50 keys per text, the rest ignored; raise it if a real commit names more.
        return array_slice(array_values(array_unique(array_map('intval', $m[1]))), 0, 50);
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function sha(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[0-9a-f]{40}$/D', $value) ? $value : null;
    }

    /** GitHub's ISO 8601 time in the app's timezone, or now when it's missing or unreadable. */
    private static function time(mixed $value): Carbon
    {
        try {
            return is_string($value) ? Carbon::parse($value)->setTimezone(config('app.timezone')) : now();
        } catch (Throwable) {
            return now();
        }
    }
}
