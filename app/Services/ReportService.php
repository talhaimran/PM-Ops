<?php

namespace App\Services;

use App\Enums\SprintState;
use App\Enums\StatusCategory;
use App\Models\EstimateHistory;
use App\Models\Issue;
use App\Models\IssueScopeEvent;
use App\Models\IssueStatusHistory;
use App\Models\Project;
use App\Models\Sprint;
use App\Models\SprintScopeEvent;
use App\Models\Status;
use App\Models\User;
use App\Models\Workspace;
use App\Support\HistoryWindow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Spec 7.13, 10-R5: the one reader of report history. Numbers come from the history tables (never activity), only for
 * issues the viewer can see (Issue::visibleTo, soft-deleted left out), with `from` clipped by HistoryWindow. Each report
 * reads every history table it needs once for all its issues and works the rest out in PHP, so its query count is fixed.
 * `series` drives the chart, `rows` the table and CSV. Instants are UTC.
 * shortcut: UTC days, switch to the viewer's timezone when users get one.
 */
class ReportService
{
    public const REPORTS = ['burndown', 'sprint', 'velocity', 'burnup', 'cumulative_flow', 'cycle_time'];

    /** 10-R6: what a project with sprints off gets, Kanban reports first. */
    private const KANBAN = ['burnup', 'cumulative_flow', 'cycle_time'];

    /** 10-R5: the FilterService fields a report takes (`labels` is read as `label`). */
    public const FILTERS = ['assignee', 'type', 'priority', 'label'];

    public const VELOCITY_SPRINTS = 8;

    /** The longest burnup, cumulative flow or cycle time range. */
    public const MAX_DAYS = 731;

    /** Issues without a value in the project's unit at an instant they were counted, by id (meta.unestimated). */
    private array $unestimated = [];

    /** Issues counted with no status history at all (10-R4: current status from creation; meta.approximate), by id. */
    private array $approximate = [];

    /** last()'s position per list ("s12" status, "e12" estimate, "m…:12" membership): [index, last t asked]. */
    private array $cursors = [];

    public function __construct(private FilterService $filters, private SprintService $sprints, private VersionService $versions, private IssueService $issues) {}

    /** @return list<string> 10-R6: the reports $project offers, in menu order */
    public function availableFor(Project $project): array
    {
        return $project->sprints_enabled ? self::REPORTS : self::KANBAN;
    }

    /**
     * @param  array{sprint?: string, version?: string, epic?: string, from?: string, to?: string, measure?: string, assignee?: mixed, type?: mixed, priority?: mixed, label?: mixed, labels?: mixed}  $params
     * @return array{report: string, unit: string, measure: string, from: ?string, to: string, series: list<array>, rows: list<array>, meta: array}
     */
    public function report(Project $project, User $viewer, string $report, array $params): array
    {
        if (! in_array($report, self::REPORTS, true)) {
            throw ValidationException::withMessages(['report' => "Report \"{$report}\" was not found. Reports for {$project->key}: ".implode(', ', $this->availableFor($project)).'.'])->status(404);
        }
        if (! in_array($report, $this->availableFor($project), true)) {
            throw ValidationException::withMessages(['report' => "{$project->key} has sprints turned off."]);
        }
        $this->unestimated = $this->approximate = $this->cursors = [];
        $params['label'] ??= $params['labels'] ?? null;
        // Issue counts per status and per day read most naturally; the rest sum estimates.
        $measure = $report === 'cycle_time' ? 'count' : ($params['measure'] ?? ($report === 'cumulative_flow' ? 'count' : 'estimate'));
        $workspace = $project->loadMissing('workspace')->workspace;

        [$from, $to, $limited, $series, $rows, $meta] = match ($report) {
            'burndown', 'sprint' => $this->sprintReport($report, $project, $viewer, $params, $measure, $workspace),
            'velocity' => $this->velocity($project, $viewer, $params, $measure, $workspace),
            'burnup' => $this->burnup($project, $viewer, $params, $measure, $workspace),
            'cumulative_flow' => $this->cumulativeFlow($project, $viewer, $params, $measure, $workspace),
            'cycle_time' => $this->cycleTime($project, $viewer, $params, $workspace),
        };

        return [
            'report' => $report, 'unit' => $project->estimate_unit, 'measure' => $measure,
            'from' => $from?->toIso8601String(), 'to' => $to->toIso8601String(),
            'series' => $series, 'rows' => $rows,
            'meta' => ['unestimated' => count($this->unestimated), 'approximate' => count($this->approximate), ...$meta, 'history_limited' => $limited],
        ];
    }

