<?php

namespace App\Http\Resources;

use App\Models\Version;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Version */
class VersionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'status' => $this->status->value,
            'start_date' => $this->start_date?->format('Y-m-d'),
            'release_date' => $this->release_date?->format('Y-m-d'),
            'released_at' => $this->released_at?->toIso8601String(),
            'release_notes' => $this->release_notes,
            'release_notes_published_at' => $this->release_notes_published_at?->toIso8601String(),
            // Live issues with this version as a fix version (VersionService::withCounts).
            'issues' => $this->whenHas('issues_total', fn () => ['total' => (int) $this->issues_total, 'open' => (int) $this->issues_open, 'resolved' => (int) $this->issues_resolved, 'done' => (int) $this->issues_done]),
        ];
    }
}
