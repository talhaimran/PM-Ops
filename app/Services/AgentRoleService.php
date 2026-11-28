<?php

namespace App\Services;

use App\Models\AgentRole;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Step B (B-R5, B-R6, B-R11, B-R16): a workspace's custom agent roles and the apply switch of every role. Built-in
 * roles (no workspace) can't be edited or deleted; their switch lives in the workspace's agent_role_apply setting.
 */
class AgentRoleService
{
    public function __construct(private AuditLogger $audit) {}

    /** The built-in roles and this workspace's own; a custom role of another workspace is not found. */
    public function visible(Workspace $workspace)
    {
        return AgentRole::where(fn ($q) => $q->whereNull('workspace_id')->orWhere('workspace_id', $workspace->id));
    }

    /** @param  bool  $custom  only the workspace's own roles (built-in ones can't be edited or deleted); else a 404 */
    public function find(Workspace $workspace, int $id, bool $custom = false): AgentRole
    {
        return ($custom ? AgentRole::where('workspace_id', $workspace->id) : $this->visible($workspace))->findOrFail($id);
    }

    /** @param array{name: string, instructions: string, allowed_tools: list<string>, apply_mode?: string} $data */
    public function create(Workspace $workspace, User $actor, array $data): AgentRole
    {
        return $this->locked($workspace, function () use ($workspace, $actor, $data) {
            $name = $this->name($workspace, $data['name']);
            $role = AgentRole::create([
                'workspace_id' => $workspace->id, 'name' => $name, 'instructions' => $data['instructions'],
                'allowed_tools' => array_values($data['allowed_tools']), 'apply_mode' => $data['apply_mode'] ?? 'propose',
            ]);
            $this->audit->log('agent_role.created', $role, ['allowed_tools' => $role->allowed_tools, 'apply_mode' => $role->apply_mode], $workspace, $actor);

            return $role;
        });
    }

    /** Name, instructions and tools; the apply switch has its own setter. @param array{name: string, instructions: string, allowed_tools: list<string>} $data */
    public function update(Workspace $workspace, User $actor, AgentRole $role, array $data): AgentRole
    {
        return $this->locked($workspace, function () use ($workspace, $actor, $role, $data) {
            $role = $this->find($workspace, $role->id, custom: true);
            $role->fill(['name' => $this->name($workspace, $data['name'], $role), 'instructions' => $data['instructions'], 'allowed_tools' => array_values($data['allowed_tools'])]);
            $dirty = array_keys($role->getDirty());
            if ($dirty) {
                $shown = array_values(array_intersect($dirty, ['name', 'allowed_tools']));
                $before = array_combine($shown, array_map(fn ($k) => $role->getOriginal($k), $shown));
                $role->save();
                // The instructions are long and not logged, only that they changed.
                $this->audit->log('agent_role.updated', $role, [
                    'before' => $before, 'after' => array_combine($shown, array_map(fn ($k) => $role->{$k}, $shown)), 'instructions_changed' => in_array('instructions', $dirty, true),
                ], $workspace, $actor);
            }

            return $role;
        });
    }

    /** Past runs keep their copy of the role's name (role_id goes null). */
    public function delete(Workspace $workspace, User $actor, AgentRole $role): void
    {
        $this->locked($workspace, function () use ($workspace, $actor, $role) {
            $role = $this->find($workspace, $role->id, custom: true);
            $role->delete();
            $this->audit->log('agent_role.deleted', $role, [], $workspace, $actor);
        });
    }

    /** 'propose' | 'apply' (B-R6): built-in roles in the workspace's agent_role_apply setting, custom ones in apply_mode. */
    public function setApplyMode(Workspace $workspace, User $actor, AgentRole $role, string $mode): void
    {
        $this->locked($workspace, function () use ($workspace, $actor, $role, $mode) {
            $role = $this->find($workspace, $role->id);
            $before = $role->appliesDirectly($workspace) ? 'apply' : 'propose';
            if ($before === $mode) {
                return;
            }
            if ($role->workspace_id === null) {
                $map = $workspace->setting('agent_role_apply') ?? [];
                $mode === 'apply' ? $map[$role->id] = 'apply' : $map = array_diff_key($map, [$role->id => 1]);
                $workspace->forceFill(['settings' => [...($workspace->settings ?? []), 'agent_role_apply' => $map]])->save();
            } else {
                $role->forceFill(['apply_mode' => $mode])->save();
            }
            $this->audit->log('agent_role.apply_mode_changed', $role, ['role' => $role->name, 'before' => $before, 'after' => $mode], $workspace, $actor);
        });
    }

    /** Unique among the workspace's roles, not a built-in's name, and never "Instruction" (a run with no role is a typed instruction under that name). */
    private function name(Workspace $workspace, string $name, ?AgentRole $except = null): string
    {
        $name = trim($name);
        $builtIn = AgentRole::whereNull('workspace_id')->pluck('name')->first(fn ($n) => strcasecmp($n, $name) === 0);
        if ($builtIn || strcasecmp($name, 'Instruction') === 0) {
            throw ValidationException::withMessages(['name' => '"'.($builtIn ?? 'Instruction').'" is already used by a built-in role or typed instruction. Pick another name.']);
        }
        // The column's collation makes this case-insensitive.
        if (AgentRole::where('workspace_id', $workspace->id)->where('name', $name)->when($except, fn ($q) => $q->whereKeyNot($except->id))->exists()) {
            throw ValidationException::withMessages(['name' => "A role named \"{$name}\" already exists."]);
        }

        return $name;
    }

    /** The workspace row is locked, so two admins can't claim the same name or flip one switch at once; $workspace is refreshed under it. */
    private function locked(Workspace $workspace, \Closure $fn): mixed
    {
        return DB::transaction(function () use ($workspace, $fn) {
            Workspace::whereKey($workspace->id)->lockForUpdate()->firstOrFail();
            $workspace->refresh();

            return $fn();
        });
    }
}
