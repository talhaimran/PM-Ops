<?php

namespace App\Services;

use App\Enums\Entitlement;
use App\Models\GithubConnection;
use App\Models\Project;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Spec 7.14 (7-R15, 7-R18): the only caller of the GitHub API, always through AiRequestGuard. The token is read from the
 * connection's encrypted column (or the one being checked) and only ever goes in the Authorization header; no message here
 * quotes a request, a response or the token.
 * shortcut: github.com only; add an API host setting for GitHub Enterprise Server when asked.
 */
class GithubClient
{
    private const API = 'https://api.github.com';

    public function __construct(private Entitlements $entitlements) {}

    /** 7-R15: the token can read the repo, else a ValidationException with the plain message. */
    public function verify(GithubConnection|string $repo, string $token): void
    {
        $repo = $repo instanceof GithubConnection ? $repo->repo : $repo;
        if ($this->get($token, "/repos/{$repo}")->status() !== 200) {
            throw ValidationException::withMessages(['token' => "This token can't read {$repo}. Give it read access to that repository."]);
        }
    }

    /**
     * 7-R18: failing, pending, passing or null (no checks) for $sha, from its first 100 check runs and its commit statuses.
     * Throws RuntimeException (code = HTTP status) when GitHub refuses or fails; PlanLimitReached without the github entitlement.
     * shortcut: first 100 check runs only, page through them if a repo shows up with more.
     */
    public function checkStatus(GithubConnection $connection, string $sha): ?string
    {
        $this->entitlements->ensureEnabled(Project::findOrFail($connection->project_id)->workspace, Entitlement::Github);
        $runs = $this->json($connection, "/repos/{$connection->repo}/commits/{$sha}/check-runs?per_page=100")['check_runs'] ?? [];
        // The individual statuses, not the combined `state`: that says pending when there are none.
        $statuses = $this->json($connection, "/repos/{$connection->repo}/commits/{$sha}/status")['statuses'] ?? [];

        $states = [
            ...array_map(fn ($r) => ($r['status'] ?? null) === 'completed' ? ($r['conclusion'] ?? null) : 'pending', is_array($runs) ? $runs : []),
            ...array_map(fn ($s) => $s['state'] ?? null, is_array($statuses) ? $statuses : []),
        ];

        return match (true) {
            (bool) array_intersect($states, ['failure', 'cancelled', 'timed_out', 'error']) => 'failing',
            in_array('pending', $states, true) => 'pending',
            in_array('success', $states, true) => 'passing',
            default => null,
        };
    }

    private function json(GithubConnection $connection, string $path): array
    {
        $response = $this->get($connection->token, $path);
        if (! $response->successful()) {
            $why = in_array($response->status(), [401, 403], true) ? 'refused the token of' : "answered HTTP {$response->status()} for";
            throw new RuntimeException("GitHub {$why} connection {$connection->id}.", $response->status());
        }

        return (array) $response->json();
    }

    private function get(string $token, string $path): Response
    {
        try {
            return AiRequestGuard::http(self::API.$path, 'github')->timeout(10)->withUserAgent('PmOps')->withToken($token)
                ->withHeaders(['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28'])->get(self::API.$path);
        } catch (ConnectionException) {
            // Not chained: its message can quote the request.
            throw ValidationException::withMessages(['token' => 'GitHub could not be reached. Try again.']);
        }
    }
}
