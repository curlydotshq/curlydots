<?php

namespace App\Modules\Billing\Requests;

use Illuminate\Support\Arr;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rule;

/**
 * Who a team's future invoices are made out to, saved without an order. Individuals
 * send neither a company name nor a VAT ID.
 */
class UpdateBillingDetailsRequest extends PurchaseRequest
{
    /** Buyers there cannot pay through Stripe Managed Payments. */
    private const RESTRICTED_COUNTRIES = ['AC', 'CN', 'CU', 'IR', 'KP', 'RU', 'SY', 'TA', 'XK'];

    /**
     * @return array<string, array<int, mixed>|ConditionalRules>
     */
    public function rules(): array
    {
        return [
            ...Arr::only($this->billingDetailsRules(), ['vat_id']),
            'company_name' => ['nullable', 'required_with:vat_id', 'string', 'max:255'],
            'country' => ['nullable', 'string', 'regex:/^[A-Z]{2}$/', Rule::notIn(self::RESTRICTED_COUNTRIES)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...parent::messages(),
            'company_name.required_with' => 'Enter the company name.',
            'country.not_in' => 'We cannot sell to buyers in this country.',
        ];
    }

    public function country(): ?string
    {
        $country = $this->validated('country');

        return is_string($country) ? $country : null;
    }
}
