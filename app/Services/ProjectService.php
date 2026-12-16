<?php

namespace App\Services;

use App\Enums\AgentStatus;
use App\Enums\ApprovalStatus;
use App\Enums\Entitlement;
use App\Enums\IssuePriority;
use App\Enums\ProjectRole;
use App\Enums\SprintState;
use App\Models\Agent;
use App\Models\ApprovalRequest;
use App\Models\Column;
use App\Models\Group;
use App\Models\Issue;
use App\Models\Project;
use App\Models\ProjectAgentSettings;
use App\Models\User;
use App\Policies\ProjectPolicy;
use App\Support\ProjectTemplates;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProjectService
{
    private const SIDEBAR_LIMIT = 30;

    public function __construct(private CurrentWorkspace $current, private AuditLogger $audit, private Entitlements $entitlements, private WorkspaceUsage $usage, private AgentService $agents, private StatusService $statuses, private MembershipService $memberships, private LabelService $labels, private AttachmentService $attachments) {}

    /** $archived: the archived ones instead of the active ones (5-R3). */
    public function listFor(User $user, int $perPage = 25, ?int $page = null, ?string $cursor = null, int $max = 100, bool $archived = false): LengthAwarePaginator
    {
        [$perPage, $page] = Pagination::resolve($cursor, $perPage, $page, max: $max);

        // Keys are unique inside a workspace, so this order is total.
        return $user->accessibleProjects()->when($archived, fn ($q) => $q->whereNotNull('projects.archived_at'), fn ($q) => $q->active())->orderBy('key')->paginate($perPage, page: $page);
    }

    /**
     * 5-R1, 5-R4: read-only from now on. Its waiting approval requests go Stale (no notification); queued and running
     * agent runs fail at their next step (AgentRunService::stopReason). The caller authorized 'archive'.
     */
    public function archive(Project $project, User $actor): void
    {
        // Lock order: approval requests, then the project row.
        DB::transaction(function () use ($project, $actor) {
            $waiting = ApprovalRequest::where('status', ApprovalStatus::Pending)->whereIn('issue_id', Issue::withTrashed()->where('project_id', $project->id)->select('id'))
                ->orderBy('id')->lockForUpdate()->pluck('id');
            $project = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            if (! $project->isWritable()) {
                return;
            }
            $project->forceFill(['archived_at' => now()])->save();
            ApprovalRequest::whereIn('id', $waiting)->update(['status' => ApprovalStatus::Stale, 'note' => "{$project->key} was archived", 'updated_at' => now()]);
            $this->audit->log('project.archived', $project, ['name' => $project->name], $this->current->get(), $actor);
        });
        $project->refresh();
    }

    /** 5-D3: archived projects don't count toward the limit, so coming back needs room; changes nothing else back (5-R4). */
    public function restore(Project $project, User $actor): void
    {
        $workspace = $this->current->get();
        // Lock order: the project row, then the workspace row (Entitlements::locked).
        DB::transaction(function () use ($project, $workspace, $actor) {
            $project = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            if ($project->isWritable()) {
                return;
            }
            $this->entitlements->locked($workspace, function () use ($project, $workspace, $actor) {
                $this->entitlements->ensure($workspace, Entitlement::Projects);
                $project->forceFill(['archived_at' => null])->save();
                $this->audit->log('project.restored', $project, ['name' => $project->name], $workspace, $actor);
            });
        });
        $project->refresh();
    }

    /**
     * 5-R6: the person's own non-archived projects grouped by category in category order, "Other" last; at most 30
     * (`more` then points to All projects).
     *
     * @return array{groups: list<array{name: string, projects: list<array{key: string, name: string}>}>, more: bool}
     */
    public function sidebar(User $user): array
    {
        $rows = $user->accessibleProjects()->active()->whereHas('members', fn ($m) => $m->whereKey($user->id))
            ->leftJoin('project_categories', 'project_categories.id', '=', 'projects.category_id')
            ->orderByRaw('project_categories.id is null')->orderBy('project_categories.position')->orderBy('project_categories.id')->orderBy('projects.key')
            ->select('projects.key', 'projects.name', 'project_categories.id as category_id', 'project_categories.name as category_name')->limit(self::SIDEBAR_LIMIT + 1)->get();

        $groups = $rows->take(self::SIDEBAR_LIMIT)->groupBy(fn ($p) => $p->category_id ?? 'other') // by id: a category named "Other" stays its own heading
            ->map(fn ($projects) => ['name' => $projects[0]->category_name ?? 'Other', 'projects' => $projects->map(fn ($p) => ['key' => $p->key, 'name' => $p->name])->values()->all()])->values()->all();

        return ['groups' => $groups, 'more' => $rows->count() > self::SIDEBAR_LIMIT];
    }

    /**
     * 5-R7, 5-R8: `template` (scrum|kanban|bugs) or `copy_from` (a project key the creator can see), never both.
     *
     * @param  array{key: string, name: string, description?: ?string, template?: ?string, copy_from?: ?string}  $data
     */
    public function create(User $creator, array $data): Project
    {
        $workspace = $this->current->get();
        $template = $data['template'] ?? null;
        $copyFrom = $data['copy_from'] ?? null;
        $data = Arr::except($data, ['template', 'copy_from']);
        if ($template && $copyFrom) {
            throw ValidationException::withMessages(['template' => 'Pick a template or copy a project\'s setup, not both.']);
        }
        if ($template && ! isset(ProjectTemplates::all()[$template])) {
            throw ValidationException::withMessages(['template' => 'Unknown template "'.$template.'". Valid templates: '.implode(', ', array_keys(ProjectTemplates::all())).'.']);
        }
        // Seen by the creator only (archived allowed): anything else is the same 404 as a missing key.
        $source = $copyFrom ? $this->resolve($creator, $copyFrom) : null;

        return $this->entitlements->locked($workspace, function () use ($creator, $data, $workspace, $template, $source) {
            $this->entitlements->ensure($workspace, Entitlement::Projects);
            // The creator becomes the project's Admin: a billed seat if they were a Viewer.
            $this->entitlements->ensurePerson($workspace, $this->usage->isBilled($workspace, $creator->email), true);

            $project = new Project([...$data, 'key' => strtoupper($data['key'])]);
            $project->workspace_id = $this->current->get()->id;
            $project->save();
            $this->memberships->add($project, $creator, ProjectRole::Admin);
            if ($source) {
                $this->copySetup($source, $project);
            } else {
                $columns = $template ? ProjectTemplates::all()[$template]['columns'] : Column::DEFAULTS;
                foreach (array_keys($columns) as $i => $name) {
                    $column = $project->columns()->create(['name' => $name, 'position' => $i])->setRelation('project', $project);
                    $this->statuses->attach($column, $this->statuses->forColumn($workspace, $name, $columns[$name], $project->key, $creator));
                }
                foreach ($template ? ProjectTemplates::all()[$template]['labels'] : [] as $label) {
                    $this->labels->create($project, ['name' => $label]);
                }
            }
            $this->audit->log('project.created', $project, ['name' => $project->name] + ($template ? ['template' => $template] : []) + ($source ? ['copied_from' => $source->key] : []), $this->current->get(), $creator);

            return $project;
        });
    }

    /** 5-R8: columns in order with their library statuses, labels, agent instructions and the Mode C switch; no issues, sprints, members or filters. */
    private function copySetup(Project $source, Project $project): void
    {
        foreach ($source->columns()->with('statuses')->orderBy('position')->orderBy('id')->get() as $i => $from) {
            $column = $project->columns()->create(['name' => $from->name, 'position' => $i])->setRelation('project', $project);
            foreach ($from->statuses as $status) {
                $this->statuses->attach($column, $status);
            }
        }
        foreach ($source->labels()->orderBy('id')->get() as $label) {
            $this->labels->create($project, ['name' => $label->name, 'color' => $label->color]);
        }
        if ($settings = $source->agentSettings) {
            ProjectAgentSettings::create(['project_id' => $project->id, 'instructions' => $settings->instructions, 'mode_c_enabled' => $settings->mode_c_enabled]);
        }
    }

    /** @param array{name?: string, description?: ?string, agent_instructions?: ?string, mode_c_enabled?: bool} $data */
    public function update(Project $project, array $data): Project
    {
        return DB::transaction(function () use ($project, $data) {
            if (array_key_exists('agent_instructions', $data)) {
                $this->setInstructions($project, $data['agent_instructions']);
            }
            if (array_key_exists('mode_c_enabled', $data)) {
                $this->setModeC($project, (bool) $data['mode_c_enabled']);
            }
            $project->update(Arr::except($data, ['agent_instructions', 'mode_c_enabled']));

            return $project;
        });
    }

    /**
     * 10-R1, 10-R8: the estimate unit, Sprints on/off and Done clearing days (web, people, project Admins: the caller authorizes).
     * Under the project row, so a sprint start can't slip in while sprints turn off. Switching the unit converts and deletes
     * nothing (10-R3). The audit row holds before and after of the keys that changed.
     *
     * @param  array{estimate_unit?: string, sprints_enabled?: bool, done_clear_days?: int}  $data
     */
    public function updatePlanning(Project $project, User $actor, array $data): Project
    {
        return DB::transaction(function () use ($project, $actor, $data) {
            $locked = Project::whereKey($project->id)->lockForUpdate()->firstOrFail();
            ProjectPolicy::ensureWritable($locked);
            $locked->forceFill(Arr::only($data, ['estimate_unit', 'sprints_enabled', 'done_clear_days']));
            if ($locked->isDirty('sprints_enabled') && ! $locked->sprints_enabled
                && $active = $locked->sprints()->where('state', SprintState::Active->value)->first()) {
                throw ValidationException::withMessages(['sprints_enabled' => "Complete {$active->name} first."]);
            }
            $changes = collect($locked->getDirty())->mapWithKeys(fn ($v, $key) => [$key => ['from' => $locked->getOriginal($key), 'to' => $locked->{$key}]])->all();
            if ($changes) {
                $locked->save();
                $this->audit->log('project.planning_changed', $locked, $changes, $this->current->get(), $actor);
            }

            return $project->setRawAttributes($locked->getAttributes(), true);
        });
    }

    /** A4: empty means none. The audit row says the text changed, never what it says (it may be long). */
    private function setInstructions(Project $project, ?string $text): void
    {
        $text = trim((string) $text) ?: null;
        $settings = ProjectAgentSettings::firstOrNew(['project_id' => $project->id]);
        if ($settings->instructions === $text) {
            return;
        }
        $settings->instructions = $text;
        $settings->save();
        $this->audit->log('project.agent_settings_changed', $project, ['instructions_changed' => true], $this->current->get());
    }

    /** A5: the project's Mode C switch; no row means on. */
    private function setModeC(Project $project, bool $on): void
    {
        $settings = ProjectAgentSettings::firstOrNew(['project_id' => $project->id]);
        if (($settings->mode_c_enabled ?? true) === $on) {
            return;
        }
        $settings->mode_c_enabled = $on;
        $settings->save();
        $this->audit->log('project.agent_settings_changed', $project, ['mode_c_enabled' => $on], $this->current->get());
    }

    public function delete(Project $project): void
    {
        // Issues first: they restrict column deletes, so the project cascade can't remove them in any order.
        DB::transaction(function () use ($project) {
            // Deleting a project is permanent: its issues go for good, including soft-deleted ones. Children elsewhere (an
            // Initiative's epics) stay with no parent (9-R9). Parents are cleared first rather than by the keys' SET NULL,
            // which MySQL refuses for some multi-row cascades on issues (error 6575, too many tables).
            DB::table('issues')->join('issues as up', 'up.id', '=', 'issues.parent_id')->where('up.project_id', $project->id)->update(['issues.parent_id' => null]);
            $project->issues()->withTrashed()->forceDelete();
            // An agent limited to this project alone would be left with none, which means all of them: revoke it.
            // Its row is locked first, so two deletes of its last two projects run in turn and the second sees the
            // first (the count is a locking read, so it reads the latest rows, not this transaction's snapshot).
            $agents = Agent::whereIn('id', DB::table('agent_projects')->where('project_id', $project->id)->select('agent_id'))
                ->where('status', '!=', AgentStatus::Revoked)->orderBy('id')->lockForUpdate()->get();
            $scopedElsewhere = DB::table('agent_projects')->join('projects', 'projects.id', '=', 'agent_projects.project_id')
                ->whereIn('agent_projects.agent_id', $agents->modelKeys())->where('agent_projects.project_id', '!=', $project->id)
                ->sharedLock()->pluck('agent_projects.agent_id');
            $agents->reject(fn (Agent $agent) => $scopedElsewhere->contains($agent->id))
                ->each(fn (Agent $agent) => $this->agents->revoke($agent, null, 'projects_deleted'));
            $project->delete();
            // 6-R12: its attachment rows went with its issues; the files go once this commits.
            $this->attachments->forgetFolder($project);
            $this->audit->log('project.deleted', $project, ['name' => $project->name], $project->workspace()->first());
        });
    }

    /** Valid values for issue fields, used to build pickers and to explain errors. */
    public function issueOptions(Project $project): array
    {
        return [
            // Board order; each issue takes one of these (1-R2).
            'statuses' => $project->statuses()->get()->map(fn ($s) => ['name' => $s->name, 'category' => $s->category->value, 'color' => $s->color])->all(),
            'members' => $project->activeMembers()->orderBy('name')->get(['users.id', 'name', 'email'])
                ->map(fn ($u) => ['name' => $u->name, 'email' => $u->email])->all(),
            'labels' => $project->labels()->get(['id', 'name', 'color'])
                ->map(fn ($l) => ['id' => $l->id, 'name' => $l->name, 'color' => $l->color])->all(),
            'sprints' => $project->sprints()->where('state', '!=', SprintState::Completed->value)->orderBy('id')->pluck('name')->all(),
            // 5-R12/5-R13: the workspace's groups for the @ list; `team`: on this project, so the Team picker offers it.
            // People counted as mentions reach them: through the workspace's members, so someone who left isn't counted.
            'groups' => Group::where('workspace_id', $project->workspace_id)
                ->withCount(['members' => fn ($q) => $q->whereIn('users.id', $project->loadMissing('workspace')->workspace->members()->select('users.id')->getQuery())])
                ->withExists(['projects as team' => fn ($q) => $q->whereKey($project->id)])->orderBy('name')->orderBy('id')->get()
                ->map(fn (Group $g) => ['name' => $g->name, 'handle' => $g->handle, 'people' => $g->members_count, 'team' => (bool) $g->team])->all(),
            // 8-R7: unreleased then released, never archived (an issue's own archived version shows from the issue).
            'versions' => $project->versions()->usable()->get(['name', 'status'])->map(fn ($v) => ['name' => $v->name, 'status' => $v->status->value])->all(),
            'types' => collect(app(IssueTypeService::class)->options($project->loadMissing('workspace')->workspace))->pluck('name')->all(),
            'priorities' => IssuePriority::values(),
            // 10-R1: the estimate field's unit, and whether the sprint field shows.
            'estimate_unit' => $project->estimate_unit,
            'sprints_enabled' => $project->sprints_enabled,
        ];
    }

    /**
     * Find a project the user belongs to by key (case-insensitive).
     * Non-members get the same 404 as a missing project, so keys don't leak.
     */
    public function resolve(User $user, string $key): Project
    {
        $project = $user->accessibleProjects()->where('key', strtoupper($key))->first();

        if ($project) {
            return $project;
        }

        $keys = $user->accessibleProjects()->orderBy('key')->limit(50)->pluck('key');
        $hint = $keys->isEmpty()
            ? 'You are not a member of any project yet; create one first.'
            : 'Projects you can access: '.$keys->implode(', ').'.';

        throw ValidationException::withMessages([
            'project' => "Project \"{$key}\" was not found. {$hint}",
        ])->status(404);
    }
}
