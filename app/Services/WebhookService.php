<?php

namespace App\Services;

use App\Enums\Entitlement;
use App\Jobs\DeliverWebhook;
use App\Models\Activity;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\Project;
use App\Models\Sprint;
use App\Models\User;
use App\Models\Version;
use App\Models\Webhook;
use App\Models\WebhookDelivery;
use App\Models\Workspace;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Spec 7.14 (7-R1..R13): every webhook write and audit row, the outbox (emit) and the one send path. Web-only for people who
 * manage the project (the caller authorizes with ProjectPolicy::manage). Every send goes through AiRequestGuard.
 */
class WebhookService
{
    use DetectsConcurrencyErrors;

    /** 7-R8: filter fields that depend on who is looking, so a webhook can't use them. */
    public const VIEWER_FIELDS = ['watching', 'watcher', 'mentioned', 'changed_by_agent', 'by_agent', 'q'];

    public function __construct(private Entitlements $entitlements, private AuditLogger $audit, private FilterService $filters, private NotificationService $notifications, private CurrentWorkspace $current) {}

    /**
     * @param  array{url: string, events: list<string>, filter?: ?array, filter_name?: ?string}  $data
     * @return array{webhook: Webhook, secret: string} the secret is shown this once
     */
    public function create(Project $project, User $user, array $data): array
    {
        $workspace = $project->workspace;
        $this->entitlements->ensureEnabled($workspace, Entitlement::Webhooks);
        $attributes = $this->validated($user, $data, null);
        $secret = self::newSecret();

        $webhook = DB::transaction(function () use ($project, $user, $attributes, $secret, $workspace) {
            // The project row, so two saves can't both pass the count.
            Project::whereKey($project->id)->lockForUpdate()->first();
            $limit = (int) config('pm.webhooks_per_project');
            if ($project->webhooks()->count() >= $limit) {
                throw ValidationException::withMessages(['url' => "{$project->key} has {$limit} webhooks, the most a project can have. Delete one to add another."]);
            }
            $webhook = $project->webhooks()->create([...$attributes, 'secret' => $secret, 'active' => true, 'created_by' => $user->id]);
            $this->audit->log('webhook.created', $webhook, [
                'project' => $project->key, 'url' => $webhook->shownUrl(), 'events' => $webhook->events, 'filtered' => $webhook->filter !== null,
            ], $workspace, $user);

            return $webhook;
        });

        return ['webhook' => $webhook, 'secret' => $secret];
    }

    /** Any of url, events, filter (+ filter_name) and active. Turning it on clears the failures (7-R10); the saver becomes created_by. */
    public function update(Webhook $webhook, User $user, array $data): Webhook
    {
        $workspace = $webhook->project->workspace;
        $this->entitlements->ensureEnabled($workspace, Entitlement::Webhooks);
        $attributes = $this->validated($user, $data, $webhook);
        if (array_key_exists('active', $data)) {
            $attributes['active'] = (bool) $data['active'];
            if ($attributes['active'] && ! $webhook->active) {
                $attributes += ['disabled_reason' => null, 'failure_count' => 0];
            }
        }
        $audited = fn (Webhook $w) => ['url' => $w->shownUrl(), 'events' => $w->events, 'filter' => $w->filter, 'filter_name' => $w->filter_name, 'active' => $w->active];

        return DB::transaction(function () use ($webhook, $user, $attributes, $audited, $workspace) {
            // Workspace row first, then the webhook row: the order a change takes them in (its audit or entitlement lock, then
            // the delivery insert's share lock on the webhook), so the two can't deadlock.
            Workspace::whereKey($webhook->project->workspace_id)->lockForUpdate()->first();
            $before = $audited($webhook);
            $webhook->update([...$attributes, 'created_by' => $user->id]);
            $after = $audited($webhook);
            $changed = array_keys(array_filter($after, fn ($value, $field) => $value !== $before[$field], ARRAY_FILTER_USE_BOTH));
            if ($changed) {
                $this->audit->log('webhook.updated', $webhook, [
                    'project' => $webhook->project->key, 'before' => array_intersect_key($before, array_flip($changed)), 'after' => array_intersect_key($after, array_flip($changed)),
                ], $workspace, $user);
            }

            return $webhook;
        });
    }

