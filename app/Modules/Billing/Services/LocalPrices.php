<?php

namespace App\Modules\Billing\Services;

use App\Modules\Billing\Enums\BillingInterval;
use NumberFormatter;

/**
 * Our prices in the buyer's currency. The plan has listed prices (billing.local_prices);
 * credit is a US dollar amount converted at the day's exchange rate. Checkout charges
 * exactly these amounts, so the page can show them before the buyer goes to Stripe.
 */
class LocalPrices
{
    public const BASE_CURRENCY = 'eur';

    public const CREDIT_CURRENCY = 'usd';

    /** Currencies Stripe counts in whole units instead of cents. */
    private const ZERO_DECIMAL = ['jpy', 'krw'];

    public function __construct(
        private CreditExchangeRates $rates,
    ) {}

    /**
     * The currency of a country, or euros where we have no price in it.
     */
    public function currencyOf(?string $country): string
    {
        if ($country === null) {
            return self::BASE_CURRENCY;
        }

        $currency = strtolower((string) (new NumberFormatter('en_'.$country, NumberFormatter::CURRENCY))->getTextAttribute(NumberFormatter::CURRENCY_CODE));

        return $this->supports($currency) ? $currency : self::BASE_CURRENCY;
    }

    public function supports(string $currency): bool
    {
        return $currency === self::BASE_CURRENCY || config("billing.local_prices.{$currency}") !== null;
    }

    public function plan(BillingInterval $interval, string $currency, StripeCatalog $catalog): int
    {
        return $currency === self::BASE_CURRENCY ? $catalog->net[$interval->value]
            : (int) round(config("billing.local_prices.{$currency}.{$interval->value}") * self::minorUnits($currency));
    }

    /**
     * The currency credit is sold in and what 10,000 US dollars of it cost there, in
     * its smallest unit, so that only the price of an order is rounded. Without an exchange rate, credit is sold in dollars.
     *
     * @return array{0: string, 1: int}
     */
    public function creditRate(string $currency): array
    {
        $rate = $currency === self::CREDIT_CURRENCY ? null : $this->rates->perUsDollar($currency);

        return $rate === null
            ? [self::CREDIT_CURRENCY, 1_000_000]
            : [$currency, (int) round(10_000 * $rate * self::minorUnits($currency))];
    }

    public static function creditPrice(int $usdCents, int $pricePer10000Dollars): int
    {
        return (int) round($usdCents * $pricePer10000Dollars / 1_000_000);
    }

    public static function minorUnits(string $currency): int
    {
        return in_array(strtolower($currency), self::ZERO_DECIMAL, true) ? 1 : 100;
    }
}
