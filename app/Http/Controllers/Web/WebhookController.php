<?php

namespace App\Http\Controllers\Web;

use App\Enums\Entitlement;
use App\Http\Controllers\Controller;
use App\Http\Requests\Webhooks\SaveWebhookRequest;
use App\Http\Resources\ProjectResource;
use App\Http\Resources\SavedFilterResource;
use App\Http\Resources\WebhookDeliveryResource;
use App\Http\Resources\WebhookResource;
use App\Models\AuditLog;
use App\Models\Project;
use App\Models\Webhook;
use App\Services\Entitlements;
use App\Services\FilterService;
use App\Services\SavedFilterService;
use App\Services\WebhookService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Spec 7.14 (7-R20): a project's webhooks, delivery log, test event and Resend. Web only, for people who manage the project. */
class WebhookController extends Controller
{
    public function __construct(private WebhookService $webhooks, private FilterService $filters, private SavedFilterService $saved, private Entitlements $entitlements) {}

    public function index(Request $request, Project $project): Response
    {
        Gate::authorize('manage', $project);
        // A new secret arrives here in flash props; keep it out of plain-text browser history (PR 3 scan F1).
        Inertia::encryptHistory();
        $hooks = $project->webhooks()->orderBy('id')->get();
        // 7-R9: "Secret set · rotated 3 Dec" comes from the audit row; the secret itself never leaves WebhookService.
        $rotated = AuditLog::where('workspace_id', $project->workspace_id)->where('action', 'webhook.secret_rotated')->whereIn('target_id', $hooks->pluck('id'))
            ->groupBy('target_id')->selectRaw('target_id, max(created_at) as at')->pluck('at', 'target_id');

        return Inertia::render('Projects/Webhooks', [
            'project' => (new ProjectResource($project))->resolve(),
            'webhooks' => $hooks->map(fn (Webhook $w) => (new WebhookResource($w->setAttribute('rotated_at', $rotated[$w->id] ?? null)))->resolve())->all(),
            'events' => Webhook::EVENTS,
            // Without the entitlement the webhooks stay but send nothing (7-R20).
            'paused' => $this->entitlements->get($project->workspace, Entitlement::Webhooks) === false,
            'limit' => (int) config('pm.webhooks_per_project'),
            // Fields and values the filter bar must not offer: they depend on who is looking (7-R8), and the project is fixed.
            'excluded' => [...WebhookService::VIEWER_FIELDS, 'project', 'me'],
            'filter_options' => $this->filters->options($request->user(), $project),
            'saved_filters' => SavedFilterResource::collection($this->saved->menu($request->user(), $project))->resolve(),
        ]);
    }

    public function store(SaveWebhookRequest $request, Project $project): RedirectResponse
    {
        ['webhook' => $webhook, 'secret' => $secret] = $this->webhooks->create($project, $request->user(), $request->validated());

        // Shown once, in this flash only (7-R9).
        return redirect()->route('projects.webhooks.index', $project->key)->with('secret', ['value' => $secret, 'url' => $webhook->shownUrl()]);
    }

    public function update(SaveWebhookRequest $request, Project $project, int $webhook): RedirectResponse
    {
        $this->webhooks->update($this->find($project, $webhook), $request->user(), $request->validated());

        return back();
    }

    public function destroy(Request $request, Project $project, int $webhook): RedirectResponse
    {
        $this->webhooks->delete($this->find($project, $webhook), $request->user());

        return redirect()->route('projects.webhooks.index', $project->key);
    }

    public function rotate(Request $request, Project $project, int $webhook): RedirectResponse
    {
        $hook = $this->find($project, $webhook);
        $secret = $this->webhooks->rotateSecret($hook, $request->user());

        return redirect()->route('projects.webhooks.index', $project->key)->with('secret', ['value' => $secret, 'url' => $hook->shownUrl()]);
    }

    public function test(Request $request, Project $project, int $webhook): RedirectResponse
    {
        $delivery = $this->webhooks->sendTest($this->find($project, $webhook), $request->user());

        return redirect()->route('projects.webhooks.index', $project->key)->with('webhookTest', [
            'webhook' => $webhook, 'status' => $delivery->status, 'code' => $delivery->response_code, 'error' => $delivery->error, 'duration_ms' => $delivery->duration_ms,
        ]);
    }

    public function deliveries(Request $request, Project $project, int $webhook): Response
    {
        $hook = $this->find($project, $webhook);

        return Inertia::render('Projects/WebhookDeliveries', [
            'project' => (new ProjectResource($project))->resolve(),
            'webhook' => (new WebhookResource($hook))->resolve(),
            'paused' => $this->entitlements->get($project->workspace, Entitlement::Webhooks) === false,
            // shortcut: every row carries its payload; load it on expand if payloads outgrow a page.
            'deliveries' => WebhookDeliveryResource::collection($hook->deliveries()->orderByDesc('created_at')->orderByDesc('id')->paginate(25))->response()->getData(true),
        ]);
    }

    public function resend(Request $request, Project $project, int $webhook, string $delivery): RedirectResponse
    {
        $row = $this->find($project, $webhook)->deliveries()->findOrFail($delivery);
        $this->webhooks->resend($row, $request->user());

        return back();
    }

    /** Authorizes first, then finds the webhook in this project only: another project's id is a 404 like a missing one. */
    private function find(Project $project, int $id): Webhook
    {
        Gate::authorize('manage', $project);

        return $project->webhooks()->findOrFail($id);
    }
}