    /** Burndown and the sprint report: one sprint's scope events, statuses and estimates. */
    private function sprintReport(string $report, Project $project, User $viewer, array $params, string $measure, Workspace $workspace): array
    {
        $sprint = $this->sprint($project, $params);
        $started = CarbonImmutable::parse($sprint->started_at);
        $completed = $sprint->completed_at ? CarbonImmutable::parse($sprint->completed_at) : null;
        // A `from` before the sprint is the sprint's start: only a window after it limits the report.
        if (isset($params['from']) && CarbonImmutable::parse($params['from'], 'UTC')->lt($started)) {
            unset($params['from']);
        }
        [$from, $to, $limited] = $this->range($params, $started, $completed ?? CarbonImmutable::now(), $workspace, max: $completed ?? CarbonImmutable::now());

        $events = SprintScopeEvent::where('sprint_id', $sprint->id)->orderBy('created_at')->orderBy('id')->toBase()->get(['issue_id', 'event', 'created_at']);
        $issues = $this->load($this->query($project, $viewer, $params)->whereIn('issues.id', SprintScopeEvent::where('sprint_id', $sprint->id)->select('issue_id')), $project);
        $ev = $this->byIssue($events, fn ($e) => [$this->ts($e->created_at), $e->event]);
        $end = $completed?->getTimestamp();
        $members = $this->withoutCompletionMoves($ev, $end);
        $inScope = fn (array $h, int $t) => $this->member($members[$h['id']] ?? [], $t, "m{$h['id']}");

        if ($report === 'burndown') {
            return $this->burndown($sprint, $issues, $inScope, $from, $to, $limited, $measure);
        }

        $rows = [];
        $endTs = $end ?? $to->getTimestamp();
        if ($from->getTimestamp() <= $endTs && $endTs <= $to->getTimestamp()) {
            foreach (['completed' => true, 'not_completed' => false] as $group => $done) {
                foreach ($issues as $h) {
                    if ($inScope($h, $endTs) && $this->completed($h, $endTs) === $done) {
                        $rows[] = $this->issueRow($h, $group, $endTs, $measure);
                    }
                }
            }
        }
        foreach (['added' => 'joined', 'removed' => 'left'] as $group => $event) {
            foreach ($issues as $h) {
                foreach ($ev[$h['id']] ?? [] as [$ts, $e]) {
                    // The completion's own moves are "not completed", not removed.
                    // (withoutCompletionMoves has the shortcut for sprints completed before step 10.)
                    if ($e === $event && $ts > $started->getTimestamp() && $ts >= $from->getTimestamp() && $ts <= $to->getTimestamp() && ! ($e === 'left' && $ts === $end)) {
                        $rows[] = $this->issueRow($h, $group, $ts, $measure);
                    }
                }
            }
        }
        usort($rows, fn ($a, $b) => [array_search($a['group'], ['completed', 'not_completed', 'added', 'removed']), $a['at'], $a['number']] <=> [array_search($b['group'], ['completed', 'not_completed', 'added', 'removed']), $b['at'], $b['number']]);
        $series = collect(['completed' => 'Completed', 'not_completed' => 'Not completed', 'added' => 'Added after start', 'removed' => 'Removed'])
            ->map(fn ($name, $key) => $this->series($key, $name, [['x' => $name, 'y' => $this->num(collect($rows)->where('group', $key)->sum('value'))]]))->values()->all();

        return [$from, $to, $limited, $series, array_map(fn ($r) => Arr::except($r, ['value', 'number']), $rows), ['sprint' => $sprint->name]];
    }