    /** Its delivery log goes with it (cascade), so a pending retry finds no row and sends nothing. */
    public function delete(Webhook $webhook, User $user): void
    {
        DB::transaction(function () use ($webhook, $user) {
            // Workspace row first, then the webhook row: the order a change takes them in (its audit or entitlement lock, then
            // the delivery insert's share lock on the webhook), so the two can't deadlock.
            Workspace::whereKey($webhook->project->workspace_id)->lockForUpdate()->first();
            $this->audit->log('webhook.deleted', $webhook, ['project' => $webhook->project->key, 'url' => $webhook->shownUrl()], $webhook->project->workspace, $user);
            $webhook->delete();
        });
    }

    /** 7-R9: a new secret, used at once (pending retries are signed with it). Returned this once; the audit row never holds it. */
    public function rotateSecret(Webhook $webhook, User $user): string
    {
        $secret = self::newSecret();
        DB::transaction(function () use ($webhook, $user, $secret) {
            // Workspace row first, then the webhook row: the order a change takes them in (its audit or entitlement lock, then
            // the delivery insert's share lock on the webhook), so the two can't deadlock.
            Workspace::whereKey($webhook->project->workspace_id)->lockForUpdate()->first();
            $webhook->update(['secret' => $secret]);
            $this->audit->log('webhook.secret_rotated', $webhook, ['project' => $webhook->project->key, 'url' => $webhook->shownUrl()], $webhook->project->workspace, $user);
        });

        return $secret;
    }

    /** 7-R11: a `ping`, sent now with one attempt and no retry; the row says how it went. */
    public function sendTest(Webhook $webhook, User $user): WebhookDelivery
    {
        $this->entitlements->ensureEnabled($webhook->project->workspace, Entitlement::Webhooks);
        $delivery = $webhook->deliveries()->create(['event' => 'ping', 'payload' => WebhookPayload::build($webhook->project, 'ping', [], $user)]);
        if (! $this->attempt($delivery, $webhook)) {
            $delivery->update(['status' => 'failed']);
        }

        return $delivery->fresh();
    }

    /** 7-R11: a new row (new X-Pm-Delivery, same payload id) queued for any row in the log, while the webhook is on. */
    public function resend(WebhookDelivery $delivery, User $user): WebhookDelivery
    {
        $webhook = $delivery->webhook()->firstOrFail();
        $this->entitlements->ensureEnabled($webhook->project->workspace, Entitlement::Webhooks);
        if (! $webhook->active) {
            throw ValidationException::withMessages(['webhook' => 'Turn the webhook on to resend.']);
        }
        // The stored JSON, decoded to objects, so an empty `changes` stays {} rather than becoming [].
        $again = $webhook->deliveries()->create(['event' => $delivery->event, 'payload' => json_decode($delivery->getRawOriginal('payload'))]);
        DeliverWebhook::dispatch($again->id);

        return $again;
    }

    /**
     * 7-R5 (PR 78 review): one outbox row per active webhook on $project subscribed to $event whose filter matches, written in
     * the caller's transaction (a rollback removes them with the change; a commit can't lose them), each queued with its id only
     * after that transaction commits (a lost dispatch is picked up by dispatchPending()). Nothing on a suspended or archived
     * workspace or without the webhooks entitlement. A failure is reported and rolled back to its savepoint, never an error
     * for the person who made the change; except a deadlock or lost lock, which has already rolled back the caller's whole
     * transaction in MySQL, so it is rethrown and the change fails cleanly (the client can retry).
     * shortcut: one row per issue per webhook, a 1,000-issue bulk edit queues 1,000 sends; batch if receivers complain.
     *
     * @param  array{issue?: Issue, comment?: Comment, sprint?: Sprint, version?: Version, moved_to?: ?string, changes?: array, activity?: Activity}  $data
     */
    public function emit(Project $project, string $event, array $data, ?User $actor): void
    {
        try {
            // A savepoint inside the caller's transaction: a failure here undoes only these rows and their dispatches.
            DB::transaction(fn () => $this->queue($project, $event, $data, $actor));
        } catch (Throwable $e) {
            $this->reportUnlessConcurrency($e);
        }
    }

