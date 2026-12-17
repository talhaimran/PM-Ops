<?php

namespace App\Services;

use App\Enums\Resolution;
use App\Http\Resources\IssueResource;
use App\Models\Issue;
use App\Models\IssueType;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * 9-R11, 9-R12: reads across levels. Every one goes through Issue::visibleTo($viewer): a hidden parent stops the breadcrumb,
 * a hidden child is never listed or counted (Review Focus 1). Nothing is stored; all of it is computed on read.
 */
class IssueTreeService
{
    /** The parent, its parent and so on while each is visible, top-down (breadcrumb order); the first hidden one ends it. @return list<Issue> */
    public function ancestors(Issue $issue, User $viewer): array
    {
        $up = [];
        // Levels run −1..2, so a branch has at most three ancestors; $seen stops a corrupt loop.
        $seen = [$issue->id => true];
        while ($issue->parent_id && ! isset($seen[$issue->parent_id])
            && ($issue = Issue::visibleTo($viewer)->with('project')->find($issue->parent_id))) {
            $seen[$issue->id] = true;
            array_unshift($up, $issue);
        }

        return $up;
    }

    /**
     * Direct children $viewer can see, by project, then rank: at most $limit. Sets $issue->childrenTruncated when more exist
     * (one extra row tells, no extra query); get_issue_tree reads the whole branch.
     *
     * @return Collection<int, Issue>
     */
    public function children(Issue $issue, User $viewer, int $limit = 100): Collection
    {
        $children = $this->childrenOf([$issue->id], $viewer, $limit + 1);
        $issue->childrenTruncated = $children->count() > $limit;

        return $children->take($limit);
    }

