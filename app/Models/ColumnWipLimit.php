<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** 10-R10: written only by BoardService::setWipLimit. */
#[Fillable(['column_id', 'limit'])]
class ColumnWipLimit extends Model
{
    protected function casts(): array
    {
        return ['limit' => 'integer'];
    }
}
