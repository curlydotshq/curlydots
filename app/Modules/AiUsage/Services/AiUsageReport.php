<?php

namespace App\Modules\AiUsage\Services;

use App\Models\Project;
use App\Models\Team;
use App\Modules\AiUsage\Data\AiUsageReportData;
use App\Modules\AiUsage\Data\OpenAiReconciliationData;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiUsageFeature;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Models\AiUsageRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Aggregates the AI usage ledger for the superadmin dashboard.
 *
 * List price and batch share only count requests made with the platform's provider
 * key, because those are the requests whose margin we earn. Requests made with a
 * team's own key are counted separately: they cost us nothing and bill nothing.
 *
 * @phpstan-type Metrics array{
 *     requests: int,
 *     failed_requests: int,
 *     platform_requests: int,
 *     batch_requests: int,
 *     team_key_requests: int,
 *     input_tokens: int,
 *     cached_input_tokens: int,
 *     output_tokens: int,
 *     list_price_usd_micros: int,
 *     batch_list_price_usd_micros: int,
 *     batch_savings_usd_micros: int,
 *     provider_cost_usd_micros: int,
 *     billed_usd_micros: int,
 *     margin_usd_micros: int,
 *     team_key_list_price_usd_micros: int,
 * }
 */
class AiUsageReport
{
    private const METRIC_COLUMNS = [
        'requests',
        'failed_requests',
        'platform_requests',
        'batch_requests',
        'team_key_requests',
        'input_tokens',
        'cached_input_tokens',
        'output_tokens',
        'list_price_usd_micros',
        'batch_list_price_usd_micros',
        'batch_savings_usd_micros',
        'provider_cost_usd_micros',
        'billed_usd_micros',
        'team_key_list_price_usd_micros',
    ];

    public function build(Carbon $from, Carbon $to, ?AiUsageFeature $feature): AiUsageReportData
    {
        $start = $from->copy()->startOfDay();
        $end = $to->copy()->endOfDay();
        $records = fn (): Builder => AiUsageRecord::query()
            ->whereBetween('created_at', [$start, $end])
            ->when($feature !== null, fn (Builder $query) => $query->where('feature', $feature?->value));

        $teamRows = $this->aggregate($records(), ['team_id']);
        $projectRows = $this->aggregate($records(), ['team_id', 'project_id']);

        return new AiUsageReportData(
            from: $start->toDateString(),
            to: $end->toDateString(),
            markup_percent: (int) config('ai_usage.markup_percent'),
            openai_reconciliation: $feature === null ? $this->reconcileOpenAi($records(), $start, $end) : null,
            totals: $this->metrics($this->aggregate($records(), [])->first()),
            daily: $this->daily($records(), $start, $end),
            teams: $this->teams($teamRows, $projectRows),
            models: array_values($this->aggregate($records(), ['provider', 'model'])
                ->map(fn (stdClass $row): array => ['provider' => (string) $row->provider, 'model' => (string) $row->model, ...$this->metrics($row)])
                ->sortByDesc(fn (array $row): array => [$row['provider_cost_usd_micros'], $row['requests']])
                ->all()),
            failures: array_values($records()
                ->where('status', AiUsageStatus::Failed->value)
                ->selectRaw('provider, model, error_code, COUNT(*) as requests, MAX(created_at) as last_failed_at')
                ->groupBy('provider', 'model', 'error_code')
                ->toBase()
                ->get()
                ->groupBy(fn (stdClass $row): string => json_encode([$row->provider, $row->model, AiUsageFieldFilter::errorCode($row->error_code)], JSON_THROW_ON_ERROR))
                ->map(fn (Collection $rows): array => [
                    'provider' => (string) $rows->first()->provider,
                    'model' => (string) $rows->first()->model,
                    'error_code' => AiUsageFieldFilter::errorCode($rows->first()->error_code),
                    'requests' => (int) $rows->sum('requests'),
                    'last_failed_at' => Carbon::parse((string) $rows->max('last_failed_at'))->toIso8601String(),
                ])
                ->sortByDesc('requests')
                ->all()),
        );
    }

    /**
     * Only compare complete UTC days covered by the dedicated project's Costs API.
     *
     * @param  Builder<AiUsageRecord>  $records
     */
    private function reconcileOpenAi(Builder $records, Carbon $start, Carbon $end): ?OpenAiReconciliationData
    {
        $project = config('ai_usage.openai_project_id');
        if (! $project) {
            return null;
        }

        $costs = DB::table('open_ai_daily_costs')->where('project_id', $project)
            ->whereBetween('day', [$start->toDateString(), $end->toDateString()])
            ->where('day', '<', today('UTC')->toDateString())->orderBy('day')->pluck('cost_usd_micros', 'day');
        if ($costs->isEmpty()) {
            return null;
        }

        $ledger = $records->where('credential_source', AiCredentialSource::Platform->value)
            ->where('provider', 'openai')->whereIn(DB::raw('DATE(created_at)'), $costs->keys())
            ->selectRaw('SUM(provider_cost_usd_micros) as estimated, SUM(billed_usd_micros) as billed')->toBase()->first();
        $reported = (int) $costs->sum();

        return new OpenAiReconciliationData(
            days: $costs->count(),
            through: (string) $costs->keys()->last(),
            reported_usd_micros: $reported,
            estimated_usd_micros: (int) $ledger->estimated,
            difference_usd_micros: $reported - (int) $ledger->estimated,
            margin_usd_micros: (int) $ledger->billed - $reported,
        );
    }