    private function burndown(Sprint $sprint, Collection $issues, \Closure $inScope, CarbonImmutable $from, CarbonImmutable $to, bool $limited, string $measure): array
    {
        // 10-R7: a window that cuts the sprint's start bases the ideal line on the scope at the window's start (M4).
        $startTs = $limited ? $from->getTimestamp() : CarbonImmutable::parse($sprint->started_at)->getTimestamp();
        $scope = $issues->sum(fn ($h) => $inScope($h, $startTs) ? $this->value($h, $startTs, $measure) : 0);
        $idealEnd = $sprint->end_date ? CarbonImmutable::parse($sprint->end_date->format('Y-m-d'), 'UTC')->endOfDay()->startOfSecond() : $to;
        $span = max(1, $idealEnd->getTimestamp() - $startTs);
        $ideal = fn (int $t) => $this->num(round(max(0, $scope * (1 - ($t - $startTs) / $span)), 1));

        $points = $rows = [];
        foreach ($this->instants($from, $to) as $at) {
            $t = $at->getTimestamp();
            $remaining = $this->num($issues->sum(fn ($h) => $inScope($h, $t) && ! $this->completed($h, $t) ? $this->value($h, $t, $measure) : 0));
            $points[] = ['x' => $at->toIso8601String(), 'y' => $remaining];
            $rows[] = ['at' => $at->toIso8601String(), 'remaining' => $remaining, 'ideal' => $ideal($t)];
        }
        $idealPoints = $points ? [['x' => $from->toIso8601String(), 'y' => $ideal($from->getTimestamp())], ['x' => $idealEnd->toIso8601String(), 'y' => 0]] : [];

        return [$from, $to, $limited, [$this->series('remaining', 'Remaining', $points), $this->series('ideal', 'Ideal', $idealPoints)], $rows, ['sprint' => $sprint->name]];
    }

    /** 10-R5: the last 8 completed sprints in the range; 10-R7: those completed before the window are dropped. */
    private function velocity(Project $project, User $viewer, array $params, string $measure, Workspace $workspace): array
    {
        $to = $this->to($params);
        $from = isset($params['from']) ? CarbonImmutable::parse($params['from'], 'UTC')->startOfDay() : null;
        $sprints = $project->sprints()->where('state', SprintState::Completed)->whereNotNull('started_at')->where('completed_at', '<=', $to)
            ->when($from, fn ($q) => $q->where('completed_at', '>=', $from))
            ->orderByDesc('completed_at')->orderByDesc('id')->limit(self::VELOCITY_SPRINTS)->get()->reverse()->values();
        $start = HistoryWindow::start($workspace);
        if ($start && isset($params['to']) && $to->lt($start)) {
            throw $this->beforeWindow($start);
        }
        $kept = $sprints->reject(fn (Sprint $s) => $start && $s->completed_at->lt($start))->values();
        // 10-R7: a kept sprint that started before the window is committed as of the window's start, and says so.
        $limited = $kept->count() < $sprints->count() || $kept->contains(fn (Sprint $s) => $start && $s->started_at->lt($start));
        if ($start && (! $from || $from->lt($start))) {
            $from = $start;
        }

        $ids = $kept->pluck('id');
        $events = SprintScopeEvent::whereIn('sprint_id', $ids)->orderBy('created_at')->orderBy('id')->toBase()->get(['sprint_id', 'issue_id', 'event', 'created_at']);
        $issues = $this->load($this->query($project, $viewer, $params)->whereIn('issues.id', SprintScopeEvent::whereIn('sprint_id', $ids)->select('issue_id')), $project);
        $rows = [];
        foreach ($kept as $sprint) {
            [$s, $c] = [max($sprint->started_at->getTimestamp(), $start?->getTimestamp() ?? 0), $sprint->completed_at->getTimestamp()];
            $ev = $this->withoutCompletionMoves($this->byIssue($events->where('sprint_id', $sprint->id), fn ($e) => [$this->ts($e->created_at), $e->event]), $c);
            $in = fn (array $h, int $t) => $this->member($ev[$h['id']] ?? [], $t, "m{$sprint->id}:{$h['id']}");
            $rows[] = [
                'sprint' => $sprint->name, 'started_at' => $this->iso($s), 'completed_at' => $sprint->completed_at->toIso8601String(),
                'committed' => $this->num($issues->sum(fn ($h) => $in($h, $s) ? $this->value($h, $s, $measure) : 0)),
                'completed' => $this->num($issues->sum(fn ($h) => $in($h, $c) && $this->completed($h, $c) ? $this->value($h, $c, $measure) : 0)),
            ];
        }
        $series = fn (string $key, string $name) => $this->series($key, $name, array_map(fn ($r) => ['x' => $r['sprint'], 'y' => $r[$key]], $rows));

        return [$from, $to, $limited, [$series('committed', 'Committed'), $series('completed', 'Completed')], $rows, []];
    }

