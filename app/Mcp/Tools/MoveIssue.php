<?php

namespace App\Mcp\Tools;

use App\Enums\Resolution;
use App\Http\Requests\Board\MoveIssueRequest;
use App\Http\Resources\IssueResource;
use App\Mcp\Tools\Concerns\RespondsWithJson;
use App\Services\BoardService;
use App\Services\IssueService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;

#[Name('move_issue')]
#[Description('Move an issue to a status and/or a position in its board column. Moving to a Done-category status waits for a person\'s approval; give a reason. A column over its WIP limit still takes the issue; the answer carries `warnings` with code `wip_limit`.')]
class MoveIssue extends Tool
{
    use RespondsWithJson;

    public function handle(Request $request, IssueService $issues, BoardService $board): Response
    {
        $request->validate(['issue' => 'required|string']);
        $issue = $issues->resolve($request->user(), $request->get('issue'));
        Gate::authorize('update', $issue);
        $rules = new MoveIssueRequest;
        $issue = $board->move($issue, $request->user(), $request->validate($rules->rules(), $rules->messages()));
        if ($issue->heldApproval) {
            return $this->held($issue);
        }

        return $this->result(trim("Moved {$issue->key} to {$issue->status->name}. ".collect($issue->warnings)->where('code', 'wip_limit')->implode('message', ' ')), new IssueResource($issue));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'issue' => $schema->string()->description('Issue key, e.g. WEB-12.')->required(),
            'status' => $schema->string()->description('Destination status name (a column name works when the column has one status); omit to reorder within the current column.'),
            'resolution' => $schema->string()->enum(Resolution::class)->description('With a Done-category status: how it ended (default done). duplicate needs duplicate_of.'),
            'duplicate_of' => $schema->string()->description('Key of the original issue, required with resolution duplicate, e.g. WEB-3.'),
            'position' => $schema->integer()->min(0)->description('0-based index in the destination column; default bottom. Do not combine with after.'),
            'after' => $schema->string()->description('Place directly after this issue key (must be in the destination column).'),
            'reason' => $schema->string()->max(200)->description('Why, when asking a person to approve a move to Done.'),
            'confirm' => $schema->boolean()->description('Move although the issue is blocked or follows an unresolved issue; without it such a move is refused with the reason.'),
        ];
    }
}
