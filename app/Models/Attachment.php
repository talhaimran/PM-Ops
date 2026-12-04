<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Spec 7.8: a file on an issue or comment. Written only by AttachmentService; counts toward storage until purged. */
#[Fillable(['workspace_id', 'issue_id', 'comment_id', 'user_id', 'agent_id', 'via', 'name', 'mime', 'size', 'path', 'thumb_path'])]
class Attachment extends Model
{
    use SoftDeletes;

    /** 6-R6: the only types served inline (with their sniffed type); everything else is an octet-stream download. */
    public const INLINE = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'video/mp4', 'video/webm', 'application/pdf'];

    /** The INLINE types that render as <img>. */
    public const IMAGES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    protected function casts(): array
    {
        return ['size' => 'integer'];
    }

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }

    public function comment(): BelongsTo
    {
        return $this->belongsTo(Comment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }
}