    /** 10-R19: scope = events after an issue's first one; before it, a member since creation if a member today (no events) or its first event is `left`. */
    private function burnup(Project $project, User $viewer, array $params, string $measure, Workspace $workspace): array
    {
        if (isset($params['version'])) {
            $version = $this->versions->resolve($project, $params['version']);
            [$scope, $id, $meta] = ['version', $version->id, ['version' => $version->name]];
            $members = fn (Builder $q) => $q->whereIn('issues.id', DB::table('issue_fix_versions')->where('version_id', $version->id)->select('issue_id'));
        } elseif (isset($params['epic'])) {
            $epic = $this->issues->resolve($viewer, $params['epic']);
            if ($epic->project_id !== $project->id) {
                throw ValidationException::withMessages(['epic' => "{$epic->key} isn't in {$project->key}. Open the burnup from its own project."]);
            }
            if ($epic->issueType->level < 1) {
                throw ValidationException::withMessages(['epic' => "{$epic->key} is a {$epic->issueType->name}. Burnup works for epics and initiatives."]);
            }
            [$scope, $id, $meta] = ['parent', $epic->id, ['epic' => $epic->key]];
            $members = fn (Builder $q) => $q->where('issues.parent_id', $epic->id);
        } else {
            throw ValidationException::withMessages(['version' => 'Name a version or an epic for the burnup.']);
        }
        $empty = null;
        if ($scope === 'version') {
            // The version's own span unless the caller names one: start date, else its first scope event, else creation; to its release date or now.
            $day = fn ($d) => CarbonImmutable::parse($d instanceof \DateTimeInterface ? $d->format('Y-m-d') : substr((string) $d, 0, 10), 'UTC')->startOfDay();
            $today = $day(now());
            $end = isset($version->release_date) ? min($day($version->release_date), $today) : $today;
            $first = IssueScopeEvent::where('scope', 'version')->where('scope_id', $id)->min('created_at');
            $start = $day($version->start_date ?? $first ?? $version->created_at);
            $start = $start->gt($end) ? $end : $start->max($end->subDays(self::MAX_DAYS - 1));
            $window = HistoryWindow::start($workspace);
            // A span wholly before the plan's window is an empty, limited report (as a sprint's is), never an error.
            if (! isset($params['to']) && $window && $end->lt($window)) {
                $empty = $window;
            }
            $params['from'] ??= $start->format('Y-m-d');
            if (! isset($params['to']) && $version->release_date) {
                $params['to'] = $end->format('Y-m-d');
            }
        }
        if ($empty) {
            $first = IssueScopeEvent::orderBy('id')->value('created_at');

            return [$empty, $empty, true, [$this->series('scope', 'Scope', []), $this->series('completed', 'Completed', [])], [], [...$meta, 'approximate_before' => $first ? CarbonImmutable::parse($first, 'UTC')->toIso8601String() : null]];
        }
        [$from, $to, $limited] = $this->range($params, null, CarbonImmutable::now(), $workspace);

        $events = IssueScopeEvent::where('scope', $scope)->where('scope_id', $id)->orderBy('created_at')->orderBy('id')->toBase()->get(['issue_id', 'event', 'created_at']);
        // An Initiative's children may sit in other projects (9-R7): any project the viewer can see.
        $query = $this->query($scope === 'version' ? $project : null, $viewer, $params)
            ->where(fn ($q) => $members($q)->orWhereIn('issues.id', IssueScopeEvent::where('scope', $scope)->where('scope_id', $id)->select('issue_id')));
        $today = (clone $query)->tap($members)->pluck('issues.id')->flip();
        $issues = $this->load($query, $project);
        $ev = $this->byIssue($events, fn ($e) => [$this->ts($e->created_at), $e->event]);
        // 10-R19: scope history starts with the table's first row (about the deploy date; it names no issue).
        $first = IssueScopeEvent::orderBy('id')->value('created_at');

        $member = function (array $h, int $t) use ($ev, $today) {
            if ($t < $h['created']) {
                return false;
            }
            $events = $ev[$h['id']] ?? [];
            if (! $events || $events[0][0] > $t) {
                return $events ? $events[0][1] === 'left' : isset($today[$h['id']]);
            }

            return $this->member($events, $t, "m{$h['id']}");
        };
        $points = ['scope' => [], 'completed' => []];
        $rows = [];
        foreach ($this->instants($from, $to) as $at) {
            $t = $at->getTimestamp();
            $in = $issues->filter(fn ($h) => $member($h, $t));
            $row = ['at' => $at->toIso8601String(), 'scope' => $this->num($in->sum(fn ($h) => $this->value($h, $t, $measure))),
                'completed' => $this->num($in->sum(fn ($h) => $this->completed($h, $t) ? $this->value($h, $t, $measure) : 0))];
            $points['scope'][] = ['x' => $row['at'], 'y' => $row['scope']];
            $points['completed'][] = ['x' => $row['at'], 'y' => $row['completed']];
            $rows[] = $row;
        }
        // shortcut: no scope history before deploy, approximate baseline until then (10-D2); a range that starts after it is exact.
        $firstAt = $first ? CarbonImmutable::parse($first, 'UTC') : null;
        $meta['approximate_before'] = $firstAt && $from->lt($firstAt) ? $firstAt->toIso8601String() : null;

        return [$from, $to, $limited, [$this->series('scope', 'Scope', $points['scope']), $this->series('completed', 'Completed', $points['completed'])], $rows, $meta];
    }

