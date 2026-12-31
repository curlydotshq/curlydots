<?php

namespace App\Modules\Benchmarks\Services;

use App\Modules\Benchmarks\Enums\BenchmarkErrorCategory;
use App\Modules\Benchmarks\Enums\BenchmarkErrorSeverity;
use App\Modules\Benchmarks\Enums\BenchmarkVerdict;
use App\Modules\Benchmarks\Exceptions\InvalidBenchmarkJudgmentException;

/**
 * Validates judge output strictly. Malformed or self-contradictory judgments are
 * rejected instead of being interpreted, so they can never count as a pass.
 */
class BenchmarkJudgmentValidator
{
    private const MAX_ERRORS = 30;

    private const MAX_SPAN_LENGTH = 2000;

    private const MAX_TEXT_LENGTH = 4000;

    /**
     * @param  array<mixed>|null  $structured
     * @return array{verdict: string, rationale: string, errors: list<array{category: string, severity: string, span: string, explanation: string, source: string}>}
     */
    public function validate(?array $structured): array
    {
        if ($structured === null) {
            throw new InvalidBenchmarkJudgmentException('Judge returned no structured output.');
        }

        $verdict = is_string($structured['verdict'] ?? null) ? BenchmarkVerdict::tryFrom($structured['verdict']) : null;
        if ($verdict === null) {
            throw new InvalidBenchmarkJudgmentException('Judge verdict is missing or not one of: '.implode(', ', BenchmarkVerdict::values()).'.');
        }

        $rationale = $structured['rationale'] ?? null;
        if (! is_string($rationale) || mb_strlen($rationale) > self::MAX_TEXT_LENGTH) {
            throw new InvalidBenchmarkJudgmentException('Judge rationale is missing or too long.');
        }

        $rawErrors = $structured['errors'] ?? null;
        if (! is_array($rawErrors) || ! array_is_list($rawErrors) || count($rawErrors) > self::MAX_ERRORS) {
            throw new InvalidBenchmarkJudgmentException('Judge errors must be a list with at most '.self::MAX_ERRORS.' entries.');
        }

        $errors = [];
        $severities = [];

        foreach ($rawErrors as $index => $rawError) {
            $errors[] = $this->validateError($rawError, $index);
            $severities[] = BenchmarkErrorSeverity::from($errors[$index]['severity']);
        }

        $this->assertConsistent($verdict, BenchmarkErrorSeverity::highest($severities));

        return [
            'verdict' => $verdict->value,
            'rationale' => trim($rationale),
            'errors' => $errors,
        ];
    }

    /**
     * Adds deterministic findings. They can only escalate a verdict, never soften it.
     *
     * @param  array{verdict: string, rationale: string, errors: list<array{category: string, severity: string, span: string, explanation: string, source: string}>}  $judgment
     * @param  list<array{category: string, severity: string, span: string, explanation: string, source: string}>  $deterministicErrors
     * @return array{verdict: string, rationale: string, errors: list<array{category: string, severity: string, span: string, explanation: string, source: string}>}
     */
    public function withDeterministicErrors(array $judgment, array $deterministicErrors): array
    {
        if ($deterministicErrors === []) {
            return $judgment;
        }

        $errors = [...$judgment['errors'], ...$deterministicErrors];
        $highest = BenchmarkErrorSeverity::highest(array_map(
            static fn (array $error): BenchmarkErrorSeverity => BenchmarkErrorSeverity::from($error['severity']),
            $errors,
        ));

        $currentVerdict = BenchmarkVerdict::from($judgment['verdict']);
        $escalatedVerdict = BenchmarkVerdict::fromSeverity($highest);

        $verdict = $currentVerdict === BenchmarkVerdict::NeedsContext && ! $escalatedVerdict->isMajorOrCritical()
            ? $currentVerdict
            : $escalatedVerdict;

        return [
            'verdict' => $verdict->value,
            'rationale' => $judgment['rationale'],
            'errors' => $errors,
        ];
    }

    /**
     * @return array{category: string, severity: string, span: string, explanation: string, source: string}
     */
    private function validateError(mixed $rawError, int $index): array
    {
        if (! is_array($rawError)) {
            throw new InvalidBenchmarkJudgmentException("Judge error #{$index} is not an object.");
        }

        $category = is_string($rawError['category'] ?? null) ? BenchmarkErrorCategory::tryFrom($rawError['category']) : null;
        if ($category === null) {
            throw new InvalidBenchmarkJudgmentException("Judge error #{$index} has an unknown category.");
        }

        $severity = is_string($rawError['severity'] ?? null) ? BenchmarkErrorSeverity::tryFrom($rawError['severity']) : null;
        if ($severity === null) {
            throw new InvalidBenchmarkJudgmentException("Judge error #{$index} has an unknown severity.");
        }

        $span = $rawError['span'] ?? '';
        if (! is_string($span) || mb_strlen($span) > self::MAX_SPAN_LENGTH) {
            throw new InvalidBenchmarkJudgmentException("Judge error #{$index} has an invalid span.");
        }

        $explanation = $rawError['explanation'] ?? null;
        if (! is_string($explanation) || trim($explanation) === '' || mb_strlen($explanation) > self::MAX_TEXT_LENGTH) {
            throw new InvalidBenchmarkJudgmentException("Judge error #{$index} needs a non-empty explanation.");
        }

        return [
            'category' => $category->value,
            'severity' => $severity->value,
            'span' => $span,
            'explanation' => trim($explanation),
            'source' => 'judge',
        ];
    }

    private function assertConsistent(BenchmarkVerdict $verdict, ?BenchmarkErrorSeverity $highestSeverity): void
    {
        if ($verdict === BenchmarkVerdict::NeedsContext) {
            if ($highestSeverity !== null && $highestSeverity !== BenchmarkErrorSeverity::Minor) {
                throw new InvalidBenchmarkJudgmentException('Judge used needs_context together with major or critical errors.');
            }

            return;
        }

        $expectedVerdict = BenchmarkVerdict::fromSeverity($highestSeverity);

        if ($verdict !== $expectedVerdict) {
            throw new InvalidBenchmarkJudgmentException(sprintf(
                'Judge verdict "%s" is inconsistent with its errors (expected "%s").',
                $verdict->value,
                $expectedVerdict->value,
            ));
        }
    }
}
