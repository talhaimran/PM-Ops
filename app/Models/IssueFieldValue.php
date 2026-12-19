<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 11-D1: one value of a field on an issue (a multi-select has one row per option, `seq`). Written only by FieldValueService (PR 2). */
class IssueFieldValue extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['seq' => 'integer', 'value_date' => 'date:Y-m-d'];
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(CustomField::class, 'custom_field_id');
    }

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }
}
