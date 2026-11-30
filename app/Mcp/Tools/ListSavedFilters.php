<?php

namespace App\Mcp\Tools;

use App\Http\Resources\SavedFilterResource;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Services\SavedFilterService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_saved_filters')]
#[Description('List the saved filters you can run: your own private ones and those shared with a project you can access. People make them in the web app; run one with run_saved_filter.')]
#[IsReadOnly]
class ListSavedFilters extends Tool
{
    use RespondsWithJson;

    public function handle(Request $request, SavedFilterService $saved): Response
    {
        $filters = $saved->menu($request->user());

        return $this->result("You can run {$filters->count()} saved filters.", SavedFilterResource::collection($filters)->resolve());
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
