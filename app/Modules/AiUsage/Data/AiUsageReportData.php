<?php

namespace App\Modules\AiUsage\Data;

use Spatie\LaravelData\Resource;

/**
 * Superadmin AI usage report. Money values are USD micros; see AiUsageReport for
 * the metrics every totals, daily, team, project, and model entry carries.
 */
class AiUsageReportData extends Resource
{
    /**
     * @param  array<string, int>  $totals
     * @param  list<array<string, int|string>>  $daily
     * @param  list<array<string, mixed>>  $teams
     * @param  list<array<string, int|string>>  $models
     * @param  list<array{provider: string, model: string, error_code: string|null, requests: int, last_failed_at: string}>  $failures
     */
    public function __construct(
        public string $from,
        public string $to,
        public int $markup_percent,
        /** @var array<string, int> */
        public array $totals,
        /** @var list<array<string, int|string>> */
        public array $daily,
        /** @var list<array<string, mixed>> */
        public array $teams,
        /** @var list<array<string, int|string>> */
        public array $models,
        /** @var list<array<string, int|string|null>> */
        public array $failures,
        public ?OpenAiReconciliationData $openai_reconciliation,
    ) {}
}
