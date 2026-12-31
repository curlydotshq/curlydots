<?php

namespace App\Modules\Benchmarks\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateBenchmarkReferenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The expected text guards against overwriting a reference that changed meanwhile.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'max:10000'],
            'expected_text' => ['required', 'string', 'max:10000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'text.required' => 'Reference text cannot be empty.',
            'text.max' => 'Reference text may not be longer than 10000 characters.',
        ];
    }
}
