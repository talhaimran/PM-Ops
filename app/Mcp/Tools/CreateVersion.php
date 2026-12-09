<?php

namespace App\Mcp\Tools;

use App\Http\Requests\Versions\StoreVersionRequest;
use App\Http\Resources\VersionResource;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Services\ProjectService;
use App\Services\VersionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Name('create_version')]
#[Description('Create an unreleased version; add it to issues with fix_versions or affects_versions on create_issue and update_issue.')]
class CreateVersion extends Tool
{
    use RespondsWithJson;

    public function handle(Request $request, ProjectService $projects, VersionService $versions): Response
    {
        $request->validate(['project' => 'required|string']);
        $project = $projects->resolve($request->user(), $request->get('project'));
        Gate::authorize('contribute', $project);
        $rules = new StoreVersionRequest;
        $version = $versions->create($project, $request->user(), $request->validate($rules->rules(), $rules->messages()));

        return $this->result("Created version {$version->name} (unreleased).", new VersionResource($version));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Project key, e.g. WEB.')->required(),
            'name' => $schema->string()->max(60)->description('Unique in the project (case aside); no comma.')->required(),
            'description' => $schema->string()->nullable(),
            'start_date' => $schema->string()->format('date')->nullable()->description('YYYY-MM-DD.'),
            'release_date' => $schema->string()->format('date')->nullable()->description('YYYY-MM-DD, on or after start_date.'),
        ];
    }
}
