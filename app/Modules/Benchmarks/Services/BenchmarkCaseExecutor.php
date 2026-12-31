<?php

namespace App\Modules\Benchmarks\Services;

use App\Modules\Benchmarks\Enums\BenchmarkResultStatus;
use App\Modules\Benchmarks\Exceptions\InvalidBenchmarkJudgmentException;
use App\Modules\Benchmarks\Models\BenchmarkResult;
use Illuminate\Support\Str;
use Prism\Prism\Contracts\Schema;
use Prism\Prism\Schema\RawSchema;
use Throwable;

/**
 * Executes one claimed result: pipeline stages in order, then the judge.
 * Progress and usage are persisted after every model call so partial spend
 * survives later failures.
 */
class BenchmarkCaseExecutor
{
    public const IN_FLIGHT_REASON = 'The call started but no usage was recorded yet; if the worker stopped, the provider may still have billed it.';

    public function __construct(
        private readonly BenchmarkModelClient $client,
        private readonly BenchmarkPromptBuilder $prompts,
        private readonly BenchmarkJudgmentValidator $validator,
        private readonly PlaceholderIntegrityChecker $placeholders,
    ) {}

    public function execute(BenchmarkResult $result): void
    {
        $run = $result->run;
        $caseSnapshot = $result->case_snapshot;

        /** @var list<array{role: string, provider: string, model: string, instructions: string|null, input_price_per_million: float|null, output_price_per_million: float|null}> $stages */
        $stages = $run->pipeline_snapshot['stages'] ?? [];

        if ($stages === []) {
            $this->fail($result, BenchmarkResult::FAILURE_STAGE_EXECUTION, 'Pipeline snapshot has no stages.');

            return;
        }

        $stageOutputs = [];
        $draft = null;

        foreach ($stages as $index => $stage) {
            $stageOutputs[$index] = $this->inFlightStageOutput($index, $stage, $draft);
            $this->storePipelineProgress($result, $stageOutputs);

            $startedAt = hrtime(true);
            $response = null;
            $error = null;

            try {
                $response = $this->client->generate(
                    provider: $stage['provider'],
                    model: $stage['model'],
                    systemPrompt: (string) ($run->pipeline_snapshot['system_prompts'][$stage['role']] ?? $this->prompts->stageSystemPrompt($stage['role'])),
                    prompt: $this->prompts->stagePrompt($caseSnapshot, $stage, $draft),
                    schema: $this->prompts->stageSchema(),
                );
            } catch (Throwable $exception) {
                $error = $this->describe($exception);
            }

            $translation = $response !== null ? $this->stringField($response->structured, 'translation') : null;

            if ($error === null && $translation === null) {
                $error = 'Stage returned malformed output without a translation.';
            }

            $stageOutputs[$index] = [
                'index' => $index,
                'role' => $stage['role'],
                'provider' => $stage['provider'],
                'model' => $stage['model'],
                'input' => $draft,
                'output' => $translation,
                'notes' => $response !== null ? $this->stringField($response->structured, 'notes') : null,
                'raw' => $response?->structured,
                'prompt_tokens' => $response?->promptTokens,
                'completion_tokens' => $response?->completionTokens,
                'cache_read_input_tokens' => $response?->cacheReadInputTokens,
                'cache_write_input_tokens' => $response?->cacheWriteInputTokens,
                'thought_tokens' => $response?->thoughtTokens,
                'latency_ms' => $this->elapsedMilliseconds($startedAt),
                'cost' => $this->cost($response, $stage['input_price_per_million'] ?? null, $stage['output_price_per_million'] ?? null),
                'cost_unknown_reason' => $this->costUnknownReason($response, $stage['input_price_per_million'] ?? null, $stage['output_price_per_million'] ?? null),
                'error' => $error,
                'in_flight' => false,
            ];

            $this->storePipelineProgress($result, $stageOutputs);

            if ($error !== null) {
                $this->fail($result, BenchmarkResult::FAILURE_STAGE_EXECUTION, sprintf('Stage %d (%s): %s', $index + 1, $stage['role'], $error));

                return;
            }

            $draft = $translation;
        }

        $result->final_translation = $draft;
        $result->save();

        $this->judge($result, (string) $draft);
    }

