<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reports\ReportRequest;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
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
    public function __construct(private ReportService $reports) {}

    public function show(ReportRequest $request, Project $project, ?string $report = null): Response
    {
        Gate::authorize('view', $project);
        $available = $this->reports->availableFor($project);
        $report ??= $available[0];
        abort_unless(in_array($report, ReportService::REPORTS, true), 404);
        try {
            $data = $this->reports->report($project, $request->user(), $report, $request->validated());
            $error = null;
        } catch (ValidationException $e) {
            // No sprint yet, sprints off, no version named: an empty state with the service's words. A missing version or epic stays a 404.
            if ($e->status === 404) {
                throw $e;
            }
            [$data, $error] = [null, collect($e->errors())->flatten()->first()];
        }

        return Inertia::render('Projects/Reports', [
            'project' => (new ProjectResource($project))->resolve(),
            'report' => $report,
            'available' => $available,
            'data' => $data,
            'error' => $error,
            'params' => $request->validated(),
            'sprints' => $project->sprints()->whereNotNull('started_at')->orderByDesc('id')->pluck('name'),
            'versions' => $project->versions()->where('status', '!=', 'archived')->orderBy('name')->pluck('name'),
        ]);
    }

    /** 10-R16: the table alternative's rows (what the page shows), formula-safe, same params and history window. */
    public function csv(ReportRequest $request, Project $project, string $report): StreamedResponse
    {
        Gate::authorize('view', $project);
        $rows = $this->reports->report($project, $request->user(), $report, $request->validated())['rows'];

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
