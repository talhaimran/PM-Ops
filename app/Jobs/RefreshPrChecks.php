<?php

namespace App\Jobs;

use App\Exceptions\PlanLimitReached;
use App\Models\GithubConnection;
use App\Models\Project;
use App\Services\DevLinkService;
use App\Services\GithubClient;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Spec 7.14 (7-R18): sets check_status on the connection's open and draft PR rows whose head is $sha. Carries ids only; the
 * token is read from the connection when it runs. One queued per connection and sha at a time (a busy CI sends dozens of
 * check events); one arriving while it runs queues the next.
 */
class RefreshPrChecks implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** The uniqueness lock lapses after an hour, so a lost job doesn't block that sha for good. */
    public int $uniqueFor = 3600;

    public function __construct(public int $connectionId, public string $sha) {}

    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function uniqueId(): string
    {
        return "{$this->connectionId}:{$this->sha}";
    }

    public function handle(GithubClient $github, DevLinkService $links): void
    {
        $connection = GithubConnection::find($this->connectionId);
        if (! $connection || ! DevLinkService::openPrs($connection, $this->sha)->exists()) {
            return;
        }
        // Read-only while suspended, archived or (below) without the github entitlement.
        $project = Project::with('workspace')->find($connection->project_id);
        if (! $project?->isWritable() || ! $project->workspace->isWritable()) {
            return;
        }
        try {
            $status = $github->checkStatus($connection, $this->sha);
        } catch (PlanLimitReached) {
            return;
        } catch (RuntimeException $e) {
            if (! in_array($e->getCode(), [401, 403], true)) {
                throw $e;
            }
            // The status stays as it was; the connection id only, never the token or the response.
            Log::warning('GitHub refused a connection\'s token while reading checks.', ['github_connection_id' => $connection->id]);

            return;
        }
        $links->setCheckStatus($connection, $this->sha, $status);
    }
}
