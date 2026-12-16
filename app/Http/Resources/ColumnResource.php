<?php

namespace App\Http\Resources;

use App\Models\Column;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Column */
class ColumnResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'position' => $this->position,
            'statuses' => $this->whenLoaded('statuses', fn () => StatusResource::collection($this->statuses)->resolve()),
            'issue_count' => $this->whenCounted('issues'),
            // 10-R10: null when the column has none.
            'wip_limit' => $this->whenLoaded('wipLimit', fn () => $this->wipLimit?->limit),
        ];
    }
}
