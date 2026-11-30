<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\SavedFilters\SaveFilterRequest;
use App\Services\SavedFilterService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Step 4: saved filters are made and changed by people in the web app; agents only read (REST and MCP). */
class SavedFilterController extends Controller
{
    public function __construct(private SavedFilterService $saved) {}

    public function store(SaveFilterRequest $request): RedirectResponse
    {
        $this->saved->create($request->user(), $request->validated());

        return back();
    }

    public function update(SaveFilterRequest $request, int $savedFilter): RedirectResponse
    {
        $this->saved->update($this->saved->find($request->user(), $savedFilter, manage: true), $request->user(), $request->validated());

        return back();
    }

    public function destroy(Request $request, int $savedFilter): RedirectResponse
    {
        $this->saved->delete($this->saved->find($request->user(), $savedFilter, manage: true), $request->user());

        return back();
    }

    public function star(Request $request, int $savedFilter): RedirectResponse
    {
        $this->saved->star($this->saved->find($request->user(), $savedFilter), $request->user());

        return back();
    }

    public function unstar(Request $request, int $savedFilter): RedirectResponse
    {
        $this->saved->unstar($this->saved->find($request->user(), $savedFilter), $request->user());

        return back();
    }
}
