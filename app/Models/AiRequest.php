<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Step 4 (4-D3): one AI call outside a run (`kind` search) and its tokens, for the monthly cap. Never holds the text sent. */
#[Fillable(['workspace_id', 'user_id', 'kind', 'tokens_in', 'tokens_out', 'created_at'])]
class AiRequest extends Model
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['tokens_in' => 'integer', 'tokens_out' => 'integer'];
    }

    /** Tokens in and out of the workspace's requests this calendar month (UTC), as AgentRun::monthTokens. */
    public static function monthTokens(Workspace $workspace): int
    {
        return (int) static::where('workspace_id', $workspace->id)->where('created_at', '>=', now()->utc()->startOfMonth())
            ->sum(DB::raw('tokens_in + tokens_out'));
    }
}
