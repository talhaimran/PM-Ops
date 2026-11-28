<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\AgentRoles\SaveAgentRoleRequest;
use App\Models\AgentRole;
use App\Services\AgentRoleService;
use App\Services\Ai\RunTools;
use App\Services\CurrentWorkspace;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Settings → Agents → Roles (step B, B-R16): thin over AgentRoleService. Owners and Admins only. */
class AgentRoleController extends Controller
{
    public function __construct(private AgentRoleService $roles, private CurrentWorkspace $current) {}

    public function index(): Response
    {
        $workspace = $this->current->get();
        Gate::authorize('manageAgentRoles', $workspace);

        return Inertia::render('Settings/AgentRoles', [
            'roles' => $this->roles->visible($workspace)->orderBy('name')->get()->map(fn (AgentRole $r) => [
                'id' => $r->id, 'name' => $r->name, 'instructions' => $r->instructions, 'allowed_tools' => $r->allowed_tools,
                'apply_mode' => $r->appliesDirectly($workspace) ? 'apply' : 'propose', 'builtin' => $r->workspace_id === null,
            ])->all(),
            'tools' => RunTools::ALL,
        ]);
    }

    public function store(SaveAgentRoleRequest $request): RedirectResponse
    {
        $this->roles->create($this->current->get(), $request->user(), $request->validated());

        return back();
    }

    public function update(SaveAgentRoleRequest $request, int $role): RedirectResponse
    {
        $workspace = $this->current->get();
        $this->roles->update($workspace, $request->user(), $this->roles->find($workspace, $role, custom: true), $request->validated());

        return back();
    }

    public function destroy(Request $request, int $role): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageAgentRoles', $workspace);
        $this->roles->delete($workspace, $request->user(), $this->roles->find($workspace, $role, custom: true));

        return back();
    }

    public function apply(Request $request, int $role): RedirectResponse
    {
        $workspace = $this->current->get();
        Gate::authorize('manageAgentRoles', $workspace);
        $mode = $request->validate(['apply_mode' => ['required', 'in:propose,apply']])['apply_mode'];
        $this->roles->setApplyMode($workspace, $request->user(), $this->roles->find($workspace, $role), $mode);

        return back();
    }
}
