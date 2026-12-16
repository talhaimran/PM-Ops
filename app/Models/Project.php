<?php

namespace App\Models;

use App\Enums\ProjectRole;
use App\Services\CurrentWorkspace;
use Closure;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['key', 'name', 'description'])]
class Project extends Model
{
    /** Set by project show and get_project: IssueTypeService::options for the project's workspace (9-R12); never stored. */
    public ?array $issueTypes = null;

    /** The column defaults (10-R1), so a project made in this request carries them too. */
    protected $attributes = ['estimate_unit' => 'points', 'sprints_enabled' => true, 'done_clear_days' => 14];

    /** Route keys ({project:key}) resolve only inside the current workspace: another workspace's key is a plain 404. */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        return $this->where($field ?? $this->getRouteKeyName(), $value)
            ->where('workspace_id', app(CurrentWorkspace::class)->id() ?? 0)
            ->first();
    }

    protected function casts(): array
    {
        return ['archived_at' => 'datetime', 'sprints_enabled' => 'boolean', 'done_clear_days' => 'integer'];
    }

    /** 10-R2: the issue column estimates are written to and read from in this project's unit. */
    public function estimateColumn(): string
    {
        return $this->estimate_unit === 'hours' ? 'estimate_hours' : 'story_points';
    }

    /** "13 pts", "1 pt", "6.5 h". */
    public function unitLabel(float|int $n): string
    {
        $n = $n == (int) $n ? (int) $n : $n;

        return $this->estimate_unit === 'hours' ? "{$n} h" : ($n === 1 ? '1 pt' : "{$n} pts");
    }

    /** 5-R2: an archived project is read-only; policies and services that write into one refuse it. */
    public function isWritable(): bool
    {
        return $this->archived_at === null;
    }

    /** 5-R3: the projects lists and pickers leave archived ones out. */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull($query->qualifyColumn('archived_at'));
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProjectCategory::class, 'category_id');
    }

    public function agentSettings(): HasOne
    {
        return $this->hasOne(ProjectAgentSettings::class);
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('role')->withTimestamps();
    }

    /**
     * members() without the people deactivated in the project's workspace (5-D1: their rows stay for Reactivate, and they stay
     * assignable so history and Undo work). Pickers, mentions and "only Admin" counts use this.
     */
    public function activeMembers(): BelongsToMany
    {
        return $this->members()->whereNotExists(self::deactivatedRow());
    }

    /** For whereNotExists on any query over project_user: the row's person is deactivated in the project's workspace (5-D1). */
    public static function deactivatedRow(): Closure
    {
        return fn ($q) => $q->from('workspace_user')->join('projects as deactivated_in', 'deactivated_in.workspace_id', '=', 'workspace_user.workspace_id')
            ->whereColumn('deactivated_in.id', 'project_user.project_id')->whereColumn('workspace_user.user_id', 'project_user.user_id')->whereNotNull('workspace_user.deactivated_at');
    }

    /** The groups on this project (5-R9), each with its `role` on the pivot. */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class)->withPivot('role')->withTimestamps();
    }

    public function columns(): HasMany
    {
        return $this->hasMany(Column::class)->orderBy('position');
    }

    public function issues(): HasMany
    {
        return $this->hasMany(Issue::class);
    }

    public function labels(): HasMany
    {
        return $this->hasMany(Label::class)->orderBy('name');
    }

    public function sprints(): HasMany
    {
        return $this->hasMany(Sprint::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(Version::class);
    }

    /**
     * Statuses mapped to this project's columns in board order (column position, then mapping position), each with
     * its column_name. A query, not a relation: statuses reach a project through its columns.
     */
    public function statuses(): Builder
    {
        return Status::query()
            ->join('column_statuses', 'column_statuses.status_id', '=', 'statuses.id')
            ->join('columns', 'columns.id', '=', 'column_statuses.column_id')
            ->where('columns.project_id', $this->id)
            ->orderBy('columns.position')->orderBy('column_statuses.position')
            ->select('statuses.*', 'columns.name as column_name');
    }

    public function webhooks(): HasMany
    {
        return $this->hasMany(Webhook::class);
    }

    public function githubConnections(): HasMany
    {
        return $this->hasMany(GithubConnection::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(WorkspaceInvitation::class);
    }

    public function roleFor(User $user): ?ProjectRole
    {
        // Reuse loaded members to avoid a query per check on pages that already have them.
        $member = $this->relationLoaded('members')
            ? $this->members->firstWhere('id', $user->id)
            : $this->members()->whereKey($user->id)->first();

        return $member ? ProjectRole::from($member->pivot->role) : null;
    }
}
