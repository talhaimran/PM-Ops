<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reports\ReportRequest;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Services\FilterService;
use App\Services\ReportService;
use App\Support\Csv;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Spec 7.13, 10-R6, 10-R16: the report pages and their CSV, thin over ReportService (the same numbers as REST and MCP). */
class ReportController extends Controller
{
    public function __construct(private ReportService $reports, private FilterService $filters) {}

    public function show(ReportRequest $request, Project $project, ?string $report = null): Response
    {
        Gate::authorize('view', $project);
        $available = $this->reports->availableFor($project);
        $report ??= $available[0];
        // Unknown, or a sprint report with sprints off: not a page (REST keeps its 404/422 words).
        abort_unless(in_array($report, $available, true), 404);
        try {
            $data = $this->reports->report($project, $request->user(), $report, $request->validated());
            $error = null;
        } catch (ValidationException $e) {
            // No sprint started yet, no version named: an empty state with the service's words. An unknown sprint, version or epic is a 404.
            abort_if($e->status === 404, 404);
            [$data, $error] = [null, collect($e->errors())->flatten()->first()];
        }

        return Inertia::render('Projects/Reports', [
            'project' => (new ProjectResource($project))->resolve(),
            'report' => $report,
            'available' => $available,
            'data' => $data,
            'error' => $error,
            'params' => $request->validated(),
            // 10-R5: what the filter selects offer, for this project and viewer.
            'filter_options' => $this->filters->options($request->user(), $project, ['members', 'types', 'priorities', 'labels']),
            'sprints' => $project->sprints()->whereNotNull('started_at')->orderByDesc('id')->pluck('name'),
            'versions' => $project->versions()->where('status', '!=', 'archived')->orderBy('name')->pluck('name'),
        ]);
    }

    /** 10-R16: the table alternative's rows (what the page shows), formula-safe, same params and history window. */
    public function csv(ReportRequest $request, Project $project, string $report): StreamedResponse
    {
        Gate::authorize('view', $project);
        abort_unless(in_array($report, $this->reports->availableFor($project), true), 404);
        try {
            $rows = $this->reports->report($project, $request->user(), $report, $request->validated())['rows'];
        } catch (ValidationException $e) {
            abort($e->status === 404 ? 404 : 422, $e->getMessage()); // a download link, so never a redirect back
        }

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            if ($rows) {
                fputcsv($out, array_map(Csv::cell(...), array_keys($rows[0])), escape: '');
            }
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($v) => is_string($v) ? Csv::cell($v) : (is_bool($v) ? ($v ? 'true' : 'false') : $v), array_values($row)), escape: '');
            }
            fclose($out);
        }, "pmops-{$project->key}-{$report}-".now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