    /** Swallow and report a webhook failure, but never a deadlock: the change it ran in is gone, so the caller must fail too. */
    private function reportUnlessConcurrency(Throwable $e): void
    {
        if ($e instanceof DeadlockException || $this->causedByConcurrencyError($e)) {
            throw $e;
        }
        report($e);
    }

    /** After commit: a failure here (a queue outage, a notice) is reported, never a 500 for a change that committed. */
    private static function afterCommit(\Closure $work): void
    {
        DB::afterCommit(function () use ($work) {
            try {
                $work();
            } catch (Throwable $e) {
                report($e);
            }
        });
    }

    /**
     * 7-R4: the event one issue activity row is (called by ActivityLogger::log, in the change's transaction). One query when
     * the project has no active webhook. Comment edits and deletes and sprint start/complete have no activity row; their
     * services call emit() themselves.
     */
    public function fromActivity(Activity $activity, Issue $issue, ?User $actor): void
    {
        $changes = $activity->changes ?? [];
        $event = match ($activity->action) {
            'created' => 'issue.created',
            'deleted' => 'issue.deleted',
            'restored' => 'issue.restored',
            'reopened' => 'issue.reopened',
            'commented' => 'comment.added',
            'linked' => 'link.added',
            'unlinked' => 'link.removed',
            'attached' => 'attachment.added',
            // An Undo, an overwrite and an approved request are edits too.
            'updated', 'undid', 'overwrote', 'approved' => match (true) {
                isset($changes['resolution']['to']) => 'issue.resolved',
                isset($changes['status']) => 'issue.moved',
                default => 'issue.updated',
            },
            // rejected, attachment_deleted, attachment_restored and GitHub's pr_opened / pr_merged / pr_closed (7-R17): nothing.
            default => null,
        };
        try {
            if (! $event || ! Webhook::where('project_id', $issue->project_id)->where('active', true)->exists()) {
                return;
            }
            $comment = $event === 'comment.added' && isset($changes['comment_id']) ? Comment::find($changes['comment_id']) : null;
            $this->emit(Project::findOrFail($issue->project_id), $event, ['issue' => $issue, 'comment' => $comment, 'changes' => $changes, 'activity' => $activity], $actor);
        } catch (Throwable $e) {
            $this->reportUnlessConcurrency($e);
        }
    }

    private function queue(Project $project, string $event, array $data, ?User $actor): void
    {
        $hooks = $project->webhooks()->where('active', true)->get()->filter(fn (Webhook $w) => in_array($event, $w->events, true));
        if ($hooks->isEmpty()) {
            return;
        }
        // Read now: the caller's copy may be older than a suspension or a plan change.
        $workspace = Workspace::find($project->workspace_id);
        if (! $workspace?->isWritable() || $this->entitlements->get($workspace, Entitlement::Webhooks) === false) {
            return;
        }
        $project->setRelation('workspace', $workspace);
        $hooks = $hooks->filter(fn (Webhook $w) => $this->matches($w, $project, $data['issue'] ?? null));
        if ($hooks->isEmpty()) {
            return;
        }
        $payload = WebhookPayload::build($project, $event, $data, $actor);
        foreach ($hooks as $webhook) {
            $id = $webhook->deliveries()->create(['event' => $event, 'payload' => $payload])->id;
            // A lost dispatch leaves the row pending for dispatchPending().
            self::afterCommit(fn () => DeliverWebhook::dispatch($id));
        }
    }

