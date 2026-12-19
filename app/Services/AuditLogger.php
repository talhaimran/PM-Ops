<?php

namespace App\Services;

use App\Events\AuditRecorded;
use App\Models\Agent;
use App\Models\AgentRole;
use App\Models\AuditLog;
use App\Models\CustomField;
use App\Models\Dashboard;
use App\Models\GithubConnection;
use App\Models\Group;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Project;
use App\Models\ProjectCategory;
use App\Models\Status;
use App\Models\User;
use App\Models\Version;
use App\Models\Webhook;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Spec 7.0d: admin and security events, append-only. Issue changes stay in ActivityLogger. Callers pass labels and
 * metadata, never a password, token, secret or recovery code (AuditLogTest sweeps for them).
 */
class AuditLogger
{
    public function __construct(private CurrentWorkspace $current) {}

    /** Workspace defaults to the current one; actor to the signed-in user unless $actorType is "system". */
    public function log(string $action, ?Model $target = null, array $metadata = [], ?Workspace $workspace = null, ?User $actor = null, string $actorType = 'user'): void
    {
        $actor ??= $actorType === 'user' ? auth()->user() : null;
        $workspace ??= $this->current->id() ? $this->current->get() : null;

        $this->write($workspace?->id, $action, $target, $metadata, $actor, $actorType);
    }

    /** Scheduled jobs: no actor and an explicit workspace (null for rows that outlive it, like workspace.deleted). */
    public function system(string $action, ?Model $target, ?Workspace $workspace, array $metadata = []): void
    {
        $this->write($workspace?->id, $action, $target, $metadata, null, 'system');
    }

    /** The internal admin API (3-R18): actor type staff with their name and email, or system when none was sent. */
    public function staff(string $action, ?Model $target, Workspace $workspace, ?array $staff, array $metadata = []): void
    {
        $staff = $staff ? ['name' => $staff['name'], 'email' => $staff['email']] : null;
        $this->write($workspace->id, $action, $target, $staff ? [...$metadata, 'staff' => $staff] : $metadata, null, $staff ? 'staff' : 'system');
    }

    /** Sign-in events go to every workspace the user belongs to; with no user or no workspace, one unscoped row. */
    public function forEveryWorkspaceOf(?User $user, string $action, array $metadata = []): void
    {
        $ids = $user ? $user->workspaces()->pluck('workspaces.id')->all() : [];
        foreach ($ids ?: [null] as $id) {
            $this->write($id, $action, $user, $metadata, $user, 'user');
        }
    }

    private function write(?int $workspaceId, string $action, ?Model $target, array $metadata, ?User $actor, string $actorType): void
    {
        $request = app()->bound('request') ? request() : null;
        // 3-R19: in a support session the staff member acted, not the user they view as.
        if ($actorType === 'user' && ($support = $request?->attributes->get('support_session'))) {
            [$actor, $actorType] = [null, 'staff'];
            $metadata = [...$metadata, 'staff' => ['name' => $support->staff_name, 'email' => $support->staff_email]];
        }

        $log = AuditLog::create([
            'workspace_id' => $workspaceId,
            'actor_user_id' => $actor?->id,
            'actor_type' => $actorType,
            'agent_id' => $actor?->agent()?->id,
            'agent_run_id' => ActivityLogger::run($actor)?->id,
            'via' => $actorType === 'user' ? ActivityLogger::via($actor) : 'system',
            'action' => $action,
            'target_type' => $target ? $this->type($target) : null,
            'target_id' => $target?->getKey(),
            'target_label' => $target ? $this->label($target) : null,
            'metadata' => $metadata ?: null,
            'ip' => $request?->ip(),
            'user_agent' => $request?->userAgent() ? Str::limit($request->userAgent(), 500, '') : null,
        ]);
        // 3-R1: after commit, so a rolled-back change emits nothing.
        event(new AuditRecorded($log));
    }

    private function type(Model $target): string
    {
        return match (true) {
            $target instanceof PersonalAccessToken => 'token',
            $target instanceof WorkspaceInvitation => 'invitation',
            default => Str::snake(class_basename($target)),
        };
    }

    /** Kept on the row, so the log still reads after the target is deleted. */
    private function label(Model $target): ?string
    {
        return match (true) {
            $target instanceof Workspace => $target->name,
            $target instanceof Project, $target instanceof Issue => $target->key,
            $target instanceof User, $target instanceof WorkspaceInvitation => $target->email,
            $target instanceof PersonalAccessToken => $target->name,
            $target instanceof Agent => $target->label(),
            // Host and path only: receivers put tokens in the query.
            $target instanceof Webhook => $target->shownUrl(),
            $target instanceof GithubConnection => $target->repo,
            $target instanceof Status, $target instanceof IssueType, $target instanceof CustomField, $target instanceof Version, $target instanceof AgentRole, $target instanceof ProjectCategory, $target instanceof Group, $target instanceof Dashboard => $target->name,
            default => null,
        };
    }
}
