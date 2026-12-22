<?php

namespace App\Services;

use App\Enums\FieldType;
use App\Enums\IssuePriority;
use App\Enums\LinkType;
use App\Enums\Resolution;
use App\Enums\SprintState;
use App\Enums\StatusCategory;
use App\Enums\VersionStatus;
use App\Models\Activity;
use App\Models\Agent;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\CustomField;
use App\Models\DevLink;
use App\Models\Group;
use App\Models\Issue;
use App\Models\IssueLink;
use App\Models\IssueType;
use App\Models\IssueWatcher;
use App\Models\Label;
use App\Models\Mention;
use App\Models\Project;
use App\Models\Sprint;
use App\Models\Status;
use App\Models\User;
use App\Models\Version;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Spec 7.12, 4-R1..R6: the one filter model for the board, the lists, REST, MCP and (later) saved filters and plain-English
 * search. A flat object: several values in a field are OR, separate fields are AND.
 */
class FilterService
{
    /** Every field, in canonical order (4-R2). */
    public const FIELDS = [
        'project', 'type', 'status', 'category', 'resolution', 'priority', 'label', 'fix_version', 'affects_version',
        'assignee', 'reporter', 'watcher', 'mentioned', 'group',
        'created', 'updated', 'resolved', 'due', 'start', 'overdue',
        'sprint', 'parent', 'epic', 'estimate', 'custom_fields',
        'blocked', 'blocked_by', 'predecessors_open', 'linked_to',
        'q', 'changed_by_agent', 'via', 'by_agent', 'has_attachments',
        'has_open_pr', 'pr_merged', 'has_branch', 'cleared',
    ];

    /** Activity `via` values (ActivityLogger::via). */
    public const VIA = ['web', 'api', 'mcp', 'agent_run'];

    public const MAX_VALUES = 20;

    /** The most values of one kind `options()` lists. shortcut: the filter bar lists at most 200 values per field, add type-to-search choices when a workspace outgrows it */
    public const OPTION_LIMIT = 200;

    /** Date field => column; "today" is UTC (4-R5). shortcut: UTC days, switch to the viewer's timezone when users get one. */
    private const DATES = ['created' => 'created_at', 'updated' => 'updated_at', 'resolved' => 'resolved_at', 'due' => 'due_date', 'start' => 'start_date'];

    private const BOOLEANS = ['overdue', 'blocked', 'predecessors_open', 'changed_by_agent', 'has_attachments', 'has_open_pr', 'pr_merged', 'has_branch', 'cleared'];

    private const KEY = '/^([A-Za-z][A-Za-z0-9]{1,9})-(\d+)$/';

    /**
     * [stopwords, min length, max length] from the database's full-text settings: a word MATCH ignores must not be required.
     * shortcut: read once per process, and InnoDB fixed the list when the FULLTEXT indexes were built; after changing the
     * settings, rebuild the indexes and restart the workers.
     */
    private static ?array $fullText = null;

    /** Form Request rules for the flat (query string) form; `q` keeps its old rule. */
    public static function rules(): array
    {
        return collect(self::FIELDS)->mapWithKeys(fn (string $field) => [$field => $field === 'q'
            ? ['nullable', 'string', 'max:100']
            : ['nullable', fn (string $attribute, mixed $value, Closure $fail) => ($error = self::error($field, $value)) && $fail($error)],
        ])->all();
    }

