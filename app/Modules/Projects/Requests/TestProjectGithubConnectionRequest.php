<?php

namespace App\Modules\Projects\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class TestProjectGithubConnectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'github_repository' => ['nullable', 'string', 'max:191'],
            'github_base_branch' => ['nullable', 'string', 'max:191'],
            'github_access_token' => ['nullable', 'string', 'max:255'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $normalized = [];
        foreach (['github_repository', 'github_base_branch', 'github_access_token'] as $key) {
            if ($this->has($key) && is_string($this->input($key))) {
                $normalized[$key] = trim($this->input($key));
            }
        }

        if ($normalized !== []) {
            $this->merge($normalized);
        }
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $repository = $this->input('github_repository');
            if (is_string($repository) && $repository !== '' && preg_match('/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/', $repository) !== 1) {
                $validator->errors()->add('github_repository', 'GitHub repository must use owner/repo format.');
            }

            $baseBranch = $this->input('github_base_branch');
            if (is_string($baseBranch) && $baseBranch !== '' && (
                str_starts_with($baseBranch, '-')
                || str_contains($baseBranch, '..')
                || preg_match('/^[A-Za-z0-9._\/-]+$/', $baseBranch) !== 1
            )) {
                $validator->errors()->add('github_base_branch', 'GitHub base branch contains invalid characters.');
            }
        });
    }
}
