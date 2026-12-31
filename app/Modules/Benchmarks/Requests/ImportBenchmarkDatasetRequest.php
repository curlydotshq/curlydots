<?php

namespace App\Modules\Benchmarks\Requests;

use App\Modules\Benchmarks\Services\BenchmarkDatasetImporter;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ImportBenchmarkDatasetRequest extends FormRequest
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
        $maxKilobytes = intdiv((int) config('benchmarks.import_max_bytes'), 1024);

        return [
            'format' => ['nullable', 'string', Rule::in(BenchmarkDatasetImporter::FORMATS)],
            'file' => ['nullable', 'required_without:content', 'file', "max:{$maxKilobytes}"],
            'content' => ['nullable', 'required_without:file', 'string', 'max:'.(int) config('benchmarks.import_max_bytes')],
            'name' => ['nullable', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:2000'],
            'source_url' => ['nullable', 'url:http,https', 'max:2048'],
            'license' => ['nullable', 'string', 'max:191'],
            'provenance' => ['nullable', 'string', 'max:4000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'format.in' => 'Unknown import format. Use json or jsonl.',
            'file.required_without' => 'Upload a file or paste the import content.',
            'content.required_without' => 'Upload a file or paste the import content.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            if ($this->importFormat() === null) {
                $validator->errors()->add('format', 'Unknown import format. Choose json or jsonl, or upload a .json/.jsonl file.');
            }
        });
    }

    public function importFormat(): ?string
    {
        $format = $this->input('format');

        return BenchmarkDatasetImporter::inferFormat(
            is_string($format) ? $format : null,
            $this->file('file')?->getClientOriginalName(),
        );
    }

    public function importContent(): string
    {
        $file = $this->file('file');

        if ($file !== null) {
            return (string) $file->get();
        }

        return (string) $this->input('content', '');
    }

    /**
     * @return array<string, string|null>
     */
    public function datasetAttributes(): array
    {
        /** @var array<string, string|null> $attributes */
        $attributes = $this->safe()->only(['name', 'description', 'source_url', 'license', 'provenance']);

        return $attributes;
    }
}
