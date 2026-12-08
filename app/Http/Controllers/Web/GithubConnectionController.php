<?php

namespace App\Http\Controllers\Web;

use App\Enums\Entitlement;
use App\Http\Controllers\Controller;
use App\Http\Requests\Github\ConnectRepoRequest;
use App\Http\Resources\ProjectResource;
use App\Models\GithubConnection;
use App\Models\Project;
use App\Services\Entitlements;
use App\Services\GithubService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Spec 7.14 (7-R15, 7-R20): a project's GitHub repos. Web only, for people who manage the project. */
class GithubConnectionController extends Controller
{
    public function __construct(private GithubService $github, private Entitlements $entitlements) {}

    public function index(Request $request, Project $project): Response
    {
        Gate::authorize('manage', $project);
        // The payload URL and secret arrive here in flash props; keep them out of plain-text browser history (PR 3 scan F1).
        Inertia::encryptHistory();

        return Inertia::render('Projects/Github', [
            'project' => (new ProjectResource($project))->resolve(),
            // Never the token, secret or payload URL: they were shown once.
            'connections' => $project->githubConnections()->orderBy('id')->get()->map(fn (GithubConnection $c) => [
                'id' => $c->id, 'repo' => $c->repo, 'last_event_at' => $c->last_event_at?->toIso8601String(),
            ])->all(),
            // Without the entitlement connections stay and show, read-only (7-R20).
            'paused' => $this->entitlements->get($project->workspace, Entitlement::Github) === false,
        ]);
    }

    public function store(ConnectRepoRequest $request, Project $project): RedirectResponse
    {
        ['connection' => $connection, 'url' => $url, 'secret' => $secret] = $this->github->connect($project, $request->user(), $request->validated('repo'), $request->validated('token'));

        // Shown once, in this flash only.
        return redirect()->route('projects.github.index', $project->key)->with('githubSecret', ['value' => $secret, 'url' => $url, 'repo' => $connection->repo]);
    }

    public function update(ConnectRepoRequest $request, Project $project, int $connection): RedirectResponse
    {
        $this->github->updateToken($project->githubConnections()->findOrFail($connection), $request->user(), $request->validated('token'));

        return back();
    }

    public function destroy(Request $request, Project $project, int $connection): RedirectResponse
    {
        Gate::authorize('manage', $project);
        $this->github->disconnect($project->githubConnections()->findOrFail($connection), $request->user());

        return redirect()->route('projects.github.index', $project->key);
    }
}
