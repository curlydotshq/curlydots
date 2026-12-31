<?php

namespace App\Modules\Benchmarks\Requests;

use App\Modules\Benchmarks\Enums\BenchmarkVerdict;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreBenchmarkReviewRequest extends FormRequest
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
            'decision' => ['required', 'string', Rule::enum(BenchmarkVerdict::class)],
            'notes' => ['nullable', 'string', 'max:4000'],
            'preference_only' => ['sometimes', 'boolean'],
            'approve_reference' => ['sometimes', 'boolean'],
            'reference_text' => ['nullable', 'string', 'max:10000'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $isAcceptable = $this->input('decision') === BenchmarkVerdict::Acceptable->value;

            if ($this->boolean('approve_reference') && ! $isAcceptable) {
                $validator->errors()->add('approve_reference', 'Only translations reviewed as acceptable can be approved as references.');
            }

            if ($this->boolean('preference_only') && ! $isAcceptable) {
                $validator->errors()->add('preference_only', 'A preference-only note means the translation is acceptable; choose a defect severity otherwise.');
            }
        });
    }
}
