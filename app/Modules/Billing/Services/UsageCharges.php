<?php

namespace App\Modules\Billing\Services;

use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\Billing\Models\CreditHold;
use Illuminate\Database\Eloquent\Builder;

/**
 * What AI usage on the platform's key costs a team in US dollars: the provider's list
 * price plus the markup. A request's charge is stored on its settled credit hold;
 * a request without one costs its billed amount.
 */
class UsageCharges
{
    /**
     * A SQL expression for one usage row's charge in US dollar micros, for queries
     * on ai_usage_records.
     */
    public function chargeSql(): string
    {
        return 'COALESCE((SELECT credit_holds.charged_usd_micros FROM credit_holds WHERE credit_holds.ai_usage_record_id = ai_usage_records.id), ai_usage_records.billed_usd_micros)';
    }

    /**
     * Adds each record's stored charge, for chargeOf().
     *
     * @param  Builder<AiUsageRecord>  $query
     * @return Builder<AiUsageRecord>
     */
    public function withStoredCharges(Builder $query): Builder
    {
        return $query->addSelect([
            'stored_charge_usd_micros' => CreditHold::query()->select('charged_usd_micros')->whereColumn('credit_holds.ai_usage_record_id', 'ai_usage_records.id'),
        ]);
    }

    /**
     * What the record was charged in US dollar micros. Needs withStoredCharges().
     */
    public function chargeOf(AiUsageRecord $record): int
    {
        $stored = $record->getAttribute('stored_charge_usd_micros');

        return $stored !== null ? (int) $stored : $record->billed_usd_micros;
    }
}
