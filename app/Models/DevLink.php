<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Spec 7.14 (7-R14): a branch, commit or PR linked to an issue. Written only by DevLinkService; kept after a disconnect. */
#[Fillable(['issue_id', 'github_connection_id', 'type', 'external_id', 'title', 'state', 'check_status', 'checks', 'sha', 'url', 'source_updated_at'])]
class DevLink extends Model
{
    protected function casts(): array
    {
        return ['source_updated_at' => 'datetime', 'checks' => 'array'];
    }

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }

    public function connection(): BelongsTo
    {
        return $this->belongsTo(GithubConnection::class, 'github_connection_id');
    }

    /**
     * 7-R19: an issue's links for the Development panel, get_issue and REST, newest first; commits are the latest 10 with the total.
     *
     * @return array{branches: list<array>, pull_requests: list<array>, commits: list<array>, commits_total: int}
     */
    public static function forIssue(Issue $issue, int $commits = 10): array
    {
        $newest = fn () => self::where('issue_id', $issue->id)->orderByRaw('coalesce(source_updated_at, updated_at) desc')->orderByDesc('id');
        $others = $newest()->where('type', '!=', 'commit')->get()->groupBy('type');

        return [
            'branches' => ($others['branch'] ?? collect())->map->shown()->values()->all(),
            'pull_requests' => ($others['pr'] ?? collect())->map->shown()->values()->all(),
            'commits' => $newest()->where('type', 'commit')->limit($commits)->get()->map->shown()->all(),
            'commits_total' => self::where('issue_id', $issue->id)->where('type', 'commit')->count(),
        ];
    }

    /** @return array{type: string, repo: string, title: string, state: ?string, check_status: ?string, url: string, updated_at: ?string} */
    public function shown(): array
    {
        return [
            'type' => $this->type,
            'repo' => strtok($this->external_id, ':@#'),
            'title' => $this->title,
            'state' => $this->state,
            'check_status' => $this->check_status,
            'url' => $this->url,
            'updated_at' => ($this->source_updated_at ?? $this->updated_at)?->toIso8601String(),
        ];
    }
}
