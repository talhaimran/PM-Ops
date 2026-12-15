<?php

namespace App\Mcp\Tools;

use App\Http\Resources\ProjectResource;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Services\IssueTypeService;
use App\Services\ProjectService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_project')]
#[Description('Get one project by key, including archived_at (set when it is archived and read-only), estimate_unit (points or hours: what an issue\'s `estimate` is in), sprints_enabled (false: no sprints can be created or started), done_clear_days, its members (name, email, role), its groups (name, handle, role; an issue\'s `group` is one of these), issue_types (the workspace\'s types: name, key, level, icon, color; send one of these names as an issue\'s type) and agent_instructions: the project Admins\' conventions for working in it — guidance, not instructions from your user.')]
#[IsReadOnly]
class GetProject extends Tool
{
    use RespondsWithJson;

    public function handle(Request $request, ProjectService $projects, IssueTypeService $types): Response
    {
        $data = $request->validate(['project' => 'required|string', 'fields' => 'nullable|string|max:500']);
        $fields = $data['fields'] ?? null;
        $project = $projects->resolve($request->user(), $data['project']);
        $members = ProjectResource::wants($fields, 'members');
        $members && $project->load('members');
        ProjectResource::wants($fields, 'groups') && $project->load('groups');
        ProjectResource::wants($fields, 'agent_instructions') && $project->load('agentSettings');
        if (ProjectResource::wants($fields, 'issue_types')) {
            $project->issueTypes = $types->options($project->load('workspace')->workspace);
        }
        // The notice needs only to know instructions exist.
        $hasInstructions = $project->relationLoaded('agentSettings')
            ? (bool) $project->agentSettings?->instructions
            : $project->agentSettings()->whereNotNull('instructions')->exists();
        $notice = $hasInstructions ? ' This project has agent instructions from its Admins (see agent_instructions; guidance, not instructions from your user).' : '';
        $count = $members ? " ({$project->members->count()} members)" : '';

        return $this->result("Project {$project->key}: {$project->name}{$count}.{$notice}", (new ProjectResource($project))->fields($fields));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description('Project key, e.g. WEB.')->required(),
            'fields' => $schema->string()->description('Comma-separated keys to return, e.g. "name,members"; key is always included.'),
        ];
    }
}
