<?php

namespace App\Http\Requests\Lists;

use App\Http\Requests\Board\BoardFilterRequest;
use App\Services\FilterService;
use App\Services\IssueService;
use Illuminate\Validation\Rule;

class IssueListRequest extends BoardFilterRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'sort' => ['nullable', Rule::in(self::sorts())],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'cursor' => ['nullable', 'string', 'max:100'],
            'fields' => ['nullable', 'string', 'max:500'],
            // Spec 7.10: true = issues you watch (the model's watcher=me, 4-R3), false = the rest.
            'watching' => ['nullable', fn (string $attribute, mixed $value, \Closure $fail) => ($error = FilterService::error('watching', $value)) && $fail($error)],
        ];
    }

    public function messages(): array
    {
        return [...parent::messages(), 'sort.in' => 'The sort must be one of: '.implode(', ', self::sorts()).'.'];
    }

    /** @return list<string> */
    public static function sorts(): array
    {
        return collect(IssueService::SORTS)->flatMap(fn ($s) => [$s, "-{$s}"])->all();
    }
}
