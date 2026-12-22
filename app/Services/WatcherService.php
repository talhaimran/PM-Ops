<?php

namespace App\Services;

use App\Enums\WorkspaceRole;
use App\Http\Middleware\EnsureWorkspaceWritable;
use App\Models\Issue;
use App\Models\IssueWatcher;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Spec 7.10: who watches an issue. Authorization is the caller's (IssuePolicy::watch / unwatch); target() itself checks watchOthers / unwatchOthers
 * before it looks an email up. The rest only writes.
 * A watcher counts (list, count, `watching`) only while they can still see the issue's project: a member of it, or an
 * Owner or Admin of its workspace. Rows of people who lost access stay in the table but are never counted or shown.
 */
class WatcherService
{
    /** $actor is who asked (kept for the notifications in step 3's next slices); a manual watch upgrades an existing auto row. */
    public function watch(Issue $issue, User $user, User $actor, string $source = 'manual'): void
    {
        if ($source !== 'manual') {
            // autoWatch: inside its caller's write, which already holds its project and workspace rows.
            IssueWatcher::insertOrIgnore(['issue_id' => $issue->id, 'user_id' => $user->id, 'source' => $source, 'created_at' => now(), 'updated_at' => now()]);

            return;
        }
        DB::transaction(function () use ($issue, $user) {
            // The project row, then the workspace row (both shared): a suspension can't commit between the check and the write (3-R16).
            EnsureWorkspaceWritable::lockProjects($issue->project_id);
            IssueWatcher::insertOrIgnore(['issue_id' => $issue->id, 'user_id' => $user->id, 'source' => 'manual', 'created_at' => now(), 'updated_at' => now()]);
            // An explicit watch outranks an earlier auto one; autoWatch never lowers it (insertOrIgnore keeps the row).
            IssueWatcher::where('issue_id', $issue->id)->where('user_id', $user->id)->where('source', 'auto')->update(['source' => 'manual']);
        });
    }

    public function unwatch(Issue $issue, User $user, User $actor): void
    {
        DB::transaction(function () use ($issue, $user) {
            EnsureWorkspaceWritable::lockProjects($issue->project_id);
            IssueWatcher::where('issue_id', $issue->id)->where('user_id', $user->id)->delete();
        });
    }

    /**
     * 3-R2: reporter, assignee and commenters start watching, unless they turned auto_watch off or can't see the project.
     * shortcut: one membership query per autoWatch call (about 2 per issue on bulk create), batch the check if bulk create gets slow.
     */
    public function autoWatch(Issue $issue, User $user): void
    {
        if ($user->auto_watch && DB::table('project_user')->where('project_id', $issue->project_id)->where('user_id', $user->id)->exists()) {
            $this->watch($issue, $user, $user, 'auto');
        }
    }

    /** @return Collection<int, User> */
    public function watchers(Issue $issue): Collection
    {
        $seeing = fn ($q) => $q->whereIn('id', DB::table('project_user')->where('project_id', $issue->project_id)->select('user_id'))
            ->orWhereIn('id', DB::table('workspace_user')->whereIn('role', [WorkspaceRole::Owner->value, WorkspaceRole::Admin->value])
                ->where('workspace_id', DB::table('projects')->where('id', $issue->project_id)->select('workspace_id'))->select('user_id'));

        return User::whereIn('id', IssueWatcher::where('issue_id', $issue->id)->select('user_id'))->where($seeing)->orderBy('name')->orderBy('id')->get(['id', 'name', 'email']);
    }

    public function isWatching(Issue $issue, User $user): bool
    {
        return $this->watchers($issue)->contains('id', $user->id);
    }

    /** What IssueResource shows on the single issue. @return array{watchers_count: int, watching: bool, watchers: list<array{id: int, name: string, email: string}>} */
    public function summary(Issue $issue, User $viewer): array
    {
        $watchers = $this->watchers($issue);

        return [
            'watchers_count' => $watchers->count(),
            'watching' => $watchers->contains('id', $viewer->id),
            'watchers' => $watchers->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email])->all(),
        ];
    }

    /** The person to watch or unwatch: $email (a member of the issue's project), or $actor when absent. */
    public function target(Issue $issue, ?string $email, User $actor, string $ability = 'watch'): User
    {
        $email = strtolower(trim((string) $email));
        if ($email === '' || $email === strtolower($actor->email)) {
            return $actor;
        }
        // Before the lookup: its error lists the project's members.
        Gate::forUser($actor)->authorize($ability.'Others', $issue);
        $user = $issue->project->activeMembers()->where('email', $email)->first();
        if (! $user) {
            $emails = $issue->project->activeMembers()->orderBy('email')->limit(50)->pluck('email')->implode(', ');
            throw ValidationException::withMessages(['user' => "{$email} is not a member of {$issue->project->key}. Add one of: {$emails}."]);
        }

        return $user;
    }
}
