<?php

namespace App\Modules\Billing\Services;

use App\Modules\AiUsage\Data\AiSpendRequest;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\Billing\Enums\CreditHoldStatus;
use App\Modules\Billing\Models\CreditHold;
use Illuminate\Support\Facades\DB;

class HostedSpend
{
    public static function paused(): bool
    {
        return config('billing.enabled') && DB::table('hosted_spend_controls')->useWritePdo()->where('paused', true)->exists();
    }

    /** Lock before the first snapshot read, so two teams cannot reserve the same remaining budget. */
    public static function lockProvider(string $provider): bool
    {
        $control = DB::table('hosted_spend_controls')->where('provider', $provider)->lockForUpdate()->first();

        return $control !== null && ! $control->paused;
    }

    /**
     * One team may hold at most half the unspent budget at once. Always allow
     * one request if it fits globally, even near the end of the day. Late
     * batches count against the global ceiling but not twice against the
     * team's allowance when their standard fallback runs.
     */
    public static function remainingUsdMicros(string $provider, ?AiSpendRequest $request = null): int
    {
        $limit = (int) config('billing.daily_limit_usd.'.$provider) * 1_000_000;
        $spent = AiUsageRecord::query()->where('credential_source', AiCredentialSource::Platform)
            ->where('provider', $provider)->where('created_at', '>=', today('UTC'))->sum('provider_cost_usd_micros');
        $holds = CreditHold::query()->whereIn('status', [CreditHoldStatus::Held, CreditHoldStatus::ProviderOnly])
            ->where('provider', $provider);
        $unspent = $limit - (int) $spent;
        $remaining = $unspent - (int) $holds->sum('max_cost_usd_micros');
        if ($request === null) {
            return $remaining;
        }

        if (str_starts_with($request->key, 'standard:fallback:')) {
            $holds->held();
        }
        $teamHeld = (int) $holds->where('team_id', $request->teamId)->sum('max_cost_usd_micros');

        return $teamHeld === 0 ? $remaining : min($remaining, intdiv($unspent, 2) - $teamHeld);
    }
}