    private function judge(BenchmarkResult $result, string $candidate): void
    {
        $judge = $result->run->judge_snapshot;

        $result->judge_latency_ms = 0;
        $result->judge_prompt_tokens = null;
        $result->judge_completion_tokens = null;
        $result->judge_cost = null;
        $result->judge_output = $this->judgeOutput(null, null, null, self::IN_FLIGHT_REASON, inFlight: true);
        $result->save();

        $startedAt = hrtime(true);
        $response = null;

        try {
            $response = $this->client->generate(
                provider: $judge['provider'],
                model: $judge['model'],
                systemPrompt: (string) ($judge['system_prompt'] ?? $this->prompts->judgeSystemPrompt()),
                prompt: $this->prompts->judgePrompt($result->case_snapshot, $candidate),
                schema: $this->judgeSchema($judge),
            );
        } catch (Throwable $exception) {
            $result->judge_latency_ms = $this->elapsedMilliseconds($startedAt);
            $result->judge_output = $this->judgeOutput(null, null, $this->describe($exception), 'The provider did not report token usage.');
            $this->fail($result, BenchmarkResult::FAILURE_STAGE_JUDGE, 'Judge call failed: '.$this->describe($exception));

            return;
        }

        $inputPrice = $judge['input_price_per_million'] ?? null;
        $outputPrice = $judge['output_price_per_million'] ?? null;
        $costUnknownReason = $this->costUnknownReason($response, $inputPrice, $outputPrice);

        $result->judge_latency_ms = $this->elapsedMilliseconds($startedAt);
        $result->judge_prompt_tokens = $response->promptTokens;
        $result->judge_completion_tokens = $response->completionTokens;
        $result->judge_cost = $this->formatCost($this->cost($response, $inputPrice, $outputPrice));

        try {
            $judgment = $this->validator->validate($response->structured);
        } catch (InvalidBenchmarkJudgmentException $exception) {
            $result->judge_output = $this->judgeOutput($response, null, $exception->getMessage(), $costUnknownReason);
            $this->fail($result, BenchmarkResult::FAILURE_STAGE_JUDGE, 'Invalid judgment: '.$exception->getMessage());

            return;
        }

        $judgment = $this->validator->withDeterministicErrors(
            $judgment,
            $this->placeholders->check((string) $result->case_snapshot['source_text'], $candidate),
        );

        $result->judge_output = $this->judgeOutput($response, $judgment['rationale'], null, $costUnknownReason);
        $result->auto_verdict = $judgment['verdict'];
        $result->auto_errors = $judgment['errors'];
        $result->status = BenchmarkResultStatus::Completed;
        $result->failure_stage = null;
        $result->error_message = null;
        $result->save();
    }

    /**
     * Recorded before a stage call starts, so a worker killed mid-call leaves an
     * explicit "usage unknown" entry instead of silently omitting a possibly billed call.
     *
     * @param  array{role: string, provider: string, model: string}  $stage
     * @return array<string, mixed>
     */
    private function inFlightStageOutput(int $index, array $stage, ?string $draft): array
    {
        return [
            'index' => $index,
            'role' => $stage['role'],
            'provider' => $stage['provider'],
            'model' => $stage['model'],
            'input' => $draft,
            'output' => null,
            'notes' => null,
            'raw' => null,
            'prompt_tokens' => null,
            'completion_tokens' => null,
            'cache_read_input_tokens' => null,
            'cache_write_input_tokens' => null,
            'thought_tokens' => null,
            'latency_ms' => 0,
            'cost' => null,
            'cost_unknown_reason' => self::IN_FLIGHT_REASON,
            'error' => null,
            'in_flight' => true,
        ];
    }

