<?php

namespace App\Mcp\Tools;

use App\Enums\Resolution;
use App\Enums\StatusCategory;
use App\Http\Requests\Board\BoardFilterRequest;
use App\Http\Resources\BoardResource;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Services\BoardService;
use App\Services\FilterService;
use App\Services\ProjectService;
use Illuminate\Contracts\JsonSchema\JsonSchema as Schema;
use Illuminate\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_board')]
#[Description('Show a project board: columns in order with issue cards sorted by rank (epics and initiatives hidden), optionally filtered with a JSON filter (or the flat params). Columns carry wip_limit, wip_count, estimate_total (in the project\'s unit), issue_count and cleared (Done issues left off the board; they stay in search_issues).')]
#[IsReadOnly]
class GetBoard extends Tool
{
    use RespondsWithJson;

    public function handle(Request $request, ProjectService $projects, BoardService $board): Response
    {
        $request->validate(['project' => 'required|string']);
        $project = $projects->resolve($request->user(), $request->get('project'));
        $rules = new BoardFilterRequest;
        $params = $request->validate([
            ...$rules->rules(),
            'filter' => ['nullable', 'array:'.implode(',', FilterService::FIELDS)],
        ], [...$rules->messages(), 'filter.array' => 'The filter takes only these fields: '.implode(', ', FilterService::FIELDS).'.']);
        // 4-R9: `filter` wins over a flat param of the same name.
        $data = (new BoardResource($board->board($project, [...$params, ...($params['filter'] ?? [])], $request->user())))->resolve();

        $summary = collect($data['columns'])->map(fn ($c) => "{$c['name']}: ".count($c['issues']))->implode(', ');

        return $this->result("{$project->key} board — {$summary}.".($data['truncated'] ? ' Truncated; add filters to narrow it.' : ''), $data);
    }

    public function schema(Schema $schema): array
    {
        return [
            'project' => $schema->string()->description('Project key, e.g. WEB.')->required(),
            'filter' => JsonSchema::fromArray(FilterService::schema())->description('The filter model (preferred): one key per field, a value or a list of up to 20 (any of them); fields are AND. E.g. {"assignee":["me","unassigned"],"created":{"from":"-7d"},"blocked":false}. Wins over the flat params below.'),
            'assignee' => $schema->string()->description('Member email, or "unassigned".'),
            'type' => $schema->string()->description('Issue type name or built-in key, e.g. Bug.'),
            'priority' => $schema->string()->enum(['lowest', 'low', 'medium', 'high', 'highest']),
            'label' => $schema->string()->description('Label name.'),
            'category' => $schema->string()->enum(StatusCategory::class)->description('Status category: to_do, in_progress or done.'),
            'resolution' => $schema->string()->enum(Resolution::class),
            'q' => $schema->string()->description('Text in the title, or an issue key.'),
            'sprint' => $schema->string()->description('Sprint name, "active" or "backlog".'),
        ];
    }
}
