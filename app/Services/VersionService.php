<?php

namespace App\Services;

use App\Enums\Resolution;
use App\Enums\StatusCategory;
use App\Enums\VersionStatus;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Models\Version;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Spec 7.7: a version belongs to one project; every lookup goes through $project->versions(), so a name or id from
 * another project or workspace never resolves. Every write locks the project row, then re-reads the version (8-R4).
 */
class VersionService
{
    public function __construct(private AuditLogger $audit, private FilterService $filters, private WebhookService $webhooks) {}

    /** @param array{name: string, description?: ?string, start_date?: ?string, release_date?: ?string} $data */
    public function create(Project $project, User $actor, array $data): Version
    {
        return DB::transaction(function () use ($project, $actor, $data) {
            Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            $name = $this->cleanName($data['name'] ?? '');
            $this->ensureUnique($project, $name);
            $this->ensureDateOrder($data['start_date'] ?? null, $data['release_date'] ?? null);

            $version = $project->versions()->create([...array_intersect_key($data, array_flip(['description', 'start_date', 'release_date'])), 'name' => $name, 'status' => VersionStatus::Unreleased]);
            $version->setRelation('project', $project);
            $this->audit->log('version.created', $version, ['project' => $project->key, 'name' => $name], null, $actor);

            return $version;
        });
    }

