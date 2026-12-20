<?php

namespace App\Policies;

use App\Enums\ProjectRole;
use App\Enums\WorkspaceRole;
use App\Http\Middleware\EnsureWorkspaceWritable;
use App\Models\CustomField;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * 11-R5 (spec 7.6 "edit rule as workflows", spec 5): the field library and a type's fields, web only and people only.
 * Services check it themselves (no routes in PR 1), so it also refuses a support session and a read-only workspace.
 * `update` reads which projects hold values, so CustomFieldService calls it with the field row locked.
 */
class FieldPolicy
{
    /** Workspace Owners and Admins, and any project Admin. */
    public function create(User $user, Workspace $workspace): Response
    {
        return $this->guard($user, $workspace) ?? match (true) {
            $this->workspaceAdmin($user, $workspace), $this->adminProjects($user, $workspace)->containsStrict(null) => Response::allow(),
            default => Response::deny('Only Owners, Admins and project Admins can add fields.'),
        };
    }

    /** Reading the library (Settings → Fields): who may create one, with no writable-workspace check, so a read-only workspace stays readable. */
    public function view(User $user, Workspace $workspace): Response
    {
        if ($user->viaToken()) {
            return Response::deny('Only people can change fields and issue types. Do this in the web app.');
        }

        return match (true) {
            $this->workspaceAdmin($user, $workspace), $this->adminProjects($user, $workspace)->containsStrict(null) => Response::allow(),
            default => Response::deny('Only Owners, Admins and project Admins can see fields settings.'),
        };
    }

    /**
     * `update` for many fields at once (the page's can_edit): the same rule in a fixed number of queries.
     *
     * @param  list<int>  $fieldIds
     * @return array<int, bool> by field id
     */
    public function editable(User $user, Workspace $workspace, array $fieldIds): array
    {
        $all = fn (bool $to) => array_fill_keys($fieldIds, $to);
        if ($this->guard($user, $workspace)) {
            return $all(false);
        }
        if ($this->workspaceAdmin($user, $workspace)) {
            return $all(true);
        }
        $mine = $this->adminProjects($user, $workspace);
        if (! $mine->containsStrict(null)) {
            return $all(false);
        }
        $outside = DB::table('issue_field_values')->join('issues', 'issues.id', '=', 'issue_field_values.issue_id')->whereIn('issue_field_values.custom_field_id', $fieldIds)
            ->whereNotIn('issues.project_id', $mine->keys())->distinct()->pluck('issue_field_values.custom_field_id')->flip();

        return array_map(fn ($id) => ! $outside->has($id), array_combine($fieldIds, $fieldIds));
    }

    /**
     * Owners and Admins; a project Admin (of a live project) when they administer every project with an issue holding a
     * value of it. An archived project they administer still covers its values; it just grants no right on its own.
     */
    public function update(User $user, CustomField $field): Response
    {
        $workspace = $field->workspace()->firstOrFail();
        if ($denied = $this->guard($user, $workspace)) {
            return $denied;
        }
        if ($this->workspaceAdmin($user, $workspace)) {
            return Response::allow();
        }
        $mine = $this->adminProjects($user, $workspace);
        if (! $mine->containsStrict(null)) {
            return Response::deny('Only Owners, Admins and project Admins can change fields.');
        }
        // Soft-deleted issues count; no project is named (a hidden one must not be hinted).
        $outside = DB::table('issue_field_values')->join('issues', 'issues.id', '=', 'issue_field_values.issue_id')
            ->where('issue_field_values.custom_field_id', $field->id)->whereNotIn('issues.project_id', $mine->keys())->exists();

        return $outside ? Response::deny("Ask a workspace Admin: {$field->name} is used in projects you don't administer.") : Response::allow();
    }

    public function archive(User $user, CustomField $field): Response
    {
        return $this->update($user, $field);
    }

    public function restore(User $user, CustomField $field): Response
    {
        return $this->update($user, $field);
    }

    public function delete(User $user, CustomField $field): Response
    {
        return $this->update($user, $field);
    }

    /** A type's fields and template stay with type management (9-R5): Owners and Admins. */
    public function bind(User $user, Workspace $workspace): Response
    {
        return $this->guard($user, $workspace) ?? Gate::forUser($user)->inspect('manageIssueTypes', $workspace);
    }

    private function guard(User $user, Workspace $workspace): ?Response
    {
        if ($user->viaToken()) {
            return Response::deny('Only people can change fields and issue types. Do this in the web app.');
        }
        $refusal = EnsureWorkspaceWritable::refusal($workspace, app()->bound('request') && request()->attributes->has('support_session'));

        return $refusal ? Response::deny($refusal['message']) : null;
    }

    private function workspaceAdmin(User $user, Workspace $workspace): bool
    {
        return in_array($user->workspaceRole($workspace), [WorkspaceRole::Owner, WorkspaceRole::Admin], true);
    }

    /**
     * This workspace's projects $user is Admin of (a member of the workspace only), id => archived_at. Only a live one
     * (null) makes them a project Admin here: archived projects grant no write rights (5-R2).
     */
    private function adminProjects(User $user, Workspace $workspace): Collection
    {
        if (! $user->workspaceRole($workspace)) {
            return collect();
        }

        return DB::table('project_user')->join('projects', 'projects.id', '=', 'project_user.project_id')->where('projects.workspace_id', $workspace->id)
            ->where('project_user.user_id', $user->id)->where('project_user.role', ProjectRole::Admin->value)->pluck('projects.archived_at', 'projects.id');
    }
}
