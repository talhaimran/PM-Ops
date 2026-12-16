<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Timeline\TimelineRequest;
use App\Services\ProjectService;
use App\Services\TimelineService;
use Illuminate\Http\JsonResponse;

class TimelineController extends Controller
{
    /**
     * The project's timeline over the issues you can see (spec 7.13): `rows` are its Initiatives, then Epics not under one of
     * them, as bars (`start`/`due`; `derived` when the span comes from the children's dates), with `progress` (percent of the
     * children's estimates done, in `unit`). `expand[]=WEB-3` adds that row's children. Undated rows are in `unscheduled`;
     * `arrows` are precedes links between rows; `releases` are dated versions. Change dates with PATCH /issues/{key}.
     */
    public function show(TimelineRequest $request, string $key, ProjectService $projects, TimelineService $timeline): JsonResponse
    {
        return response()->json(['data' => $timeline->timeline($projects->resolve($request->user(), $key), $request->user(), $request->validated())]);
    }
}
