<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Search\PlainSearchRequest;
use App\Services\CurrentWorkspace;
use App\Services\PlainSearchService;
use Illuminate\Http\JsonResponse;

/** 4-R20: Search's plain-English box. Answers JSON, so the proposal shows without a visit; the page applies it. */
class PlainSearchController extends Controller
{
    public function __invoke(PlainSearchRequest $request, PlainSearchService $search, CurrentWorkspace $current): JsonResponse
    {
        $result = $search->build($request->user(), $current->get(), $request->validated('text'));

        return response()->json(['filter' => (object) $result['filter'], 'dropped' => $result['dropped']]);
    }
}
