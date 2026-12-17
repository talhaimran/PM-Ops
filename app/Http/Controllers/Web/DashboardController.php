<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboards\SaveDashboardRequest;
use App\Http\Requests\Dashboards\SaveWidgetRequest;
use App\Models\Dashboard;
use App\Models\SavedFilter;
use App\Services\CurrentWorkspace;
use App\Services\DashboardService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/** 10-R13: dashboards are made and changed by people in the web app; agents only read (REST and MCP). The pages are 10-D3's. */
class DashboardController extends Controller
{
    public function __construct(private DashboardService $dashboards) {}

    /** /dashboard: the person's own (made from the default layout the first time). Not inside a transaction: see ensureDefault. */
    public function index(Request $request): Response|SymfonyResponse
    {
        $workspace = app(CurrentWorkspace::class)->get();
        // Most visits (and every live reload) have a dashboard already: read it without the workspace row lock.
        $own = $this->dashboards->own($request->user(), $workspace);
        if (! $own) {
            // A live reload never makes the default (a GET that writes while the page shows another dashboard): visit it in full.
            if ($request->header('X-Inertia-Partial-Data')) {
                return Inertia::location(route('dashboard'));
            }
            // Read-only contexts (a support session, a suspended or archived workspace) show the unsaved default instead.
            $own = $request->attributes->has('support_session') || ! $workspace->isWritable()
                ? $this->dashboards->defaultFor($request->user(), $workspace)
                : $this->dashboards->ensureDefault($request->user(), $workspace);
        }

        return $this->page($request, $own->exists ? $own->load(['project', 'user:id,name']) : $own);
    }

    public function show(Request $request, int $dashboard): Response
    {
        try {
            $found = $this->dashboards->find($request->user(), $dashboard);
        } catch (ValidationException) {
            abort(404); // a hidden dashboard answers like a missing one
        }

        return $this->page($request, $found);
    }

    private function page(Request $request, Dashboard $dashboard): Response
    {
        $user = $request->user();

        return Inertia::render('Dashboards/Show', [
            'dashboard' => [
                'id' => $dashboard->id, 'name' => $dashboard->name, 'visibility' => $dashboard->visibility->value, 'project' => $dashboard->project?->key,
                'owner' => $dashboard->user?->name, 'mine' => $dashboard->user_id === $user->id,
                // The same rule the edit routes use (DashboardPolicy::update): the owner, or an Admin of the shared project.
                'can_edit' => $dashboard->exists && Gate::forUser($user)->allows('update', $dashboard),
            ],
            'dashboards' => fn () => $this->dashboards->forUser($user)->map(fn (Dashboard $d) => ['id' => $d->id, 'name' => $d->name, 'project' => $d->project?->key, 'mine' => $d->user_id === $user->id])->values()->all(),
            // A closure: a live reload asks for `widgets` only.
            'widgets' => fn () => $this->dashboards->widgets($dashboard, $user),
            'types' => DashboardService::TYPES,
            'max_widgets' => DashboardService::MAX_WIDGETS,
            // What the add-widget and share pickers offer; the server checks each choice again.
            // The first 100, plus what this dashboard already names (its share project, its widgets' projects and filters) when the viewer can see it.
            'projects' => function () use ($user, $dashboard) {
                $listed = $user->accessibleProjects()->active()->orderBy('key')->limit(100)->get();
                $named = $dashboard->widgets()->pluck('settings')->map(fn ($s) => $s['project_id'] ?? null)->push($dashboard->project_id)->filter()->unique()->diff($listed->modelKeys())->all();

                return $listed->concat($named ? $user->accessibleProjects()->whereKey($named)->get() : [])->map(fn ($p) => ['key' => $p->key, 'name' => $p->name])->all();
            },
            'saved_filters' => function () use ($user, $dashboard) {
                $listed = SavedFilter::visibleTo($user)->orderBy('name')->limit(100)->get(['id', 'name']);
                $named = $dashboard->widgets()->pluck('settings')->map(fn ($s) => $s['saved_filter_id'] ?? null)->filter()->unique()->diff($listed->modelKeys())->all();

                return $listed->concat($named ? SavedFilter::visibleTo($user)->whereKey($named)->get(['id', 'name']) : [])->all();
            },
        ]);
    }

    public function store(SaveDashboardRequest $request): RedirectResponse
    {
        return redirect()->route('dashboards.show', $this->dashboards->create($request->user(), $request->validated()));
    }

    public function update(SaveDashboardRequest $request, int $dashboard): RedirectResponse
    {
        $this->dashboards->update($this->dashboards->find($request->user(), $dashboard, manage: true), $request->user(), $request->validated());

        return back();
    }

    public function destroy(Request $request, int $dashboard): RedirectResponse
    {
        $this->dashboards->delete($this->dashboards->find($request->user(), $dashboard, manage: true), $request->user());

        return redirect()->route('dashboard');
    }

    public function copy(Request $request, int $dashboard): RedirectResponse
    {
        return redirect()->route('dashboards.show', $this->dashboards->copy($this->dashboards->find($request->user(), $dashboard), $request->user()));
    }

    public function layout(Request $request, int $dashboard): RedirectResponse
    {
        $data = $request->validate(['widgets' => ['present', 'array']]);
        $this->dashboards->saveLayout($this->dashboards->find($request->user(), $dashboard), $request->user(), $data['widgets']);

        return back();
    }

    public function storeWidget(SaveWidgetRequest $request, int $dashboard): RedirectResponse
    {
        $this->dashboards->addWidget($this->dashboards->find($request->user(), $dashboard), $request->user(), $request->validated('type'), $request->validated('settings') ?? []);

        return back();
    }

    public function updateWidget(SaveWidgetRequest $request, int $dashboard, int $widget): RedirectResponse
    {
        $found = $this->dashboards->findWidget($this->dashboards->find($request->user(), $dashboard), $widget);
        $this->dashboards->updateWidget($found, $request->user(), $request->validated());

        return back();
    }

    public function destroyWidget(Request $request, int $dashboard, int $widget): RedirectResponse
    {
        $this->dashboards->removeWidget($this->dashboards->findWidget($this->dashboards->find($request->user(), $dashboard), $widget), $request->user());

        return back();
    }
}
