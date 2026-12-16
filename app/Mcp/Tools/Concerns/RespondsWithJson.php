<?php

namespace App\Mcp\Tools\Concerns;

use App\Http\Resources\ApprovalRequestResource;
use App\Http\Resources\IssueResource;
use App\Models\Issue;
use App\Services\Pagination;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Mcp\Response;

trait RespondsWithJson
{
    /** One text block: a short human summary, then compact JSON. */
    protected function result(string $summary, mixed $data): Response
    {
        if ($data instanceof JsonResource) {
            $data = $data->resolve();
        }

        return Response::text($summary."\n\n".json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** An agent's move to Done held for a person (A2): who has to act, then the same JSON as REST's 202. */
    protected function held(Issue $issue): Response
    {
        return $this->result(
            ApprovalRequestResource::sentence($issue->heldApproval),
            ApprovalRequestResource::pending($issue->heldApproval, new IssueResource($issue))->getData(true),
        );
    }

    /** 10-R10: the WIP limit sentences on saved issues, for a tool's summary ("" when none). */
    protected function wipWarnings(Issue ...$issues): string
    {
        return collect($issues)->flatMap(fn (Issue $issue) => collect($issue->warnings)->where('code', 'wip_limit')->pluck('message'))->implode(' ');
    }

    /** Paginated list with a summary that tells the agent how to fetch more. */
    protected function paginated(string $noun, LengthAwarePaginator $page, string $resource, ?string $fields = null, array $extra = []): Response
    {
        $next = Pagination::next($page);
        $more = $next ? ' Pass page='.($page->currentPage() + 1)." (or cursor={$next}) for more." : '';

        return $this->result(
            "Showing {$page->count()} of {$page->total()} {$noun} (page {$page->currentPage()}).{$more}",
            [
                'data' => ($fields === null ? $resource::collection($page->getCollection()) : $resource::collectionWith($page->getCollection(), $fields))->resolve(),
                'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total(), 'has_more' => $page->hasMorePages(), 'next_cursor' => $next],
                ...$extra,
            ],
        );
    }
}