    /**
     * 7-R8: the filter runs on the event's issue (deleted ones too, this project only) with its owner's visibility; an owner who
     * can no longer see the project gets no row and turns the webhook off after commit. Sprint and version events (no issue) ignore it.
     * Inside the change's transaction this only reads; the one write is the delivery row (webhooks / webhook_deliveries).
     */
    private function matches(Webhook $webhook, Project $project, ?Issue $issue): bool
    {
        if (! $webhook->filter || ! $issue) {
            return true;
        }
        $owner = $webhook->created_by ? User::find($webhook->created_by) : null;
        $previous = $this->current->id() ? $this->current->get() : null;
        $this->current->set($project->workspace);
        try {
            $sees = $owner && $project->workspace->members()->whereKey($owner->id)->exists() && $owner->accessibleProjects()->whereKey($project->id)->exists();
            if (! $sees) {
                // Skipped now; turned off after the change commits. Its audit and inbox rows lock the workspace row, which
                // mustn't be taken inside a transaction that already holds the issue (CLAUDE.md lock order). disable() is
                // a conditional update, so several events in one change still turn it off (and notify) once.
                self::afterCommit(fn () => $this->disable($webhook, 'filter_owner_left'));

                return false;
            }

            return $this->filters->apply(Issue::withTrashed()->where('issues.project_id', $project->id)->whereKey($issue->id), $webhook->filter, $owner)->exists();
        } finally {
            $previous ? $this->current->set($previous) : $this->current->forget();
        }
    }

    /**
     * DeliverWebhook's work (7-R7). True when there is nothing more to do (sent, or cancelled, failed or gone); false when the
     * attempt failed and the queue should retry.
     */
    public function deliver(string $deliveryId): bool
    {
        $delivery = WebhookDelivery::with('webhook.project.workspace')->find($deliveryId);
        if (! $delivery || $delivery->status !== 'pending') {
            return true;
        }
        if ($delivery->created_at->lte(now()->subDay())) {
            $delivery->update(['status' => 'failed']);

            return true;
        }
        $webhook = $delivery->webhook;
        $workspace = $webhook->project->workspace;
        if (! $webhook->active || ! $workspace->isWritable() || $this->entitlements->get($workspace, Entitlement::Webhooks) === false) {
            $delivery->update(['status' => 'cancelled']);

            return true;
        }

        return $this->attempt($delivery, $webhook);
    }

    /**
     * One signed POST of the stored JSON to the webhook's current URL with its current secret. Only 2xx is success (a redirect
     * isn't followed). The response body is never read; the row keeps only the class of failure, never an exception message
     * (it can quote the URL's query or the request).
     */
    private function attempt(WebhookDelivery $delivery, Webhook $webhook): bool
    {
        // The JSON as stored, so every retry sends the same bytes and `changes` stays an object.
        $body = $delivery->getRawOriginal('payload');
        $timestamp = (string) now()->timestamp;
        $delivery->increment('attempts');
        $started = hrtime(true);
        $code = null;
        try {
            $response = AiRequestGuard::http($webhook->url, 'webhook')->timeout(10)->withUserAgent('PmOps-Webhooks')
                ->withBody($body, 'application/json')->withHeaders([
                    'X-Pm-Event' => $delivery->event,
                    'X-Pm-Delivery' => $delivery->id,
                    'X-Pm-Timestamp' => $timestamp,
                    'X-Pm-Signature' => 'sha256='.hash_hmac('sha256', "{$timestamp}.{$body}", $webhook->secret),
                ])->post($webhook->url);
            $code = $response->status();
            $error = $response->successful() ? null : "HTTP {$code}";
        } catch (ValidationException $e) {
            $error = 'Refused: '.$e->getMessage();
        } catch (ConnectionException $e) {
            $error = str_contains($e->getMessage(), 'cURL error 28') || stripos($e->getMessage(), 'timed out') !== false ? 'Timed out' : 'Could not connect';
        } catch (Throwable) {
            $error = 'Could not send';
        }

        $delivery->update([
            'response_code' => $code, 'duration_ms' => intdiv(hrtime(true) - $started, 1_000_000), 'error' => $error === null ? null : Str::limit($error, 290),
            ...($error === null ? ['status' => 'delivered', 'delivered_at' => now()] : []),
        ]);
        if ($error === null) {
            Webhook::whereKey($webhook->id)->update(['failure_count' => 0]);
        } else {
            $this->countFailure($webhook);
        }

        return $error === null;
    }

    /** 7-R10: atomic count; off once at the limit with nothing delivered for 24 hours (a webhook younger than that keeps trying). */
    private function countFailure(Webhook $webhook): void
    {
        Webhook::whereKey($webhook->id)->increment('failure_count');
        $webhook = Webhook::find($webhook->id);
        if ($webhook && $webhook->failure_count >= (int) config('pm.webhook_failure_limit') && $webhook->created_at->lte(now()->subDay())
            && ! $webhook->deliveries()->where('status', 'delivered')->where('delivered_at', '>', now()->subDay())->exists()) {
            $this->disable($webhook, 'failures');
        }
    }

