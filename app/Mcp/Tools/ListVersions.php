<?php

namespace App\Mcp\Tools;

use App\Enums\VersionStatus;
use App\Http\Resources\VersionResource;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Services\Pagination;
use App\Services\ProjectService;
use App\Services\VersionService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_versions')]
#[Description('List a project\'s versions (unreleased first; archived ones only with status archived) with status, dates, issue counts and published release notes.')]
#[IsReadOnly]
class ListVersions extends Tool
{
    use RespondsWithJson;

    public function handle(Request $request, ProjectService $projects, VersionService $versions): Response
    {
        $data = $request->validate(['project' => 'required|string', 'status' => 'nullable|in:unreleased,released,archived', 'page' => 'integer|min:1|max:10000', 'per_page' => 'integer|min:1|max:50', 'cursor' => 'nullable|string|max:100']);
        $project = $projects->resolve($request->user(), $data['project']);
        [$perPage, $pageNumber] = Pagination::resolve($data['cursor'] ?? null, $data['per_page'] ?? null, $data['page'] ?? null, max: 50);
        $page = $versions->list($project, $data['status'] ?? null)->paginate($perPage, page: $pageNumber);

        return $this->paginated("versions in {$project->key}", $page, VersionResource::class);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Project key, e.g. WEB.')->required(),
            'status' => $schema->string()->enum(VersionStatus::class)->description('Default: unreleased and released.'),
            'page' => $schema->integer()->min(1)->max(10000),
            'cursor' => $schema->string()->description('next_cursor from the previous page; use instead of page.'),
            'per_page' => $schema->integer()->min(1)->max(50)->description('Items per page, default 25, max 50.'),
        ];
    }
}
