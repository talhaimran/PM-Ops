<?php

namespace App\Models;

use App\Enums\FieldType;
use App\Policies\FieldPolicy;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Spec 7.6 (11-D1): a workspace's field; `catalog` rows come from FieldCatalog. Written only by CustomFieldService. */
#[Fillable(['name', 'options', 'help'])]
#[UsePolicy(FieldPolicy::class)]
class CustomField extends Model
{
    protected function casts(): array
    {
        return ['type' => FieldType::class, 'options' => 'array', 'catalog' => 'boolean', 'archived_at' => 'datetime'];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /** Not archived (11-R7). */
    public function scopeLive(Builder $query): void
    {
        $query->whereNull('custom_fields.archived_at');
    }

    /** The option named $name, any case. @return array{id: int, name: string}|null */
    public function option(string $name): ?array
    {
        $name = mb_strtolower(trim($name));

        return collect($this->options ?? [])->first(fn ($o) => mb_strtolower($o['name']) === $name);
    }
}