    /**
     * @return array{raw: array<mixed>|null, rationale: string|null, error: string|null, usage: array<string, int|null>|null, cost_unknown_reason: string|null, in_flight: bool}
     */
    private function judgeOutput(?BenchmarkModelResponse $response, ?string $rationale, ?string $error, ?string $costUnknownReason, bool $inFlight = false): array
    {
        return [
            'raw' => $response?->structured,
            'rationale' => $rationale,
            'error' => $error,
            'usage' => $response?->usage(),
            'cost_unknown_reason' => $costUnknownReason,
            'in_flight' => $inFlight,
        ];
    }

    /**
     * Uses the schema frozen into the run. The typed builder schema is only reused
     * when it is identical, because some providers map typed schemas more precisely.
     *
     * @param  array<string, mixed>  $judge
     */
    private function judgeSchema(array $judge): Schema
    {
        $currentSchema = $this->prompts->judgeSchema();

        if (! is_array($judge['schema'] ?? null) || $judge['schema'] == $currentSchema->toArray()) {
            return $currentSchema;
        }

        return new RawSchema((string) ($judge['schema_name'] ?? $currentSchema->name()), $judge['schema']);
    }

    /**
     * @param  array<int, array<string, mixed>>  $stageOutputs
     */
    private function storePipelineProgress(BenchmarkResult $result, array $stageOutputs): void
    {
        $promptTokens = array_filter(array_column($stageOutputs, 'prompt_tokens'), 'is_int');
        $completionTokens = array_filter(array_column($stageOutputs, 'completion_tokens'), 'is_int');
        $costs = array_column($stageOutputs, 'cost');

        $result->stage_outputs = $stageOutputs;
        $result->pipeline_prompt_tokens = $promptTokens === [] ? null : array_sum($promptTokens);
        $result->pipeline_completion_tokens = $completionTokens === [] ? null : array_sum($completionTokens);
        $result->pipeline_cost = in_array(null, $costs, true) ? null : $this->formatCost(array_sum($costs));
        $result->pipeline_latency_ms = array_sum(array_column($stageOutputs, 'latency_ms'));
        $result->save();
    }

    private function fail(BenchmarkResult $result, string $stage, string $message): void
    {
        $result->status = BenchmarkResultStatus::Failed;
        $result->failure_stage = $stage;
        $result->error_message = Str::limit($message, 1000);
        $result->save();
    }

    /**
     * Cost stays unknown (null) unless both base token counts and both explicit base
     * rates exist and no extra billed category (cached input, reasoning) was used,
     * because only base rates can be configured and partial sums would understate spend.
     */
    private function cost(?BenchmarkModelResponse $response, mixed $inputPrice, mixed $outputPrice): ?float
    {
        if ($response === null || $this->costUnknownReason($response, $inputPrice, $outputPrice) !== null) {
            return null;
        }

        return round(
            ((int) $response->promptTokens / 1_000_000) * (float) $inputPrice + ((int) $response->completionTokens / 1_000_000) * (float) $outputPrice,
            6,
        );
    }

    private function costUnknownReason(?BenchmarkModelResponse $response, mixed $inputPrice, mixed $outputPrice): ?string
    {
        if ($response === null || $response->promptTokens === null || $response->completionTokens === null) {
            return 'The provider did not report token usage.';
        }

        if ($response->hasExtraBilledTokens()) {
            return 'The call used cached-input or reasoning tokens, which have no configured rate.';
        }

        if (! is_numeric($inputPrice) || ! is_numeric($outputPrice)) {
            return 'No explicit input and output rates are configured.';
        }

        return null;
    }

    private function formatCost(?float $cost): ?string
    {
        return $cost === null ? null : number_format($cost, 6, '.', '');
    }

    /**
     * @param  array<mixed>|null  $structured
     */
    private function stringField(?array $structured, string $field): ?string
    {
        $value = $structured[$field] ?? null;

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }

    private function elapsedMilliseconds(int|float $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }

    private function describe(Throwable $exception): string
    {
        return Str::limit(class_basename($exception).': '.$exception->getMessage(), 500);
    }
}
