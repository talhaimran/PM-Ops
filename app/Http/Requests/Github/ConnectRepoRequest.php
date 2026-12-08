<?php

namespace App\Http\Requests\Github;

use Illuminate\Foundation\Http\FormRequest;

/** Spec 7.14: the shape only. GithubService checks the repo name and token format, the plan, and the token with GitHub. */
class ConnectRepoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manage', $this->route('project'));
    }

    /** Connecting sends repo and token; a token update sends only the token. */
    public function rules(): array
    {
        return [
            'repo' => [$this->isMethod('POST') ? 'required' : 'prohibited', 'string', 'max:140'],
            'token' => ['required', 'string', 'max:255'],
        ];
    }
}
