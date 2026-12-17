<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\DashboardResource;
use App\Services\DashboardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** 10-R15: dashboards are read-only here; people make and change them in the web app. */
class DashboardController extends Controller
{
    public function __construct(private DashboardService $dashboards) {}

    /** Your dashboards and those shared with a project you can access, by name (at most 100). */
    public function index(Request $request): AnonymousResourceCollection
    {
        return DashboardResource::collection($this->dashboards->forUser($request->user()));
    }

    /**
     * A dashboard with every widget's data, computed for you: each widget has `type`, its grid place (`x`, `y`, `w`, `h`),
     * `project`, `settings`, `data` and `history_limited` (the plan's window cut it). A widget whose project or saved
     * filter you can't see has `data: null` and `unavailable` saying why.
     */
    public function show(Request $request, int $dashboard): JsonResponse
    {
        $found = $this->dashboards->find($request->user(), $dashboard);

        return response()->json(['data' => [...DashboardResource::make($found)->resolve(), 'widgets' => $this->dashboards->widgets($found, $request->user())]]);
    }
}