    /**
     * @param  Builder<AiUsageRecord>  $query
     * @param  list<string>  $groups  Select expressions to group by.
     * @param  list<string>|null  $groupBy  Columns or aliases to group by, when they differ from $groups.
     * @return Collection<int, stdClass>
     */
    private function aggregate(Builder $query, array $groups, ?array $groupBy = null): Collection
    {
        $groupBy ??= $groups;
        $platform = sprintf("credential_source = '%s'", AiCredentialSource::Platform->value);
        $teamKey = sprintf("credential_source = '%s'", AiCredentialSource::Team->value);
        $batch = sprintf("%s AND processing_mode = '%s'", $platform, AiProcessingMode::Batch->value);
        $failed = sprintf("status = '%s'", AiUsageStatus::Failed->value);

        $select = implode(', ', [
            ...$groups,
            'COUNT(*) as requests',
            "SUM(CASE WHEN {$failed} THEN 1 ELSE 0 END) as failed_requests",
            "SUM(CASE WHEN {$platform} THEN 1 ELSE 0 END) as platform_requests",
            "SUM(CASE WHEN {$batch} THEN 1 ELSE 0 END) as batch_requests",
            "SUM(CASE WHEN {$teamKey} THEN 1 ELSE 0 END) as team_key_requests",
            'SUM(input_tokens) as input_tokens',
            'SUM(cached_input_tokens) as cached_input_tokens',
            'SUM(output_tokens) as output_tokens',
            "SUM(CASE WHEN {$platform} THEN list_price_usd_micros ELSE 0 END) as list_price_usd_micros",
            "SUM(CASE WHEN {$batch} THEN list_price_usd_micros ELSE 0 END) as batch_list_price_usd_micros",
            "SUM(CASE WHEN {$batch} THEN list_price_usd_micros - provider_cost_usd_micros ELSE 0 END) as batch_savings_usd_micros",
            'SUM(provider_cost_usd_micros) as provider_cost_usd_micros',
            'SUM(billed_usd_micros) as billed_usd_micros',
            "SUM(CASE WHEN {$teamKey} THEN list_price_usd_micros ELSE 0 END) as team_key_list_price_usd_micros",
        ]);

        return $query->selectRaw($select)->when($groupBy !== [], fn (Builder $q) => $q->groupBy($groupBy))->toBase()->get();
    }

    /**
     * @return Metrics
     */
    private function metrics(?stdClass $row): array
    {
        $metrics = [];
        foreach (self::METRIC_COLUMNS as $column) {
            $metrics[$column] = (int) ($row->{$column} ?? 0);
        }
        $metrics['margin_usd_micros'] = $metrics['billed_usd_micros'] - $metrics['provider_cost_usd_micros'];

        /** @var Metrics $metrics */
        return $metrics;
    }

    /**
     * Returns one entry per calendar day of the period, including days without usage.
     *
     * @param  Builder<AiUsageRecord>  $query
     * @return list<array<string, int|string>>
     */
    private function daily(Builder $query, Carbon $start, Carbon $end): array
    {
        $rows = $this->aggregate($query, ['DATE(created_at) as day'], ['day'])
            ->keyBy(fn (stdClass $row): string => (string) $row->day);

        $days = [];
        for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
            $date = $day->toDateString();
            $days[] = ['date' => $date, ...$this->metrics($rows->get($date))];
        }

        return $days;
    }

    /**
     * @param  Collection<int, stdClass>  $teamRows
     * @param  Collection<int, stdClass>  $projectRows
     * @return list<array<string, mixed>>
     */
    private function teams(Collection $teamRows, Collection $projectRows): array
    {
        $teams = Team::query()->whereIn('id', $teamRows->pluck('team_id')->filter())->get(['id', 'name', 'slug'])->keyBy('id');
        $projects = Project::query()->whereIn('id', $projectRows->pluck('project_id')->filter())->pluck('name', 'id');
        $projectsByTeam = $projectRows->groupBy(fn (stdClass $row): string => (string) $row->team_id);

        return array_values($teamRows
            ->map(function (stdClass $row) use ($teams, $projects, $projectsByTeam): array {
                $team = $row->team_id === null ? null : $teams->get((int) $row->team_id);

                return [
                    'team_id' => $row->team_id === null ? null : (int) $row->team_id,
                    'team_name' => $team?->name,
                    'team_slug' => $team?->slug,
                    ...$this->metrics($row),
                    'projects' => $projectsByTeam->get((string) $row->team_id, collect())
                        ->map(fn (stdClass $projectRow): array => [
                            'project_id' => $projectRow->project_id === null ? null : (int) $projectRow->project_id,
                            'project_name' => $projectRow->project_id === null ? null : $projects->get((int) $projectRow->project_id),
                            ...$this->metrics($projectRow),
                        ])
                        ->sortByDesc(fn (array $project): array => [$project['billed_usd_micros'], $project['provider_cost_usd_micros'], $project['requests']])
                        ->values()
                        ->all(),
                ];
            })
            ->sortByDesc(fn (array $team): array => [$team['billed_usd_micros'], $team['provider_cost_usd_micros'], $team['requests']])
            ->all());
    }
}
