<?php

namespace App\Services;

use App\Enums\Entitlement;
use App\Enums\FilterVisibility;
use App\Enums\ProjectRole;
use App\Http\Resources\SavedFilterResource;
use App\Models\Project;
use App\Models\SavedFilter;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Step 4 (4-R11..R14, 4-D1): saved filters, private or shared with one project. Written only here, by people (the web);
 * agents read and run them through the same visibleTo scope.
 */
class SavedFilterService
{
    public const MAX_STARS = 20;

    /** shortcut: the menu lists at most this many, add search in the menu when someone keeps more. */
    public const MENU_LIMIT = 100;

    public function __construct(private FilterService $filters, private IssueService $issues, private ProjectService $projects, private Entitlements $entitlements, private CurrentWorkspace $current) {}

    /** The filters a person can open: their private ones and shared ones; with a project (the board), only that project's shared ones. */
    public function menu(User $user, ?Project $project = null): Collection
    {
        return SavedFilter::visibleTo($user)
            ->when($project, fn ($q) => $q->where(fn ($w) => $w->where('visibility', FilterVisibility::Private)->orWhere('project_id', $project->id)))
            ->with(['user:id,name', 'project.members' => fn ($q) => $q->whereKey($user->id)])
            ->withExists(['stars as starred' => fn ($q) => $q->whereKey($user->id)])
            ->orderBy('name')->orderBy('id')->limit(self::MENU_LIMIT)->get();
    }

    /** What a page with a filter bar needs: the menu, and the projects this person may share a new filter with. */
    public function forPage(User $user, ?Project $project = null): array
    {
        return [
            'saved_filters' => SavedFilterResource::collection($this->menu($user, $project))->resolve(),
            'save_to' => $user->accessibleProjects()->active()->when($project, fn ($q) => $q->whereKey($project->id))
                ->whereHas('members', fn ($m) => $m->whereKey($user->id)->whereIn('project_user.role', [ProjectRole::Admin->value, ProjectRole::Member->value]))
                ->orderBy('key')->limit(50)->pluck('key')->all(),
        ];
    }

    /**
     * One filter the person can open (404 listing theirs otherwise: a hidden one answers like a missing one). $manage also
     * finds their own shared filter after they lost its project, so they can still delete it (4-D1 counts it).
     */
    public function find(User $user, int|string $id, bool $manage = false): SavedFilter
    {
        // Grouped, so the id applies to both branches.
        $found = SavedFilter::where(fn ($q) => $q->visibleTo($user)
            ->when($manage, fn ($q) => $q->orWhere(fn ($own) => $own->where('saved_filters.workspace_id', $this->current->id())->where('user_id', $user->id))))
            ->with('project')->find($id);
        if ($found) {
            return $found;
        }

        $mine = SavedFilter::visibleTo($user)->orderBy('id')->limit(20)->get(['id', 'name']);
        $hint = $mine->isEmpty() ? 'You have no saved filters yet; save one from the filter bar in the web app.' : 'Saved filters you can run: '.$mine->map(fn ($f) => "{$f->id} ({$f->name})")->implode(', ').'.';

        throw ValidationException::withMessages(['saved_filter' => "Saved filter \"{$id}\" was not found. {$hint}"])->status(404);
    }

    /** @param array{name: string, filter: array, visibility?: string, project?: ?string} $data */
    public function create(User $user, array $data): SavedFilter
    {
        $workspace = $this->current->get();
        $filter = $this->clean($data['filter'] ?? [], $user);
        $project = $this->shareTarget($user, $data['visibility'] ?? 'private', $data['project'] ?? null);

        // Counted under the workspace lock, so two quick saves can't both pass (4-D1: private and shared count alike).
        // A project filter's project_id share-locks its project: take the project first (CLAUDE.md lock order).
        return $this->entitlements->lockedAfter($workspace, fn () => $project ? Project::whereKey($project->id)->lockForUpdate()->first() : null, function () use ($user, $workspace, $data, $filter, $project) {
            $this->entitlements->ensureCount($workspace, Entitlement::SavedFiltersPerUser, SavedFilter::where('workspace_id', $workspace->id)->where('user_id', $user->id)->count());

            return SavedFilter::create([
                'workspace_id' => $workspace->id,
                'user_id' => $user->id,
                'project_id' => $project?->id,
                'name' => trim($data['name']),
                'filter' => $filter,
                'visibility' => $project ? FilterVisibility::Project : FilterVisibility::Private,
            ]);
        });
    }

