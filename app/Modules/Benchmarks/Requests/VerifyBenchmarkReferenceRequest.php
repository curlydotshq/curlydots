<?php

namespace App\Modules\Benchmarks\Requests;

use Illuminate\Foundation\Http\FormRequest;

class VerifyBenchmarkReferenceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The expected text ensures only the reference text the reviewer saw is verified.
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
