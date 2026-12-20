<?php

namespace App\Http\Requests\Bulk;

use App\Enums\IssuePriority;
use App\Services\BulkEditService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * 4-R15 to 4-R17, one request for the three bulk routes: preview takes `keys` or `all` + `filter`; apply takes the
 * previewed `items` (key, version) and `confirm`; both take `changes`. Undo takes the token apply flashed.
 */
class BulkEditRequest extends FormRequest
{
    public function rules(): array
    {
        if ($this->routeIs('bulk-edit.undo')) {
            // apply()'s opaque token (BulkEditService::undo decrypts and checks it).
            return ['token' => ['required', 'string', 'max:2000000']];
        }

        // Canonical only (WEB-1, not WEB-01): apply() matches versions by the key text.
        $key = 'regex:/^[A-Za-z][A-Za-z0-9]{1,9}-[1-9]\d*$/';
        $max = 'max:'.BulkEditService::limit();
        $items = [
            'items.*' => ['array'],
            'items.*.key' => ['required', 'string', $key],
            'items.*.version' => ['required', 'integer', 'min:1'],
        ];

        $selection = $this->routeIs('bulk-edit.apply')
            ? ['items' => ['required', 'array', 'min:1', $max], ...$items, 'confirm' => ['sometimes', 'boolean']]
            // The filter is checked by FilterService::normalize, which names the forms each field takes.
            : ['keys' => ['required_without:all', 'array', 'min:1', $max], 'keys.*' => ['string', $key], 'all' => ['sometimes', 'accepted'], 'filter' => ['sometimes', 'array']];
        $fields = ['assignee', 'group', 'status', 'priority', 'labels_add', 'labels_remove', 'fix_versions_add', 'fix_versions_remove', 'affects_versions_add', 'affects_versions_remove', 'sprint', 'estimate', 'custom_fields'];

        return [
            ...$selection,
            'changes' => ['required', 'array:'.implode(',', [...$fields, 'delete'])],
            // null = unassigned.
            'changes.assignee' => ['nullable', 'string', 'max:255'],
            // null = no team (5-R13).
            'changes.group' => ['nullable', 'string', 'max:40'],
            'changes.status' => ['sometimes', 'string', 'max:100'],
            'changes.priority' => ['sometimes', Rule::enum(IssuePriority::class)],
            'changes.labels_add' => ['sometimes', 'array', 'max:20'],
            'changes.labels_add.*' => ['string', 'max:50'],
            'changes.labels_remove' => ['sometimes', 'array', 'max:20'],
            'changes.labels_remove.*' => ['string', 'max:50'],
            ...collect(['fix_versions_add', 'fix_versions_remove', 'affects_versions_add', 'affects_versions_remove'])->flatMap(fn ($f) => [
                "changes.{$f}" => ['sometimes', 'array', 'max:20'],
                "changes.{$f}.*" => ['string', 'max:60'],
            ])->all(),
            // null = the backlog.
            'changes.sprint' => ['nullable', 'string', 'max:100'],
            // 10-R2: in each issue's project unit (IssueService checks whole points or half hours).
            'changes.estimate' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            // 11-R16: {key or name: value} for one field; null clears. The value is checked per issue (IssueService).
            'changes.custom_fields' => ['sometimes', 'array', fn (string $attribute, mixed $value, \Closure $fail) => (count($value) !== 1 || array_is_list($value)) && $fail('Bulk edit sets or clears one field at a time.')],
            'changes.delete' => ['sometimes', 'accepted', 'prohibits:'.collect($fields)->map(fn ($f) => "changes.{$f}")->implode(',')],
        ];
    }

    public function messages(): array
    {
        $tooMany = BulkEditService::tooMany();

        return [
            'keys.max' => $tooMany,
            'items.max' => $tooMany,
            'changes.required' => 'Choose at least one change.',
            'changes.array' => 'Changes can be: assignee, group, status, priority, labels_add, labels_remove, fix_versions_add, fix_versions_remove, affects_versions_add, affects_versions_remove, sprint, estimate, custom_fields or delete.',
            'changes.delete.prohibits' => 'Delete goes on its own, without other changes.',
            'changes.priority.enum' => 'The priority must be one of: '.implode(', ', IssuePriority::values()).'.',
        ];
    }

    /** @return array{keys?: list<string>, filter?: array} */
    public function selection(): array
    {
        return $this->has('keys') ? ['keys' => $this->validated('keys')] : ['filter' => $this->validated('filter') ?? []];
    }
}
