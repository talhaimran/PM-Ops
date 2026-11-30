<?php

namespace App\Http\Resources;

use App\Models\SavedFilter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/** @mixin SavedFilter */
class SavedFilterResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = auth()->user();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'filter' => (object) $this->filter,
            'visibility' => $this->visibility->value,
            'project' => $this->project?->key,
            'owner' => $this->user?->name,
            'starred' => (bool) ($this->starred ?? false),
            // Web only: an agent never edits (4-R14).
            'can_manage' => $user && ! $user->viaToken() && Gate::forUser($user)->allows('update', $this->resource),
        ];
    }
}
