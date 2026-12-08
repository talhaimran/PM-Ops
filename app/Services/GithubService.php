<?php

namespace App\Services;

use App\Enums\Entitlement;
use App\Models\GithubConnection;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Spec 7.14 (7-R13, 7-R15): every write to github_connections and its audit rows. Web-only for people who manage the project
 * (the caller authorizes with ProjectPolicy::manage, which also refuses archived projects). The token is checked with GitHub
 * before it is stored; the webhook secret is made here and returned once. Neither goes in an audit row.
 */
class GithubService
{
    /** owner/name in GitHub's charset (owner up to 39, name up to 100); "." and ".." aren't repo names. */
    public const REPO_PATTERN = '/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,38})\/(?!\.\.?$)[A-Za-z0-9._-]{1,100}$/D';

    /** Classic (ghp_…) and fine-grained (github_pat_…) tokens: letters, digits and underscores only, so nothing can ride in the header. */
    public const TOKEN_PATTERN = '/^[A-Za-z0-9_]{20,255}$/D';

    public function __construct(private Entitlements $entitlements, private GithubClient $client, private AuditLogger $audit) {}

    /** @return array{connection: GithubConnection, url: string, secret: string} the URL and secret are shown this once */
    public function connect(Project $project, User $user, string $repo, #[SensitiveParameter] string $token): array
    {
        $this->entitlements->ensureEnabled($project->workspace, Entitlement::Github);
        $repo = strtolower(trim($repo));
        if (strlen($repo) > 140 || ! preg_match(self::REPO_PATTERN, $repo)) {
            throw ValidationException::withMessages(['repo' => 'Enter the repository as owner/name, e.g. acme/website.']);
        }
        self::checkToken($token);
        $taken = fn () => ValidationException::withMessages(['repo' => "{$project->key} is already connected to {$repo}."]);
        if ($project->githubConnections()->where('repo', $repo)->exists()) {
            throw $taken();
        }
        // Outside the transaction: no lock is held while GitHub answers.
        $this->client->verify($repo, $token);
        $secret = bin2hex(random_bytes(32));

        try {
            $connection = DB::transaction(function () use ($project, $user, $repo, $token, $secret) {
                $connection = $project->githubConnections()->create([
                    'repo' => $repo, 'hook_id' => (string) Str::uuid(), 'token' => $token, 'webhook_secret' => $secret, 'created_by' => $user->id,
                ]);
                $this->audit->log('github.connected', $connection, ['project' => $project->key, 'repo' => $repo], $project->workspace, $user);

                return $connection;
            });
        } catch (UniqueConstraintViolationException) {
            throw $taken();
        }

        return ['connection' => $connection, 'url' => $connection->webhookUrl(), 'secret' => $secret];
    }

    /** Re-verified before it replaces the old one. */
    public function updateToken(GithubConnection $connection, User $user, #[SensitiveParameter] string $token): void
    {
        $project = $connection->project;
        $this->entitlements->ensureEnabled($project->workspace, Entitlement::Github);
        self::checkToken($token);
        $this->client->verify($connection, $token);
        DB::transaction(function () use ($connection, $user, $token, $project) {
            $connection->update(['token' => $token]);
            $this->audit->log('github.token_updated', $connection, ['project' => $project->key, 'repo' => $connection->repo], $project->workspace, $user);
        });
    }

    /** GitHub's webhook then gets 404s; dev links stay (their connection id is nulled). Allowed on Free: it only removes access. */
    public function disconnect(GithubConnection $connection, User $user): void
    {
        $project = $connection->project;
        DB::transaction(function () use ($connection, $user, $project) {
            $this->audit->log('github.disconnected', $connection, ['project' => $project->key, 'repo' => $connection->repo], $project->workspace, $user);
            $connection->delete();
        });
    }

    private static function checkToken(#[SensitiveParameter] string $token): void
    {
        if (! preg_match(self::TOKEN_PATTERN, $token)) {
            throw ValidationException::withMessages(['token' => 'Paste a GitHub personal access token (it starts with github_pat_ or ghp_).']);
        }
    }
}
