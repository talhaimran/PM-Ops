<?php

namespace App\Http\Requests;

use App\Enums\DateShift;
use App\Models\User;
use App\Rules\CurrentPassword;
use App\Services\DashboardService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => [
                'sometimes',
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class)->ignore($this->user()->id),
            ],
            // A new email can reset the password, so a stolen session must not be able to set one.
            ...(! $this->has('email') || $this->input('email') === $this->user()->getOriginal('email') ? [] : ['current_password' => ['required', new CurrentPassword]]),
            // Spec 7.5 (2-R9): what to do with successors when a due date moves.
            'date_shift' => ['sometimes', Rule::enum(DateShift::class)],
            // Spec 5.1: how My issues is grouped; "focus" is stored as null.
            'my_issues_group' => ['sometimes', 'nullable', Rule::in(DashboardService::GROUPS)],
            // Spec 7.10: watch what you report, are assigned or comment on.
            'auto_watch' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['current_password.required' => $this->user()->hasPassword() ? 'Enter your current password to change your email.' : CurrentPassword::NONE];
    }
}
