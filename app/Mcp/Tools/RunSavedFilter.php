<?php

namespace App\Mcp\Tools;

use App\Http\Requests\Lists\IssueListRequest;
use App\Http\Resources\IssueCardResource;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Services\IssueService;
use App\Services\SavedFilterService;
use Illuminate\Contracts\JsonSchema\JsonSchema as Schema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('run_saved_filter')]
#[Description('Run a saved filter (see list_saved_filters) and list its issues, paginated. A shared filter runs inside its project; you see only what you can access. Returns the filter that ran.')]
#[IsReadOnly]
class RunSavedFilter extends Tool
{
    use RespondsWithJson;

    public function handle(Request $request, SavedFilterService $saved): Response
    {
        $rules = new IssueListRequest;
        $params = $request->validate([
            'id' => ['required', 'integer', 'min:1'],
            ...collect($rules->rules())->only(['sort', 'page', 'cursor', 'fields'])->all(),
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ], $rules->messages());
        $filter = $saved->find($request->user(), $params['id']);

        return $this->paginated('issues', $saved->run($filter, $request->user(), [...$params, 'max_per_page' => 50]), IssueCardResource::class, $params['fields'] ?? null, ['filter' => (object) $saved->effectiveFilter($filter, $request->user())]);
    }

    public function schema(Schema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->description('A saved filter id from list_saved_filters.')->required(),
            'sort' => $schema->string()->description('One of '.implode(', ', IssueService::SORTS).', or field.<key> for a select, user, date, number or checkbox field (empty values last). Default -key (newest first). "-" means descending.'),
            'page' => $schema->integer()->min(1)->max(10000),
            'cursor' => $schema->string()->description('next_cursor from the previous page; use instead of page.'),
            'fields' => $schema->string()->description('Comma-separated keys to return, e.g. "title,status"; key is always included.'),
            'per_page' => $schema->integer()->min(1)->max(50)->description('Default 25.'),
        ];
    }
}
