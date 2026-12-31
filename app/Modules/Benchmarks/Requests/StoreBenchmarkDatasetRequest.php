<?php

namespace App\Modules\Benchmarks\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreBenchmarkDatasetRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'source_url' => ['nullable', 'url:http,https', 'max:2048'],
            'license' => ['nullable', 'string', 'max:191'],
            'provenance' => ['nullable', 'string', 'max:4000'],
        ];
    }
}
