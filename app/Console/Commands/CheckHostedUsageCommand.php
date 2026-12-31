<?php

namespace App\Console\Commands;

use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\Billing\Services\HostedSpend;
use App\Modules\Translations\Enums\AiTranslationBatchItemStatus;
use App\Modules\Translations\Models\AiTranslationBatchItem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CheckHostedUsageCommand extends Command
{
    protected $signature = 'billing:check-hosted-usage {--current : Only check the current budget}';

    protected $description = 'Report budget pressure, unexpected provider costs, losses and batch fallback spikes';

    public function handle(): int
    {
        if (! config('billing.enabled')) {
            return self::SUCCESS;
        }

        $alerts = [];
        foreach (config('billing.daily_limit_usd') as $provider => $limit) {
            if ($limit > 0 && HostedSpend::remainingUsdMicros($provider) <= $limit * 200_000) {
                $alerts[] = "{$provider}: at least 80% of today's budget used or reserved";
            }
        }
        if (! $this->option('current')) {
            $alerts = array_merge($alerts, $this->previousDayAlerts());
        }
        if ($alerts === []) {
            return self::SUCCESS;
        }

        $message = implode('; ', $alerts);
        report(new RuntimeException($message));
        $this->warn($message);

        return self::FAILURE;
    }

    /** @return list<string> */
    private function previousDayAlerts(): array
    {
        $alerts = [];
        $end = today('UTC');
        $start = $end->copy()->subDay();
        $costs = AiUsageRecord::query()->where('credential_source', AiCredentialSource::Platform)
            ->where('created_at', '>=', $start)->where('created_at', '<', $end)
            ->selectRaw('provider, SUM(provider_cost_usd_micros) AS cost, SUM(billed_usd_micros) AS billed')
            ->groupBy('provider')->toBase()->get()->keyBy('provider');

        foreach ($costs as $provider => $row) {
            if ($row->cost > $row->billed) {
                $alerts[] = "{$provider}: negative estimated margin on {$start->toDateString()}";
            }
        }

        $project = config('ai_usage.openai_project_id');
        if ($project) {
            $reported = DB::table('open_ai_daily_costs')->where('project_id', $project)->where('day', $start->toDateString())->value('cost_usd_micros');
            $estimated = (int) ($costs->get('openai')->cost ?? 0);
            if ($reported === null) {
                $alerts[] = 'Missing OpenAI cost reconciliation for '.$start->toDateString();
            } elseif ($reported > $estimated) {
                $alerts[] = sprintf('OpenAI reported $%.6f above estimate on %s', ($reported - $estimated) / 1_000_000, $start->toDateString());
            }
        }

        $counts = AiTranslationBatchItem::query()->whereHas('batch', fn ($query) => $query
            ->where('credential_source', AiCredentialSource::Platform)->where('finished_at', '>=', $start)->where('finished_at', '<', $end))
            ->selectRaw('status, COUNT(*) AS items')->groupBy('status')->toBase()->pluck('items', 'status');
        $fallback = (int) $counts->get(AiTranslationBatchItemStatus::Fallback->value, 0);
        $total = $fallback + (int) $counts->get(AiTranslationBatchItemStatus::Completed->value, 0);
        if ($total >= 10 && $fallback * 10 >= $total * 3) {
            $alerts[] = "{$fallback} of {$total} hosted batch items fell back on {$start->toDateString()}";
        }

        return $alerts;
    }
}
