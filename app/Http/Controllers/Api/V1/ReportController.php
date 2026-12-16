<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reports\ReportRequest;
use App\Services\ProjectService;
use App\Services\ReportService;
use Illuminate\Http\JsonResponse;

class ReportController extends Controller
{
    /**
     * A report over the issues you can see (spec 7.13): `burndown`, `sprint`, `velocity` (sprints on only), `burnup`
     * (`version` or `epic`), `cumulative_flow`, `cycle_time`. Only resolution Done counts as completed. `from`/`to` are UTC
     * dates (default: the sprint, or the last 30 days); filter with `assignee`, `type`, `priority`, `label`; `measure` is
     * `estimate` (in the project's `unit`) or `count`. `series` is the chart, `rows` the table. `meta.history_limited` is
     * true when the plan's history window cut the range.
     */
    public function show(ReportRequest $request, string $key, string $report, ProjectService $projects, ReportService $reports): JsonResponse
    {
        return response()->json(['data' => $reports->report($projects->resolve($request->user(), $key), $request->user(), $report, $request->validated())]);
    }
}
