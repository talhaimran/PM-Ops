<?php

namespace App\Mcp\Tools;

use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Services\IssueService;
use App\Services\IssueTreeService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_issue_tree')]
#[Description('Read an issue\'s whole branch in one call: ancestors (top-down, {key, title, type, level}), root (key, title, type, level, status, assignee, story_points, rollup {children, done, percent, points {total, done}, due {earliest, latest}} over its direct children, and children: the same nodes, by rank) and truncated (true past 500 descendants). Levels: Initiative 2, Epic 1, Story/Task/Bug 0, Sub-task -1. Only issues you can see are shown or counted.')]
#[IsReadOnly]
class GetIssueTree extends Tool
{
    use RespondsWithJson;

    public function handle(Request $request, IssueService $issues, IssueTreeService $tree): Response
    {
        $request->validate(['issue' => 'required|string']);
        $branch = $tree->tree($issues->resolve($request->user(), $request->get('issue')), $request->user());
        $count = 0;
        array_walk_recursive($branch['root'], function ($value, $field) use (&$count) {
            $count += $field === 'key';
        });
        $more = $branch['truncated'] ? ' Truncated: read a child\'s tree for the rest.' : '';

        return $this->result("{$branch['root']['key']} [{$branch['root']['type']}]: {$branch['root']['title']}; {$count} issues in this branch.{$more}", $branch);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'issue' => $schema->string()->description('Issue key, e.g. WEB-12.')->required(),
        ];
    }
}
