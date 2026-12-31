<?php

namespace App\Modules\Billing\Requests;

use Illuminate\Validation\ConditionalRules;

/**
 * A credit top-up by its net price, which is the credit it buys; VAT is added at checkout.
 */
class StartCreditCheckoutRequest extends PurchaseRequest
{
    /**
     * @return array<string, array<int, mixed>|ConditionalRules>
     */
    public function rules(): array
    {
        return [
            'net_cents' => ['required', 'integer', 'min:1'],
            ...$this->billingDetailsRules(),
        ];
    }
}
