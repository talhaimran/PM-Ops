<?php

namespace App\Mcp\Tools;

use App\Enums\IssuePriority;
use App\Enums\Resolution;
use App\Enums\StatusCategory;
use App\Http\Requests\Lists\IssueListRequest;
use App\Http\Resources\IssueCardResource;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Services\FilterService;
use App\Services\IssueService;
use App\Services\ProjectService;
use Illuminate\Contracts\JsonSchema\JsonSchema as Schema;
use Illuminate\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('search_issues')]
#[Description('Search and list issues across your projects (or one project) with a JSON filter (or the flat params) and sorting; paginated. Returns the normalized filter used.')]
#[IsReadOnly]
class SearchIssues extends Tool
{
    use RespondsWithJson;

    public function handle(Request $request, ProjectService $projects, IssueService $issues, FilterService $filters): Response
    {
        $rules = new IssueListRequest;
        $params = $request->validate([
            ...$rules->rules(),
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'filter' => ['nullable', 'array:'.implode(',', FilterService::FIELDS)],
        ], [...$rules->messages(), 'filter.array' => 'The filter takes only these fields: '.implode(', ', FilterService::FIELDS).'.']);
        // 4-R9: `filter` wins over a flat param of the same name. One flat project key scopes the search (404 if unknown).
        $project = is_string($params['project'] ?? null) ? $projects->resolve($request->user(), $params['project']) : null;
        $params = [...$params, ...($params['filter'] ?? [])];
        $filter = $filters->normalize($params, $request->user());

        return $this->paginated('issues', $issues->list($request->user(), $project, [...$params, 'max_per_page' => 50]), IssueCardResource::class, $params['fields'] ?? null, ['filter' => (object) $filter]);
    }

    public function schema(Schema $schema): array
    {
        return [
            'filter' => JsonSchema::fromArray(FilterService::schema())->description('The filter model (preferred): one key per field, a value or a list of up to 20 (any of them); fields are AND. E.g. {"assignee":["me","unassigned"],"created":{"from":"-7d"},"sprint":"current"}. Wins over the flat params below.'),
            'q' => $schema->string()->description('Text in the title, description or comments (prefix match, ranked by relevance without a sort), or an issue key like WEB-12.'),
            'project' => $schema->string()->description('Limit to one project key; omit to search all your projects.'),
            'assignee' => $schema->string()->description('Member email, or "unassigned".'),
            'type' => $schema->string()->description('Issue type name or built-in key, e.g. Bug.'),
            'priority' => $schema->string()->enum(IssuePriority::class),
            'label' => $schema->string()->description('Label name.'),
            'category' => $schema->string()->enum(StatusCategory::class)->description('Status category: to_do, in_progress or done.'),
            'resolution' => $schema->string()->enum(Resolution::class),
            'sprint' => $schema->string()->description('Sprint name, "active" or "backlog".'),
            'blocked' => $schema->boolean()->description('true: issues with an unresolved blocker; false: issues without one.'),
            'blocked_by' => $schema->string()->description('An issue key: the issues it blocks, e.g. WEB-12.'),
            'watching' => $schema->boolean()->description('true: issues you watch; false: the rest.'),
            'sort' => $schema->string()->description('One of '.implode(', ', IssueService::SORTS).', or field.<key> for a select, user, date, number or checkbox field (empty values last). Default -key (newest first). "-" means descending.'),
            'page' => $schema->integer()->min(1)->max(10000),
            'cursor' => $schema->string()->description('next_cursor from the previous page; use instead of page.'),
            'fields' => $schema->string()->description('Comma-separated keys to return, e.g. "title,status"; key is always included.'),
            'per_page' => $schema->integer()->min(1)->max(50)->description('Default 25.'),
        ];
    }
}
