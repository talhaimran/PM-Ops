<?php

namespace App\Http\Requests\Bulk;

use App\Enums\IssuePriority;
use App\Http\Requests\Issues\StoreIssueRequest;
use App\Services\BulkEditService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * 4-R15 to 4-R17, one request for the three bulk routes: preview takes `keys` or `all` + `filter`; apply takes the
 * previewed `items` (key, version) and `confirm`; both take `changes`. Undo takes the data apply flashed.
 */
class BulkEditRequest extends FormRequest
{
    /** The issue fields an Undo may put back (UndoService::forUpdate for the changes below). */
    private const UNDO_FIELDS = ['assignee', 'status', 'resolution', 'duplicate_of', 'priority', 'labels', 'sprint', 'story_points'];

    public function rules(): array
    {
        $max = 'max:'.BulkEditService::limit();
        $items = [
            'items.*' => ['array'],
            'items.*.key' => ['required', 'string', 'max:30'],
            'items.*.version' => ['required', 'integer', 'min:1'],
        ];

        if ($this->routeIs('bulk-edit.undo')) {
            $issue = (new StoreIssueRequest)->rules();

            return [
                'items' => ['sometimes', 'array', $max],
                ...$items,
                'items.*.data' => ['required', 'array:'.implode(',', self::UNDO_FIELDS)],
                ...collect(self::UNDO_FIELDS)->mapWithKeys(fn ($f) => ["items.*.data.{$f}" => $issue[$f]])->all(),
                'items.*.data.labels.*' => $issue['labels.*'],
                'restore' => ['sometimes', 'array', $max],
                'restore.*' => ['string', 'max:30'],
            ];
        }

        $selection = $this->routeIs('bulk-edit.apply')
            ? ['items' => ['required', 'array', 'min:1', $max], ...$items, 'confirm' => ['sometimes', 'boolean']]
            // The filter is checked by FilterService::normalize, which names the forms each field takes.
            : ['keys' => ['required_without:all', 'array', 'min:1', $max], 'keys.*' => ['string', 'max:30'], 'all' => ['sometimes', 'accepted'], 'filter' => ['sometimes', 'array']];
        $fields = ['assignee', 'status', 'priority', 'labels_add', 'labels_remove', 'sprint', 'estimate'];

        return [
            ...$selection,
            'changes' => ['required', 'array:'.implode(',', [...$fields, 'delete'])],
            // null = unassigned.
            'changes.assignee' => ['nullable', 'string', 'max:255'],
            'changes.status' => ['sometimes', 'string', 'max:100'],
            'changes.priority' => ['sometimes', Rule::enum(IssuePriority::class)],
            'changes.labels_add' => ['sometimes', 'array', 'max:20'],
            'changes.labels_add.*' => ['string', 'max:50'],
            'changes.labels_remove' => ['sometimes', 'array', 'max:20'],
            'changes.labels_remove.*' => ['string', 'max:50'],
            // null = the backlog.
            'changes.sprint' => ['nullable', 'string', 'max:100'],
            'changes.estimate' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'changes.delete' => ['sometimes', 'accepted', 'prohibits:'.collect($fields)->map(fn ($f) => "changes.{$f}")->implode(',')],
        ];
    }

    public function messages(): array
    {
        $tooMany = BulkEditService::tooMany();

        return [
            'keys.max' => $tooMany,
            'items.max' => $tooMany,
            'restore.max' => $tooMany,
            'changes.required' => 'Choose at least one change.',
            'changes.array' => 'Changes can be: assignee, status, priority, labels_add, labels_remove, sprint, estimate or delete.',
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
