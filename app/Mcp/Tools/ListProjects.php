<?php

namespace App\Mcp\Tools;

use App\Http\Resources\ProjectResource;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Services\ProjectService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_projects')]
#[Description('List projects you are a member of, with your role in each. Archived (read-only) projects are left out; archived: true lists only them.')]
#[IsReadOnly]
class ListProjects extends Tool
{
    use RespondsWithJson;

    public function handle(Request $request, ProjectService $projects): Response
    {
        $data = $request->validate(['page' => 'integer|min:1|max:10000', 'per_page' => 'integer|min:1|max:50', 'cursor' => 'nullable|string|max:100', 'fields' => 'nullable|string|max:500', 'archived' => 'boolean']);

        return $this->paginated('projects', $projects->listFor($request->user(), $data['per_page'] ?? 25, $data['page'] ?? 1, $data['cursor'] ?? null, 50, $data['archived'] ?? false), ProjectResource::class, $data['fields'] ?? null);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'page' => $schema->integer()->min(1)->max(10000)->description('Page number, default 1.'),
            'fields' => $schema->string()->description('Comma-separated keys to return, e.g. "name,my_role"; key is always included.'),
            'cursor' => $schema->string()->description('next_cursor from the previous page; use instead of page.'),
            'per_page' => $schema->integer()->min(1)->max(50)->description('Items per page, default 25, max 50.'),
            'archived' => $schema->boolean()->description('true: list only archived projects instead of the active ones. Default false.'),
        ];
    }
}
