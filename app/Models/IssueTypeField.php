<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** 11-R9: a field on an issue type (order, required on create, default, on cards). Written only by IssueTypeService. */
#[Fillable(['issue_type_id', 'custom_field_id', 'position', 'required', 'default', 'on_card'])]
class IssueTypeField extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['position' => 'integer', 'required' => 'boolean', 'default' => 'json', 'on_card' => 'boolean'];
    }

    public function field(): BelongsTo
    {
        return $this->belongsTo(CustomField::class, 'custom_field_id');
    }

    public function issueType(): BelongsTo
    {
        return $this->belongsTo(IssueType::class);
    }
}
