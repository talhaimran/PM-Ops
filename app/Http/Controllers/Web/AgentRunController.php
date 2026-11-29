<?php

namespace App\Http\Controllers\Web;

use App\Enums\AgentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\AgentRuns\StartManyRequest;
use App\Http\Requests\AgentRuns\StartRunRequest;
use App\Models\Agent;
use App\Models\AgentRole;
use App\Services\AgentRunService;
use App\Services\ChangeSetService;
use App\Services\CurrentWorkspace;
use App\Services\IssueService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Step B: a person starts and stops in-app agent runs and applies or discards what they proposed (B-D6: their own runs only). */
class AgentRunController extends Controller
{
    public function __construct(private AgentRunService $runs, private ChangeSetService $changes, private IssueService $issues, private CurrentWorkspace $current) {}

    public function start(StartRunRequest $request, string $key): RedirectResponse
    {
        $user = $request->user();
        $this->runs->start($user, $this->agent($request), $this->issues->resolve($user, $key), $this->role($request), $request->validated('instruction'));

        return back();
    }

    /** The list view's selection (B-R10): one run per issue, all or none. */
    public function startMany(StartManyRequest $request): RedirectResponse
    {
        $user = $request->user();
        $issues = collect($request->validated('issues'))->map(fn ($key) => $this->issues->resolve($user, $key));
        // Search offers the selection without a per-project check, so a read-only issue is a form error, not a 403.
        if ($denied = $issues->first(fn ($issue) => $user->cannot('update', $issue))) {
            throw ValidationException::withMessages(['issue' => "You can't change {$denied->key}, so an agent can't work on it."]);
        }
        $this->runs->startMany($user, $this->agent($request), $issues, $this->role($request), $request->validated('instruction'));

        return back();
    }

    public function cancel(Request $request, int $run): RedirectResponse
    {
        [$run] = $this->changes->resolve($request->user(), $run);
        $this->runs->cancel($run, $request->user());

        return back();
    }

    /** All proposed changes, or (with $change) one. */
    public function apply(Request $request, int $run, ?int $change = null): RedirectResponse
    {
        [$run, $change] = $this->changes->resolve($request->user(), $run, $change);
        $result = $this->changes->apply($run, $request->user(), $change);
        $count = count($result['conflicts']);

        return $count ? back()->with('warning', ($count === 1 ? '1 change' : "{$count} changes")." couldn't be applied: ".$result['conflicts'][0]['message']) : back();
    }

    /** Everything not applied yet, or (with $change) one. */
    public function discard(Request $request, int $run, ?int $change = null): RedirectResponse
    {
        [$run, $change] = $this->changes->resolve($request->user(), $run, $change);
        $this->changes->discard($run, $request->user(), $change);

        return back();
    }

    private function agent(StartRunRequest $request): Agent
    {
        $agents = Agent::where('owner_user_id', $request->user()->id)->where('workspace_id', $this->current->id());

        return (clone $agents)->find($request->validated('agent'))
            ?? throw ValidationException::withMessages(['agent' => 'Choose one of your own agents: '.((clone $agents)->where('status', AgentStatus::Active)->orderBy('name')->pluck('name')->implode(', ') ?: 'none yet').'.']);
    }

    private function role(StartRunRequest $request): ?AgentRole
    {
        if (! $request->filled('role')) {
            return null;
        }
        $roles = AgentRole::where(fn ($q) => $q->whereNull('workspace_id')->orWhere('workspace_id', $this->current->id()));

        return (clone $roles)->find($request->validated('role'))
            ?? throw ValidationException::withMessages(['role' => 'That role was not found. Roles: '.$roles->orderBy('name')->pluck('name')->implode(', ').'.']);
    }
}
