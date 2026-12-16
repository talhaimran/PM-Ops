<?php

namespace App\Services;

use App\Enums\Resolution;
use App\Models\EstimateHistory;
use App\Models\Issue;
use App\Models\IssueScopeEvent;
use App\Models\IssueStatusHistory;
use App\Models\Sprint;
use App\Models\SprintScopeEvent;
use App\Models\Status;
use App\Models\User;
use Illuminate\Support\Collection;

/** Spec 7.13: one row per real change of status, sprint, estimate or scope (10-R19), attributed like the activity log. Call inside the change's transaction. */
class HistoryRecorder
{
    /**
     * A status change, or (10-R4) a resolution change inside the same Done status: the caller calls it on either. $resolution
     * is the issue's resolution after the change (null outside Done).
     */
    public function statusChanged(Issue $issue, ?Status $from, Status $to, ?User $actor, ?Resolution $resolution): void
    {
        if ($from?->id === $to->id && $resolution === null) {
            return;
        }
        IssueStatusHistory::create([
            'issue_id' => $issue->id, 'from_status_id' => $from?->id, 'to_status_id' => $to->id, 'to_category' => $to->category->value,
            'resolution' => $resolution?->value, ...ActivityLogger::attribution($actor),
        ]);
    }

    /**
     * Bulk form of statusChanged() for a column delete: $rows have id, status_id (the status they leave) and resolution.
     * Into Done a resolution they have stays, else done (as the bulk update sets it).
     */
    public function statusesMoved(Collection $rows, Status $to, ?User $actor): void
    {
        $who = [...ActivityLogger::attribution($actor), 'created_at' => now()];
        IssueStatusHistory::insert($rows->reject(fn ($r) => $r->status_id === $to->id)
            ->map(fn ($r) => ['issue_id' => $r->id, 'from_status_id' => $r->status_id, 'to_status_id' => $to->id, 'to_category' => $to->category->value,
                'resolution' => $to->isDone() ? ($r->resolution ?? Resolution::Done->value) : null, ...$who])->all());
    }

    /**
     * Left $from (with the estimates it had then) and/or joined $to (with the issue's estimates now). 10-R4: both values,
     * story points in `estimate` and hours in `estimate_hours`.
     *
     * @param  array{points: ?int, hours: ?float}|null  $leftEstimate
     */
    public function sprintChanged(Issue $issue, ?Sprint $from, ?Sprint $to, ?User $actor, ?array $leftEstimate): void
    {
        if ($from?->id === $to?->id) {
            return;
        }
        $now = ['points' => $issue->story_points, 'hours' => $issue->estimate_hours];
        foreach (['left' => [$from, $leftEstimate], 'joined' => [$to, $now]] as $event => [$sprint, $estimate]) {
            if ($sprint) {
                SprintScopeEvent::create(['sprint_id' => $sprint->id, 'issue_id' => $issue->id, 'event' => $event, 'estimate' => $estimate['points'] ?? null,
                    'estimate_hours' => $estimate['hours'] ?? null, ...ActivityLogger::attribution($actor)]);
            }
        }
    }

    /**
     * 10-R19: $issue joined and/or left scopes: `version` (fix versions only) or `parent`, by id. One insert for all.
     *
     * @param  list<int>  $joined
     * @param  list<int>  $left
     */
    public function scopeChanged(Issue $issue, string $scope, array $joined, array $left, ?User $by): void
    {
        $row = ['issue_id' => $issue->id, 'scope' => $scope, ...ActivityLogger::attribution($by), 'created_at' => now()];
        $rows = [...array_map(fn ($id) => [...$row, 'scope_id' => (int) $id, 'event' => 'left'], $left), ...array_map(fn ($id) => [...$row, 'scope_id' => (int) $id, 'event' => 'joined'], $joined)];
        if ($rows) {
            IssueScopeEvent::insert($rows);
        }
    }

    /** 10-R4: $unit is the column that changed (points or hours), whatever the project's unit is now. */
    public function estimateChanged(Issue $issue, float|int|null $from, float|int|null $to, ?User $actor, string $unit): void
    {
        if ($from === $to) {
            return;
        }
        EstimateHistory::create(['issue_id' => $issue->id, 'unit' => $unit, 'from_estimate' => $from, 'to_estimate' => $to, ...ActivityLogger::attribution($actor)]);
    }
}
