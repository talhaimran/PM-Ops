<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\Project;
use App\Models\Version;
use App\Services\ProjectService;
use App\Services\VersionService;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;

trait ResolvesVersion
{
    /** Validate project + version arguments, authorize writes, and return both. @return array{0: Project, 1: Version} */
    protected function projectAndVersion(Request $request, ProjectService $projects, VersionService $versions, bool $write = true): array
    {
        $request->validate(['project' => 'required|string', 'version' => 'required|string']);
        $project = $projects->resolve($request->user(), $request->get('project'));
        if ($write) {
            Gate::authorize('contribute', $project);
        }

        return [$project, $versions->resolve($project, (string) $request->get('version'))];
    }
}
