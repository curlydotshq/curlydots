<?php

namespace App\Modules\Benchmarks\Requests;

use App\Modules\Benchmarks\Services\BenchmarkDatasetImporter;
use Illuminate\Foundation\Http\FormRequest;

class StoreBenchmarkCaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            ...BenchmarkDatasetImporter::caseRules(),
            'references.*' => ['required', 'string', 'max:10000'],
            'metadata.*' => ['nullable', 'string', 'max:2048'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'target_language.different' => 'Source and target language must differ.',
            'source_language.in' => 'Only en and de are supported.',
            'target_language.in' => 'Only en and de are supported.',
        ];
    }

    protected function prepareForValidation(): void
    {
        foreach (['source_language', 'target_language'] as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $this->merge([$field => mb_strtolower(trim($value))]);
            }
        }

        $references = $this->input('references');
        if (is_array($references)) {
            $this->merge([
                'references' => array_values(array_filter(
                    $references,
                    static fn (mixed $reference): bool => $reference !== null && (! is_string($reference) || trim($reference) !== ''),
                )),
            ]);
        }
    }
}
