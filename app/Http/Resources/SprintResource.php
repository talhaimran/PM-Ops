<?php

namespace App\Http\Resources;

use App\Models\Sprint;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Sprint */
class SprintResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'goal' => $this->goal,
            'state' => $this->state->value,
            'start_date' => $this->start_date?->format('Y-m-d'),
            'end_date' => $this->end_date?->format('Y-m-d'),
            'started_at' => $this->started_at,
            'completed_at' => $this->completed_at,
            'issue_count' => $this->whenCounted('issues'),
            // In the project's unit (10-R2): whole points, or hours with halves.
            'points_total' => $this->whenHas('points_total', fn () => 0 + ($this->points_total ?? 0)),
            'points_done' => $this->whenHas('points_done', fn () => 0 + ($this->points_done ?? 0)),
            'estimate_unit' => $this->whenHas('points_total', fn () => $this->project->estimate_unit),
        ];
    }
}
