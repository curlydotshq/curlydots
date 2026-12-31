<?php

namespace App\Modules\Benchmarks\Requests;

use Illuminate\Foundation\Http\FormRequest;

class DeleteBenchmarkReferenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The expected text guards against removing a reference that changed meanwhile.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'expected_text' => ['required', 'string', 'max:10000'],
        ];
    }
}
