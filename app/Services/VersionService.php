<?php

namespace App\Services;

use App\Enums\VersionStatus;
use App\Models\Issue;
use App\Models\Project;
use App\Models\User;
use App\Models\Version;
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
    public function __construct(private AuditLogger $audit) {}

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
                $this->audit->log('version.updated', $version, [...$meta, 'changes' => [...$changes->all(), ...(isset($descriptionChanged) ? ['description_changed' => true] : [])]], null, $actor);
            }
            if ($own) {
                $this->audit->log($moved['to'] === VersionStatus::Archived->value ? 'version.archived' : 'version.restored', $version, $meta, null, $actor);
            }

            return $version;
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
            'fixIssues as issues_total',
            'fixIssues as issues_open' => fn ($q) => $q->open(),
            'fixIssues as issues_resolved' => fn ($q) => $q->whereNotNull('resolution'),
        ]);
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
