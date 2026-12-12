<?php

namespace App\Mcp\Tools;

use App\Http\Resources\IssueResource;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Services\IssueService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_issue')]
#[Description('Get an issue by key with its child issues (children lists at most 100; children_truncated says when more exist; use get_issue_tree for the whole branch), comments (with comment ids) and attachments (ids for get_attachment and attachment:ID references) and dev_links (GitHub branches, pull requests and the latest commits). Its version (and each comment\'s) is what update_issue and update_comment need.')]
#[IsReadOnly]
class GetIssue extends Tool
{
    use RespondsWithJson;

    public function handle(Request $request, IssueService $issues): Response
    {
        $data = $request->validate(['issue' => 'required|string', 'fields' => 'nullable|string|max:500']);
        $issue = $issues->loadFull($issues->resolve($request->user(), $request->get('issue')), $request->user());

        return $this->result(
            "{$issue->key} [{$issue->issueType->name}, {$issue->status->name}, {$issue->priority->value}]: {$issue->title}",
            (new IssueResource($issue))->fields($data['fields'] ?? null),
        );
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'issue' => $schema->string()->description('Issue key, e.g. WEB-12.')->required(),
            'fields' => $schema->string()->description('Comma-separated keys to return, e.g. "title,status,comments"; key and version are always included.'),
        ];
    }
}
