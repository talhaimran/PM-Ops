<?php

namespace App\Services;

use App\Models\GithubConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Spec 7.14 (7-R15, owner decision): the only caller of the GitHub API, always through AiRequestGuard. The token is used only to
 * check, on connect and token update, that it can read the repo; check status comes from GitHub's events (DevLinkService).
 * The token only ever goes in the Authorization header; no message here quotes a request, a response or the token.
 * shortcut: github.com only; add an API host setting for GitHub Enterprise Server when asked.
 */
class GithubClient
{
    private const API = 'https://api.github.com';

    /** 7-R15: the token can read the repo, else a ValidationException with the plain message. */
    public function verify(GithubConnection|string $repo, #[SensitiveParameter] string $token): void
    {
        $repo = $repo instanceof GithubConnection ? $repo->repo : $repo;
        $url = self::API."/repos/{$repo}";
        try {
            $status = AiRequestGuard::http($url, 'github')->timeout(10)->withUserAgent('PmOps')->withToken($token)
                ->withHeaders(['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28'])->get($url)->status();
        } catch (ConnectionException) {
            // Not chained: its message can quote the request.
            throw ValidationException::withMessages(['token' => 'GitHub could not be reached. Try again.']);
        }
        if ($status !== 200) {
            throw ValidationException::withMessages(['token' => "This token can't read {$repo}. Give it read access to that repository."]);
        }
    }
}
