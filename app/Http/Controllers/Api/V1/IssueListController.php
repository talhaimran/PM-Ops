<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Board\BoardFilterRequest;
use App\Http\Requests\Lists\IssueListRequest;
use App\Http\Resources\IssueResource;
use App\Services\DashboardService;
use App\Services\FilterService;
use App\Services\IssueService;
use App\Services\Pagination;
use App\Services\ProjectService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;

class IssueListController extends Controller
{
    public function __construct(private ProjectService $projects, private IssueService $issues, private DashboardService $dashboard, private FilterService $filters) {}

    /**
     * List a project's issues (epics included), paginated.
     *
     * Filters (spec 7.12): the filter model's fields as query params, e.g. `assignee[]=me&assignee[]=unassigned`, `created[from]=-7d`,
     * `sprint=current`, `blocked=true`, `linked_to=WEB-4`, `q` (title, description and comments; ranked by relevance without a `sort`).
     * Several values in a field are OR, fields are AND; `meta.filter` is the normalized filter used. Each issue carries `blocked`.
     * Pass `cursor` (the previous `meta.next_cursor`) instead of `page` to walk the list; `fields` (comma-separated keys) trims each issue, `key` stays.
     * Custom fields (11-R14): `custom_fields[severity][]=S1&custom_fields[reviewer]=me&custom_fields[approved]=true`: option names or
     * `none` for selects, emails, `me` or `none` for people, `[from]`/`[to]` for dates, `[min]`/`[max]` for numbers, true/false for
     * checkboxes; text and URL fields aren't filters, and an unknown or archived key matches nothing.
     * `sort`: key, title, type, priority, status, assignee, story_points, estimate (in each issue's project unit), due_date, created, updated,
     * or `field.<key>` for a select (option order), user, date, number or checkbox field (empty last); prefix "-" for descending (default -key).
     */
    public function index(IssueListRequest $request, string $key): AnonymousResourceCollection
    {
        $project = $this->projects->resolve($request->user(), $key);

        return $this->listed($request, $this->issues->list($request->user(), $project, $request->validated()));
    }

    /** Search issues across all your projects (or one, with `project`). Same filters and sorts as the project list; `q` also matches keys like WEB-12. */
    public function search(IssueListRequest $request): AnonymousResourceCollection
    {
        // One project key scopes the search as before (404 if unknown); a list of keys is a filter.
        $key = $request->validated('project');
        $project = is_string($key) ? $this->projects->resolve($request->user(), $key) : null;

        return $this->listed($request, $this->issues->list($request->user(), $project, $request->validated()));
    }

    /** Issues assigned to you across projects, by priority then due date (max 100). Not done unless you filter by `category` or `resolution`. */
    public function mine(Request $request): AnonymousResourceCollection
    {
        $filters = new BoardFilterRequest;
        $data = $request->validate(['fields' => ['nullable', 'string', 'max:500'], ...Arr::only($filters->rules(), ['category', 'resolution'])], $filters->messages());

        return IssueResource::collectionWith($this->dashboard->myIssues($request->user(), 100, $data), $data['fields'] ?? null);
    }

    private function listed(IssueListRequest $request, LengthAwarePaginator $page): AnonymousResourceCollection
    {
        $collection = Pagination::collection(IssueResource::class, $page);
        $collection->collection->each->fields($request->validated('fields'));
        $collection->additional['meta']['filter'] = (object) $this->filters->normalize($request->validated(), $request->user());

        return $collection;
    }

    /** Status counts (column order), counts by type, open and overdue counts, and active sprint progress. */
    public function summary(Request $request, string $key): JsonResponse
    {
        $project = $this->projects->resolve($request->user(), $key);

        return response()->json(['data' => ['project' => $project->key, ...$this->dashboard->summaries(collect([$project]))[$project->id]]]);
    }
}
