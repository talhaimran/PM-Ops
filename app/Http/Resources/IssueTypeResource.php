<?php

namespace App\Http\Resources;

use App\Models\IssueType;
use App\Services\FieldValueService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin IssueType 11-R18: what describe_issue_type and GET /api/v1/issue-types/{type} return. */
class IssueTypeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'name' => $this->name,
            'key' => $this->key,
            'level' => $this->level,
            'icon' => $this->icon,
            'color' => $this->color,
            'description_template' => $this->description_template,
            // A JSON Schema object of its live fields (FieldValueService::schema).
            'schema' => app(FieldValueService::class)->schema($this->resource),
        ];
    }
}