    /** One conditional update, so of two racing callers only the one that turned it off audits and notifies. */
    private function disable(Webhook $webhook, string $reason): void
    {
        if (! Webhook::whereKey($webhook->id)->where('active', true)->update(['active' => false, 'disabled_reason' => $reason])) {
            return;
        }
        $webhook->refresh()->load('project.workspace');
        $this->audit->system('webhook.disabled', $webhook, $webhook->project->workspace, [
            'project' => $webhook->project->key, 'url_host' => $webhook->host(), 'reason' => $reason, 'failures' => $webhook->failure_count,
        ]);
        $this->notifications->webhookDisabled($webhook);
    }

    /**
     * 3-R22's sweep: queues again a row no job has tried after 10 minutes (the process died between the insert and the dispatch).
     * Touching the row keeps it to once per 10 minutes; receivers dedupe by X-Pm-Delivery. Rows past 24 hours stay put.
     */
    public function dispatchPending(): int
    {
        $pending = WebhookDelivery::where('status', 'pending')->where('attempts', 0)
            ->where('updated_at', '<=', now()->subMinutes(10))->where('created_at', '>', now()->subDay())->pluck('id');
        foreach ($pending as $id) {
            WebhookDelivery::whereKey($id)->update(['updated_at' => now()]);
            DeliverWebhook::dispatch($id);
        }

        return $pending->count();
    }

    /** 7-R12: rows older than 30 days, in chunks. */
    public function purge(): int
    {
        $deleted = 0;
        do {
            $n = WebhookDelivery::where('created_at', '<', now()->subDays(30))->limit(1000)->delete();
            $deleted += $n;
        } while ($n > 0);

        return $deleted;
    }

    /** The url, events and filter in $data (all of them on create), checked; a filter is FilterService's normalized form. */
    private function validated(User $user, array $data, ?Webhook $current): array
    {
        $out = [];
        if (! $current || array_key_exists('url', $data)) {
            $url = trim((string) ($data['url'] ?? ''));
            $problem = strlen($url) > 2048 ? 'Use a webhook URL of at most 2,048 characters.' : AiEndpoint::problem($url, 'webhook');
            if ($problem) {
                throw ValidationException::withMessages(['url' => $problem]);
            }
            $out['url'] = $url;
        }
        if (! $current || array_key_exists('events', $data)) {
            $events = $data['events'] ?? null;
            if (! is_array($events) || ! $events || array_diff($events, Webhook::EVENTS)) {
                throw ValidationException::withMessages(['events' => 'Choose at least one event from: '.implode(', ', Webhook::EVENTS).'.']);
            }
            $out['events'] = array_values(array_intersect(Webhook::EVENTS, $events));
        }
        if (array_key_exists('filter', $data)) {
            $out['filter'] = $data['filter'] ? $this->filter($user, (array) $data['filter']) : null;
            $name = Str::limit(trim((string) ($data['filter_name'] ?? '')), 120, '');
            $out['filter_name'] = $out['filter'] && $name !== '' ? $name : null;
        }

        return $out;
    }

    /** 7-R8: normalized, refusing viewer-relative fields (and `me`); the project is always the webhook's, so `project` is dropped. */
    private function filter(User $user, array $input): ?array
    {
        $filter = $this->filters->normalize($input, $user);
        $relative = array_values(array_intersect(self::VIEWER_FIELDS, array_keys($filter)));
        foreach (['assignee', 'reporter'] as $field) {
            if (in_array('me', array_map('strtolower', $filter[$field] ?? []), true)) {
                $relative[] = "{$field}: me";
            }
        }
        if ($relative) {
            $allowed = array_diff(FilterService::FIELDS, self::VIEWER_FIELDS, ['project']);
            throw ValidationException::withMessages(['filter' => "Webhook filters can't use ".implode(', ', $relative).': they depend on who is looking. Use: '.implode(', ', $allowed).'.']);
        }
        unset($filter['project']);

        return $filter ?: null;
    }

    private static function newSecret(): string
    {
        return 'whsec_'.rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