    /** 10-R5: board issues per status at the end of each UTC day; statuses in board column order, then the others by name. */
    private function cumulativeFlow(Project $project, User $viewer, array $params, string $measure, Workspace $workspace): array
    {
        [$from, $to, $limited] = $this->range($params, null, CarbonImmutable::now(), $workspace);
        $issues = $this->load($this->query($project, $viewer, $params)->onBoard(), $project);
        $days = [];
        for ($day = $from->startOfDay(); $day->lte($to); $day = $day->addDay()) {
            $days[$day->format('Y-m-d')] = min($day->endOfDay()->getTimestamp(), $to->getTimestamp());
        }
        $counts = [];
        foreach ($days as $date => $t) {
            foreach ($issues as $h) {
                if ($status = $this->statusAt($h, $t)) {
                    // A deleted status left no id on its history rows, only their category (1-R9).
                    $key = $status[0] ?? "deleted-{$status[1]}";
                    $counts[$key][$date] = ($counts[$key][$date] ?? 0) + $this->value($h, $t, $measure);
                }
            }
        }
        $board = $project->statuses()->get()->unique('id');
        $others = Status::whereIn('id', array_diff(array_filter(array_keys($counts), is_int(...)), $board->pluck('id')->all()))->orderBy('name')->get();
        $statuses = $board->concat($others)->mapWithKeys(fn (Status $s) => [$s->id => [$s->name, $s->category, $s->color]])->all();
        foreach (['to_do' => 'To do', 'in_progress' => 'In progress', 'done' => 'Done'] as $category => $label) {
            if (isset($counts["deleted-{$category}"])) {
                $name = "Deleted status ({$label})";
                // Rows are keyed by name, so a live status called that keeps its own.
                while (in_array($name, array_column($statuses, 0), true)) {
                    $name .= ' *';
                }
                $statuses["deleted-{$category}"] = [$name, StatusCategory::from($category), null];
            }
        }

        $series = $rows = [];
        foreach ($statuses as $key => [$name, $category, $color]) {
            $series[] = [...$this->series((string) $key, $name, array_map(fn ($date) => ['x' => $date, 'y' => $this->num($counts[$key][$date] ?? 0)], array_keys($days)), $color), 'category' => $category->value];
        }
        // Rows are keyed by name next to the day's `date`, so a status called that takes another key.
        $dateKey = 'date';
        while (in_array($dateKey, array_column($statuses, 0), true)) {
            $dateKey .= ' *';
        }
        foreach (array_keys($days) as $date) {
            // `+`, not a spread: a spread renumbers a status called "7".
            $rows[] = ['date' => $date] + collect($statuses)->mapWithKeys(fn (array $s, $key) => [($s[0] === 'date' ? $dateKey : $s[0]) => $this->num($counts[$key][$date] ?? 0)])->all();
        }

        return [$from, $to, $limited, $series, $rows, []];
    }