    /** Only the fields given change. Moving it to another project needs Member or Admin there (4-R11). */
    public function update(SavedFilter $saved, User $user, array $data): SavedFilter
    {
        Gate::forUser($user)->authorize('update', $saved);
        $changes = [];
        if (isset($data['name'])) {
            $changes['name'] = trim($data['name']);
        }
        if (array_key_exists('filter', $data)) {
            $changes['filter'] = $this->clean($data['filter'] ?? [], $user);
        }
        if (isset($data['visibility']) || array_key_exists('project', $data)) {
            $visibility = $data['visibility'] ?? $saved->visibility->value;
            $key = $data['project'] ?? $saved->project?->key;
            // The same project keeps its sharing as is: its owner may no longer have a write role there.
            $project = $visibility === 'project' && $key !== null && $saved->project && strcasecmp($key, $saved->project->key) === 0
                ? $saved->project : $this->shareTarget($user, $visibility, $key);
            $changes += ['project_id' => $project?->id, 'visibility' => $project ? FilterVisibility::Project : FilterVisibility::Private];
        }
        $saved->update($changes);

        return $saved;
    }

    /** A hard delete; its stars go with it. */
    public function delete(SavedFilter $saved, User $user): void
    {
        Gate::forUser($user)->authorize('delete', $saved);
        $saved->delete();
    }

    public function star(SavedFilter $saved, User $user): void
    {
        DB::transaction(function () use ($saved, $user) {
            User::whereKey($user->id)->lockForUpdate()->first();
            if ($saved->stars()->whereKey($user->id)->exists()) {
                return;
            }
            // Only stars this person can still see count: one on a filter from a project they left can't be unstarred.
            $count = SavedFilter::visibleTo($user)->whereHas('stars', fn ($q) => $q->whereKey($user->id))->count();
            if ($count >= self::MAX_STARS) {
                throw ValidationException::withMessages(['star' => 'You can star at most '.self::MAX_STARS.' saved filters. Unstar one first.']);
            }
            $saved->stars()->attach($user->id);
        });
    }

    public function unstar(SavedFilter $saved, User $user): void
    {
        $saved->stars()->detach($user->id);
    }

    /** 4-R12: the sidebar's stars, only those still visible; each `url` opens the filter (Search, or the project's list when shared). */
    public function starred(User $user): array
    {
        return SavedFilter::visibleTo($user)->whereHas('stars', fn ($q) => $q->whereKey($user->id))->with('project:id,key')
            ->orderBy('name')->orderBy('id')->limit(self::MAX_STARS)->get()
            ->map(fn (SavedFilter $f) => ['id' => $f->id, 'name' => $f->name, 'url' => $f->project
                ? route('projects.issues.index', ['project' => $f->project->key, ...Arr::except($f->filter, 'project')], false)
                : route('search', $f->filter, false)])->all();
    }

    /** The filter as it runs: a shared filter always carries its project (4-R11). Normalized for this runner. */
    public function effectiveFilter(SavedFilter $saved, User $user): array
    {
        return $this->filters->normalize($saved->project ? [...$saved->filter, 'project' => [$saved->project->key]] : $saved->filter, $user);
    }

    /** @param array $params sort, page, per_page, cursor, max_per_page */
    public function run(SavedFilter $saved, User $user, array $params): LengthAwarePaginator
    {
        // No project passed: access is checked again in the query that reads the issues (effectiveFilter adds the project).
        return $this->issues->list($user, null, [...Arr::only($params, ['sort', 'page', 'per_page', 'cursor', 'max_per_page']), ...$this->effectiveFilter($saved, $user)]);
    }

    /** The canonical filter to store; a filter with nothing in it can't be saved. */
    private function clean(array $input, User $user): array
    {
        $filter = $this->filters->normalize($input, $user);
        if ($filter === []) {
            throw ValidationException::withMessages(['filter' => 'Choose at least one filter before saving.']);
        }

        return $filter;
    }

    /** The project a filter (or a dashboard, 10-R13) is shared with, or null when private; the person needs Member or Admin there. */
    public function shareTarget(User $user, string $visibility, ?string $key, string $thing = 'filter'): ?Project
    {
        if ($visibility !== FilterVisibility::Project->value) {
            return null;
        }
        if ($key === null || $key === '') {
            throw ValidationException::withMessages(['project' => "Choose the project to share this {$thing} with."]);
        }
        $project = $this->projects->resolve($user, $key);
        Gate::forUser($user)->authorize('contribute', $project);

        return $project;
    }
}
