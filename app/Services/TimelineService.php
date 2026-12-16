<?php

namespace App\Services;

use App\Enums\VersionStatus;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Project;
use App\Models\User;

/**
 * Spec 7.13, 10-R12: a project's timeline, read for one viewer. Every issue comes through Issue::visibleTo (IssueTreeService
 * for children and rollups), so a hidden or deleted issue is never a row, an arrow end, part of a span or progress, or a
 * has_children hint. Nothing is written here: a drag is an ordinary issue update.
 */
class TimelineService
{
    public function __construct(private IssueTreeService $tree, private LinkService $links) {}

    /**
     * @param  array{expand?: list<string>}  $params  keys whose visible direct children to add (keys not on the timeline are ignored)
     * @return array{rows: list<array>, arrows: list<array{from: string, to: string}>, releases: list<array{name: string, date: string, status: string}>, unscheduled: list<array>, today: string, unit: string, truncated: bool, limits: array{roots: int, children: int}}
     */
    public function timeline(Project $project, User $viewer, array $params = []): array
    {
        // shortcut: at most pm.timeline_roots roots and pm.timeline_children expanded children, `truncated` says when it cut; page them if a project has more.
        [$rootLimit, $childLimit] = [(int) config('pm.timeline_roots'), (int) config('pm.timeline_children')];
        $levels = IssueType::where('workspace_id', $project->workspace_id)->where('level', '>=', 1)->pluck('level', 'id');
        // An Epic under one of this project's Initiatives is that Initiative's child, not a root, so the cap counts real roots only.
        $initiatives = Issue::where('project_id', $project->id)->whereIn('issue_type_id', $levels->filter(fn ($l) => $l >= 2)->keys())->select('id');
        $roots = Issue::visibleTo($viewer)->where('project_id', $project->id)->whereIn('issue_type_id', $levels->keys())
            ->where(fn ($q) => $q->whereNull('parent_id')->orWhereNotIn('parent_id', $initiatives))
            ->with(['project', 'issueType'])
            ->orderByRaw('(select level from issue_types where issue_types.id = issues.issue_type_id) desc')->orderBy('rank')->orderBy('id')
            ->limit($rootLimit + 1)->get();
        $truncated = $roots->count() > $rootLimit;
        $roots = $roots->take($rootLimit);

        // Expand level by level: only keys already on the timeline open, so a hidden or foreign key adds nothing.
        $expand = collect($params['expand'] ?? [])->map(fn ($k) => strtoupper((string) $k))->flip();
        $children = collect();
        $count = 0;
        for ($frontier = $roots; ($open = $frontier->filter(fn (Issue $i) => $expand->has($i->key)))->isNotEmpty(); $frontier = $next) {
            // One row past the room tells whether a visible child was left out (even with no room left at all).
            $room = max($childLimit - $count, 0);
            $next = $this->tree->childrenOf($open->pluck('id')->all(), $viewer, $room + 1)->load('issueType');
            $truncated = $truncated || $next->count() > $room;
            $next = $next->take($room);
            $count += $next->count();
            foreach ($next->groupBy('parent_id') as $parentId => $group) {
                $children[$parentId] = $group;
            }
        }

        // Depth-first: each row, then its expanded children.
        $ordered = [];
        $walk = function (Issue $issue, ?string $parent) use (&$walk, &$ordered, $children) {
            $ordered[$issue->id] = [$issue, $parent];
            foreach ($children[$issue->id] ?? [] as $child) {
                isset($ordered[$child->id]) || $walk($child, $issue->key);
            }
        };
        $roots->each(fn (Issue $i) => $walk($i, null));

        $ids = array_keys($ordered);
        $rollups = $this->tree->rollups($ids, $viewer, $project);
        $spans = $this->spans($ids, $viewer);
        $rows = $unscheduled = [];
        foreach ($ordered as [$issue, $parent]) {
            $row = $this->row($issue, $parent, $rollups[$issue->id] ?? null, $spans[$issue->id] ?? null);
            $row['start'] || $row['due'] ? $rows[] = $row : $unscheduled[] = $row;
        }

        $drawn = collect($rows)->pluck('key', 'id');

        return [
            'rows' => array_map(fn ($r) => collect($r)->except('id')->all(), $rows),
            'arrows' => array_map(fn ($l) => ['from' => $drawn[$l[0]], 'to' => $drawn[$l[1]]], $this->links->precedesAmong($drawn->keys()->all())),
            'releases' => $project->versions()->whereIn('status', [VersionStatus::Unreleased->value, VersionStatus::Released->value])
                ->whereNotNull('release_date')->orderBy('release_date')->orderBy('name')->get()
                ->map(fn ($v) => ['name' => $v->name, 'date' => $v->release_date->format('Y-m-d'), 'status' => $v->status->value])->all(),
            'unscheduled' => array_map(fn ($r) => collect($r)->except('id')->all(), $unscheduled),
            // shortcut: UTC days, switch to the viewer's timezone when users get one.
            'today' => now()->utc()->toDateString(),
            'unit' => $project->estimate_unit,
            'truncated' => $truncated,
            'limits' => ['roots' => $rootLimit, 'children' => $childLimit],
        ];
    }

    /**
     * Each issue's visible children's date span: earliest start (or due) to latest due (or start). One grouped query.
     * shortcut: direct children only; walk deeper if undated epics with dated grandchildren turn out common.
     *
     * @param  list<int>  $ids
     * @return array<int, array{string, string}>
     */
    private function spans(array $ids, User $viewer): array
    {
        return $ids ? Issue::visibleTo($viewer)->whereIn('parent_id', $ids)->groupBy('parent_id')->toBase()
            ->selectRaw('parent_id, min(coalesce(start_date, due_date)) as starts, max(coalesce(due_date, start_date)) as ends')
            ->havingRaw('starts is not null')->get()
            ->mapWithKeys(fn ($r) => [$r->parent_id => [substr($r->starts, 0, 10), substr($r->ends, 0, 10)]])->all() : [];
    }

    /** The row shape (10-R12) plus `id` for the arrows, dropped before it leaves. */
    private function row(Issue $issue, ?string $parent, ?array $rollup, ?array $span): array
    {
        $own = $issue->start_date || $issue->due_date;
        $total = $rollup['estimate']['total'] ?? 0;

        return [
            'id' => $issue->id,
            'key' => $issue->key,
            'title' => $issue->title,
            'type' => $issue->issueType->name,
            'level' => $issue->issueType->level,
            // One own date stands for both ends; none takes the children's span.
            'start' => ($own ? ($issue->start_date ?? $issue->due_date)->format('Y-m-d') : $span[0] ?? null),
            'due' => ($own ? ($issue->due_date ?? $issue->start_date)->format('Y-m-d') : $span[1] ?? null),
            'derived' => ! $own && $span !== null,
            // Which dates are the issue's own (both, start, due), null when the bar spans its children: a drag saves only these.
            'own_dates' => $issue->start_date ? ($issue->due_date ? 'both' : 'start') : ($issue->due_date ? 'due' : null),
            // Done ÷ total of the visible children's estimates in the project's unit; null when nothing is estimated.
            'progress' => $total > 0 ? (int) round($rollup['estimate']['done'] * 100 / $total) : null,
            'parent' => $parent,
            'has_children' => $rollup !== null,
            'version' => $issue->version,
        ];
    }
}
