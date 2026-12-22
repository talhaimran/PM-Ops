<?php

namespace App\Models;

use App\Enums\IssuePriority;
use App\Enums\LinkType;
use App\Enums\Resolution;
use App\Enums\StatusCategory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

#[Fillable([
    'project_id', 'number', 'title', 'description', 'issue_type_id', 'priority', 'status_id', 'resolution', 'resolved_at',
    'assignee_id', 'group_id', 'reporter_id', 'story_points', 'estimate_hours', 'due_date', 'start_date', 'parent_id', 'sprint_id', 'rank',
])]
class Issue extends Model
{
    use SoftDeletes;

    /** Set by IssueService::update when an agent's move to Done was held for a person (spec 8, A2); never stored. */
    public ?ApprovalRequest $heldApproval = null;

    /** Set by IssueService::update when "ask" left successors unmoved (spec 7.5, 2-R6); never stored. @var ?list<array<string, mixed>> */
    public ?array $proposedShifts = null;

    /** Set by IssueService create/update: what the writer should know (MentionService warnings). Not stored. */
    public array $warnings = [];

    /** Set by IssueService::loadFull: the sentence for IssueResource's `schedule_warning` (spec 7.5); never stored. */
    public ?string $scheduleWarning = null;

    /** Set by IssueService::loadFull: the links the viewer can see, grouped by type name (spec 7.5, 2-D2); never stored. */
    public ?array $links = null;

    /** Set by IssueService::loadFull: DevLink::forIssue for get_issue and REST; never stored. */
    public ?array $devLinks = null;

    /** Set by IssueResource::collection: whether the reader can see this issue's parent in another project (one query per page); never stored. */
    public ?bool $parentVisible = null;

    /** Set by FieldValueService::loadFor when only some fields' values were loaded (lists, the board); every reader reloads unless it asks for them as loaded. Never stored. */
    public bool $partialValues = false;

    /** Set by IssueTreeService::children: more visible children exist than it returned; never stored. */
    public bool $childrenTruncated = false;

    /** Set by IssueService::loadFull: IssueTreeService::rollup over the children the viewer can see (9-R11); never stored. */
    public ?array $rollup = null;

    /** Set by IssueService::loadFull: the visible ancestors as IssueTreeService::crumb rows, top-down (9-R12); never stored. */
    public ?array $ancestors = null;

    /** 9-R1: the type is shown wherever an issue is, so it always comes along (one query per load). */
    // shortcut: every Issue load also loads its type (one extra query per query), so the level is always at hand; scope it to the pages that need it if issue queries get heavy.
    protected $with = ['issueType'];

    /** Spec 7.11: the version a new issue starts at (the column default), so a created model carries it too. */
    protected $attributes = ['version' => 1];

