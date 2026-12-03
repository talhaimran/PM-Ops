<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Import\ImportMappingRequest;
use App\Http\Requests\Import\UploadCsvRequest;
use App\Http\Resources\ProjectResource;
use App\Models\Project;
use App\Services\CsvImportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/** Spec 7.15 (5-D7, 5-R17): Import CSV on the project's Issues page. Web and people only, for whoever may contribute. */
class ImportController extends Controller
{
    /** Rows the preview page lists. */
    private const SHOWN = 100;

    public function __construct(private CsvImportService $import) {}

    public function show(Request $request, Project $project): Response
    {
        Gate::authorize('contribute', $project);

        return Inertia::render('Projects/Import', [
            'project' => (new ProjectResource($project))->resolve(),
            'upload' => $this->import->pending($project, $request->user()),
            'preview' => $request->session()->get('import_preview'),
            'limits' => ['rows' => (int) config('pm.import_rows'), 'mb' => round(config('pm.import_kb') / 1024, 1)],
        ]);
    }

    public function upload(UploadCsvRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('contribute', $project);
        $this->import->read($project, $request->user(), $request->file('file'));

        return redirect()->route('projects.import', $project->key);
    }

    public function preview(ImportMappingRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('contribute', $project);
        $mapping = $request->validated('mapping');
        $preview = $this->import->preview($project, $request->user(), $mapping);
        // Flashed for one page view: every error, the first SHOWN rows with descriptions shortened (the page shows their start).
        $items = array_map(fn ($item) => isset($item['description']) ? [...$item, 'description' => Str::limit($item['description'], 80)] : $item, array_slice($preview['items'], 0, self::SHOWN));

        return back()->with('import_preview', [...$preview, 'items' => $items, 'numbers' => array_slice($preview['numbers'], 0, self::SHOWN), 'total' => count($preview['items']), 'mapping' => $mapping]);
    }

    public function store(ImportMappingRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('contribute', $project);
        $this->import->import($project, $request->user(), $request->validated('mapping'), $request->validated('upload'));

        return redirect()->route('projects.issues.index', $project->key);
    }
}
