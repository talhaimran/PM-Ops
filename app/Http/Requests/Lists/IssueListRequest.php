<?php

namespace App\Http\Requests\Lists;

use App\Http\Requests\Board\BoardFilterRequest;
use App\Services\FilterService;
use App\Services\IssueService;
use Illuminate\Validation\ValidationException;

class IssueListRequest extends BoardFilterRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'sort' => ['bail', 'nullable', 'string', function (string $attribute, mixed $value, \Closure $fail) {
                if (preg_match('/^-?field\.(.*)$/s', $value, $m)) {
                    try {
                        app(FilterService::class)->sortField($m[1]);
                    } catch (ValidationException $e) {
                        $fail(collect($e->errors())->flatten()->first());
                    }
                } elseif (! in_array($value, self::sorts(), true)) {
                    $fail(self::sortMessage());
                }
            }],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'cursor' => ['nullable', 'string', 'max:100'],
            // The layout's global search sets it: only then does an exact issue key jump to the issue.
            'go' => ['nullable', 'boolean'],
            'fields' => ['nullable', 'string', 'max:500'],
            // 11-R15: field columns on the list, Search and the CSV export (FieldValueService::columns).
            'columns' => ['bail', 'nullable', 'string', 'max:500', fn (string $attribute, mixed $value, \Closure $fail) => count(array_unique(array_filter(array_map(fn ($k) => strtolower(trim($k)), explode(',', $value))))) > 8 && $fail('Pick up to 8 field columns.')],
        ];
    }

    private static function sortMessage(): string
    {
        return 'The sort must be one of: '.implode(', ', self::sorts()).', or field.<key> (a select, user, date, number or checkbox field; - for descending).';
    }

    /** @return list<string> */
    public static function sorts(): array
    {
        return collect(IssueService::SORTS)->flatMap(fn ($s) => [$s, "-{$s}"])->all();
    }
}
