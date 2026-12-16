<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** 10-R19: an issue joined or left a version (fix versions) or a parent. Append-only; written only through HistoryRecorder::scopeChanged. */
#[Fillable(['issue_id', 'scope', 'scope_id', 'event', 'user_id', 'agent_id', 'via'])]
class IssueScopeEvent extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['scope_id' => 'integer'];
    }
}