    protected function casts(): array
    {
        return [
            'priority' => IssuePriority::class,
            'due_date' => 'date:Y-m-d',
            'start_date' => 'date:Y-m-d',
            'story_points' => 'integer',
            'estimate_hours' => 'float',
            'resolution' => Resolution::class,
            'resolved_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /** 10-R2: the estimate in its project's unit, as SQL (a primary-key subquery per row, no extra query): the estimate filter and sort share it. */
    // shortcut: correlated subquery per row, switch to a join on projects if workspace-wide searches get slow.
    public const ESTIMATE_SQL = "(CASE WHEN (SELECT p.estimate_unit FROM projects p WHERE p.id = issues.project_id) = 'hours' THEN issues.estimate_hours ELSE issues.story_points END)";

    /** 10-R2: the estimate in its project's unit (story points or hours). Needs the project relation loaded. */
    public function estimate(): int|float|null
    {
        return $this->{$this->project->estimateColumn()};
    }

    /** "WEB-12". Needs the project relation loaded. */
    protected function key(): Attribute
    {
        return Attribute::get(fn () => $this->project->key.'-'.$this->number);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function issueType(): BelongsTo
    {
        return $this->belongsTo(IssueType::class);
    }

    /** 9-D1: boards and backlogs show levels 0 and −1; epics and initiatives (levels 1 and up) live elsewhere. */
    public function scopeOnBoard(Builder $query): void
    {
        $query->whereIn('issues.issue_type_id', IssueType::where('level', '<', 1)->select('id'));
    }

    /** 9-R9: level −1 issues, the only children that go with their parent on delete, restore and purge. */
    public function scopeSubtaskLevel(Builder $query): void
    {
        $query->whereIn('issues.issue_type_id', IssueType::where('level', '<', 0)->select('id'));
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(Status::class);
    }

    /** Completed work: only resolution Done counts (sprint progress); Won't do and the rest are Done-category but not completed. */
    public function scopeCompleted(Builder $query): void
    {
        $query->where('resolution', Resolution::Done->value);
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereHas('status', fn ($status) => $status->where('category', '!=', StatusCategory::Done));
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    /** 5-D4: the Team, a group on the issue's project. */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_id');
    }

    public function sprint(): BelongsTo
    {
        return $this->belongsTo(Sprint::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Issue::class, 'parent_id');
    }

    /** Spec 7.1: the issues one level down whose parent this is (any project: an Initiative's epics may live elsewhere). */
    public function children(): HasMany
    {
        return $this->hasMany(Issue::class, 'parent_id');
    }

    /** 9-D2: the `epic` output alias, the nearest level 1 ancestor in this issue's project (load parent.parent). */
    public function nearestEpic(): ?Issue
    {
        $up = $this->parent;
        // Only a sub-task's epic is two levels up; reading parent.parent otherwise would need it loaded everywhere.
        if ($up?->issueType->level === 0) {
            $up = $up->parent;
        }

        return $up?->issueType->level === 1 && $up->project_id === $this->project_id ? $up : null;
    }

    /** 11-D1: its custom field values, a multi-select's in seq order (FieldValueService writes and loads them). */
    public function fieldValues(): HasMany
    {
        return $this->hasMany(IssueFieldValue::class)->orderBy('custom_field_id')->orderBy('seq');
    }

    public function labels(): BelongsToMany
    {
        return $this->belongsToMany(Label::class);
    }

    /** Not named `version`: that is the edit counter. */
    public function fixVersions(): BelongsToMany
    {
        return $this->belongsToMany(Version::class, 'issue_fix_versions')->orderBy('name');
    }

    public function affectsVersions(): BelongsToMany
    {
        return $this->belongsToMany(Version::class, 'issue_affects_versions')->orderBy('name');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    /** Spec 7.8: its files, not deleted ones. */
    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    /** Spec 7.14: its branches, commits and PRs (DevLink::forIssue groups them). */
    public function devLinks(): HasMany
    {
        return $this->hasMany(DevLink::class);
    }

    /** Issues that block this one (spec 7.5). Deleted ones drop out with the SoftDeletes scope. */
    public function blockers(): BelongsToMany
    {
        return $this->belongsToMany(Issue::class, 'issue_links', 'target_issue_id', 'source_issue_id')->wherePivot('type', LinkType::Blocks->value);
    }

    /** Issues this one follows (they precede it). */
    public function predecessors(): BelongsToMany
    {
        return $this->belongsToMany(Issue::class, 'issue_links', 'target_issue_id', 'source_issue_id')->wherePivot('type', LinkType::Precedes->value);
    }

    /** Issues this one precedes. */
    public function successors(): BelongsToMany
    {
        return $this->belongsToMany(Issue::class, 'issue_links', 'source_issue_id', 'target_issue_id')->wherePivot('type', LinkType::Precedes->value);
    }

    /** Only issues in projects $viewer can open (2-D2: links to the rest are hidden, not counted or hinted). */
    public function scopeVisibleTo(Builder $query, User $viewer): void
    {
        $query->whereIn($query->qualifyColumn('project_id'), $viewer->accessibleProjects()->select('projects.id'));
    }

    /**
     * 2-D2: which of $keys ("WEB-12", as stored) name an issue $viewer can see, deleted or not; one query. Uppercase.
     *
     * @param  iterable<string>  $keys
     * @return Collection<int, string>
     */
    public static function visibleKeys(User $viewer, iterable $keys): Collection
    {
        $parsed = collect($keys)->map(fn ($k) => preg_match('/^([A-Za-z][A-Za-z0-9]{1,9})-(\d+)$/', (string) $k, $m) ? [strtoupper($m[1]), $m[2]] : null)->filter();

        return $parsed->isEmpty() ? collect() : self::withTrashed()->visibleTo($viewer)->join('projects', 'projects.id', '=', 'issues.project_id')
            ->where(fn ($q) => $parsed->each(fn ($k) => $q->orWhere(fn ($q) => $q->where('projects.key', $k[0])->where('issues.number', $k[1]))))
            ->toBase()->get(['projects.key', 'issues.number'])->map(fn ($r) => "{$r->key}-{$r->number}");
    }

    /** Adds `blocked`: an unresolved blocker $viewer can see. One subquery, so a whole page costs no extra query. */
    public function scopeWithBlocked(Builder $query, User $viewer): void
    {
        $query->withExists(['blockers as blocked' => fn ($q) => $q->open()->visibleTo($viewer)]);
    }

    /** 7-R19: adds `pr` = 'open' (open or draft PR) / 'merged' / null from the most relevant PR. One subquery per page. */
    public function scopeWithPr(Builder $query): void
    {
        if (empty($query->getQuery()->columns)) {
            $query->select('issues.*');
        }
        $query->addSelect(['pr' => DevLink::where('type', 'pr')->whereColumn('dev_links.issue_id', 'issues.id')
            ->selectRaw("case when max(state in ('open', 'draft')) = 1 then 'open' when max(state = 'merged') = 1 then 'merged' end")]);
    }

    /** Approval requests still waiting for a person (A2), oldest first. */
    public function pendingApprovals(): HasMany
    {
        return $this->hasMany(ApprovalRequest::class)->open()->oldest('id')->chaperone();
    }
}