    /** 10-R5: issues whose final completion falls in the range, from their first In Progress entry; the rest are skipped. */
    private function cycleTime(Project $project, User $viewer, array $params, Workspace $workspace): array
    {
        [$from, $to, $limited] = $this->range($params, null, CarbonImmutable::now(), $workspace);
        $issues = $this->load($this->query($project, $viewer, $params)->onBoard(), $project);
        $start = HistoryWindow::start($workspace)?->getTimestamp();
        $rows = $skipped = [];
        foreach ($issues as $h) {
            $done = $this->completedSince($h, $to->getTimestamp());
            if ($done === null || $done < $from->getTimestamp()) {
                continue;
            }
            $started = collect($h['status'])->first(fn ($r) => $r[2] === 'in_progress' && $r[0] <= $done)[0] ?? null;
            if ($started === null) {
                $skipped[] = $h['issue']->key;

                continue;
            }
            // 10-R7: an In Progress entry before the window counts from the window's start, and says so.
            if ($start && $started < $start) {
                [$started, $limited] = [$start, true];
            }
            $rows[] = ['key' => $h['issue']->key, 'title' => $h['issue']->title, 'started_at' => $this->iso($started), 'completed_at' => $this->iso($done),
                'days' => $this->num(round(($done - $started) / 86400, 1)), 'done_at' => $done];
        }
        usort($rows, fn ($a, $b) => [$a['done_at'], $a['key']] <=> [$b['done_at'], $b['key']]);
        $days = collect($rows)->pluck('days')->sort()->values();
        $p85 = $days->isEmpty() ? null : $this->percentile($days->all(), 0.85);
        $rows = array_map(fn ($r) => [...Arr::except($r, 'done_at'), 'outlier' => $r['days'] > $p85], $rows);
        $meta = [
            'skipped' => $skipped,
            'average_days' => $days->isEmpty() ? null : $this->num(round($days->avg(), 1)),
            'median_days' => $days->isEmpty() ? null : $this->num(round($this->percentile($days->all(), 0.5), 1)),
            'p85_days' => $p85 === null ? null : $this->num(round($p85, 1)),
        ];

        return [$from, $to, $limited, [$this->series('cycle_time', 'Cycle time', array_map(fn ($r) => ['x' => $r['completed_at'], 'y' => $r['days'], 'key' => $r['key']], $rows))], $rows, $meta];
    }

    /** The sprint named in params, else the active one, else the latest completed; it must have started. */
    private function sprint(Project $project, array $params): Sprint
    {
        $sprint = isset($params['sprint']) ? $this->sprints->resolve($project, $params['sprint'])
            : ($project->sprints()->where('state', SprintState::Active)->first() ?? $project->sprints()->where('state', SprintState::Completed)->orderByDesc('completed_at')->orderByDesc('id')->first());
        if (! $sprint?->started_at) {
            throw ValidationException::withMessages(['sprint' => $sprint ? "{$sprint->name} hasn't started yet." : "{$project->key} has no started sprint yet. Start a sprint to see this report."]);
        }

        return $sprint;
    }

    /**
     * `from`/`to` (dates, whole UTC days) or the defaults, `to` never past now (or $max); `from` clipped by the window.
     * At most MAX_DAYS long: a sprint's range keeps its latest MAX_DAYS (limited), any other is refused. With no default, `from` is the 30 days up
     * to `to`. An explicit `to` before the window is refused (M3); a sprint wholly before it is an empty, limited report.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: bool}
     */
    private function range(array $params, ?CarbonImmutable $from, CarbonImmutable $to, Workspace $workspace, ?CarbonImmutable $max = null): array
    {
        $to = isset($params['to']) ? $this->to($params)->min($max ?? CarbonImmutable::now()) : $to;
        $from = isset($params['from']) ? CarbonImmutable::parse($params['from'], 'UTC')->startOfDay() : ($from ?? $to->utc()->startOfDay()->subDays(29));
        [$from, $limited] = HistoryWindow::clip($workspace, $from->utc());
        if ($limited && isset($params['to']) && $to->lt($from)) {
            throw $this->beforeWindow($from);
        }
        // One point per day for every issue: bound the work. A longer sprint shows its latest MAX_DAYS (its end included) and says so.
        if ($to->getTimestamp() - $from->getTimestamp() > self::MAX_DAYS * 86400) {
            if (! $max) {
                throw ValidationException::withMessages(['from' => 'Pick a range of at most '.self::MAX_DAYS.' days.']);
            }
            [$from, $limited] = [$to->subDays(self::MAX_DAYS), true];
        }

        return [$from, $to->utc()->startOfSecond(), $limited];
    }