    /**
     * The canonical filter: only set fields, in FIELDS order; lists as lists, keys and keywords in one case, booleans as
     * booleans; relative dates and `me` stay as written (resolved when applied). Unknown names are kept (4-R4). Ignores
     * keys that aren't fields (sort, page…). 4-R3: `watching=true` is `watcher: [me]`; `watching=false` stays as is.
     *
     * @throws ValidationException naming the field and the forms it takes
     */
    public function normalize(array $input, User $viewer): array
    {
        $errors = [];
        $filter = [];
        $watching = isset($input['watching']) && $input['watching'] !== '' ? self::bool($input['watching']) : null;
        if (isset($input['watching']) && $input['watching'] !== '' && $watching === null) {
            $errors['watching'] = self::error('watching', $input['watching']);
        }

        foreach (self::FIELDS as $field) {
            $value = $input[$field] ?? null;
            if ($error = self::error($field, $value)) {
                $errors[$field] = $error;

                continue;
            }
            $value = $field === 'custom_fields' ? ($value ? $this->customFields($value, $errors) : null) : $this->canonical($field, $value);
            if ($field === 'watcher' && $watching) {
                $value = array_values(array_unique([...($value ?? []), 'me']));
            }
            if ($value !== null && $value !== []) {
                $filter[$field] = $value;
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $watching === false ? [...$filter, 'watching' => false] : $filter;
    }

    /** Narrow $query (issues) to $filter (normalize()'s shape). Linked, parent and epic issues count only when $viewer can see them. */
    public function apply(Builder $query, array $filter, User $viewer): Builder
    {
        $f = $filter;
        $ids = fn (array $users) => $this->userIds($users, $viewer);
        $activity = fn () => Activity::visibleTo($viewer)->select('issue_id');

        $query
            ->when($f['project'] ?? null, fn ($q, $v) => $q->whereIn('issues.project_id', Project::whereIn('key', $v)->select('id')))
            // 9-R13: names or built-in keys, in any case (the columns' collation).
            ->when($f['type'] ?? null, fn ($q, $v) => $q->whereIn('issues.issue_type_id', IssueType::where(fn ($t) => $t->whereIn('name', $v)->orWhereIn('key', $v))->select('id')))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->whereIn('issues.status_id', Status::whereIn('name', $v)->select('id')))
            ->when($f['category'] ?? null, fn ($q, $v) => $q->whereIn('issues.status_id', Status::whereIn('category', $v)->select('id')))
            ->when($f['resolution'] ?? null, fn ($q, $v) => $q->whereIn('issues.resolution', $v))
            ->when($f['priority'] ?? null, fn ($q, $v) => $q->whereIn('issues.priority', $v))
            ->when($f['label'] ?? null, fn ($q, $v) => $q->whereHas('labels', fn ($l) => $l->whereIn('name', $v)))
            ->when($f['fix_version'] ?? null, fn ($q, $v) => $this->versions($q, 'fixVersions', $v))
            ->when($f['affects_version'] ?? null, fn ($q, $v) => $this->versions($q, 'affectsVersions', $v))
            ->when($f['assignee'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->whereIn('issues.assignee_id', $ids($v))
                ->when(in_array('unassigned', $v, true), fn ($w) => $w->orWhereNull('issues.assignee_id'))))
            ->when($f['reporter'] ?? null, fn ($q, $v) => $q->whereIn('issues.reporter_id', $ids($v)))
            ->when($f['watcher'] ?? null, fn ($q, $v) => $q->whereIn('issues.id', IssueWatcher::whereIn('user_id', $ids($v))->select('issue_id')))
            ->when(($f['watching'] ?? null) === false, fn ($q) => $q->whereNotIn('issues.id', IssueWatcher::where('user_id', $viewer->id)->select('issue_id')))
            // A mention in a deleted comment doesn't count.
            ->when($f['mentioned'] ?? null, fn ($q, $v) => $q->whereIn('issues.id', Mention::whereIn('mentioned_user_id', $ids($v))
                ->where(fn ($m) => $m->whereNull('comment_id')->orWhereIn('comment_id', Comment::select('id')))->select('issue_id')))
            // 5-D4: the team is one of these groups, or the assignee is in one. Groups of the current workspace only;
            // "@qa" is the handle qa only, a plain value a name or a handle.
            ->when($f['group'] ?? null, function ($q, $v) {
                [$handles, $plain] = collect($v)->partition(fn ($x) => str_starts_with($x, '@'));
                $groups = Group::where('workspace_id', app(CurrentWorkspace::class)->id() ?? 0)
                    ->where(fn ($g) => $g->whereIn('handle', [...$handles->map(fn ($h) => substr($h, 1)), ...$plain->map(strtolower(...))])
                        ->orWhereIn('name', $plain->all()))->select('id');
                $q->where(fn ($w) => $w->whereIn('issues.group_id', $groups)
                    ->orWhereIn('issues.assignee_id', DB::table('group_user')->whereIn('group_id', $groups)->select('user_id')));
            });

        foreach (self::DATES as $field => $column) {
            $query->when($f[$field] ?? null, fn ($q, $range) => $q
                ->when($range['from'] ?? null, fn ($q, $from) => $q->where("issues.{$column}", '>=', self::date($from)->toDateString()))
                ->when($range['to'] ?? null, fn ($q, $to) => $q->where("issues.{$column}", '<', self::date($to)->addDay()->toDateString())));
        }

        $today = today()->toDateString();

        return $query
            ->when(isset($f['overdue']), fn ($q) => $f['overdue']
                ? $q->open()->where('issues.due_date', '<', $today)
                : $q->where(fn ($w) => $w->whereNull('issues.due_date')->orWhere('issues.due_date', '>=', $today)
                    ->orWhereIn('issues.status_id', Status::where('category', StatusCategory::Done)->select('id'))))
            ->when($f['sprint'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w
                ->when(in_array('current', $v, true), fn ($w) => $w->orWhereIn('issues.sprint_id', Sprint::where('state', SprintState::Active)->select('id')))
                ->when(in_array('open', $v, true), fn ($w) => $w->orWhereIn('issues.sprint_id', Sprint::where('state', '!=', SprintState::Completed)->select('id')))
                ->when(in_array('backlog', $v, true), fn ($w) => $w->orWhereNull('issues.sprint_id'))
                ->when(array_diff($v, ['current', 'open', 'backlog']), fn ($w, $names) => $w->orWhereIn('issues.sprint_id', Sprint::whereIn('name', $names)->select('id')))))
            ->when($f['parent'] ?? null, fn ($q, $v) => $q->whereIn('issues.parent_id', $this->keyed($v, $viewer)))
            // 9-D2 (PR 90): epic keeps its old reach, the epic's issues and their sub-tasks.
            ->when($f['epic'] ?? null, fn ($q, $v) => $q->where(fn ($q) => $q->whereIn('issues.parent_id', $this->keyed($v, $viewer))
                ->orWhereIn('issues.parent_id', Issue::whereIn('parent_id', $this->keyed($v, $viewer))->select('id'))))
            // 10-R2: in each issue's own project unit.
            ->when(isset($f['estimate']['min']), fn ($q) => $q->whereRaw(Issue::ESTIMATE_SQL.' >= ?', [$f['estimate']['min']]))
            ->when(isset($f['estimate']['max']), fn ($q) => $q->whereRaw(Issue::ESTIMATE_SQL.' <= ?', [$f['estimate']['max']]))
            ->when($f['custom_fields'] ?? null, fn ($q, $v) => $this->applyFields($q, $v, $viewer))
            ->when(isset($f['blocked']), fn ($q) => $f['blocked']
                ? $q->whereHas('blockers', fn ($b) => $b->visibleTo($viewer)->open())
                : $q->whereDoesntHave('blockers', fn ($b) => $b->visibleTo($viewer)->open()))
            ->when($f['blocked_by'] ?? null, fn ($q, $v) => $q->whereIn('issues.id', IssueLink::where('type', LinkType::Blocks)->whereIn('source_issue_id', $this->keyed($v, $viewer))->select('target_issue_id')))
            ->when(isset($f['predecessors_open']), fn ($q) => $f['predecessors_open']
                ? $q->whereHas('predecessors', fn ($p) => $p->visibleTo($viewer)->open())
                : $q->whereDoesntHave('predecessors', fn ($p) => $p->visibleTo($viewer)->open()))
            ->when($f['linked_to'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w
                ->whereIn('issues.id', IssueLink::whereIn('source_issue_id', $this->keyed($v, $viewer))->select('target_issue_id'))
                ->orWhereIn('issues.id', IssueLink::whereIn('target_issue_id', $this->keyed($v, $viewer))->select('source_issue_id'))))
            ->when($f['q'] ?? null, fn ($q, $text) => $this->search($q, $text))
            ->when(isset($f['changed_by_agent']), fn ($q) => $f['changed_by_agent']
                ? $q->whereIn('issues.id', $activity()->whereNotNull('agent_id'))
                : $q->whereNotIn('issues.id', $activity()->whereNotNull('agent_id')))
            // Attachment's soft-delete scope leaves out deleted files (6-R18).
            ->when(isset($f['has_attachments']), fn ($q) => $f['has_attachments']
                ? $q->whereIn('issues.id', Attachment::select('issue_id'))
                : $q->whereNotIn('issues.id', Attachment::select('issue_id')))
            // 7-R19: dev links from GitHub (open or draft PR, merged PR, any branch).
            ->when(isset($f['has_open_pr']), fn ($q) => $this->devLinked($q, $f['has_open_pr'], 'pr', ['open', 'draft']))
            ->when(isset($f['pr_merged']), fn ($q) => $this->devLinked($q, $f['pr_merged'], 'pr', ['merged']))
            ->when(isset($f['has_branch']), fn ($q) => $this->devLinked($q, $f['has_branch'], 'branch'))
            ->when(isset($f['cleared']), fn ($q) => BoardService::filterCleared($q, $f['cleared']))
            ->when($f['via'] ?? null, fn ($q, $v) => $q->whereIn('issues.id', $activity()->whereIn('via', $v)))
            ->when($f['by_agent'] ?? null, fn ($q, $v) => $q->whereIn('issues.id', $activity()->whereIn('agent_id', Agent::whereIn('name', $v)->select('id'))));
    }

    /** @param list<string>|null $states PR states that count */
    private function devLinked(Builder $q, bool $want, string $type, ?array $states = null): Builder
    {
        $links = DevLink::where('type', $type)->when($states, fn ($l) => $l->whereIn('state', $states))->select('issue_id');

        return $want ? $q->whereIn('issues.id', $links) : $q->whereNotIn('issues.id', $links);
    }

    /**
     * 4-R6: with `q` and no explicit sort, best match first (issue score plus its best live comment's score).
     * shortcut: every match is scored by a correlated MATCH per row, cap or precompute the score if q matches 10k+ issues.
     */
    public function orderByRelevance(Builder $query, string $text): Builder
    {
        $terms = self::terms($text);

        return $terms === '' ? $query : $query->orderByRaw(
            // LEAST caps each score: an infinite MATCH score (seen after an index rebuild) would make the sum MySQL error 1690.
            'LEAST(MATCH(issues.title, issues.description) AGAINST (? IN BOOLEAN MODE), 1e9) + LEAST(COALESCE((SELECT MAX(MATCH(comments.body) AGAINST (? IN BOOLEAN MODE)) FROM comments WHERE comments.issue_id = issues.id AND comments.deleted_at IS NULL), 0), 1e9) DESC',
            [$terms, $terms],
        );
    }

    /** The model as JSON Schema (MCP's `filter` parameter; the plain-English search tool). */
    public static function schema(): array
    {
        $list = fn (string $description, ?array $enum = null) => [
            'description' => $description.' One value or a list of up to '.self::MAX_VALUES.' (any of them).',
            'anyOf' => [$one = ['type' => 'string', ...($enum ? ['enum' => $enum] : [])], ['type' => 'array', 'items' => $one, 'maxItems' => self::MAX_VALUES]],
        ];
        $range = fn (string $description) => [
            'type' => 'object', 'additionalProperties' => false,
            'description' => $description.' {from, to}, each YYYY-MM-DD or relative: today, -7d, +3d, -2w (UTC).',
            'properties' => ['from' => ['type' => 'string'], 'to' => ['type' => 'string']],
        ];
        $bool = fn (string $description) => ['type' => 'boolean', 'description' => $description];

        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'project' => $list('Project key.'),
                'type' => $list('Issue type name or built-in key, e.g. Bug.'),
                'status' => $list('Status name.'),
                'category' => $list('Status category.', StatusCategory::values()),
                'resolution' => $list('Resolution.', Resolution::values()),
                'priority' => $list('Priority.', IssuePriority::values()),
                'label' => $list('Label name.'),
                'fix_version' => $list('Fix version name, "none" (no fix version) or "unreleased" (any unreleased one).'),
                'affects_version' => $list('Affects version name, "none" (no affects version) or "unreleased" (any unreleased one).'),
                'assignee' => $list('Member email, "me" or "unassigned".'),
                'reporter' => $list('Member email or "me".'),
                'watcher' => $list('Member email or "me".'),
                'mentioned' => $list('Member email or "me": mentioned in the description or a comment.'),
                'group' => $list('Group name or handle ("@qa": that handle only): the issue\'s team is that group, or its assignee is in it.'),
                'created' => $range('Created between.'),
                'updated' => $range('Last updated between.'),
                'resolved' => $range('Resolved between.'),
                'due' => $range('Due between.'),
                'start' => $range('Starts between.'),
                'overdue' => $bool('true: open and due before today; false: the rest.'),
                'sprint' => $list('"current" (the active sprint), "open" (planned or active), "backlog", or a sprint name.'),
                'parent' => $list('Parent issue key: its direct child issues, in any project you can see.'),
                'epic' => $list('Epic key: its issues and their sub-tasks (kept for old filters).'),
                'estimate' => [
                    'type' => 'object', 'additionalProperties' => false, 'description' => 'Estimate {min, max}, inclusive, in each issue\'s project unit (story points or hours).',
                    'properties' => ['min' => ['type' => 'number', 'minimum' => 0], 'max' => ['type' => 'number', 'minimum' => 0]],
                ],
                'custom_fields' => [
                    'type' => 'object',
                    'description' => 'Custom fields, by field key (or name), e.g. {"severity": ["S1", "S2"], "reviewer": "me", "approved": true}. Select and multi-select: option names (any of them) or "none" (no value); user: emails, "me" or "none"; date: {from, to} as the date filters take; number: {min, max}; checkbox: true or false (false: not ticked). Text and URL fields aren\'t filters. An unknown or archived field matches nothing.',
                    'additionalProperties' => ['anyOf' => [
                        ['type' => 'string'], ['type' => 'boolean'], ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => self::MAX_VALUES],
                        ['type' => 'object', 'additionalProperties' => false, 'properties' => ['from' => ['type' => 'string'], 'to' => ['type' => 'string']]],
                        ['type' => 'object', 'additionalProperties' => false, 'properties' => ['min' => ['type' => 'number'], 'max' => ['type' => 'number']]],
                    ]],
                ],
                'blocked' => $bool('true: has an unresolved blocker you can see; false: hasn\'t.'),
                'blocked_by' => $list('Issue key: the issues it blocks.'),
                'predecessors_open' => $bool('true: follows an issue you can see that isn\'t resolved; false: doesn\'t.'),
                'linked_to' => $list('Issue key: issues linked to it either way, any link type.'),
                'q' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Text in the title, description or comments (words match as prefixes), or an issue key like WEB-12.'],
                'changed_by_agent' => $bool('true: an agent changed it at least once; false: never.'),
                'via' => $list('Changed at least once via.', self::VIA),
                'by_agent' => $list('Agent name: changed at least once by that agent.'),
                'has_attachments' => $bool('true: has at least one file attached (deleted ones don\'t count); false: none.'),
                'has_open_pr' => $bool('true: has an open or draft GitHub pull request linked; false: none.'),
                'pr_merged' => $bool('true: has a merged GitHub pull request linked; false: none.'),
                'has_branch' => $bool('true: has a GitHub branch linked; false: none.'),
                'cleared' => $bool('true: Done issues cleared from their project\'s board (before the latest completed sprint, or done_clear_days ago with sprints off); false: the rest.'),
            ],
        ];
    }

    /**
     * What the filter bar offers, from the projects $viewer can see only ($project: just that one, already authorized).
     * `projects` is for the lists that span projects. Each list holds at most OPTION_LIMIT values.
     * shortcut: agents come from activity on those projects (a scan of issue activity), cache or index it if that gets slow.
     */
    public function options(User $viewer, ?Project $project = null, ?array $only = null): array
    {
        $ids = $project ? [$project->id] : $viewer->accessibleProjects()->active()->select('projects.id');
        $limit = self::OPTION_LIMIT;
        $workspaceId = fn () => $project?->workspace_id ?? app(CurrentWorkspace::class)->id() ?? 0;

        // Each list is computed only when asked for ($only names the keys; the reports page needs four of them).
        $lists = [
            'projects' => fn () => $project ? [] : Project::whereIn('id', $ids)->orderBy('key')->limit($limit)->pluck('key')->all(),
            // 9-R13: the workspace's type names, in level order.
            'types' => fn () => IssueType::where('workspace_id', $workspaceId())->orderByDesc('level')->orderBy('id')->limit($limit)->pluck('name')->all(),
            'priorities' => fn () => IssuePriority::values(),
            'categories' => fn () => StatusCategory::values(),
            'resolutions' => fn () => Resolution::values(),
            'via' => fn () => self::VIA,
            'statuses' => fn () => Status::whereIn('id', DB::table('column_statuses')->join('columns', 'columns.id', '=', 'column_statuses.column_id')
                ->whereIn('columns.project_id', $ids)->select('column_statuses.status_id'))->orderBy('name')->limit($limit)->pluck('name')->all(),
            // Archived versions stay out of the choices; their names still filter.
            'versions' => fn () => Version::whereIn('project_id', $ids)->where('status', '!=', VersionStatus::Archived->value)->distinct()->orderBy('name')->limit($limit)->pluck('name')->all(),
            // Only the bulk edit's Remove pickers offer these: an issue keeps an archived version until someone takes it off.
            'archived_versions' => fn () => Version::whereIn('project_id', $ids)->where('status', VersionStatus::Archived->value)->distinct()->orderBy('name')->limit($limit)->pluck('name')->all(),
            'labels' => fn () => Label::whereIn('project_id', $ids)->distinct()->orderBy('name')->limit($limit)->pluck('name')->all(),
            'sprints' => fn () => Sprint::whereIn('project_id', $ids)->where('state', '!=', SprintState::Completed)->distinct()->orderBy('name')->limit($limit)->pluck('name')->all(),
            'members' => fn () => User::whereIn('id', DB::table('project_user')->whereIn('project_id', $ids)->select('user_id'))->orderBy('name')->limit($limit)->get(['name', 'email'])
                ->map(fn ($u) => ['name' => $u->name, 'email' => $u->email])->all(),
            'groups' => fn () => Group::where('workspace_id', $workspaceId())->orderBy('name')->limit($limit)->pluck('name')->unique()->values()->all(),
            // 11-R14: definitions only (users come from `members`), live fields on at least one type.
            'custom_fields' => fn () => $this->liveFields($workspaceId(), fn (FieldType $t) => $t->filterable())
                ->map(fn (CustomField $f) => ['key' => $f->key, 'name' => $f->name, 'type' => $f->type->value, 'options' => collect($f->options ?? [])->pluck('name')->all()])->values()->all(),
            'agents' => fn () => Agent::whereIn('id', Activity::whereIn('issue_id', Issue::whereIn('project_id', $ids)->select('id'))->whereNotNull('agent_id')->select('agent_id'))
                ->with('owner:id,name')->orderBy('name')->limit($limit)->get()->map(fn ($a) => ['value' => $a->name, 'label' => $a->name.' · '.explode(' ', $a->owner->name)[0].'’s agent'])->all(),
        ];

        return collect($lists)->only($only ?? array_keys($lists))->map(fn (Closure $list) => $list())->all();
    }

    /** List fields => the forms they take (for the 422 message), or their allowed values. */
    private static function lists(): array
    {
        $person = 'an email or me';
        $key = 'an issue key like WEB-12';

        return [
            'project' => 'a project key', 'type' => 'a type name or key', 'status' => 'a status name', 'category' => StatusCategory::values(),
            'resolution' => Resolution::values(), 'priority' => IssuePriority::values(), 'label' => 'a label name',
            'fix_version' => 'a version name, none or unreleased', 'affects_version' => 'a version name, none or unreleased',
            'assignee' => 'an email, me or unassigned', 'reporter' => $person, 'watcher' => $person, 'mentioned' => $person, 'group' => 'a group name, handle or @handle',
            'sprint' => 'current, open, backlog or a sprint name', 'parent' => $key, 'epic' => $key, 'blocked_by' => $key, 'linked_to' => $key,
            'via' => self::VIA, 'by_agent' => 'an agent name',
        ];
    }

    /** Review Focus 3: why $value isn't a valid $field filter (naming the forms it takes), or null. */
    public static function error(string $field, mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($forms = self::lists()[$field] ?? null) {
            $values = is_array($value) ? $value : [$value];
            $shaped = array_is_list($values) && count($values) <= self::MAX_VALUES
                && collect($values)->every(fn ($v) => $v === null || (is_string($v) && mb_strlen($v) <= 255));
            if (is_array($forms)) {
                return $shaped && collect($values)->every(fn ($v) => $v === null || $v === '' || in_array($v, $forms, true))
                    ? null : "The {$field} filter must be one of: ".implode(', ', $forms).'.';
            }

            return $shaped ? null : "The {$field} filter takes {$forms}, or a list of up to ".self::MAX_VALUES.' of them.';
        }
        if (isset(self::DATES[$field])) {
            return self::bounds($value, ['from', 'to'], fn ($v) => is_string($v) && self::date($v) !== null)
                ? null : "The {$field} filter takes {from, to} with dates as YYYY-MM-DD or relative days like today, -7d, +3d or -2w.";
        }
        if ($field === 'estimate') {
            return self::bounds($value, ['min', 'max'], fn ($v) => is_numeric($v) && $v >= 0)
                ? null : 'The estimate filter takes {min, max} with numbers of 0 or more.';
        }
        if (in_array($field, [...self::BOOLEANS, 'watching'], true)) {
            return self::bool($value) === null ? "The {$field} filter must be true or false." : null;
        }
        if ($field === 'q') {
            return is_string($value) && mb_strlen($value) <= 100 ? null : 'The q filter takes text of up to 100 characters.';
        }
        if ($field === 'custom_fields') {
            return self::fieldsShaped($value) ? null : 'The custom_fields filter takes {field key: value}: option names, emails, me or none for select, multi-select and user fields; {from, to} for dates; {min, max} for numbers; true or false for checkboxes.';
        }

        return null;
    }

    /** {key: value} where each value is text, a boolean, a list of text, or {from, to} / {min, max}; checked before any lookup. */
    private static function fieldsShaped(mixed $value): bool
    {
        $text = fn ($v) => is_string($v) && mb_strlen($v) <= 255;
        $scalar = fn ($v) => $v === null || is_bool($v) || is_int($v) || is_float($v) || $text($v);

        return is_array($value) && ($value === [] || ! array_is_list($value)) && count($value) <= 50
            && collect($value)->every(fn ($v, $k) => mb_strlen((string) $k) <= 40 && match (true) {
                ! is_array($v) => $scalar($v),
                array_is_list($v) => count($v) <= self::MAX_VALUES && collect($v)->every(fn ($x) => $x === null || $text($x)),
                default => ! array_diff_key($v, array_flip(['from', 'to', 'min', 'max'])) && collect($v)->every(fn ($b) => $scalar($b) && ! is_bool($b)),
            });
    }

    /**
     * 11-R14: the canonical custom_fields filter, by key in key order. A field this workspace doesn't have (or has archived)
     * is kept as written and matches nothing (4-R4); a field's own value in the wrong form, or a text or URL field, is an
     * error under `custom_fields.<key>` naming the forms it takes.
     */
    private function customFields(array $input, array &$errors): array
    {
        $fields = CustomField::where('workspace_id', app(CurrentWorkspace::class)->id() ?? 0)->get();
        // Key first (keys are fixed, 11-R2), then name, then key in any case: CustomFieldService's one order.
        $found = app(CustomFieldService::class)->resolveMany($fields, array_map('strval', array_keys($input)));
        $out = [];
        foreach (array_values($input) as $i => $value) {
            $ref = trim((string) array_keys($input)[$i]);
            $field = $found[$i];
            if ($value === null || $value === '' || $value === []) {
                continue;
            }
            if (! $field || $field->archived_at) {
                $kept = is_array($value) ? array_map(fn ($v) => is_string($v) ? trim($v) : $v, $value) : (is_string($value) ? trim($value) : $value);
                // Empty after trimming is dropped, as a live field's is (a false checkbox stays).
                array_filter((array) $kept, fn ($v) => $v !== null && $v !== '') && $out[$field->key ?? $ref] = $kept;

                continue;
            }
            try {
                // Empty after trimming ([""], {from: ""}) is dropped, as the built-in fields drop it; false (a checkbox) stays.
                if (($canonical = $this->fieldValue($field, $value)) !== []) {
                    $out[$field->key] = $canonical;
                }
            } catch (\UnexpectedValueException $e) {
                $errors["custom_fields.{$field->key}"] = $e->getMessage();
            }
        }
        ksort($out);

        return $out;
    }

    /** One field's filter value in canonical form; throws with the forms it takes. */
    private function fieldValue(CustomField $field, mixed $value): mixed
    {
        $fail = fn (string $message) => throw new \UnexpectedValueException($message);
        $list = fn () => is_array($value) && array_is_list($value) ? $value : (is_string($value) ? [$value] : null);
        $range = fn (array $keys, Closure $valid) => is_array($value) && ! array_is_list($value) && self::bounds($value, $keys, $valid);

        return match ($field->type) {
            FieldType::Select, FieldType::MultiSelect => collect($list() ?? $fail("{$field->name} takes option names or none. Options: ".collect($field->options)->pluck('name')->implode(', ').'.'))
                // Lowercase none is the keyword; another case of it is an option of that name when the field has one.
                // No option is named exactly "none" (CustomFieldService::options; older ones were renamed to None).
                ->map(fn ($v) => ($v = trim((string) $v)) === 'none' || (strtolower($v) === 'none' && ! $field->option($v)) ? 'none' : ($field->option($v)['name'] ?? $v))
                ->filter(fn ($v) => $v !== '')->unique()->values()->all(),
            FieldType::User => collect($list() ?? $fail("{$field->name} takes emails, me or none."))->map(fn ($v) => strtolower(trim((string) $v)))->filter(fn ($v) => $v !== '')->unique()->values()->all(),
            FieldType::Date => $range(['from', 'to'], fn ($v) => is_string($v) && self::date($v) !== null)
                ? collect($value)->filter(fn ($v) => $v !== null && $v !== '')->map(fn ($v) => strtolower(trim($v)))->all()
                : $fail("{$field->name} takes {from, to} with dates as YYYY-MM-DD or relative days like today, -7d, +3d or -2w."),
            FieldType::Number => $range(['min', 'max'], fn ($v) => CustomFieldService::number($v) !== null)
                ? collect($value)->filter(fn ($v) => $v !== null && $v !== '')->map(fn ($v) => CustomFieldService::number($v) + 0)->all()
                : $fail("{$field->name} takes {min, max} with numbers."),
            FieldType::Checkbox => self::bool($value) ?? $fail("{$field->name} takes true or false."),
            default => $fail(self::notFilterable($field)),
        };
    }

    public static function notFilterable(CustomField $field): string
    {
        return "{$field->name} can't be a filter: it's a {$field->type->label()} field. Filters take select, multi-select, user, date, number and checkbox fields.";
    }

    /**
     * 11-R14: issues with a value counts only where the field is on the issue's type (what the issue shows); `none` and
     * false are the rest of the issues whose type has it (CR1). Fields by key in the current workspace, live only: anything else matches nothing.
     */
    private function applyFields(Builder $query, array $filter, User $viewer): void
    {
        $fields = CustomField::where('workspace_id', app(CurrentWorkspace::class)->id() ?? 0)->live()->whereIn('key', array_keys($filter))->get()->keyBy('key');
        foreach ($filter as $key => $value) {
            $field = $fields->get($key);
            if (! $field || ! $field->type->filterable()) {
                $query->whereRaw('1 = 0');

                continue;
            }
            $rows = fn (?Closure $where = null) => DB::table('issue_field_values')->where('custom_field_id', $field->id)->when($where, $where)->select('issue_id');
            $onType = DB::table('issue_type_fields')->where('custom_field_id', $field->id)->select('issue_type_id');
            $has = fn (?Closure $where = null) => fn ($w) => $w->whereIn('issues.id', $rows($where))->whereIn('issues.issue_type_id', $onType);
            $empty = fn ($w) => $w->whereIn('issues.issue_type_id', $onType)->whereNotIn('issues.id', $rows());
            $anyOf = fn (?Closure $values, bool $none) => $query->where(fn ($w) => $w->whereRaw('1 = 0')
                ->when($values !== null, fn ($w) => $w->orWhere($has($values)))->when($none, fn ($w) => $w->orWhere($empty)));
            $none = is_array($value) && in_array('none', $value, true);

            match ($field->type) {
                FieldType::Select, FieldType::MultiSelect => $anyOf(
                    ($ids = collect($value)->reject(fn ($v) => $v === 'none')->map(fn ($v) => $field->option($v)['id'] ?? null)->filter()->values()->all())
                        ? fn ($r) => $r->whereIn('value_number', $ids) : null,
                    $none,
                ),
                FieldType::User => $anyOf(array_diff($value, ['none']) ? fn ($r) => $r->whereIn('value_user_id', $this->userIds(array_values(array_diff($value, ['none'])), $viewer)) : null, $none),
                FieldType::Date => $query->where($has(fn ($r) => $r
                    ->when($value['from'] ?? null, fn ($r, $from) => $r->where('value_date', '>=', self::date($from)->toDateString()))
                    ->when($value['to'] ?? null, fn ($r, $to) => $r->where('value_date', '<=', self::date($to)->toDateString())))),
                FieldType::Number => $query->where($has(fn ($r) => $r
                    ->when(isset($value['min']), fn ($r) => $r->where('value_number', '>=', $value['min']))
                    ->when(isset($value['max']), fn ($r) => $r->where('value_number', '<=', $value['max'])))),
                FieldType::Checkbox => $value ? $query->where($has()) : $query->where($empty),
            };
        }
    }

    /**
     * 11-R14: a `field.<key>` sort's field: live, on at least one type, of a sortable kind.
     *
     * @throws ValidationException under `sort`, naming the sortable keys
     */
    public function sortField(string $key): CustomField
    {
        $workspaceId = app(CurrentWorkspace::class)->id() ?? 0;
        // The list request checks the sort, then the query builds it: one lookup per web/REST request. Not kept across
        // requests (a stdio MCP process has no route), so a renamed or archived field is always seen.
        $request = request();
        $memo = "sort_field:{$workspaceId}:".strtolower(trim($key));
        $field = $request->route() && $request->attributes->has($memo)
            ? $request->attributes->get($memo)
            : CustomField::where('workspace_id', $workspaceId)->live()->where('key', strtolower(trim($key)))->first();
        $request->route() && $request->attributes->set($memo, $field);
        if ($field && ! $field->type->sortable()) {
            throw ValidationException::withMessages(['sort' => "{$field->name} can't be sorted: it's a {$field->type->label()} field. Sorts take select, user, date, number and checkbox fields."]);
        }

        return $field ?? throw ValidationException::withMessages(['sort' => "No field \"{$key}\" to sort by. Sortable fields: "
            .($this->liveFields($workspaceId, fn (FieldType $t) => $t->sortable())->pluck('key')->implode(', ') ?: 'none').'.']);
    }

    /** The workspace's live fields of the kinds $kinds accepts that are on at least one type, in id order. */
    private function liveFields(int $workspaceId, Closure $kinds): Collection
    {
        return CustomField::where('workspace_id', $workspaceId)->live()->whereExists(fn ($q) => $q->from('issue_type_fields')->whereColumn('custom_field_id', 'custom_fields.id'))
            ->orderBy('id')->get()->filter(fn (CustomField $f) => $kinds($f->type))->values();
    }

    /** {a?, b?} with only those keys, each empty or passing $valid. */
    private static function bounds(mixed $value, array $keys, Closure $valid): bool
    {
        return is_array($value) && ! array_diff_key($value, array_flip($keys))
            && collect($value)->every(fn ($v) => $v === null || $v === '' || $valid($v));
    }

    private function canonical(string $field, mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (isset(self::lists()[$field])) {
            $values = collect(is_array($value) ? $value : [$value])->map(fn ($v) => trim((string) $v))->filter(fn ($v) => $v !== '')
                ->map(fn ($v) => match (true) {
                    in_array($field, ['project', 'parent', 'epic', 'blocked_by', 'linked_to'], true) => strtoupper($v),
                    // "@qa" stays a handle (apply() matches it to handles only), in one case.
                    $field === 'group' && str_starts_with($v, '@') => strtolower($v),
                    in_array(strtolower($v), ['me', 'unassigned'], true) && in_array($field, ['assignee', 'reporter', 'watcher', 'mentioned'], true) => strtolower($v),
                    // shortcut: a version literally named none or unreleased can't be picked by name, add a by-id form if one turns up.
                    in_array($field, ['fix_version', 'affects_version'], true) && in_array(strtolower($v), ['none', 'unreleased'], true) => strtolower($v),
                    // shortcut: a sprint literally named open, current or backlog can't be picked by name, add a by-id form if one turns up.
                    $field === 'sprint' && in_array(strtolower($v), ['current', 'open', 'backlog', 'active'], true) => strtolower($v) === 'active' ? 'current' : strtolower($v),
                    default => $v,
                });

            return $values->unique()->values()->all();
        }
        if (isset(self::DATES[$field]) || $field === 'estimate') {
            $keys = $field === 'estimate' ? ['min', 'max'] : ['from', 'to'];

            return collect($keys)->mapWithKeys(fn ($k) => [$k => $value[$k] ?? null])->filter(fn ($v) => $v !== null && $v !== '')
                ->map(fn ($v) => $field === 'estimate' ? $v + 0 : strtolower(trim($v)))->all();
        }
        if ($field === 'q') {
            return ($text = trim($value)) === '' ? null : $text;
        }

        return self::bool($value);
    }

    private static function bool(mixed $value): ?bool
    {
        return match (true) {
            in_array($value, [true, 1, '1', 'true'], true) => true,
            in_array($value, [false, 0, '0', 'false'], true) => false,
            default => null,
        };
    }

    /** "2026-11-01", "today", "-7d", "+3d", "-2w" as a UTC day; null when it's none of those. */
    private static function date(string $value): ?CarbonImmutable
    {
        $value = strtolower(trim($value));
        if ($value === 'today') {
            return CarbonImmutable::today();
        }
        if (preg_match('/^([+-])(\d{1,4})([dw])$/', $value, $m)) {
            return CarbonImmutable::today()->addDays(($m[1] === '-' ? -1 : 1) * (int) $m[2] * ($m[3] === 'w' ? 7 : 1));
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return CarbonImmutable::createFromFormat('!Y-m-d', $value);
        }

        return null;
    }

    /** 8-R7: names, `none` (no version) and `unreleased` (any unreleased version). An archived version still matches by name. */
    private function versions(Builder $query, string $relation, array $values): Builder
    {
        return $query->where(fn ($w) => $w
            ->when(in_array('none', $values, true), fn ($w) => $w->orDoesntHave($relation))
            ->when(in_array('unreleased', $values, true), fn ($w) => $w->orWhereHas($relation, fn ($v) => $v->where('versions.status', VersionStatus::Unreleased)))
            ->when(array_diff($values, ['none', 'unreleased']), fn ($w, $names) => $w->orWhereHas($relation, fn ($v) => $v->whereIn('versions.name', $names))));
    }

    /** Ids of the users named by email, plus $viewer for "me". */
    private function userIds(array $values, User $viewer): Builder
    {
        return User::select('id')->where(fn ($u) => $u->whereIn('email', $values)
            ->when(in_array('me', $values, true), fn ($u) => $u->orWhere('id', $viewer->id)));
    }

    /** Ids of the live issues with these keys that $viewer can see; unknown and hidden keys match nothing. */
    private function keyed(array $keys, User $viewer): Builder
    {
        $parsed = collect($keys)->map(fn ($k) => preg_match(self::KEY, $k, $m) ? [strtoupper($m[1]), (int) $m[2]] : null)->filter();

        return Issue::visibleTo($viewer)->select('issues.id')->where(fn ($w) => $parsed->isEmpty()
            ? $w->whereRaw('1 = 0')
            : $parsed->each(fn ($k) => $w->orWhere(fn ($o) => $o->where('issues.number', $k[1])->whereIn('issues.project_id', Project::where('key', $k[0])->select('id')))));
    }

    /** 4-R6: an issue key matches that issue only (as before step 4); other text: title LIKE, OR full-text in title/description or a live comment. */
    private function search(Builder $query, string $text): Builder
    {
        if (preg_match(self::KEY, $text, $m)) {
            return $query->where('issues.number', $m[2])->whereIn('issues.project_id', Project::where('key', strtoupper($m[1]))->select('id'));
        }
        $terms = self::terms($text);

        return $query->where(fn ($w) => $w
            ->orWhere('issues.title', 'like', '%'.addcslashes($text, '%_\\').'%')
            ->when($terms !== '', fn ($w) => $w
                ->orWhereRaw('MATCH(issues.title, issues.description) AGAINST (? IN BOOLEAN MODE)', [$terms])
                ->orWhereIn('issues.id', Comment::whereRaw('MATCH(body) AGAINST (? IN BOOLEAN MODE)', [$terms])->select('issue_id'))));
    }

    /** BOOLEAN MODE terms: operators stripped, then every word MATCH indexes (token size and stopwords from the database) required as a prefix ("+word*"). None for a key. */
    private static function terms(string $text): string
    {
        if (preg_match(self::KEY, $text)) {
            return '';
        }
        $words = preg_split('/\s+/u', preg_replace('/[+\-<>()~*"@]+/', ' ', $text), -1, PREG_SPLIT_NO_EMPTY);
        [$stopwords, $min, $max] = self::fullText();

        return collect($words)->filter(fn ($w) => preg_match('/[\p{L}\p{N}]/u', $w) && mb_strlen($w) >= $min && mb_strlen($w) <= $max && ! isset($stopwords[mb_strtolower($w)]))
            ->map(fn ($w) => "+{$w}*")->implode(' ');
    }

    /** Off: none; else the user's table, the server's table ("db/table", column `value`), or InnoDB's built-in list. */
    private static function fullText(): array
    {
        if (self::$fullText === null) {
            $config = DB::selectOne('SELECT @@innodb_ft_enable_stopword AS enabled, @@innodb_ft_user_stopword_table AS user_table,
                @@innodb_ft_server_stopword_table AS server_table, @@innodb_ft_min_token_size AS min, @@innodb_ft_max_token_size AS max');
            $table = $config->user_table ?: $config->server_table;
            $default = fn () => DB::table('information_schema.INNODB_FT_DEFAULT_STOPWORD')->pluck('value');
            try {
                $words = ! $config->enabled ? collect() : ($table ? DB::table(str_replace('/', '.', $table))->pluck('value') : $default());
            } catch (QueryException $e) {
                // A configured table that's gone or unreadable must not fail every search.
                report($e);
                $words = $default();
            }
            self::$fullText = [$words->mapWithKeys(fn ($w) => [mb_strtolower($w) => true])->all(), (int) $config->min, (int) $config->max];
        }

        return self::$fullText;
    }
}
