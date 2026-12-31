<?php

namespace App\Console\Commands;

use App\Modules\AiUsage\Contracts\AiSpendKeyLookup;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\Billing\Models\CreditHold;
use App\Modules\Billing\Services\CreditBalanceSpendGate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Every hold must end in a settle or release. A hold still open after its
 * expires_at keeps the team's credit blocked, so it is reconciled against the usage
 * ledger: a request with a successful usage row is settled with it, any other is
 * released (a usage row without a settled hold is still charged as usage). Holds
 * whose request the provider may still process are left alone and reported once
 * they are a day overdue.
 */
class ReportOverdueCreditHoldsCommand extends Command
{
    protected $signature = 'billing:report-overdue-holds';

    protected $description = 'Settle or release expired AI credit holds and report those still in flight a day later';

    public function handle(AiSpendKeyLookup $lookup, CreditBalanceSpendGate $gate): int
    {
        $reconciled = 0;
        $overdue = collect();

        foreach (CreditHold::query()->held()->where('expires_at', '<', now())->lazyById() as $hold) {
            if ($lookup->isInFlight($hold->key)) {
                if ($hold->expires_at->lt(now()->subDay())) {
                    $overdue->push($hold);
                }

                continue;
            }

            $record = $lookup->usageRecord($hold->key);
            $reconciled += DB::transaction(function () use ($hold, $record, $gate): int {
                $expired = CreditHold::query()->whereKey($hold->id)->held()->where('expires_at', '<', now())->lockForUpdate()->first();
                if ($expired === null) {
                    return 0;
                }

                $record?->status === AiUsageStatus::Succeeded ? $gate->settle($hold->key, $record) : $gate->release($hold->key);

                return 1;
            });
        }

        if ($overdue->isNotEmpty()) {
            report(new RuntimeException(sprintf(
                '%d AI credit holds are still in flight more than a day after they expired, blocking $%.2f: %s',
                $overdue->count(),
                $overdue->sum('amount_usd_micros') / 1_000_000,
                $overdue->take(20)->map(fn (CreditHold $hold): string => "team {$hold->team_id} {$hold->key} (expired {$hold->expires_at->toIso8601String()})")->implode(', '),
            )));
        }

        $this->info("{$reconciled} expired holds reconciled, {$overdue->count()} overdue holds still in flight.");

        return self::SUCCESS;
    }
}