    /** M3: the same 422 on REST and MCP when `to` asks only for hidden history. */
    private function beforeWindow(CarbonImmutable $start): ValidationException
    {
        return ValidationException::withMessages(['to' => "History before {$start->toDateString()} is hidden on this plan. Pick a to date on or after it."]);
    }

    private function to(array $params): CarbonImmutable
    {
        return isset($params['to']) ? CarbonImmutable::parse($params['to'], 'UTC')->endOfDay()->startOfSecond()->min(CarbonImmutable::now()) : CarbonImmutable::now();
    }

    /** The project's issues (any visible project's when null) $viewer can see, not deleted, narrowed by the report's filter fields. */
    private function query(?Project $project, User $viewer, array $params): Builder
    {
        $query = Issue::visibleTo($viewer)->when($project, fn ($q) => $q->where('issues.project_id', $project->id));

        return $this->filters->apply($query, $this->filters->normalize(Arr::only($params, self::FILTERS), $viewer), $viewer);
    }

    /**
     * The issues with their status rows and estimate rows in $project's unit: three queries (plus eager loads), whatever the count.
     *
     * @return Collection<int, array{id: int, issue: Issue, created: int, status: list<array{0: int, 1: ?int, 2: string, 3: ?string}>, estimate: list<array{0: int, 1: ?float}>}>
     */
    private function load(Builder $query, Project $project): Collection
    {
        // shortcut: every issue and history row of the report is held in memory; page by issue if a report covers tens of thousands.
        $issues = (clone $query)->with(['project', 'status'])->orderBy('issues.id')->get(['issues.*']);
        $ids = (clone $query)->select('issues.id');
        $status = $this->byIssue(IssueStatusHistory::whereIn('issue_id', $ids)->orderBy('created_at')->orderBy('id')->toBase()->get(['issue_id', 'to_status_id', 'to_category', 'resolution', 'created_at']),
            fn ($r) => [$this->ts($r->created_at), $r->to_status_id, $r->to_category, $r->resolution]);
        $unit = $project->estimate_unit === 'hours' ? 'hours' : 'points';
        $estimate = $this->byIssue(EstimateHistory::whereIn('issue_id', $ids)->where('unit', $unit)->orderBy('created_at')->orderBy('id')->toBase()->get(['issue_id', 'to_estimate', 'created_at']),
            fn ($r) => [$this->ts($r->created_at), $r->to_estimate === null ? null : (float) $r->to_estimate]);

        return $issues->map(fn (Issue $i) => ['id' => $i->id, 'issue' => $i, 'created' => $i->created_at->getTimestamp(), 'status' => $status[$i->id] ?? [], 'estimate' => $estimate[$i->id] ?? []])->values();
    }

