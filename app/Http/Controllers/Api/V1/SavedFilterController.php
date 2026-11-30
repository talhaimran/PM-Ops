<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Lists\IssueListRequest;
use App\Http\Resources\IssueResource;
use App\Http\Resources\SavedFilterResource;
use App\Services\Pagination;
use App\Services\SavedFilterService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Arr;

class SavedFilterController extends Controller
{
    public function __construct(private SavedFilterService $saved) {}

    /** List saved filters: your private ones, and those shared with a project you can access. Read-only; people make them in the web app. */
    public function index(Request $request): AnonymousResourceCollection
    {
        return SavedFilterResource::collection($this->saved->menu($request->user()));
    }

    /**
     * Run a saved filter: its issues, paginated like search. A shared filter always runs inside its project, and you see only what you can access.
     * `meta.filter` is the filter that ran. Takes `sort`, `page` or `cursor`, `per_page` and `fields` like `GET /issues`.
     */
    public function issues(Request $request, int $savedFilter): AnonymousResourceCollection
    {
        $params = $request->validate(Arr::only((new IssueListRequest)->rules(), ['sort', 'per_page', 'page', 'cursor', 'fields']), (new IssueListRequest)->messages());
        $saved = $this->saved->find($request->user(), $savedFilter);

        $collection = Pagination::collection(IssueResource::class, $this->saved->run($saved, $request->user(), $params));
        $collection->collection->each->fields($params['fields'] ?? null);
        $collection->additional['meta']['filter'] = (object) $this->saved->effectiveFilter($saved, $request->user());

        return $collection;
    }
}
