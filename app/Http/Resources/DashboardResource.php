<?php

namespace App\Http\Resources;

use App\Models\Dashboard;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** 10-R13: a dashboard's header. Needs project and user loaded. `mine`: the caller owns it. Widgets come from DashboardService::widgets. @mixin Dashboard */
class DashboardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'visibility' => $this->visibility->value,
            'project' => $this->project?->key,
            'owner' => $this->user?->name,
            'mine' => $this->user_id === auth()->id(),
            'updated_at' => $this->updated_at,
        ];
    }
}