    /**
     * The parent picker's candidates (9-R6, 9-R7): visible issues exactly one level above $issue's type, in its own project unless
     * that level is 2 or more; `$q` matches a key (WEB-12) or part of a title. At most $limit, by project, then number.
     *
     * @return Collection<int, Issue>
     */
    public function parentOptions(Issue $issue, User $viewer, string $q = '', int $limit = 20): Collection
    {
        $level = $issue->issueType->level + 1;
        $q = trim($q);

        return Issue::visibleTo($viewer)->with(['project', 'issueType'])
            ->whereIn('issue_type_id', IssueType::where('workspace_id', $issue->project->workspace_id)->level($level)->select('id'))
            ->when($level < 2, fn ($query) => $query->where('project_id', $issue->project_id))
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                ->where('title', 'like', '%'.addcslashes($q, '%_\\').'%')
                ->when(preg_match('/^([A-Za-z][A-Za-z0-9]*)-(\d+)$/', $q, $m), fn ($w) => $w->orWhere(fn ($k) => $k->where('number', $m[2])
                    ->whereIn('project_id', Project::where('key', strtoupper($m[1]))->select('id'))))))
            ->orderBy('project_id')->orderBy('number')->limit($limit)->get();
    }

    /** @return array{children: int, done: int, percent: int, points: array{total: float, done: float}, estimate: array{unit: string, total: float, done: float}, due: array{earliest: ?string, latest: ?string}} */
    public function rollup(Issue $issue, User $viewer): array
    {
        $project = $issue->loadMissing('project')->project;

        return $this->rollups([$issue->id], $viewer, $project)[$issue->id] ?? self::empty($project);
    }

    /**
     * The root's visible ancestors and every visible descendant, breadth-first, at most $limit descendants (`truncated` says when it cut).
     * Two queries per level plus its eager loads, whatever the branch size.
     *
     * @return array{ancestors: list<array>, root: array, truncated: bool}
     */
    public function tree(Issue $root, User $viewer, int $limit = 500): array
    {
        $root->loadMissing(['project', 'status', 'assignee']);
        $nodes = [$root->id => $this->node($root, $root->project)];
        $levels = [[$root->id]];
        $seen = [$root->id => true];
        $truncated = false;

        for ($frontier = [$root->id]; $frontier; $frontier = $next) {
            $rollups = $this->rollups($frontier, $viewer, $root->project);
            foreach ($rollups as $id => $rollup) {
                $nodes[$id]['rollup'] = $rollup;
            }
            $next = [];
            // A cut level still gets its rollups (every visible child counts), then the walk stops.
            if (! $rollups || $truncated) {
                break;
            }
            // Room left for descendants; one more row than fits tells whether the level was cut.
            $room = $limit - count($nodes) + 1;
            $children = $room > 0 ? $this->childrenOf($frontier, $viewer, $room + 1) : collect();
            $truncated = $room <= 0 || $children->count() > $room;
            foreach ($children->take(max($room, 0)) as $child) {
                // Strict levels make loops impossible; this keeps a corrupt row from looping anyway.
                if (! isset($seen[$child->id])) {
                    $seen[$child->id] = true;
                    $nodes[$child->id] = $this->node($child, $root->project);
                    $next[] = $child->id;
                }
            }
            $next && $levels[] = $next;
        }

        // Attach children bottom-up, so each node carries its finished subtree.
        foreach (array_reverse($levels) as $ids) {
            foreach ($ids as $id) {
                $parent = $nodes[$id]['parent_id'];
                unset($nodes[$id]['parent_id']);
                if ($id !== $root->id) {
                    $nodes[$parent]['children'][] = $nodes[$id];
                }
            }
        }

        return [
            'ancestors' => array_map(self::crumb(...), $this->ancestors($root, $viewer)),
            'root' => $nodes[$root->id],
            'truncated' => $truncated,
        ];
    }

    /** How many issues a tree() node holds, itself included. */
    public static function count(array $node): int
    {
        return 1 + array_sum(array_map(self::count(...), $node['children']));
    }

    /** {key, title, type, level}: what a breadcrumb shows. */
    public static function crumb(Issue $issue): array
    {
        return ['key' => $issue->key, 'title' => $issue->title, 'type' => $issue->issueType->name, 'level' => $issue->issueType->level];
    }

    /** Visible direct children of $parentIds by project, then rank: at most $limit in all (the timeline's expand, 10-R12). @param  list<int>  $parentIds */
    public function childrenOf(array $parentIds, User $viewer, int $limit): Collection
    {
        return Issue::visibleTo($viewer)->whereIn('parent_id', $parentIds)->with(['project', 'status', 'assignee'])
            // Rank compares only inside one project (an Initiative's children can span several), so group by project first.
            ->orderBy('project_id')->orderBy('rank')->orderBy('id')->limit($limit)->get();
    }

    /**
     * One grouped query over the direct children of $parentIds that $viewer can see; parents without any are left out.
     * `points` stays story points (9-R11's shape); `estimate` is in $project's unit (7.1), summing each child's value in that unit.
     * shortcut: a whole tree uses its root's project unit, also for an Initiative's children in projects with the other unit; per-project units if asked.
     *
     * @param  list<int>  $parentIds
     * @return array<int, array>
     */
    public function rollups(array $parentIds, User $viewer, Project $project): array
    {
        $done = Resolution::Done->value;
        $column = $project->estimateColumn();

        return Issue::visibleTo($viewer)->whereIn('parent_id', $parentIds)->groupBy('parent_id')->toBase()
            ->selectRaw('parent_id, count(*) as children, sum(resolution = ?) as done, sum(story_points) as total,'
                .' sum(case when resolution = ? then story_points end) as points_done, min(due_date) as earliest, max(due_date) as latest', [$done, $done])
            ->selectRaw("sum({$column}) as unit_total, sum(case when resolution = ? then {$column} end) as unit_done", [$done])
            ->get()->mapWithKeys(fn ($r) => [$r->parent_id => [
                'children' => (int) $r->children,
                'done' => (int) $r->done,
                'percent' => intdiv((int) $r->done * 100, (int) $r->children),
                'points' => ['total' => (float) $r->total, 'done' => (float) $r->points_done],
                'estimate' => ['unit' => $project->estimate_unit, 'total' => (float) $r->unit_total, 'done' => (float) $r->unit_done],
                'due' => ['earliest' => $r->earliest, 'latest' => $r->latest],
            ]])->all();
    }

    private static function empty(Project $project): array
    {
        return ['children' => 0, 'done' => 0, 'percent' => 0, 'points' => ['total' => 0.0, 'done' => 0.0],
            'estimate' => ['unit' => $project->estimate_unit, 'total' => 0.0, 'done' => 0.0], 'due' => ['earliest' => null, 'latest' => null]];
    }

    private function node(Issue $issue, Project $unit): array
    {
        return [
            ...self::crumb($issue),
            'status' => $issue->status->name,
            'assignee' => IssueResource::user($issue->assignee),
            'story_points' => $issue->story_points,
            'estimate' => $issue->{$unit->estimateColumn()},
            'rollup' => self::empty($unit),
            'children' => [],
            'parent_id' => $issue->parent_id,
        ];
    }
}