    /**
     * 8-R4: name, description and dates freely; status only unreleased/released <-> archived (restore returns a released
     * one to released) and released -> unreleased. It never sets released: only the Release action does.
     *
     * @param  array{name?: string, description?: ?string, start_date?: ?string, release_date?: ?string, status?: string}  $data
     */
    public function update(Version $version, User $actor, array $data): Version
    {
        return DB::transaction(function () use ($version, $actor, $data) {
            $project = $version->loadMissing('project')->project;
            Project::whereKey($version->project_id)->lockForUpdate()->firstOrFail();
            $version->setRawAttributes(Version::whereKey($version->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);
            $before = $this->shape($version);

            $fields = array_intersect_key($data, array_flip(['name', 'description', 'start_date', 'release_date']));
            if (isset($fields['name'])) {
                $fields['name'] = $this->cleanName($fields['name']);
                $this->ensureUnique($project, $fields['name'], $version);
            }
            $this->ensureDateOrder(
                array_key_exists('start_date', $fields) ? $fields['start_date'] : $before['start_date'],
                array_key_exists('release_date', $fields) ? $fields['release_date'] : $before['release_date'],
            );
            $status = isset($data['status']) ? $this->nextStatus($version, VersionStatus::from($data['status'])) : [];

            $version->update([...$fields, ...$status]);
            $after = $this->shape($version);
            $changes = collect($before)->map(fn ($from, $field) => ['from' => $from, 'to' => $after[$field]])->filter(fn ($c) => $c['from'] !== $c['to']);
            if ($changes->pull('description')) {
                // Long and kept forever in the append-only log: only that it changed.
                $descriptionChanged = true;
            }
            $moved = $changes->pull('status');
            // Archive and restore have their own rows; an unrelease is an ordinary status change in `updated`.
            $own = $moved && ($moved['to'] === VersionStatus::Archived->value || $moved['from'] === VersionStatus::Archived->value);
            if ($moved && ! $own) {
                $changes->put('status', $moved);
            }
            $meta = ['project' => $project->key, 'name' => $version->name];
            if ($changes->isNotEmpty() || isset($descriptionChanged)) {
                $this->audit->log('version.updated', $version, [...$meta, 'before' => $changes->map(fn ($c) => $c['from'])->all(), 'after' => $changes->map(fn ($c) => $c['to'])->all(), ...(isset($descriptionChanged) ? ['description_changed' => true] : [])], null, $actor);
            }
            if ($own) {
                $this->audit->log($moved['to'] === VersionStatus::Archived->value ? 'version.archived' : 'version.restored', $version, $meta, null, $actor);
            }

            return $version;
        });
    }

    /**
     * 8-R10: the release page's counts and warnings over the live issues with $version as a fix version in its own project
     * that $viewer can see (FilterService with the viewer for blocked and open PRs). Counts only, never keys.
     *
     * @return array{categories: array{todo: int, in_progress: int, done: int}, open: int, resolved: int, points: array{total: float, done: float}, estimate: array{unit: string, total: float, done: float}, warnings: list<array{code: string, message: string, count: int}>}
     */
    public function summary(Version $version, User $viewer): array
    {
        $project = $version->loadMissing('project')->project;
        $column = 'issues.'.$project->estimateColumn();
        $rows = $this->issuesOf($version, $viewer)->toBase()->join('statuses', 'statuses.id', '=', 'issues.status_id')->groupBy('statuses.category')
            ->selectRaw('statuses.category, count(*) as issues, sum(issues.resolution is not null) as resolved, coalesce(sum(issues.story_points), 0) as points')
            // Done points are resolution Done only, as sprint points are.
            ->selectRaw('coalesce(sum(case when issues.resolution = ? then issues.story_points end), 0) as points_done', [Resolution::Done->value])
            // 10-R2: the same in the project's unit.
            ->selectRaw("coalesce(sum({$column}), 0) as unit_total, coalesce(sum(case when issues.resolution = ? then {$column} end), 0) as unit_done", [Resolution::Done->value])
            ->get()->keyBy('category');
        $count = fn (StatusCategory $c) => (int) ($rows[$c->value]->issues ?? 0);
        $open = $count(StatusCategory::ToDo) + $count(StatusCategory::InProgress);
        $blocked = $this->filters->apply($this->issuesOf($version, $viewer), ['blocked' => true], $viewer)->open()->count();
        $prs = $this->filters->apply($this->issuesOf($version, $viewer), ['has_open_pr' => true], $viewer)->count();

        return [
            'categories' => ['todo' => $count(StatusCategory::ToDo), 'in_progress' => $count(StatusCategory::InProgress), 'done' => $count(StatusCategory::Done)],
            'open' => $open,
            'resolved' => (int) $rows->sum('resolved'),
            'points' => ['total' => (float) $rows->sum('points'), 'done' => (float) $rows->sum('points_done')],
            'estimate' => ['unit' => $project->estimate_unit, 'total' => (float) $rows->sum('unit_total'), 'done' => (float) $rows->sum('unit_done')],
            'warnings' => array_values(array_filter([
                $open ? ['code' => 'open_issues', 'message' => $open === 1 ? '1 issue is still open.' : "{$open} issues are still open.", 'count' => $open] : null,
                $blocked ? ['code' => 'blocked', 'message' => $blocked === 1 ? '1 open issue is blocked.' : "{$blocked} open issues are blocked.", 'count' => $blocked] : null,
                $prs ? ['code' => 'open_prs', 'message' => $prs === 1 ? '1 issue has an open pull request.' : "{$prs} issues have open pull requests.", 'count' => $prs] : null,
            ])),
        ];
    }

    /**
     * 8-R9: without confirm a preview that changes nothing; with it, in one transaction under the project row, the open
     * issues $actor can see move to the target (each through IssueService: activity row, version bump, webhooks), then the
     * version is released, audited and announced (version.released). Status, resolution and approvals are never touched.
     * shortcut: one IssueService::update per open issue, a 500-issue release is 500 saves in one transaction; batch if releases time out.
     *
     * @param  array{move_open_issues_to?: ?string, release_date?: ?string, confirm?: mixed}  $data
     * @return array{released: bool, preview?: array, moved?: int, target?: ?string, version: Version, warnings: list<array{code: string, message: string, count: int}>}
     */
    public function release(Version $version, User $actor, array $data): array
    {
        $project = $version->loadMissing('project')->project;
        $ref = $data['move_open_issues_to'] ?? null;
        $date = $data['release_date'] ?? today()->toDateString();
        $this->ensureUnreleased($version);
        $this->releaseTarget($version, $ref);

        if (! filter_var($data['confirm'] ?? false, FILTER_VALIDATE_BOOL)) {
            $summary = $this->summary($version, $actor);
            try {
                $this->ensureDateOrder($version->start_date?->toDateString(), $date);
            } catch (ValidationException $e) {
                // A preview never fails on the date: it says so, and the release itself is refused.
                $summary['warnings'][] = ['code' => 'release_date_before_start', 'message' => $e->errors()['release_date'][0], 'count' => 1];
            }

            return ['released' => false, 'preview' => [...$summary, 'suggested_target' => $this->suggestedTarget($version), 'targets' => $this->targets($version)], 'version' => $version, 'warnings' => $summary['warnings']];
        }

        return DB::transaction(function () use ($version, $actor, $project, $ref, $date) {
            // Lock order (CLAUDE.md): the project row, its version row, the workspace row (shared: the audit and inbox rows
            // written below hold it anyway), then the open issues in id order. The version, the target and the open set are
            // all read after the project row (Review Focus 2); a delete of an open issue waits for the release or came first.
            Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            $version->setRawAttributes(Version::whereKey($version->id)->lockForUpdate()->firstOrFail()->getAttributes(), true);
            Workspace::whereKey($project->workspace_id)->sharedLock()->first();
            $this->ensureUnreleased($version);
            $this->ensureDateOrder($version->start_date?->toDateString(), $date);
            $target = $this->releaseTarget($version, $ref);
            $warnings = $this->summary($version, $actor)['warnings'];

            $moved = 0;
            if ($target) {
                $issues = app(IssueService::class);
                // Locked by primary key, so only these rows wait (a locking range read would hold the project's other issues too).
                $open = $this->issuesOf($version, $actor)->open()->pluck('issues.id');
                foreach (Issue::whereKey($open)->orderBy('id')->lockForUpdate()->get() as $issue) {
                    // Names, not ids: a version named "12" would win over id 12 in resolveIds.
                    $names = $issue->fixVersions()->whereKeyNot($version->id)->pluck('versions.name')->push($target->name)->unique()->values()->all();
                    $issues->update($issue, $actor, ['fix_versions' => $names]);
                    $moved++;
                }
            }

            $version->update(['status' => VersionStatus::Released, 'released_at' => now(), 'release_date' => $date]);
            $this->audit->log('version.released', $version, ['project' => $project->key, 'name' => $version->name, 'moved' => $moved, 'target' => $target?->name], null, $actor);
            $this->webhooks->emit($project, 'version.released', [
                'version' => $version, 'moved_to' => $moved ? $target->name : null,
                'changes' => ['status' => ['from' => VersionStatus::Unreleased->value, 'to' => VersionStatus::Released->value]],
            ], $actor);

            return ['released' => true, 'moved' => $moved, 'target' => $target?->name, 'version' => $version, 'warnings' => $warnings];
        });
    }

    /** Find a version of $project by name (case-insensitive) or id; 404 lists the project's versions. $usable also refuses an archived one. */
    public function resolve(Project $project, string|int $ref, bool $usable = false): Version
    {
        $ref = trim((string) $ref);
        $version = $this->find($project, $ref);

        if (! $version) {
            throw ValidationException::withMessages([
                'version' => "Version \"{$ref}\" was not found in {$project->key}. Versions: {$this->names($project)}.",
            ])->status(404);
        }
        if ($usable && $version->status === VersionStatus::Archived) {
            throw ValidationException::withMessages(['version' => "{$version->name} is archived. Versions you can use: {$this->names($project)}."]);
        }

        return $version->setRelation('project', $project);
    }

    /**
     * 8-R5: names (or ids) of $project's versions as ids, for IssueService. An archived one is refused unless $issue
     * already has it in $field or this is an Undo or clone ($restoring).
     *
     * @param  list<string|int>  $names
     * @return list<int>
     */
    public function resolveIds(Project $project, array $names, ?Issue $issue, bool $restoring, string $field = 'fix_versions'): array
    {
        $names = array_map(fn ($n) => trim((string) $n), array_values($names));
        // shortcut: one lookup per name (at most 20 an issue), so names match as resolve() and ensureUnique() do; batch them if bulk edits get slow.
        $found = array_map(fn ($n) => $this->find($project, $n), $names);

        if ($missing = array_keys(array_filter($found, fn ($v) => ! $v))) {
            throw ValidationException::withMessages([$field => 'Unknown versions: '.implode(', ', array_map(fn ($i) => $names[$i], $missing))."; versions in {$project->key}: {$this->names($project)}."]);
        }

        $kept = $issue?->exists && ! $restoring ? $issue->{Str::camel($field)}()->pluck('versions.id')->all() : [];
        $archived = collect($found)->filter(fn ($v) => $v->status === VersionStatus::Archived && ! $restoring && ! in_array($v->id, $kept, true));
        if ($archived->isNotEmpty()) {
            throw ValidationException::withMessages([$field => "{$archived->pluck('name')->implode(', ')} is archived. Versions you can use: {$this->names($project)}."]);
        }

        return collect($found)->pluck('id')->unique()->values()->all();
    }

    /** The project's versions with counts, unreleased first; archived ones only when $status asks for them. */
    public function list(Project $project, ?string $status = null): Builder
    {
        return $this->withCounts($project->versions()->getQuery())
            ->when($status, fn ($q) => $q->where('status', $status), fn ($q) => $q->where('status', '!=', VersionStatus::Archived->value))
            ->orderByRaw('status = ? desc', [VersionStatus::Unreleased->value])->orderBy('name');
    }

    /** Adds issues_total, issues_open and issues_resolved (resolution set) over live issues that have the version as a fix version. */
    public function withCounts(Builder $query): Builder
    {
        return $query->withCount([
            // Own project only, as issuesOf() does: a pivot row can't name another project's issue, but the counts must not rely on it.
            'fixIssues as issues_total' => fn ($q) => $q->whereColumn('issues.project_id', 'versions.project_id'),
            'fixIssues as issues_open' => fn ($q) => $q->whereColumn('issues.project_id', 'versions.project_id')->open(),
            'fixIssues as issues_resolved' => fn ($q) => $q->whereColumn('issues.project_id', 'versions.project_id')->whereNotNull('resolution'),
            // Done means resolution Done (Issue::scopeCompleted); Won't do and Duplicate are resolved, not done.
            'fixIssues as issues_done' => fn ($q) => $q->whereColumn('issues.project_id', 'versions.project_id')->completed(),
        ]);
    }

    /** Live issues with $version as a fix version, in its own project only, that $viewer can see. */
    private function issuesOf(Version $version, User $viewer): Builder
    {
        return Issue::visibleTo($viewer)->where('issues.project_id', $version->project_id)->whereHas('fixVersions', fn ($v) => $v->whereKey($version->id));
    }

    private function ensureUnreleased(Version $version): void
    {
        if ($version->status !== VersionStatus::Unreleased) {
            throw ValidationException::withMessages(['version' => "{$version->name} is {$version->status->value}; only an unreleased version can be released."]);
        }
    }

    /** null for none (or nothing given), else another unreleased version of the same project by name or id; anything else lists the targets. */
    private function releaseTarget(Version $version, ?string $ref): ?Version
    {
        $ref = trim((string) $ref);
        if ($ref === '' || strcasecmp($ref, 'none') === 0) {
            return null;
        }
        $target = $this->find($version->project, $ref);
        if (! $target || $target->id === $version->id || $target->status !== VersionStatus::Unreleased) {
            throw ValidationException::withMessages(['move_open_issues_to' => "\"{$ref}\" is not an unreleased version of {$version->project->key} other than {$version->name}. Targets: ".implode(', ', ['none', ...$this->targets($version)]).'.']);
        }

        return $target;
    }

    /** @return list<string> the other unreleased versions' names */
    private function targets(Version $version): array
    {
        return $version->project->versions()->where('status', VersionStatus::Unreleased)->whereKeyNot($version->id)->orderBy('name')->pluck('name')->all();
    }

    /** The next unreleased version: the earliest release date after this one's (undated ones last), then the lowest id. */
    private function suggestedTarget(Version $version): ?string
    {
        return $version->project->versions()->where('status', VersionStatus::Unreleased)->whereKeyNot($version->id)
            ->when($version->release_date, fn ($q, $date) => $q->where(fn ($w) => $w->where('release_date', '>', $date->toDateString())->orWhereNull('release_date')))
            ->orderByRaw('release_date is null')->orderBy('release_date')->orderBy('id')->value('name');
    }

    /** By name through the column's collation (so "resume" finds "Résumé"), else by id: a version named "12" wins over id 12. */
    private function find(Project $project, string $ref): ?Version
    {
        return $project->versions()->where('name', $ref)->first()
            ?? (ctype_digit($ref) ? $project->versions()->whereKey((int) $ref)->first() : null);
    }

    /** The project's non-archived names, unreleased first. */
    private function names(Project $project): string
    {
        // shortcut: the first 30 names, enough to see what is there; add paging if projects keep hundreds of open versions.
        return $project->versions()->usable()->limit(30)->pluck('name')->implode(', ') ?: 'none yet';
    }

    /** @return array<string, mixed> the columns update() may change, as strings */
    private function shape(Version $v): array
    {
        return [
            'name' => $v->name, 'description' => $v->description, 'status' => $v->status->value,
            'start_date' => $v->start_date?->toDateString(), 'release_date' => $v->release_date?->toDateString(),
        ];
    }

    /** @return array<string, mixed> the columns for moving $version to $to, or a refusal */
    private function nextStatus(Version $version, VersionStatus $to): array
    {
        $from = $version->status;
        if ($to === $from) {
            return [];
        }
        if ($to === VersionStatus::Archived) {
            return ['status' => VersionStatus::Archived];
        }
        if ($from === VersionStatus::Archived) {
            // A restore: back to what it was.
            $back = $version->released_at ? VersionStatus::Released : VersionStatus::Unreleased;

            return $to === VersionStatus::Released && $back !== VersionStatus::Released ? $this->refuseRelease() : ['status' => $back];
        }
        if ($to === VersionStatus::Unreleased) {
            return ['status' => VersionStatus::Unreleased, 'released_at' => null];
        }

        return $this->refuseRelease();
    }

    private function refuseRelease(): never
    {
        throw ValidationException::withMessages(['status' => 'A version is released with the Release action, not by editing its status.']);
    }

    private function cleanName(string $name): string
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 60) {
            throw ValidationException::withMessages(['name' => 'A version name is 1 to 60 characters.']);
        }
        if (str_contains($name, ',')) {
            throw ValidationException::withMessages(['name' => "A version name can't contain a comma."]);
        }
        if (str_contains($name, '/')) {
            throw ValidationException::withMessages(['name' => "A version name can't contain a slash: it would break the version's address in REST paths."]);
        }

        return $name;
    }

    private function ensureUnique(Project $project, string $name, ?Version $except = null): void
    {
        // The column's collation compares names without case.
        if ($project->versions()->where('name', $name)->when($except, fn ($q) => $q->whereKeyNot($except->id))->exists()) {
            throw ValidationException::withMessages(['name' => "{$project->key} already has a version named \"{$name}\"."]);
        }
    }

    private function ensureDateOrder(?string $start, ?string $release): void
    {
        if ($start && $release && Carbon::parse($release)->lt(Carbon::parse($start))) {
            throw ValidationException::withMessages(['release_date' => 'The release date must be on or after the start date.']);
        }
    }
}