    /** @return array<int, list<array>> rows grouped by issue_id, in their order, each mapped by $map */
    private function byIssue(iterable $rows, \Closure $map): array
    {
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row->issue_id][] = $map($row);
        }

        return $grouped;
    }

    /** [status id, category, resolution] at $t; null before the issue existed. 10-R4 gaps: first recorded status, or today's when it has none. */
    private function statusAt(array $h, int $t): ?array
    {
        if ($t < $h['created']) {
            return null;
        }
        if (! $h['status']) {
            $this->approximate[$h['id']] = true;

            return [$h['issue']->status_id, $h['issue']->status->category->value, $h['issue']->resolution?->value];
        }

        // Before its first row: the first recorded status (10-R4).
        return array_slice($this->last($h['status'], $t, "s{$h['id']}") ?? $h['status'][0], 1);
    }

    /** Spec 7.13: only resolution Done counts as completed. */
    private function completed(array $h, int $t): bool
    {
        $status = $this->statusAt($h, $t);

        return $status !== null && $status[1] === 'done' && $status[2] === 'done';
    }

    /** When the issue's final completion (as of $t) began, or null when it isn't completed at $t. */
    private function completedSince(array $h, int $t): ?int
    {
        if (! $h['status']) {
            return $this->completed($h, $t) ? ($h['issue']->resolved_at ?? $h['issue']->created_at)->getTimestamp() : null;
        }
        $since = null;
        foreach ($h['status'] as [$ts, , $category, $resolution]) {
            if ($ts > $t) {
                break;
            }
            $since = $category === 'done' && $resolution === 'done' ? ($since ?? $ts) : null;
        }

        return $since;
    }

    /** The estimate at $t in the project's unit (1 when counting); an unestimated issue counts 0 and is noted. */
    private function value(array $h, int $t, string $measure): float
    {
        if ($measure === 'count') {
            return 1;
        }
        $estimate = $this->last($h['estimate'], $t, "e{$h['id']}")[1] ?? null;
        if ($estimate === null) {
            $this->unestimated[$h['id']] = true;
        }

        return $estimate ?? 0;
    }

    /** In scope at $t when the last event at or before it is `joined`. */
    private function member(array $events, int $t, string $key): bool
    {
        return ($this->last($events, $t, $key)[1] ?? null) === 'joined';
    }

    /** The scope lists without the `left` rows a completion at $end wrote: those issues were still in the sprint when it ended. */
    private function withoutCompletionMoves(array $ev, ?int $end): array
    {
        // shortcut: sprints completed before step 10 have no completed_at-first ordering, so their completion moves can show as removed; upgrade if old sprint reports matter
        return $end === null ? $ev : array_map(fn ($rows) => array_values(array_filter($rows, fn ($r) => ! ($r[1] === 'left' && $r[0] === $end))), $ev);
    }

    /**
     * The last of $rows (sorted by time) at or before $t, or null. The cursor under $key remembers where the previous lookup
     * ended, so a sweep forward in time walks each list once: a report costs O(days + rows) per issue, not days × rows.
     */
    private function last(array $rows, int $t, string $key): ?array
    {
        [$i, $previous] = $this->cursors[$key] ?? [-1, PHP_INT_MIN];
        if ($t < $previous) {
            $i = -1;
        }
        $n = count($rows);
        while ($i + 1 < $n && $rows[$i + 1][0] <= $t) {
            $i++;
        }
        $this->cursors[$key] = [$i, $t];

        return $i >= 0 ? $rows[$i] : null;
    }

    private function issueRow(array $h, string $group, int $t, string $measure): array
    {
        $value = $this->value($h, $t, $measure);
        // The row's estimate column; counting doesn't flag it unestimated.
        $estimate = $measure === 'count' ? ($this->last($h['estimate'], $t, "e{$h['id']}")[1] ?? 0) : $value;

        return ['group' => $group, 'key' => $h['issue']->key, 'title' => $h['issue']->title, 'estimate' => $this->num($estimate), 'at' => $this->iso($t), 'value' => $value, 'number' => $h['issue']->number];
    }

    /** @return list<CarbonImmutable> $from, every UTC midnight after it and before $to, then $to (10-R5). Empty when $from is after $to. */
    private function instants(CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($from->gt($to)) {
            return [];
        }
        $points = [$from];
        for ($day = $from->startOfDay()->addDay(); $day->lt($to); $day = $day->addDay()) {
            $points[] = $day;
        }
        if ($to->gt($from)) {
            $points[] = $to;
        }

        return $points;
    }

    /** Linear interpolation between the closest ranks (as spreadsheets' PERCENTILE.INC); $sorted ascending. */
    private function percentile(array $sorted, float $p): float
    {
        $pos = (count($sorted) - 1) * $p;
        $low = (int) floor($pos);

        return $sorted[$low] + ($pos - $low) * (($sorted[$low + 1] ?? $sorted[$low]) - $sorted[$low]);
    }

    private function series(string $key, string $name, array $points, ?string $color = null): array
    {
        return ['key' => $key, 'name' => $name, 'color' => $color, 'points' => $points];
    }

    /** Whole numbers as ints, the rest to one decimal (halves of hours). */
    private function num(float|int $n): float|int
    {
        $n = round($n, 1);

        return $n == (int) $n ? (int) $n : $n;
    }

    private function ts(string $at): int
    {
        return CarbonImmutable::parse($at, 'UTC')->getTimestamp();
    }

    private function iso(int $ts): string
    {
        return CarbonImmutable::createFromTimestamp($ts, 'UTC')->toIso8601String();
    }
}
