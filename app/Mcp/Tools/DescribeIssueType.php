<?php

namespace App\Mcp\Tools;

use App\Http\Resources\IssueTypeResource;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Services\CurrentWorkspace;
use App\Services\IssueTypeService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('describe_issue_type')]
#[Description('Describe an issue type: its level, description template and custom fields as a JSON Schema (keys, options, formats, defaults, which are required on create; each field\'s description says how to fill it). Send the values as custom_fields on create_issue and update_issue.')]
#[IsReadOnly]
class DescribeIssueType extends Tool
{
    use RespondsWithJson;

    public function handle(Request $request, IssueTypeService $types, CurrentWorkspace $current): Response
    {
        $request->validate(['type' => 'required|string|max:40']);
        try {
            $type = $types->resolve($current->get(), $request->get('type'));
        } catch (ValidationException $e) {
            throw $e->status(404);
        }

        return $this->result("{$type->name} (level {$type->level}).", (new IssueTypeResource($type))->resolve());
    }

    public function schema(JsonSchema $schema): array
    {
        return ['type' => $schema->string()->description('A type name or built-in key, any case, e.g. Bug or subtask.')->required()];
    }
}
