<?php

namespace App\Services;

use App\Enums\Entitlement;
use App\Enums\FieldType;
use App\Enums\FilterVisibility;
use App\Enums\IssuePriority;
use App\Enums\LinkType;
use App\Enums\SprintState;
use App\Enums\StatusCategory;
use App\Http\Resources\ActivityResource;
use App\Http\Resources\ApprovalRequestResource;
use App\Http\Resources\IssueCardResource;
use App\Models\Activity;
use App\Models\ApprovalRequest;
use App\Models\Column;
use App\Models\CustomField;
use App\Models\Dashboard;
use App\Models\DashboardWidget;
use App\Models\Issue;
use App\Models\IssueLink;
use App\Models\IssueWatcher;
use App\Models\Mention;
use App\Models\Project;
use App\Models\SavedFilter;
use App\Models\Sprint;
use App\Models\User;
use App\Models\Version;
use App\Models\Workspace;
use App\Support\HistoryWindow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class DashboardService
{
    /** How a person can group My issues (spec 5.1); "focus" is the default and is stored as null. */
    public const GROUPS = ['focus', 'status', 'priority', 'project', 'sprint'];

    /** 10-R14: the widget types, in the add-widget menu's order. */
    public const TYPES = ['saved_filter', 'assigned_to_me', 'watching', 'my_mentions', 'sprint_progress', 'burndown', 'velocity', 'cumulative_flow',
        'cycle_time', 'breakdown', 'created_vs_resolved', 'version_progress', 'pending_approvals', 'recent_activity'];

    public const MAX_WIDGETS = 20;

    /** Rows a list widget shows. */
    public const ROWS = 10;

    /** Dashboards a person's menu and REST list show. shortcut: no paging, add it when someone can see more than 100. */
    public const LIST_LIMIT = 100;

    private const HIDDEN = "You can't see this widget's project.";

    public function __construct(
        private IssueService $issues,
        private MentionService $mentions,
        private ProjectService $projects,
        private SavedFilterService $savedFilters,
        private ReportService $reports,
        private VersionService $versions,
        private ApprovalService $approvals,
        private Entitlements $entitlements,
        private AuditLogger $audit,
        private CurrentWorkspace $current,
    ) {}

    /**
     * Issues assigned to the user across their projects: priority desc, due date (nulls last), key. Not done unless
     * $filters (category, resolution) say what to show instead.
     */
    public function myIssues(User $user, int $limit = 50, array $filters = []): Collection
    {
        $query = Issue::whereIn('project_id', $user->accessibleProjects()->active()->select('projects.id'))
            ->where('assignee_id', $user->id)
            ->when(
                $filters['category'] ?? $filters['resolution'] ?? null,
                fn ($q) => $this->issues->filter($q, Arr::only($filters, ['category', 'resolution']), $user),
                fn ($q) => $q->open(),
            )
            ->withBlocked($user)
            ->with(IssueService::DISPLAY);

        // shortcut: the grouping is applied to these rows only, so a group can be cut by the limit; upgrade when people have more open issues than the limit.
        return $this->withFocus($user, $query
            ->orderByRaw("FIELD(priority, 'lowest', 'low', 'medium', 'high', 'highest') desc")
            ->orderByRaw('due_date is null')
            ->orderBy('due_date')
            ->orderBy('project_id')
            ->orderBy('number')
            ->limit($limit)
            ->get());
    }

    /**
     * Spec 5.1 (2-R8): sets `focus` on each open issue, the first group it qualifies for (null when done). Two queries
     * for the whole page. "Blocking others" counts only unresolved targets $user can see (2-D2).
     */
    private function withFocus(User $user, Collection $issues): Collection
    {
        $ids = $issues->modelKeys();
        // 3-R10: an approval waiting for them, or a mention of them they haven't answered.
        $waiting = ApprovalRequest::open()->where('owner_user_id', $user->id)->whereIn('issue_id', $ids)->pluck('issue_id')->merge($this->mentions->unanswered($user, collect($ids)))->flip();
        $blocking = IssueLink::where('type', LinkType::Blocks->value)->whereIn('source_issue_id', $ids)
            ->whereIn('target_issue_id', Issue::visibleTo($user)->open()->select('issues.id'))->pluck('source_issue_id')->flip();

        foreach ($issues as $issue) {
            $issue->setAttribute('focus', match (true) {
                $issue->status->category === StatusCategory::Done => null,
                $waiting->has($issue->id) => 'waiting_on_you',
                $blocking->has($issue->id) => 'blocking_others',
                $issue->priority === IssuePriority::Highest || $issue->due_date?->lt(today()) => 'urgent_or_overdue',
                $issue->due_date?->lte(today()->addDays(3)) => 'due_soon',
                $issue->status->category === StatusCategory::InProgress => 'in_progress',
                default => 'to_do',
            });
        }

        return $issues;
    }

    /** Spec 7.10: open issues the user watches, in projects they can see; the same order as My issues. */
    public function watching(User $user, int $limit = 50): Collection
    {
        return Issue::whereIn('project_id', $user->accessibleProjects()->active()->select('projects.id'))
            ->whereIn('issues.id', IssueWatcher::where('user_id', $user->id)->select('issue_id'))
            ->open()
            ->withBlocked($user)
            ->with(IssueService::DISPLAY)
            ->orderByRaw("FIELD(priority, 'lowest', 'low', 'medium', 'high', 'highest') desc")
            ->orderByRaw('due_date is null')
            ->orderBy('due_date')
            ->orderBy('project_id')
            ->orderBy('number')
            ->limit($limit)
            ->get();
    }

    /** The dashboard tile: open issues assigned to the user, whatever filter the list below it has. */
    public function openAssignedCount(User $user): int
    {
        return Issue::whereIn('project_id', $user->accessibleProjects()->active()->select('projects.id'))->where('assignee_id', $user->id)->open()->count();
    }

    /**
     * Per-project status counts, type counts, open/overdue counts and active sprint progress,
     * computed with a fixed number of queries regardless of how many projects there are.
     *
     * @param  Collection<int, Project>  $projects
     * @return array<int, array> keyed by project id
     */
    public function summaries(Collection $projects): array
    {
        $ids = $projects->pluck('id');
        $columns = Column::whereIn('project_id', $ids)->with('statuses')->orderBy('position')->get()->groupBy('project_id');
        $byStatus = Issue::whereIn('issues.project_id', $ids)->join('statuses', 'statuses.id', '=', 'issues.status_id')
            ->selectRaw('issues.project_id, issues.status_id, statuses.category, count(*) as total')
            ->groupBy('issues.project_id', 'issues.status_id', 'statuses.category')->get()->groupBy('project_id');
        $byType = Issue::withoutEagerLoads()->whereIn('issues.project_id', $ids)->join('issue_types', 'issue_types.id', '=', 'issues.issue_type_id')
            ->selectRaw('issues.project_id, issue_types.name, count(*) as total')->groupBy('issues.project_id', 'issue_types.name')->get()->groupBy('project_id');
        $overdue = Issue::whereIn('project_id', $ids)
            ->open()
            ->whereDate('due_date', '<', today())
            ->selectRaw('project_id, count(*) as total')->groupBy('project_id')->pluck('total', 'project_id');

        $sprints = Sprint::whereIn('project_id', $ids)
            ->where('state', SprintState::Active->value)
            ->withCount(['issues', 'issues as issues_done' => fn ($q) => $q->completed()])
            ->withSum('issues as points_total', 'story_points')
            ->withSum(['issues as points_done' => fn ($q) => $q->completed()], 'story_points')
            ->withSum('issues as hours_total', 'estimate_hours')
            ->withSum(['issues as hours_done' => fn ($q) => $q->completed()], 'estimate_hours')
            ->get()
            ->keyBy('project_id');

        return $projects->mapWithKeys(function ($project) use ($columns, $byStatus, $byType, $overdue, $sprints) {
            $counts = $byStatus[$project->id] ?? collect();
            // Per board column, as the board shows them.
            $statuses = ($columns[$project->id] ?? collect())
                ->map(fn ($c) => ['name' => $c->name, 'count' => (int) $counts->whereIn('status_id', $c->statuses->modelKeys())->sum('total')])->values();
            $sprint = $sprints[$project->id] ?? null;

            return [$project->id => [
                'statuses' => $statuses->all(),
                'types' => ($byType[$project->id] ?? collect())->mapWithKeys(fn ($r) => [$r->name => (int) $r->total])->all(),
                'total' => (int) $counts->sum('total'),
                'open' => (int) $counts->where('category', '!=', StatusCategory::Done->value)->sum('total'),
                'overdue' => (int) ($overdue[$project->id] ?? 0),
                'active_sprint' => $sprint ? [
                    'name' => $sprint->name,
                    'start_date' => $sprint->start_date?->format('Y-m-d'),
                    'end_date' => $sprint->end_date?->format('Y-m-d'),
                    'issue_count' => (int) $sprint->issues_count,
                    'issues_done' => (int) $sprint->issues_done,
                    // 10-R2: in the project's unit (the keys keep their step 0 names).
                    'unit' => $project->estimate_unit,
                    'points_total' => $project->estimate_unit === 'hours' ? (float) $sprint->hours_total : (int) $sprint->points_total,
                    'points_done' => $project->estimate_unit === 'hours' ? (float) $sprint->hours_done : (int) $sprint->points_done,
                ] : null,
            ]];
        })->all();
    }

    /** 10-R13: the dashboards a person can open (their own private ones and those shared in their projects), by name. */
    public function forUser(User $user): EloquentCollection
    {
        return Dashboard::visibleTo($user)->with(['project:id,key', 'user:id,name'])->orderBy('name')->orderBy('id')->limit(self::LIST_LIMIT)->get();
    }

    /**
     * One dashboard the person can open (404 listing theirs otherwise: a hidden one answers like a missing one). $manage
     * also finds their own shared one after they lost its project, so they can still make it private or delete it.
     */
    public function find(User $user, int|string $id, bool $manage = false): Dashboard
    {
        $found = Dashboard::where(fn ($q) => $q->visibleTo($user)
            ->when($manage, fn ($q) => $q->orWhere(fn ($own) => $own->where('dashboards.workspace_id', $this->current->id())->where('user_id', $user->id))))
            ->with(['project', 'user:id,name'])->find($id);
        if ($found) {
            return $found;
        }

        $mine = Dashboard::visibleTo($user)->orderBy('id')->limit(20)->get(['id', 'name']);
        $hint = $mine->isEmpty() ? 'You have no dashboards yet; open Dashboard in the web app to get one.' : 'Dashboards you can open: '.$mine->map(fn ($d) => "{$d->id} ({$d->name})")->implode(', ').'.';

        throw ValidationException::withMessages(['dashboard' => "Dashboard \"{$id}\" was not found. {$hint}"])->status(404);
    }

    /** A widget of $dashboard (404 listing its widgets otherwise). */
    public function findWidget(Dashboard $dashboard, int|string $id): DashboardWidget
    {
        $widgets = $dashboard->widgets()->orderBy('id')->get();

        $widget = $widgets->firstWhere('id', (int) $id)
            ?? throw ValidationException::withMessages(['widget' => "Widget \"{$id}\" is not on this dashboard. Its widgets: ".($widgets->modelKeys() ? implode(', ', $widgets->modelKeys()) : 'none').'.'])->status(404);

        return $widget->setRelation('dashboard', $dashboard);
    }

    /** @param array{name: string, visibility?: string, project?: ?string} $data */
    public function create(User $user, array $data): Dashboard
    {
        $workspace = $this->current->get();
        $project = $this->savedFilters->shareTarget($user, $data['visibility'] ?? 'private', $data['project'] ?? null, 'dashboard');

        // 10-R18: the shared project's row, then the workspace row (counted under it, so two quick creates can't both pass).
        return $this->entitlements->lockedAfter($workspace, fn () => $project ? Project::whereKey($project->id)->lockForUpdate()->first() : null, function () use ($user, $workspace, $data, $project) {
            $this->ensureRoom($workspace, $user);
            $dashboard = Dashboard::create([
                'workspace_id' => $workspace->id, 'user_id' => $user->id, 'project_id' => $project?->id, 'name' => trim($data['name']),
                'visibility' => $project ? FilterVisibility::Project : FilterVisibility::Private,
            ]);
            if ($project) {
                $this->audit->log('dashboard.shared', $dashboard, ['project' => $project->key]);
            }

            return $dashboard->setRelation('project', $project);
        });
    }

    /** Only the fields given change; `visibility` / `project` share or unshare it (share()). */
    public function update(Dashboard $dashboard, User $user, array $data): Dashboard
    {
        Gate::forUser($user)->authorize('update', $dashboard);
        $target = null;
        // The share target is resolved and checked before anything is written, so a refused share leaves the name as it was.
        $sharing = isset($data['visibility']) || array_key_exists('project', $data);
        if ($sharing) {
            $visibility = $data['visibility'] ?? $dashboard->visibility->value;
            $key = $data['project'] ?? $dashboard->project?->key;
            // The same project keeps its sharing as is: its owner may no longer have a write role there.
            $same = $visibility === 'project' && $key !== null && $dashboard->project && strcasecmp($key, $dashboard->project->key) === 0;
            $target = $same ? $dashboard->project : $this->savedFilters->shareTarget($user, $visibility, $key, 'dashboard');
        }

        // Share first: it takes the project row before the dashboard row, the order share() always uses.
        DB::transaction(function () use ($dashboard, $user, $data, $sharing, $target) {
            if ($sharing) {
                $this->share($dashboard, $user, $target);
            }
            if (isset($data['name'])) {
                $dashboard->update(['name' => trim($data['name'])]);
            }
        });

        return $dashboard;
    }

    /** Shares $dashboard with $project (Member or Admin there), or makes it private (null); audited (10-R13). */
    public function share(Dashboard $dashboard, User $user, ?Project $project): Dashboard
    {
        Gate::forUser($user)->authorize('update', $dashboard);
        $before = $dashboard->project;
        if ($before?->id === $project?->id) {
            return $dashboard;
        }
        if ($project) {
            Gate::forUser($user)->authorize('contribute', $project);
        }

        DB::transaction(function () use ($dashboard, $project, $before) {
            // The project row before the workspace row the audit insert share-locks (CLAUDE.md lock order).
            if ($project) {
                Project::whereKey($project->id)->lockForUpdate()->first();
            }
            $dashboard->update(['project_id' => $project?->id, 'visibility' => $project ? FilterVisibility::Project : FilterVisibility::Private]);
            if ($before) {
                $this->audit->log('dashboard.unshared', $dashboard, ['project' => $before->key]);
            }
            if ($project) {
                $this->audit->log('dashboard.shared', $dashboard, ['project' => $project->key]);
            }
        });

        return $dashboard->setRelation('project', $project);
    }

    /** A hard delete; its widgets go with it. A person left with none gets the default again on their next visit. */
    public function delete(Dashboard $dashboard, User $user): void
    {
        Gate::forUser($user)->authorize('delete', $dashboard);
        $dashboard->delete();
    }

    /** A private copy for $user (any dashboard they can open), counted like a new one. */
    public function copy(Dashboard $dashboard, User $user): Dashboard
    {
        $workspace = $this->current->get();

        return $this->entitlements->locked($workspace, function () use ($dashboard, $user, $workspace) {
            $this->ensureRoom($workspace, $user);
            $copy = Dashboard::create(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'name' => Str::limit('Copy of '.$dashboard->name, 60, ''), 'visibility' => FilterVisibility::Private]);
            $copy->widgets()->createMany($dashboard->widgets()->orderBy('id')->get()->map->only(['type', 'settings', 'x', 'y', 'w', 'h'])->all());

            return $copy;
        });
    }

    /** @param list<array{id: int, x: int, y: int, w: int, h: int}> $items moves and resizes $dashboard's widgets (three columns) */
    public function saveLayout(Dashboard $dashboard, User $user, array $items): void
    {
        Gate::forUser($user)->authorize('update', $dashboard);
        Validator::make(['widgets' => $items], [
            'widgets' => 'array|max:'.self::MAX_WIDGETS,
            'widgets.*.id' => 'required|integer', 'widgets.*.x' => 'required|integer|min:0|max:2', 'widgets.*.y' => 'required|integer|min:0|max:1000',
            'widgets.*.w' => 'required|integer|min:1|max:3', 'widgets.*.h' => 'required|integer|min:1|max:4',
        ])->validate();
        $widgets = $dashboard->widgets()->get()->keyBy('id');
        foreach ($items as $i => $item) {
            if (! $widgets->has($item['id'])) {
                throw ValidationException::withMessages(["widgets.{$i}.id" => "Widget \"{$item['id']}\" is not on this dashboard. Its widgets: ".($widgets->keys()->implode(', ') ?: 'none').'.']);
            }
            if ($item['x'] + $item['w'] > 3) {
                throw ValidationException::withMessages(["widgets.{$i}.x" => 'A widget fits inside three columns: x + w is at most 3.']);
            }
        }

        DB::transaction(fn () => collect($items)->each(fn ($item) => $widgets[$item['id']]->update(Arr::only($item, ['x', 'y', 'w', 'h']))));
    }

    public function addWidget(Dashboard $dashboard, User $user, string $type, array $settings): DashboardWidget
    {
        Gate::forUser($user)->authorize('update', $dashboard);
        $settings = $this->settings($user, $type, $settings);

        return DB::transaction(function () use ($dashboard, $type, $settings) {
            // So two quick adds can't pass 20 (a leaf lock: nothing is locked after it).
            Dashboard::whereKey($dashboard->id)->lockForUpdate()->first();
            $widgets = $dashboard->widgets()->get(['y', 'h']);
            if ($widgets->count() >= self::MAX_WIDGETS) {
                throw ValidationException::withMessages(['widgets' => 'A dashboard holds at most '.self::MAX_WIDGETS.' widgets. Remove one first.']);
            }

            // At the bottom; the person drags it where they want it.
            return $dashboard->widgets()->create(['type' => $type, 'settings' => $settings, 'x' => 0, 'y' => (int) $widgets->max(fn ($w) => $w->y + $w->h), 'w' => 1, 'h' => 2]);
        });
    }

    /** @param array{settings?: array} $data */
    public function updateWidget(DashboardWidget $widget, User $user, array $data): DashboardWidget
    {
        Gate::forUser($user)->authorize('update', $widget->dashboard);
        $widget->update(['settings' => $this->settings($user, $widget->type, $data['settings'] ?? [])]);

        return $widget;
    }

    public function removeWidget(DashboardWidget $widget, User $user): void
    {
        Gate::forUser($user)->authorize('update', $widget->dashboard);
        $widget->delete();
    }

    /**
     * 10-R13, 10-D3: the person's own dashboard, made from the default layout the first time (and again when they have
     * none). Checked under the workspace row lock, so two tabs at once make one.
     * Never call it inside a transaction that has already read: its check would see that older snapshot and miss the other tab's row.
     */
    public function ensureDefault(User $user, Workspace $workspace): Dashboard
    {
        return $this->entitlements->locked($workspace, function () use ($user, $workspace) {
            $own = Dashboard::where('workspace_id', $workspace->id)->where('user_id', $user->id)->orderBy('id')->first();
            if ($own) {
                return $own;
            }
            $dashboard = $this->blueprint($user, $workspace);
            $dashboard->save();
            $dashboard->widgets()->saveMany($dashboard->widgets);

            return $dashboard;
        });
    }

    /** The person's own first dashboard in the workspace, read without a lock (the page's read path); null when they have none. */
    public function own(User $user, Workspace $workspace): ?Dashboard
    {
        return Dashboard::where('workspace_id', $workspace->id)->where('user_id', $user->id)->orderBy('id')->first();
    }

    /** get_dashboard with no id: the caller's first own dashboard they can open, else the default layout, unsaved (reads never write). */
    public function defaultFor(User $user, Workspace $workspace): Dashboard
    {
        return Dashboard::visibleTo($user)->where('user_id', $user->id)->with(['project', 'user:id,name'])->orderBy('id')->first() ?? $this->blueprint($user, $workspace);
    }

    /**
     * 10-D3: Pending approvals, Assigned to me, Watching, My mentions, then Sprint progress (Breakdown by status with sprints
     * off) for up to 3 of the person's projects, most recently active first. Unsaved.
     */
    private function blueprint(User $user, Workspace $workspace): Dashboard
    {
        $projects = $user->accessibleProjects()->active()->whereHas('members', fn ($m) => $m->whereKey($user->id))
            ->withMax('issues', 'updated_at')->orderByDesc('issues_max_updated_at')->orderBy('projects.id')->limit(3)->get();
        $rows = [['pending_approvals', [], 0, 0, 3, 1], ['assigned_to_me', [], 0, 1, 2, 2], ['watching', [], 2, 1, 1, 2]];
        $flow = [['my_mentions', []], ...$projects->map(fn (Project $p) => $p->sprints_enabled
            ? ['sprint_progress', ['project_id' => $p->id]]
            : ['breakdown', ['project_id' => $p->id, 'by' => 'status', 'chart' => 'pie']])];
        foreach ($flow as $i => [$type, $settings]) {
            $rows[] = [$type, $settings, $i % 3, 3 + intdiv($i, 3) * 2, 1, 2];
        }

        $dashboard = new Dashboard(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'name' => 'My dashboard', 'visibility' => FilterVisibility::Private]);

        return $dashboard->setRelation('project', null)->setRelation('user', $user)
            ->setRelation('widgets', (new DashboardWidget)->newCollection(array_map(fn ($r) => new DashboardWidget(array_combine(['type', 'settings', 'x', 'y', 'w', 'h'], $r)), $rows)));
    }

    /**
     * Every widget of $dashboard with its data for $viewer, top to bottom. `settings` (ids) only on widgets the viewer can
     * see; `project` is the widget's project key.
     */
    public function widgets(Dashboard $dashboard, User $viewer): array
    {
        $widgets = $dashboard->exists ? $dashboard->widgets()->orderBy('y')->orderBy('x')->orderBy('id')->get() : $dashboard->widgets;

        return $widgets->values()->map(function (DashboardWidget $w, int $i) use ($viewer) {
            $data = $this->widgetData($w, $viewer);

            // An unsaved default's widgets get -1, -2…: the grid keys by id, and these never reach a write (editing is off).
            return ['id' => $w->id ?? -($i + 1), 'type' => $w->type, 'x' => $w->x, 'y' => $w->y, 'w' => $w->w, 'h' => $w->h,
                'settings' => isset($data['unavailable']) ? null : (object) $w->settings, 'project' => null, ...$data];
        })->values()->all();
    }

    /**
     * 10-R14: one widget's data for $viewer, in a fixed number of queries for its type. A project or saved filter the viewer
     * can't see gives no data; a report that can't run (no started sprint, sprints off) says why.
     *
     * @return array{data: mixed, history_limited: bool, unavailable?: string, project?: string}
     */
    public function widgetData(DashboardWidget $widget, User $viewer): array
    {
        $s = $widget->settings ?? [];
        $project = null;
        if (isset($s['project_id'])) {
            $project = $viewer->accessibleProjects()->whereKey($s['project_id'])->first();
            if (! $project) {
                return $this->unavailable(self::HIDDEN);
            }
        }

        try {
            [$data, $limited] = match ($widget->type) {
                'saved_filter' => [$this->savedFilterData($s, $viewer), false],
                'assigned_to_me' => [['open' => $this->openAssignedCount($viewer), 'group' => $viewer->my_issues_group ?? 'focus', 'issues' => $this->cards($this->myIssues($viewer, self::ROWS))], false],
                'watching' => [$this->cards($this->watching($viewer, self::ROWS)), false],
                'my_mentions' => [$this->myMentions($viewer), false],
                'sprint_progress' => [$this->sprintProgress($project, $viewer), false],
                'burndown', 'velocity', 'cumulative_flow', 'cycle_time' => $this->report($project, $viewer, $widget->type),
                'breakdown' => [$this->breakdown($project, $viewer, $s['by'] ?? 'status', $s['chart'] ?? 'pie'), false],
                'created_vs_resolved' => $this->createdVsResolved($project, $viewer, (int) ($s['days'] ?? 30)),
                'version_progress' => [$this->versionProgress($project, $viewer, (int) ($s['version_id'] ?? 0)), false],
                'pending_approvals' => [$this->pendingApprovals($viewer), false],
                'recent_activity' => $this->recentActivity($project, $viewer),
            };
        } catch (ValidationException $e) {
            return $this->unavailable(collect($e->errors())->flatten()->first());
        }
        if ($data === null) {
            return $this->unavailable(self::HIDDEN);
        }

        return ['data' => $data, 'history_limited' => $limited, ...($project ? ['project' => $project->key] : [])];
    }

    /** The settings to store for $type: ids for what the editor named (project key, saved filter id, version name), checked for them. */
    private function settings(User $user, string $type, array $settings): array
    {
        if (! in_array($type, self::TYPES, true)) {
            throw ValidationException::withMessages(['type' => "Unknown widget type \"{$type}\". Types: ".implode(', ', self::TYPES).'.']);
        }
        $project = ['required', 'string', 'max:10'];
        $rules = match ($type) {
            'assigned_to_me', 'watching', 'my_mentions', 'pending_approvals' => [],
            'saved_filter' => ['saved_filter' => ['required', 'integer', 'min:1'], 'display' => ['nullable', 'in:list,count']],
            // 11-R15: or field:<key or name> (FieldBreakdown kinds).
            'breakdown' => ['project' => $project, 'by' => ['nullable', 'string', 'max:60', 'regex:/^(status|priority|assignee|type|field:.+)$/'], 'chart' => ['nullable', 'in:pie,bar']],
            'created_vs_resolved' => ['project' => $project, 'days' => ['nullable', 'integer', 'min:7', 'max:90']],
            'version_progress' => ['project' => $project, 'version' => ['required', 'string', 'max:60']],
            default => ['project' => $project],
        };
        $data = Validator::make(['settings' => $settings], ['settings' => 'array', ...collect($rules)->mapWithKeys(fn ($r, $k) => ["settings.{$k}" => $r])->all()])->validate()['settings'] ?? [];
        $stored = isset($rules['project']) ? ['project_id' => ($found = $this->projects->resolve($user, $data['project']))->id] : [];

        return match ($type) {
            'saved_filter' => ['saved_filter_id' => $this->savedFilters->find($user, $data['saved_filter'])->id, 'display' => $data['display'] ?? 'list'],
            'breakdown' => [...$stored, 'by' => str_starts_with($by = $data['by'] ?? 'status', 'field:') ? 'field:'.$this->breakdownField(substr($by, 6))->key : $by, 'chart' => $data['chart'] ?? 'pie'],
            'created_vs_resolved' => [...$stored, 'days' => (int) ($data['days'] ?? 30)],
            'version_progress' => [...$stored, 'version_id' => $this->versions->resolve($found, $data['version'])->id],
            default => $stored,
        };
    }

    private function ensureRoom(Workspace $workspace, User $user): void
    {
        // 10-R13: private and shared alike, the default included.
        $this->entitlements->ensureCount($workspace, Entitlement::DashboardsPerUser, Dashboard::where('workspace_id', $workspace->id)->where('user_id', $user->id)->count());
    }

    private function unavailable(string $message): array
    {
        return ['data' => null, 'history_limited' => false, 'unavailable' => $message];
    }

    private function cards(Collection $issues): array
    {
        return IssueCardResource::collection($issues)->resolve();
    }

    /** null when the viewer can't see the filter. */
    private function savedFilterData(array $s, User $viewer): ?array
    {
        $saved = SavedFilter::visibleTo($viewer)->with('project')->find($s['saved_filter_id'] ?? 0);
        if (! $saved) {
            return null;
        }
        $list = ($s['display'] ?? 'list') === 'list';
        $page = $this->savedFilters->run($saved, $viewer, ['per_page' => $list ? self::ROWS : 1]);

        return ['name' => $saved->name, 'total' => $page->total(), ...($list ? ['issues' => $this->cards($page->getCollection())] : [])];
    }

    /** The latest mentions of the viewer in issues they can see (descriptions, and comments not deleted). */
    private function myMentions(User $viewer): array
    {
        // Joined on the mention's own comment (by primary key), so the live-comment check stays index-bound.
        $mentions = Mention::select('mentions.*')->where('mentions.mentioned_user_id', $viewer->id)
            ->whereIn('mentions.issue_id', Issue::visibleTo($viewer)->select('issues.id'))
            ->leftJoin('comments', 'comments.id', '=', 'mentions.comment_id')
            ->where(fn ($q) => $q->whereNull('mentions.comment_id')->orWhereNull('comments.deleted_at'))
            ->latest('mentions.id')->limit(self::ROWS)->get();
        $issues = Issue::with(IssueService::DISPLAY)->findMany($mentions->pluck('issue_id')->unique())->keyBy('id');
        $by = User::whereKey($mentions->pluck('by_user_id')->filter()->unique())->pluck('name', 'id');

        return $mentions->map(fn (Mention $m) => [
            'issue' => IssueCardResource::make($issues[$m->issue_id])->resolve(),
            'comment_id' => $m->comment_id, 'by' => $by[$m->by_user_id] ?? null, 'at' => $m->created_at?->toIso8601String(),
        ])->all();
    }

    /** The active sprint's visible issues: counts and estimates (resolution Done) in the project's unit. */
    private function sprintProgress(Project $project, User $viewer): array
    {
        if (! $project->sprints_enabled) {
            throw ValidationException::withMessages(['project' => "{$project->key} has sprints turned off."]);
        }
        $sprint = $project->sprints()->where('state', SprintState::Active)->first();
        if (! $sprint) {
            return ['sprint' => null, 'unit' => $project->estimate_unit, 'issues' => 0, 'issues_done' => 0, 'estimate_total' => 0, 'estimate_done' => 0];
        }
        $column = 'issues.'.$project->estimateColumn();
        $row = Issue::visibleTo($viewer)->where('issues.sprint_id', $sprint->id)->toBase()
            ->selectRaw("count(*) as issues, coalesce(sum(issues.resolution = ?), 0) as done, coalesce(sum({$column}), 0) as total, coalesce(sum(case when issues.resolution = ? then {$column} end), 0) as total_done", ['done', 'done'])
            ->first();
        $num = fn ($v) => $project->estimate_unit === 'hours' ? (float) $v : (int) $v;

        return [
            'sprint' => ['name' => $sprint->name, 'start_date' => $sprint->start_date?->format('Y-m-d'), 'end_date' => $sprint->end_date?->format('Y-m-d')],
            'unit' => $project->estimate_unit, 'issues' => (int) $row->issues, 'issues_done' => (int) $row->done,
            'estimate_total' => $num($row->total), 'estimate_done' => $num($row->total_done),
        ];
    }

    /** @return array{0: array, 1: bool} ReportService's default range, clipped by the plan (10-R7) */
    private function report(Project $project, User $viewer, string $type): array
    {
        $report = $this->reports->report($project, $viewer, $type, []);

        return [$report, $report['meta']['history_limited']];
    }

    /**
     * 11-R15: a breakdown's field (key or name) in the current workspace: live, and a select, multi-select, user or checkbox.
     *
     * @throws ValidationException saying why not
     */
    private function breakdownField(string $ref): CustomField
    {
        $field = app(CustomFieldService::class)->resolve($this->current->get(), $ref, 'by');
        if ($field->archived_at) {
            throw ValidationException::withMessages(['by' => "{$field->name} is archived."]);
        }
        if (! in_array($field->type, [FieldType::Select, FieldType::MultiSelect, FieldType::User, FieldType::Checkbox], true)) {
            throw ValidationException::withMessages(['by' => "{$field->name} can't be a breakdown: it's a {$field->type->label()} field. Breakdowns take select, multi-select, user and checkbox fields."]);
        }

        return $field;
    }

    /** Issue counts by status (all issues), or by priority, assignee, type or a field (open issues). */
    private function breakdown(Project $project, User $viewer, string $by, string $chart): array
    {
        $query = Issue::visibleTo($viewer)->where('issues.project_id', $project->id)->when($by !== 'status', fn ($q) => $q->open())->toBase();
        if (str_starts_with($by, 'field:')) {
            return ['by' => $by, 'chart' => $chart, 'rows' => $this->fieldBreakdown($query, $project->workspace_id, substr($by, 6))];
        }
        $rows = match ($by) {
            'status' => $query->join('statuses', 'statuses.id', '=', 'issues.status_id')->groupBy('statuses.id', 'statuses.name', 'statuses.color', 'statuses.category')
                ->selectRaw('statuses.name as label, statuses.color, statuses.category, count(*) as count')->orderByDesc('count')->orderBy('label')->get(),
            'priority' => $query->groupBy('issues.priority')->selectRaw('issues.priority as label, count(*) as count')
                ->orderByRaw("FIELD(issues.priority, 'lowest', 'low', 'medium', 'high', 'highest') desc")->get()
                ->each(fn ($r) => $r->label = ucfirst($r->label)),
            'assignee' => $query->leftJoin('users', 'users.id', '=', 'issues.assignee_id')->groupBy('issues.assignee_id', 'users.name')
                ->selectRaw('users.name as label, count(*) as count')->orderByRaw('users.name is null')->orderByDesc('count')->orderBy('label')->get()
                ->each(fn ($r) => $r->label ??= 'Unassigned'),
            'type' => $query->join('issue_types', 'issue_types.id', '=', 'issues.issue_type_id')->groupBy('issue_types.name')
                ->selectRaw('issue_types.name as label, count(*) as count')->orderByDesc('count')->orderBy('label')->get(),
        };

        return ['by' => $by, 'chart' => $chart, 'rows' => $rows->map(fn ($r) => [...(array) $r, 'count' => (int) $r->count])->all()];
    }

    /**
     * 11-R15: open issues per value of a field where it is on the issue's type (a multi-select counts an issue once per
     * option), options in their order, people by count, then None (a checkbox: Yes, then No). Four queries.
     *
     * @return list<array{label: string, count: int}>
     */
    private function fieldBreakdown(QueryBuilder $query, int $workspaceId, string $key): array
    {
        $field = CustomField::where('workspace_id', $workspaceId)->where('key', $key)->first();
        if (! $field || $field->archived_at) {
            throw ValidationException::withMessages(['by' => $field ? "{$field->name} is archived." : 'That field no longer exists. Pick another breakdown.']);
        }
        $onType = DB::table('issue_type_fields')->where('custom_field_id', $field->id)->select('issue_type_id');
        $counts = (clone $query)->join('issue_field_values as v', 'v.issue_id', '=', 'issues.id')->where('v.custom_field_id', $field->id)->whereIn('issues.issue_type_id', $onType)
            ->groupBy('v.value_number', 'v.value_user_id')->selectRaw('v.value_number, v.value_user_id, count(distinct issues.id) as n')->get();
        $with = (clone $query)->whereIn('issues.id', DB::table('issue_field_values')->where('custom_field_id', $field->id)->select('issue_id'))->whereIn('issues.issue_type_id', $onType)->count();
        $none = (clone $query)->count() - $with;

        $rows = match ($field->type) {
            FieldType::User => (fn ($names) => $counts->map(fn ($r) => ['label' => $names[$r->value_user_id] ?? '', 'count' => (int) $r->n])
                ->sortBy(fn ($r) => [-$r['count'], $r['label']])->values()->all())(User::whereIn('id', $counts->pluck('value_user_id'))->pluck('name', 'id')),
            FieldType::Checkbox => $with ? [['label' => 'Yes', 'count' => $with]] : [],
            default => collect($field->options)->map(fn ($o) => ['label' => $o['name'], 'count' => (int) ($counts->first(fn ($r) => (int) $r->value_number === $o['id'])->n ?? 0)])
                ->filter(fn ($r) => $r['count'] > 0)->values()->all(),
        };

        return [...$rows, ...($none > 0 ? [['label' => $field->type === FieldType::Checkbox ? 'No' : 'None', 'count' => $none]] : [])];
    }

    /** Issues created and resolved per UTC day over the last $days, clipped by the plan (10-R7). */
    private function createdVsResolved(Project $project, User $viewer, int $days): array
    {
        $today = CarbonImmutable::now('UTC')->startOfDay();
        [$from, $limited] = HistoryWindow::clip($project->loadMissing('workspace')->workspace, $today->subDays($days - 1));
        $perDay = fn (string $column) => Issue::visibleTo($viewer)->where('issues.project_id', $project->id)->where("issues.{$column}", '>=', $from)->toBase()
            ->selectRaw("date(issues.{$column}) as day, count(*) as n")->groupBy('day')->pluck('n', 'day');
        [$created, $resolved] = [$perDay('created_at'), $perDay('resolved_at')];
        $rows = [];
        for ($day = $from; $day->lte($today); $day = $day->addDay()) {
            $rows[] = ['date' => $day->toDateString(), 'created' => (int) ($created[$day->toDateString()] ?? 0), 'resolved' => (int) ($resolved[$day->toDateString()] ?? 0)];
        }

        return [['days' => $days, 'rows' => $rows], $limited];
    }

    /** VersionService::summary for the viewer (8-R4 numbers), with the version's name and dates. */
    private function versionProgress(Project $project, User $viewer, int $versionId): array
    {
        $version = Version::where('project_id', $project->id)->find($versionId)
            ?? throw ValidationException::withMessages(['version' => "This widget's version is no longer in {$project->key}."]);

        return ['version' => $version->name, 'status' => $version->status->value, 'release_date' => $version->release_date?->format('Y-m-d'),
            ...$this->versions->summary($version->setRelation('project', $project), $viewer)];
    }

    /**
     * ApprovalService::decidable, limited to the projects the caller can access (an agent's token scope): the oldest ROWS
     * requests and how many more wait.
     * shortcut: ApprovalRequestResource looks up the old status of each moved request (one query each), bounded by ROWS; store the name in `action` if that matters.
     */
    private function pendingApprovals(User $viewer): array
    {
        $query = $this->approvals->decidable($viewer, $this->current->get())
            ->whereHas('issue', fn ($i) => $i->whereIn('project_id', $viewer->accessibleProjects()->select('projects.id')));
        $total = (clone $query)->count();

        return ['requests' => ApprovalRequestResource::collection($query->limit(self::ROWS)->get())->resolve(), 'more' => max(0, $total - self::ROWS)];
    }

    /** @return array{0: list<array>, 1: bool} the project's latest visible activity, clipped by the plan (10-R7) */
    private function recentActivity(Project $project, User $viewer): array
    {
        $query = Activity::whereIn('issue_id', Issue::visibleTo($viewer)->where('issues.project_id', $project->id)->select('issues.id'))->visibleTo($viewer);
        $limited = HistoryWindow::clipActivity($query, $project->loadMissing('workspace')->workspace);
        $rows = $query->with(['user', 'agent.owner'])->latest('id')->limit(self::ROWS)->get();
        ActivityLogger::hideUnseenOriginals($rows, $viewer);
        $numbers = Issue::whereKey($rows->pluck('issue_id')->unique())->pluck('number', 'id');

        return [$rows->map(fn (Activity $a) => ['issue' => "{$project->key}-{$numbers[$a->issue_id]}", ...ActivityResource::make($a)->resolve()])->all(), $limited];
    }
}
