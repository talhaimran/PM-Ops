<?php

namespace App\Http\Controllers;

use App\Enums\Entitlement;
use App\Exceptions\PlanLimitReached;
use App\Http\Middleware\EnsureWorkspaceWritable;
use App\Models\GithubConnection;
use App\Policies\ProjectPolicy;
use App\Services\CurrentWorkspace;
use App\Services\DevLinkService;
use App\Services\Entitlements;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Spec 7.14 (7-R16): GitHub's deliveries for one connection. No session, CSRF or workspace middleware: the connection's hook_id
 * and secret are the only credentials. Checks run in this order, each before anything is parsed or stored: hook_id, size,
 * signature, plan and state, delivery id, JSON, repo. Answers never echo the payload.
 */
class GithubWebhookController extends Controller
{
    private const EVENTS = ['ping', 'push', 'create', 'delete', 'pull_request', 'check_suite', 'check_run', 'status'];

    public function __invoke(Request $request, string $hookId, Entitlements $entitlements, DevLinkService $links, CurrentWorkspace $current): JsonResponse|Response
    {
        $connection = GithubConnection::with('project.workspace')->where('hook_id', $hookId)->first();
        if (! $connection) {
            return self::answer('Not found.', 404);
        }
        $max = (int) config('pm.github_max_kb') * 1024;
        if ((int) $request->header('Content-Length') > $max || strlen($raw = $request->getContent()) > $max) {
            return self::answer('The delivery is too large.', 413);
        }
        $signature = $request->header('X-Hub-Signature-256');
        if (! is_string($signature) || ! hash_equals('sha256='.hash_hmac('sha256', $raw, $connection->webhook_secret), $signature)) {
            return self::answer('The signature does not match this connection\'s secret.', 401);
        }
        $project = $connection->project;
        $workspace = $project->workspace;
        // get(), not ensureEnabled(): a refused delivery stores nothing, not even a plan_limit.reached row.
        if ($entitlements->get($workspace, Entitlement::Github) === false) {
            return self::answer((new PlanLimitReached(Entitlement::Github, 0, 0))->getMessage(), 403);
        }
        if (! $workspace->isWritable()) {
            return self::answer(EnsureWorkspaceWritable::MESSAGES[$workspace->state()], 403);
        }
        if (! $project->isWritable()) {
            return self::answer(ProjectPolicy::archived($project), 403);
        }
        // GitHub's redelivery reuses the id. A short lease covers processing and becomes "done" for a day only after it
        // succeeds; an error forgets it (below), and a worker killed mid-way leaves only the lease, so a redelivery works
        // once it lapses. Processing twice is harmless (links and checks are idempotent).
        $delivery = $request->header('X-GitHub-Delivery');
        $dedupe = is_string($delivery) && preg_match('/^[A-Za-z0-9-]{1,64}$/D', $delivery) ? "pm:gh:{$hookId}:{$delivery}" : null;
        if ($dedupe && ! Cache::add($dedupe, 'processing', now()->addMinutes(5))) {
            return Cache::get($dedupe) === 'done' ? self::answer('duplicate', 200) : self::answer('This delivery is still being processed. Redeliver it later.', 409);
        }
        try {
            $payload = json_decode($raw, true);
            if (! is_array($payload)) {
                return self::answer('The body is not JSON.', 400);
            }
            $repo = $payload['repository']['full_name'] ?? null;
            if (! is_string($repo) || strtolower($repo) !== $connection->repo) {
                return self::answer('Ignored: the delivery is for another repository.', 422);
            }
            $event = (string) $request->header('X-GitHub-Event');
            if (! in_array($event, self::EVENTS, true)) {
                return response()->noContent();
            }
            $current->set($workspace);
            try {
                $links->handle($connection, $event, $payload);
            } finally {
                $current->forget();
            }
            $connection->forceFill(['last_event_at' => now()])->save();

            return self::answer('ok', 200);
        } catch (Throwable $e) {
            $failed = true;
            // rescue: a cache error is reported and never replaces this one; the 5-minute lease then lapses on its own.
            $dedupe && rescue(fn () => Cache::forget($dedupe));

            throw $e;
        } finally {
            // Every answer above (ok, 400, 422, 204) is final for this delivery.
            ! isset($failed) && $dedupe && Cache::put($dedupe, 'done', now()->addDay());
        }
    }

    private static function answer(string $message, int $status): JsonResponse
    {
        return response()->json(['message' => $message], $status);
    }
}
