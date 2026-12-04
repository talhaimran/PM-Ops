<?php

namespace App\Http\Resources;

use App\Models\Attachment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Spec 7.8 (6-R15): an attachment as agents and the export see it; the bytes come from the download, never here. Load user and agent.owner. @mixin Attachment */
class AttachmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'mime' => $this->mime,
            'size' => $this->size,
            'by' => IssueResource::user($this->user),
            'agent' => IssueResource::agent($this->agent),
            // Uploaded inline in that comment; null = the issue (panel or description).
            'comment_id' => $this->comment_id,
            'created_at' => $this->created_at,
        ];
    }
}
