<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\AuditLogger;
use App\Services\ProjectExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** 5-R18: GET /{workspace}/projects/{key}/export.json, web and people only; works suspended, archived or with the project archived. */
class ProjectExportController extends Controller
{
    public function __invoke(Request $request, Project $project, ProjectExportService $export, AuditLogger $audit): StreamedResponse
    {
        // A support session never takes a bulk copy of the workspace's data.
        abort_if($request->attributes->has('support_session'), 403);
        Gate::authorize('export', $project);
        $user = $request->user();
        // `issues`: how many there were when the export started (the file is not a snapshot).
        $audit->log('project.exported', $project, ['key' => $project->key, 'issues' => $project->issues()->count()]);

        // shortcut: headers (200) go out before the body, so a failure mid-stream leaves a truncated file the JSON parser rejects;
        // build the file in a queued job and offer it when done if projects grow past what one request streams reliably.
        return response()->streamDownload(function () use ($export, $project, $user) {
            foreach ($export->stream($project, $user) as $part) {
                echo $part;
            }
        }, "{$project->key}-export-".now()->format('Y-m-d').'.json', ['Content-Type' => 'application/json; charset=UTF-8']);
    }
}
