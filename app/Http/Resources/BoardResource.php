<?php

namespace App\Http\Resources;

use App\Models\Issue;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Wraps BoardService::board(): columns with their statuses, WIP limit, totals in the project's unit and compact issue cards. */
class BoardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'columns' => $this->resource['columns']->map(fn ($column) => [
                'id' => $column->id,
                'name' => $column->name,
                'position' => $column->position,
                'statuses' => StatusResource::collection($column->statuses)->resolve(),
                // 10-R10: the limit (null: none) and how many board issues count toward it, unfiltered.
                'wip_limit' => $column->wipLimit?->limit,
                'wip_count' => $column->wip_count,
                // 10-R9: Done issues past the cutoff that match the filters, left off the board.
                'cleared' => $column->cleared,
                // 5.1: the cards shown, summed in the project's unit (estimate_unit on each card).
                'estimate_total' => $column->issues->sum(fn (Issue $i) => $i->estimate() ?? 0),
                'issue_count' => $column->issues->count(),
                'issues' => $column->issues->map(fn (Issue $i) => self::card($i))->values()->all(),
            ])->values()->all(),
            'truncated' => $this->resource['truncated'],
            // 10-R11: swimlanes in order when the viewer chose some; each card's `lane` is one of these keys.
            'lanes' => $this->resource['lanes'] ?? null,
        ];
    }

    public static function card(Issue $issue): array
    {
        return [
            'key' => $issue->key,
            'title' => $issue->title,
            'type' => $issue->issueType->name,
            'priority' => $issue->priority->value,
            'status' => $issue->status->name,
            'category' => $issue->status->category->value,
            'status_color' => $issue->status->color,
            'resolution' => $issue->resolution?->value,
            'resolved_at' => $issue->resolved_at?->toIso8601String(),
            'assignee' => $issue->assignee ? ['name' => $issue->assignee->name, 'email' => $issue->assignee->email] : null,
            'labels' => $issue->labels->pluck('name')->all(),
            'estimate' => $issue->estimate(),
            'estimate_unit' => $issue->project->estimate_unit,
            'story_points' => $issue->story_points,
            'estimate_hours' => $issue->estimate_hours,
            'due_date' => $issue->due_date?->format('Y-m-d'),
            'parent' => $issue->parent ? $issue->project->key.'-'.$issue->parent->number : null,
            // Spec 7.11: what an edit from a list sends back (the board's resolution chip, an agent's update_issue).
            'version' => $issue->version,
            // Spec 7.5: only where the query asked for it (Issue::withBlocked).
            // Spec 5.1: the Focus group, on My issues rows only.
            ...(array_key_exists('focus', $issue->getAttributes()) ? ['focus' => $issue->getAttributes()['focus']] : []),
            ...(array_key_exists('pr', $issue->getAttributes()) ? ['pr' => $issue->getAttributes()['pr']] : []),
            ...(array_key_exists('blocked', $issue->getAttributes()) ? ['blocked' => (bool) $issue->getAttributes()['blocked']] : []),
            ...(array_key_exists('lane', $issue->getAttributes()) ? ['lane' => $issue->getAttributes()['lane']] : []),
            // 11-R15: the board's cards only (BoardService::board): up to 3 on_card fields with a value, {key, name, type, value}.
            ...(array_key_exists('card_fields', $issue->getAttributes()) ? ['card_fields' => $issue->getAttributes()['card_fields']] : []),
        ];
    }
}
