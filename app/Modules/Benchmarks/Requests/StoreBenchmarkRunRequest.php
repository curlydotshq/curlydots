<?php

namespace App\Modules\Benchmarks\Requests;

use App\Models\Team;
use App\Modules\Benchmarks\Enums\BenchmarkProvider;
use App\Modules\Benchmarks\Models\BenchmarkPipeline;
use App\Modules\Benchmarks\Services\BenchmarkQueueConfiguration;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreBenchmarkRunRequest extends FormRequest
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
        $teamId = $this->team()->id;

        return [
            'dataset_id' => ['required', 'string', Rule::exists('benchmark_datasets', 'public_id')->where('team_id', $teamId)],
            'pipeline_id' => ['required', 'string', Rule::exists('benchmark_pipelines', 'public_id')->where('team_id', $teamId)],
            'judge_provider' => ['required', 'string', Rule::in(BenchmarkProvider::values())],
            'judge_model' => ['required', 'string', 'max:120', 'regex:'.StoreBenchmarkPipelineRequest::MODEL_ID_PATTERN],
            'judge_input_price_per_million' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'judge_output_price_per_million' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'split' => ['required', 'string', Rule::in(['test', 'dev'])],
            'direction' => ['required', 'string', Rule::in(['all', ...config('benchmarks.supported_directions')])],
            'max_cases' => ['nullable', 'integer', 'min:1', 'max:'.(int) config('benchmarks.max_cases_per_run')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'dataset_id.exists' => 'Dataset not found in this team.',
            'pipeline_id.exists' => 'Pipeline not found in this team.',
            'max_cases.max' => 'A run can contain at most '.(int) config('benchmarks.max_cases_per_run').' cases.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $unsupportedQueueReason = app(BenchmarkQueueConfiguration::class)->unsupportedReason();
            if ($unsupportedQueueReason !== null) {
                $validator->errors()->add('queue', $unsupportedQueueReason);
            }

            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $judgeProvider = BenchmarkProvider::from((string) $this->input('judge_provider'));
            if (! $judgeProvider->isConfigured()) {
                $validator->errors()->add('judge_provider', "Provider {$judgeProvider->value} is not configured on the server.");
            }

            $pipeline = BenchmarkPipeline::query()
                ->where('team_id', $this->team()->id)
                ->where('public_id', (string) $this->input('pipeline_id'))
                ->first();

            foreach ($pipeline === null ? [] : $pipeline->stages as $index => $stage) {
                $provider = BenchmarkProvider::tryFrom($stage['provider']);
                if ($provider === null || ! $provider->isConfigured()) {
                    $validator->errors()->add('pipeline_id', sprintf('Stage %d provider %s is not configured on the server.', $index + 1, $stage['provider']));
                }
            }
        });
    }

    /**
     * @return array{split: string, direction: string, max_cases: int, judge_provider: string, judge_model: string, judge_input_price_per_million: float|int|string|null, judge_output_price_per_million: float|int|string|null}
     */
    public function runOptions(): array
    {
        $validated = $this->validated();

        return [
            'split' => $validated['split'],
            'direction' => $validated['direction'],
            'max_cases' => (int) ($validated['max_cases'] ?? config('benchmarks.default_cases_per_run')),
            'judge_provider' => $validated['judge_provider'],
            'judge_model' => trim($validated['judge_model']),
            'judge_input_price_per_million' => $validated['judge_input_price_per_million'] ?? null,
            'judge_output_price_per_million' => $validated['judge_output_price_per_million'] ?? null,
        ];
    }

    private function team(): Team
    {
        /** @var Team $team */
        $team = $this->route('team');

        return $team;
    }
}
