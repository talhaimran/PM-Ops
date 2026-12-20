<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Board\BoardFilterRequest;
use App\Http\Requests\Board\MoveIssueRequest;
use App\Http\Resources\ApprovalRequestResource;
use App\Http\Resources\BoardResource;
use App\Http\Resources\IssueResource;
use App\Services\BoardService;
use App\Services\IssueService;
use App\Services\ProjectService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class BoardController extends Controller
{
    public function __construct(private ProjectService $projects, private IssueService $issues, private BoardService $board) {}

    /**
     * The project's board: columns in order with issue cards sorted by rank (epics and initiatives hidden).
     *
     * Filters: `assignee` (email or "unassigned"), `type`, `priority`, `label` (name), `q` (title text or key),
     * `blocked` (true/false), `blocked_by` (an issue key), and the rest of the filter model (`custom_fields` too). Cards carry
     * `blocked` and `card_fields`: up to 3 of the type's card fields that have a value, `[{key, name, type, value}]`.
     *
     * Each column has `wip_limit` (null: none) and `wip_count` (its board issues, unfiltered), `estimate_total` (in the
     * project's `estimate_unit`) and `issue_count` over its cards, and `cleared`: Done issues resolved before the latest
     * completed sprint ended (sprints on) or more than `done_clear_days` ago (sprints off) are left off the board and
     * counted here; search, lists and reports still have them.
     */
    public function show(BoardFilterRequest $request, string $key): BoardResource
    {
        $project = $this->projects->resolve($request->user(), $key);

        return new BoardResource($this->board->board($project, $request->validated(), $request->user()));
    }

    /**
     * Move an issue to a column and/or place in it.
     *
     * `status` is the destination status name, or a column name when that column has one status (default: current).
     * Place it with `position` (0-based index in the destination column, default bottom) or `after` (key of an issue in that column).
     *
     * An agent moving to a Done-category status gets 202 `{"status": "pending_approval", "approval_request": {...}, "issue": {...}}`
     * and the issue stays where it is until a person approves. `reason` (optional, max 200) says why.
     * A blocked issue (or one whose predecessor isn't resolved) entering an In Progress-category status is a 422 with
     * `errors.confirm`; resend with `confirm: true` to move it anyway.
     * A column over its WIP limit still takes the issue: the answer carries `warnings: [{"code": "wip_limit", "message": …}]`.
     */
    public function move(MoveIssueRequest $request, string $key): IssueResource|JsonResponse
    {
        $issue = $this->issues->resolve($request->user(), $key);
        Gate::authorize('update', $issue);
        $issue = $this->board->move($issue, $request->user(), $request->validated());

        return $issue->heldApproval ? ApprovalRequestResource::pending($issue->heldApproval, new IssueResource($issue)) : new IssueResource($issue);
    }
}
