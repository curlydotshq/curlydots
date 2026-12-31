<?php

namespace App\Modules\Billing\Requests;

use App\Modules\Billing\Models\BillingContract;
use App\Modules\Billing\Services\LocalPrices;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ConditionalRules;
use Illuminate\Validation\Rule;

/**
 * The order the buyer confirms on our review step. Businesses may give their company
 * name and VAT ID; whoever gives neither buys as a consumer and must expressly ask
 * us to start before the withdrawal period ends (§ 356 (4) BGB), because Stripe
 * Checkout cannot collect that consent.
 */
abstract class PurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>|ConditionalRules>
     */
    protected function billingDetailsRules(): array
    {
        return [
            'company_name' => ['nullable', 'string', 'max:255'],
            'vat_id' => ['nullable', 'string', 'regex:/^[A-Z]{2}[A-Z0-9+*.]{2,13}$/'],
            'currency' => ['nullable', 'string', 'regex:/^[a-z]{3}$/'],
            'expected_price_cents' => ['sometimes', 'integer', 'min:1'],
            'locale' => ['nullable', Rule::in(BillingContract::LOCALES)],
            'terms_version' => ['nullable', 'string', 'max:32'],
            'early_start_consent' => Rule::when(
                fn (): bool => ! $this->isBusiness(),
                ['accepted'],
                ['nullable', 'boolean'],
            ),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'vat_id.regex' => 'Enter the VAT ID with its country prefix, for example DE123456789.',
            'early_start_consent.accepted' => 'Please confirm that we may start before the withdrawal period ends.',
        ];
    }

    public function companyName(): ?string
    {
        $companyName = trim((string) $this->validated('company_name'));

        return $companyName === '' ? null : $companyName;
    }

    public function vatId(): ?string
    {
        $vatId = $this->validated('vat_id');

        return is_string($vatId) && $vatId !== '' ? $vatId : null;
    }

    /**
     * Whether the buyer reviewed this price. Without a currency, they reviewed euros.
     */
    public function reviewed(int $priceCents, string $currency): bool
    {
        return ($this->validated('currency') ?? LocalPrices::BASE_CURRENCY) === $currency
            && (int) $this->validated('expected_price_cents', $priceCents) === $priceCents;
    }

    public function earlyStartConsent(): bool
    {
        return $this->boolean('early_start_consent');
    }

    /**
     * The language the order review was shown in.
     */
    public function orderLocale(): string
    {
        $locale = $this->validated('locale');

        return is_string($locale) ? $locale : BillingContract::LOCALES[0];
    }

    private function isBusiness(): bool
    {
        return trim((string) $this->input('company_name')) !== '' || trim((string) $this->input('vat_id')) !== '';
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('vat_id'))) {
            $this->merge(['vat_id' => strtoupper((string) preg_replace('/[\s\-]/', '', $this->input('vat_id')))]);
        }
    }
}
