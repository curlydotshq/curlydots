<?php

namespace App\Modules\Billing\Requests;

use App\Modules\Billing\Enums\BillingInterval;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rule;

class StartPlanCheckoutRequest extends PurchaseRequest
{
    /**
     * @return array<string, array<int, mixed>|ConditionalRules>
     */
    public function rules(): array
    {
        return [
            'interval' => ['required', 'string', Rule::enum(BillingInterval::class)],
            ...$this->billingDetailsRules(),
        ];
    }

    public function billingInterval(): BillingInterval
    {
        return BillingInterval::from((string) $this->validated('interval'));
    }
}
