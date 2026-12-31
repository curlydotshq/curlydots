<?php

namespace App\Modules\AiUsage\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TeamAiUsageData extends Data
{
    /** @var array<int, TeamAiUsageModelData> */
    public array $models;

    /** @var array<int, TeamAiUsageRecordData> */
    public array $records;

    /** @var array<int, TeamAiUsageDailyData> */
    public array $daily;

    /** @var array<int, TeamAiUsageProjectData> */
    public array $projects;

    /**
     * @param  array<int, TeamAiUsageModelData>  $models
     * @param  array<int, TeamAiUsageRecordData>  $records
     * @param  array<int, TeamAiUsageDailyData>  $daily
     * @param  array<int, TeamAiUsageProjectData>  $projects
     */
    public function __construct(
        public string $month,
        public bool $billing_enabled,
        public int $markup_percent,
        public TeamAiUsageTotalsData $totals,
        array $models,
        array $records,
        public int $page,
        public int $last_page,
        array $daily = [],
        array $projects = [],
    ) {
        $this->models = $models;
        $this->records = $records;
        $this->daily = $daily;
        $this->projects = $projects;
    }
}
