<?php

namespace App\Services;

use App\Models\AiRequest;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Models\Version;
use App\Models\Workspace;
use App\Services\Ai\AiClient;
use App\Services\Ai\AiProviderError;
use App\Services\Ai\ReleaseNotesPrompt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * 8-D1, 8-R13, 8-R14: release notes. sources() gives the version's resolution Done issues the asker can see, grouped;
 * draft() asks the workspace's provider for Markdown notes from them (people only, never stored); publish() stores
 * the edited text on the version (people only).
 */
class ReleaseNotesService
{
    // shortcut: 200 issues per draft, chunk if bigger releases need it.
    public const MAX_ISSUES = 200;

    public const MAX_NOTES = 20_000;

    public const AGENT_HINT = 'Write the notes yourself; a person publishes them in PmOps.';

    private const TIMEOUT = 60;

    private const DESCRIPTION = 300;

    public function __construct(private AiClient $ai, private AiSettingsService $settings, private AuditLogger $audit) {}

    /**
     * truncated: there were more than MAX_ISSUES, and the oldest resolved were left out.
     *
     * @return array{features: list<array>, fixes: list<array>, improvements: list<array>, truncated: bool} each {key, title, type, resolved_at}
     */
    public function sources(Version $version, User $viewer): array
    {
        $groups = ['features' => [], 'fixes' => [], 'improvements' => []];
        $done = $this->done($version, $viewer);
        foreach ($done->take(self::MAX_ISSUES) as $issue) {
            // 9-R14: by built-in key, so a renamed type keeps its group; custom types are improvements.
            $group = match ($issue->issueType->key) {
                'story', 'epic', 'initiative' => 'features',
                'bug' => 'fixes',
                default => 'improvements',
            };
            $groups[$group][] = ['key' => $issue->key, 'title' => $issue->title, 'type' => $issue->issueType->name, 'resolved_at' => $issue->resolved_at?->toIso8601String()];
        }

        return [...$groups, 'truncated' => $done->count() > self::MAX_ISSUES];
    }

    /** @throws ValidationException no provider or Mode C off (404), the month's cap, nothing Done, or a provider error */
    public function draft(Version $version, User $user): string
    {
        if ($user->viaToken()) {
            throw new AuthorizationException('Release notes are drafted by people in PmOps, not tokens.');
        }
        $project = $version->loadMissing('project')->project;
        // The draft sends issue text to the provider, as runs do, so it follows Mode C.
        if (! $this->settings->modeCEnabled($project)) {
            throw ValidationException::withMessages(['notes' => 'AI drafting is off for this project.'])->status(404);
        }
        $workspace = $project->workspace()->firstOrFail();
        // shortcut: the cap is checked without a lock, as plain-English search does (bounded by the throttle).
        // shortcut: B-D10 soft cap, nothing reserved, so drafts in flight together can pass it by one call each; reserve across runs, search and drafts if the owner makes the cap hard.
        if ($stop = $this->settings->capReached($workspace)) {
            throw ValidationException::withMessages(['notes' => $stop]);
        }
        $issues = $this->done($version, $user)->take(self::MAX_ISSUES)->map(fn (Issue $i) => [
            'key' => $i->key, 'type' => $i->issueType->name, 'title' => $i->title, 'description' => mb_substr((string) $i->description, 0, self::DESCRIPTION),
        ])->all();
        if (! $issues) {
            throw ValidationException::withMessages(['notes' => "No issue in {$version->name} is resolved Done yet, so there is nothing to draft from."]);
        }

        try {
            $reply = $this->ai->chat($workspace, ReleaseNotesPrompt::system(), [['role' => 'user', 'content' => ReleaseNotesPrompt::user($version->name, $issues)]], [], self::TIMEOUT);
        } catch (AiProviderError $e) {
            // A call that may still have been billed counts toward the cap (as plain-English search).
            if ($e->tokensIn + $e->tokensOut > 0) {
                $this->record($workspace, $user, $e->tokensIn, $e->tokensOut);
            }
            throw ValidationException::withMessages(['notes' => $e->getMessage()]);
        }
        $this->record($workspace, $user, $reply->tokensIn ?? 0, $reply->tokensOut ?? 0);

        $notes = trim((string) $reply->text);

        return $notes !== '' ? $notes : throw ValidationException::withMessages(['notes' => 'The AI provider sent no notes. Try again.']);
    }

    /** 8-D1: stores the person's edited Markdown on the version and audits it. The caller authorizes `contribute`. */
    public function publish(Version $version, User $user, string $markdown): Version
    {
        if ($user->viaToken()) {
            throw new AuthorizationException('Release notes are published by people in PmOps, not tokens.');
        }

        return DB::transaction(function () use ($version, $user, $markdown) {
            $project = $version->loadMissing('project')->project;
            Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            $version = Version::whereKey($version->id)->lockForUpdate()->firstOrFail()->setRelation('project', $project);
            $version->forceFill(['release_notes' => $markdown, 'release_notes_published_at' => now(), 'release_notes_published_by' => $user->id])->save();
            // The text itself is long and kept in the version; the append-only log says only that it was published.
            $this->audit->log('version.release_notes_published', $version, ['project' => $project->key, 'name' => $version->name], null, $user);

            return $version;
        });
    }

    /** The version's live resolution Done issues in its own project that $viewer can see, newest resolved first; one past the cap, to tell when it cut. @return Collection<int, Issue> */
    private function done(Version $version, User $viewer): Collection
    {
        return Issue::visibleTo($viewer)->where('issues.project_id', $version->project_id)->whereHas('fixVersions', fn ($v) => $v->whereKey($version->id))
            ->completed()->with('project')->orderByDesc('resolved_at')->orderByDesc('id')->limit(self::MAX_ISSUES + 1)->get();
    }

    private function record(Workspace $workspace, User $user, int $in, int $out): void
    {
        AiRequest::create(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'kind' => 'release_notes', 'tokens_in' => $in, 'tokens_out' => $out]);
    }
}
