<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Project;
use App\Services\AuditLogger;
use App\Services\ProjectExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** 5-R18, 6-R17: GET /{workspace}/projects/{key}/export.zip, web and people only; works suspended, archived or with the project archived. */
class ProjectExportController extends Controller
{
    public function __invoke(Request $request, Project $project, ProjectExportService $export, AuditLogger $audit): BinaryFileResponse
    {
        // A support session never takes a bulk copy of the workspace's data.
        abort_if($request->attributes->has('support_session'), 403);
        Gate::authorize('export', $project);
        // `issues` and `files`: how many there were when the export started (the file is not a snapshot).
        $audit->log('project.exported', $project, [
            'key' => $project->key, 'issues' => $project->issues()->count(),
            'files' => Attachment::whereHas('issue', fn ($q) => $q->where('project_id', $project->id))->count(),
        ]);

        // The zip is built in a private temp file (6-D3), so a failure is a normal error response, never a truncated download.
        return response()->download($export->zip($project, $request->user()), "{$project->key}-export-".now()->format('Y-m-d').'.zip', ['Content-Type' => 'application/zip'])
            ->deleteFileAfterSend();
    }
}
