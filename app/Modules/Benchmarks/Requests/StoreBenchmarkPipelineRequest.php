<?php

namespace App\Modules\Benchmarks\Requests;

use App\Modules\Benchmarks\Enums\BenchmarkProvider;
use App\Modules\Benchmarks\Enums\BenchmarkStageRole;
use App\Modules\Benchmarks\Services\BenchmarkPipelineService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreBenchmarkPipelineRequest extends FormRequest
{
    public const MODEL_ID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:\/@+-]*$/';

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
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'stages' => ['required', 'array', 'list', 'min:1', 'max:'.BenchmarkPipelineService::MAX_STAGES],
            'stages.*.role' => ['required', 'string', Rule::enum(BenchmarkStageRole::class)],
            'stages.*.provider' => ['required', 'string', Rule::in(BenchmarkProvider::values())],
            'stages.*.model' => ['required', 'string', 'max:120', 'regex:'.self::MODEL_ID_PATTERN],
            'stages.*.instructions' => ['nullable', 'string', 'max:4000'],
            'stages.*.input_price_per_million' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'stages.*.output_price_per_million' => ['nullable', 'numeric', 'min:0', 'max:10000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'stages.max' => 'A pipeline can have at most '.BenchmarkPipelineService::MAX_STAGES.' stages.',
            'stages.list' => 'Stages must be an ordered list, not an object.',
            'stages.*.provider.in' => 'Provider must be one of: '.implode(', ', BenchmarkProvider::values()).'.',
            'stages.*.model.regex' => 'Model ids may only contain letters, digits and . _ : / @ + -',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $stages = $this->input('stages');

            if (! is_array($stages) || ! array_is_list($stages)) {
                return;
            }

            foreach ($stages as $index => $stage) {
                $role = is_array($stage) ? ($stage['role'] ?? null) : null;
                $expectedRole = $index === 0 ? BenchmarkStageRole::Translate->value : BenchmarkStageRole::Review->value;

                if ($role !== null && $role !== $expectedRole) {
                    $validator->errors()->add(
                        "stages.{$index}.role",
                        $index === 0 ? 'The first stage must translate.' : 'Stages after the first must review the previous draft.',
                    );
                }
            }
        });
    }
}
