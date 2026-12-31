<?php

namespace App\Modules\AiUsage\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Models\Team;
use App\Modules\AiUsage\Data\TeamAiUsageDailyData;
use App\Modules\AiUsage\Data\TeamAiUsageData;
use App\Modules\AiUsage\Data\TeamAiUsageModelData;
use App\Modules\AiUsage\Data\TeamAiUsageProjectData;
use App\Modules\AiUsage\Data\TeamAiUsageRecordData;
use App\Modules\AiUsage\Data\TeamAiUsageTotalsData;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\Billing\Services\UsageCharges;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * The team's own AI usage for one calendar month (UTC), so customers can check every
 * charge against the provider's list price. With billing, each request also shows
 * the AI credit it used. What the provider
 * charges us stays private: every query here names its columns.
 */
class ApiTeamAiUsageController extends Controller
{
    private const PER_PAGE = 25;

    public function __construct(private UsageCharges $charges) {}

    private function billingEnabled(): bool
    {
        return (bool) config('billing.enabled');
    }

    public function show(Request $request, Team $team): TeamAiUsageData
    {
        $validated = $request->validate([
            'month' => ['sometimes', 'date_format:Y-m'],
            'status' => ['sometimes', Rule::enum(AiUsageStatus::class)],
            'project' => ['sometimes', Rule::exists('projects', 'slug')->where('team_id', $team->id)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $start = isset($validated['month'])
            ? Carbon::createFromFormat('!Y-m', $validated['month'], 'UTC')
            : Carbon::now('UTC')->startOfMonth();
        $end = $start->copy()->addMonth();

        $inMonth = fn (): Builder => AiUsageRecord::query()
            ->where('team_id', $team->id)
            ->where('created_at', '>=', $start)
            ->where('created_at', '<', $end);

        $records = $this->filtered($inMonth(), $team, $validated)
            ->when($this->billingEnabled(), fn (Builder $query) => $this->charges->withStoredCharges($query))
            ->addSelect([
                'id', 'team_id', 'project_id', 'translation_key_id', 'language_code', 'feature', 'provider', 'model',
                'processing_mode', 'credential_source', 'status', 'input_tokens', 'cached_input_tokens', 'output_tokens',
                'list_price_usd_micros', 'billed_usd_micros', 'created_at',
            ])
            ->with(['project:id,name', 'translationKey:id,key'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE, page: (int) ($validated['page'] ?? 1));

        return new TeamAiUsageData(
            month: $start->format('Y-m'),
            billing_enabled: $this->billingEnabled(),
            markup_percent: (int) config('ai_usage.markup_percent'),
            totals: $this->totals($inMonth()),
            models: $this->models($inMonth()),
            records: array_map(
                fn (AiUsageRecord $record): TeamAiUsageRecordData => TeamAiUsageRecordData::fromModel($record, $this->billingEnabled() ? $this->charges : null),
                $records->items(),
            ),
            page: $records->currentPage(),
            last_page: $records->lastPage(),
            daily: $this->daily($inMonth(), $start, $end),
            projects: $this->projects($inMonth()),
        );
    }

    /**
     * The filters narrow the listed requests only; the totals always cover the whole month.
     *
     * @param  Builder<AiUsageRecord>  $query
     * @param  array{status?: string, project?: string}  $filters
     * @return Builder<AiUsageRecord>
     */
    private function filtered(Builder $query, Team $team, array $filters): Builder
    {
        $status = $filters['status'] ?? null;
        $project = $filters['project'] ?? null;

        return $query
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->when($project !== null, fn (Builder $query) => $query->whereIn(
                'project_id', $team->projects()->where('slug', $project)->select('id'),
            ));
    }

    private function chargeSumSql(): string
    {
        return "COALESCE(SUM({$this->charges->chargeSql()}), 0) as charged_usd_micros";
    }

    /**
     * @param  Builder<AiUsageRecord>  $query
     */
    private function totals(Builder $query): TeamAiUsageTotalsData
    {
        $row = $query->toBase()
            ->selectRaw('COUNT(*) as requests')
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as failed_requests', [AiUsageStatus::Failed->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN credential_source = ? THEN 1 ELSE 0 END), 0) as team_key_requests', [AiCredentialSource::Team->value])
            ->selectRaw('COALESCE(SUM(input_tokens), 0) as input_tokens')
            ->selectRaw('COALESCE(SUM(output_tokens), 0) as output_tokens')
            ->selectRaw('COALESCE(SUM(list_price_usd_micros), 0) as list_price_usd_micros')
            ->selectRaw('COALESCE(SUM(billed_usd_micros), 0) as billed_usd_micros')
            ->selectRaw($this->chargeSumSql())
            ->first();

        return new TeamAiUsageTotalsData(
            requests: (int) ($row->requests ?? 0),
            failed_requests: (int) ($row->failed_requests ?? 0),
            team_key_requests: (int) ($row->team_key_requests ?? 0),
            input_tokens: (int) ($row->input_tokens ?? 0),
            output_tokens: (int) ($row->output_tokens ?? 0),
            list_price_usd_micros: (int) ($row->list_price_usd_micros ?? 0),
            billed_usd_micros: (int) ($row->billed_usd_micros ?? 0),
            charged_usd_micros: $this->billingEnabled() ? (int) ($row->charged_usd_micros ?? 0) : null,
        );
    }

    /**
     * Covers requests on the team's own key only: which models CurlyDots runs on its keys is not disclosed.
     *
     * @param  Builder<AiUsageRecord>  $query
     * @return list<TeamAiUsageModelData>
     */
    private function models(Builder $query): array
    {
        return array_values($query->toBase()
            ->where('credential_source', AiCredentialSource::Team->value)
            ->select(['provider', 'model'])
            ->selectRaw('COUNT(*) as requests')
            ->selectRaw('COALESCE(SUM(input_tokens), 0) as input_tokens')
            ->selectRaw('COALESCE(SUM(output_tokens), 0) as output_tokens')
            ->selectRaw('COALESCE(SUM(list_price_usd_micros), 0) as list_price_usd_micros')
            ->selectRaw('COALESCE(SUM(billed_usd_micros), 0) as billed_usd_micros')
            ->selectRaw($this->chargeSumSql())
            ->groupBy('provider', 'model')
            ->orderByDesc('billed_usd_micros')
            ->orderByDesc('requests')
            ->get()
            ->map(fn (object $row): TeamAiUsageModelData => new TeamAiUsageModelData(
                provider: (string) $row->provider,
                model: (string) $row->model,
                requests: (int) $row->requests,
                input_tokens: (int) $row->input_tokens,
                output_tokens: (int) $row->output_tokens,
                list_price_usd_micros: (int) $row->list_price_usd_micros,
                billed_usd_micros: (int) $row->billed_usd_micros,
                charged_usd_micros: $this->billingEnabled() ? (int) $row->charged_usd_micros : null,
            ))
            ->all());
    }

    /**
     * Returns one entry per UTC calendar day of the selected month, including days without usage.
     *
     * @param  Builder<AiUsageRecord>  $query
     * @return list<TeamAiUsageDailyData>
     */
    private function daily(Builder $query, Carbon $start, Carbon $end): array
    {
        $rows = $query->toBase()
            ->selectRaw('DATE(created_at) as day')
            ->selectRaw('COUNT(*) as requests')
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as failed_requests', [AiUsageStatus::Failed->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN credential_source = ? THEN 1 ELSE 0 END), 0) as team_key_requests', [AiCredentialSource::Team->value])
            ->selectRaw('COALESCE(SUM(input_tokens), 0) as input_tokens')
            ->selectRaw('COALESCE(SUM(output_tokens), 0) as output_tokens')
            ->selectRaw('COALESCE(SUM(list_price_usd_micros), 0) as list_price_usd_micros')
            ->selectRaw('COALESCE(SUM(billed_usd_micros), 0) as billed_usd_micros')
            ->selectRaw($this->chargeSumSql())
            ->groupBy('day')
            ->get()
            ->keyBy(static fn (object $row): string => (string) $row->day);

        $days = [];
        $lastDay = $end->copy()->subDay();
        for ($day = $start->copy(); $day->lte($lastDay); $day->addDay()) {
            $date = $day->toDateString();
            $row = $rows->get($date);
            $days[] = new TeamAiUsageDailyData(
                date: $date,
                requests: (int) ($row->requests ?? 0),
                failed_requests: (int) ($row->failed_requests ?? 0),
                team_key_requests: (int) ($row->team_key_requests ?? 0),
                input_tokens: (int) ($row->input_tokens ?? 0),
                output_tokens: (int) ($row->output_tokens ?? 0),
                list_price_usd_micros: (int) ($row->list_price_usd_micros ?? 0),
                billed_usd_micros: (int) ($row->billed_usd_micros ?? 0),
                charged_usd_micros: $this->billingEnabled() ? (int) ($row->charged_usd_micros ?? 0) : null,
            );
        }

        return $days;
    }

    /**
     * @param  Builder<AiUsageRecord>  $query
     * @return list<TeamAiUsageProjectData>
     */
    private function projects(Builder $query): array
    {
        $rows = $query->toBase()
            ->select('project_id')
            ->selectRaw('COUNT(*) as requests')
            ->selectRaw('COALESCE(SUM(CASE WHEN status = ? THEN 1 ELSE 0 END), 0) as failed_requests', [AiUsageStatus::Failed->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN credential_source = ? THEN 1 ELSE 0 END), 0) as team_key_requests', [AiCredentialSource::Team->value])
            ->selectRaw('COALESCE(SUM(input_tokens), 0) as input_tokens')
            ->selectRaw('COALESCE(SUM(output_tokens), 0) as output_tokens')
            ->selectRaw('COALESCE(SUM(list_price_usd_micros), 0) as list_price_usd_micros')
            ->selectRaw('COALESCE(SUM(billed_usd_micros), 0) as billed_usd_micros')
            ->selectRaw($this->chargeSumSql())
            ->groupBy('project_id')
            ->orderByDesc('billed_usd_micros')
            ->orderByDesc('requests')
            ->get();

        $projectIds = $rows->pluck('project_id')->filter()->all();
        $projectsById = $projectIds === []
            ? collect()
            : Project::query()->whereIn('id', $projectIds)->get(['id', 'name', 'slug'])->keyBy('id');

        return array_values($rows
            ->map(function (object $row) use ($projectsById): TeamAiUsageProjectData {
                $project = $row->project_id === null ? null : $projectsById->get((int) $row->project_id);

                return new TeamAiUsageProjectData(
                    project_id: $row->project_id === null ? null : (int) $row->project_id,
                    project_name: $project?->name,
                    project_slug: $project?->slug,
                    requests: (int) $row->requests,
                    failed_requests: (int) $row->failed_requests,
                    team_key_requests: (int) $row->team_key_requests,
                    input_tokens: (int) $row->input_tokens,
                    output_tokens: (int) $row->output_tokens,
                    list_price_usd_micros: (int) $row->list_price_usd_micros,
                    billed_usd_micros: (int) $row->billed_usd_micros,
                    charged_usd_micros: $this->billingEnabled() ? (int) $row->charged_usd_micros : null,
                );
            })
            ->all());
    }
}
