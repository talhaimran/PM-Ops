<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Http\Requests\Workspaces\UploadLogoRequest;
use App\Services\CurrentWorkspace;
use App\Services\WorkspaceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/** 6-D4: the workspace logo. Owners and Admins change it; the signed link is only for members of that workspace (the workspace middleware). */
class WorkspaceLogoController extends Controller
{
    public function __construct(private CurrentWorkspace $current, private WorkspaceService $workspaces) {}

    public function show(): Response
    {
        $workspace = $this->current->get();
        abort_unless($workspace->logo_path, 404);

        return Storage::disk(config('pm.attachment_disk'))->response($workspace->logo_path, 'logo.webp', [
            'Content-Type' => 'image/webp',
            'Content-Disposition' => 'inline; filename="logo.webp"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=600',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function store(UploadLogoRequest $request): RedirectResponse
    {
        Gate::authorize('update', $this->current->get());
        $this->workspaces->setLogo($this->current->get(), $request->file('logo'));

        return back();
    }

    public function destroy(): RedirectResponse
    {
        Gate::authorize('update', $this->current->get());
        $this->workspaces->removeLogo($this->current->get());

        return back();
    }
}
