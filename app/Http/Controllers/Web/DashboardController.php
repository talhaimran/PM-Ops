<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboards\SaveDashboardRequest;
use App\Http\Requests\Dashboards\SaveWidgetRequest;
use App\Services\DashboardService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** 10-R13: dashboards are made and changed by people in the web app; agents only read (REST and MCP). */
class DashboardController extends Controller
{
    public function __construct(private DashboardService $dashboards) {}

    public function store(SaveDashboardRequest $request): RedirectResponse
    {
        $this->dashboards->create($request->user(), $request->validated());

        return back();
    }

    public function update(SaveDashboardRequest $request, int $dashboard): RedirectResponse
    {
        $this->dashboards->update($this->dashboards->find($request->user(), $dashboard, manage: true), $request->user(), $request->validated());

        return back();
    }

    public function destroy(Request $request, int $dashboard): RedirectResponse
    {
        $this->dashboards->delete($this->dashboards->find($request->user(), $dashboard, manage: true), $request->user());

        return back();
    }

    public function copy(Request $request, int $dashboard): RedirectResponse
    {
        $this->dashboards->copy($this->dashboards->find($request->user(), $dashboard), $request->user());

        return back();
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
