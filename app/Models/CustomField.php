<?php

namespace App\Models;

use App\Enums\FieldType;
use App\Policies\FieldPolicy;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Spec 7.6 (11-D1): a workspace's field; `catalog` rows come from FieldCatalog. Written only by CustomFieldService. */
#[Fillable(['name', 'options', 'help'])]
#[UsePolicy(FieldPolicy::class)]
class CustomField extends Model
{
    protected function casts(): array
    {
        return ['type' => FieldType::class, 'catalog' => 'boolean', 'archived_at' => 'datetime'];
    }

    /**
     * The live options in order, `[{id, name}]`. The column also keeps removed ones (`removed: true`) so an id is never
     * reused (11-D1); only CustomFieldService reads those, through allOptions().
     */
    protected function options(): Attribute
    {
        return Attribute::make(
            get: fn (?string $json) => $json === null ? null : array_values(array_filter(json_decode($json, true), fn ($o) => empty($o['removed']))),
            set: fn (?array $options) => $options === null ? null : json_encode($options),
        );
    }

    /** Every option ever given an id, removed ones included. @return list<array{id: int, name: string, removed?: bool}> */
    public function allOptions(): array
    {
        return json_decode($this->attributes['options'] ?? 'null', true) ?? [];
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
