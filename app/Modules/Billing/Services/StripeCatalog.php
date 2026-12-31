<?php

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Enums\BillingInterval;
use App\Modules\Billing\Exceptions\BillingProviderException;
use App\Modules\Billing\Models\BillingContract;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;

/**
 * What we sell, as Stripe's six prices describe it. The credit prices only hold the
 * product, limits and presets: their amounts are read as US cents of credit, although
 * the price itself is in euros.
 */
final readonly class StripeCatalog
{
    /**
     * @param  array<string, int>  $net
     * @param  array<string, int>  $gross
     * @param  list<int>  $presets
     * @param  array<string, string>  $ids
     * @param  array<string, string>  $products
     * @param  array<string, string>  $descriptions
     */
    private function __construct(
        public array $net,
        public array $gross,
        public int $minimum,
        public int $maximum,
        public int $vatBasisPoints,
        public array $presets,
        private array $ids,
        private array $products,
        private array $descriptions,
    ) {}

    public static function mock(): self
    {
        return new self(['monthly' => 900, 'yearly' => 9000], ['monthly' => 1071, 'yearly' => 10710], 1000, 100000, 1900, [1000, 2500, 5000, 10000], [], [], []);
    }

    /** @return list<string> */
    public static function lookupKeys(): array
    {
        $keys = [];
        foreach (['consumer', 'business'] as $buyer) {
            foreach (['monthly', 'yearly', 'credit'] as $item) {
                $keys[] = "curlydots_{$buyer}_{$item}";
            }
        }

        return $keys;
    }

    /** @param list<array<string, mixed>> $prices */
    public static function fromPrices(array $prices): self
    {
        $indexed = array_column($prices, null, 'lookup_key');
        $net = $gross = $ids = $products = $descriptions = [];
        $credit = null;
        foreach (self::lookupKeys() as $key) {
            [, $buyer, $item] = explode('_', $key);
            $interval = BillingInterval::tryFrom($item);
            $kind = $interval === null ? 'credit' : 'plan';
            $price = $indexed[$key] ?? [];
            $product = $price['product'] ?? [];
            $taxCode = config("billing.stripe.tax_codes.{$kind}_{$buyer}");
            self::check(($price['active'] ?? false) === true && ($price['currency'] ?? null) === 'eur'
                && config("billing.stripe.{$kind}_tax_behavior") === 'exclusive'
                && ($price['tax_behavior'] ?? null) === 'exclusive' && ($product['active'] ?? false) === true
                && filled($taxCode) && ($product['tax_code'] ?? null) === $taxCode && filled($product['description'] ?? null)
                && filled($product['id'] ?? null) && filled($price['id'] ?? null) && ! isset($price['transform_quantity']));

            $products[$key] = $product['id'];
            $descriptions[$key] = $product['description'];
            if ($interval !== null) {
                $recurring = $price['recurring'] ?? [];
                $amount = $price['unit_amount'] ?? null;
                $total = $price['metadata']['de_gross_cents'] ?? '';
                self::check(($recurring['interval'] ?? null) === $interval->stripeInterval() && ($recurring['interval_count'] ?? null) === 1
                    && ($recurring['usage_type'] ?? null) === 'licensed' && ! isset($recurring['trial_period_days'])
                    && is_int($amount) && $amount > 0 && ($price['unit_amount_decimal'] ?? (string) $amount) === (string) $amount
                    && ctype_digit($total) && (int) $total > $amount && ($net[$item] ?? $amount) === $amount
                    && ($gross[$item] ?? (int) $total) === (int) $total);
                $net[$item] = $amount;
                $gross[$item] = (int) $total;
                $ids[$key] = $price['id'];
            } else {
                $bounds = $price['custom_unit_amount'] ?? [];
                $min = $bounds['minimum'] ?? null;
                $max = $bounds['maximum'] ?? null;
                $vat = $price['metadata']['de_vat_basis_points'] ?? '';
                $options = $price['metadata']['presets'] ?? '';
                self::check(! isset($price['recurring']) && is_int($min) && is_int($max) && $min > 0 && $min <= $max && $max <= 99999999
                    && ctype_digit($vat) && (int) $vat > 0 && (int) $vat <= 10000);
                $presets = [];
                foreach ($options === '' ? [] : explode(',', $options) as $preset) {
                    self::check(ctype_digit($preset) && (int) $preset >= $min && (int) $preset <= $max);
                    $presets[] = (int) $preset;
                }
                $settings = [$min, $max, (int) $vat, $presets];
                self::check($credit === null || $credit === $settings);
                $credit = $settings;
            }
        }

        if ($credit === null) {
            throw new BillingProviderException('Missing Stripe credit price.', null);
        }

        return new self($net, $gross, $credit[0], $credit[1], $credit[2], $credit[3], $ids, $products, $descriptions);
    }

    private static function check(bool $valid): void
    {
        if (! $valid) {
            throw new BillingProviderException('Stripe prices are unavailable. Please try again later.', null);
        }
    }

    public function validateCredit(int $amount): void
    {
        if ($amount < $this->minimum || $amount > $this->maximum) {
            throw ValidationException::withMessages(['net_cents' => 'Choose an amount within the current top-up limits.']);
        }
    }

    /**
     * Credit is named with its dollar amount, because the price is usually in another currency.
     *
     * @return array<string, mixed>
     */
    public function lineItem(BillingContract $contract): array
    {
        $buyer = $contract->is_business ? 'business' : 'consumer';
        $item = $contract->billing_interval->value ?? 'credit';
        $key = "curlydots_{$buyer}_{$item}";
        $interval = $contract->billing_interval;
        if ($interval !== null && $contract->currency === LocalPrices::BASE_CURRENCY) {
            return ['price' => $this->ids[$key], 'quantity' => 1];
        }

        return ['price_data' => [
            ...($contract->credit_usd_cents === null ? ['product' => $this->products[$key]] : ['product_data' => [
                'name' => __('billing.confirmation.credit_product_amount', ['amount' => Number::currency($contract->credit_usd_cents / 100, 'USD', $contract->locale)], $contract->locale),
                'description' => $this->descriptions[$key],
                'tax_code' => config("billing.stripe.tax_codes.credit_{$buyer}"),
            ]]),
            'currency' => $contract->currency,
            'unit_amount' => $contract->price_cents,
            'tax_behavior' => 'exclusive',
            ...($interval === null ? [] : ['recurring' => ['interval' => $interval->stripeInterval()]]),
        ], 'quantity' => 1];
    }
}
