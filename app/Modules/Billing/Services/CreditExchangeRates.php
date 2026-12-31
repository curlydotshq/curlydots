<?php

namespace App\Modules\Billing\Services;

use App\Enums\ExternalServiceMode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * What a US dollar of AI credit costs in the buyer's currency: the reference rates of
 * central banks, which Frankfurter publishes. They are asked for once a day. While a
 * request fails, it is repeated every hour. A rate is used until a week after its date.
 */
class CreditExchangeRates
{
    private const CACHE_KEY = 'billing:credit-exchange-rates';

    private const MOCK = ['chf' => 0.86447, 'eur' => 0.93499, 'gbp' => 0.78208, 'jpy' => 161.97];

    /**
     * Null while there is no current rate for the currency. One request a minute at most
     * waits for Frankfurter; others use the rates known so far.
     */
    public function perUsDollar(string $currency): ?float
    {
        if (ExternalServiceMode::current()->usesMocks()) {
            return self::MOCK[$currency] ?? null;
        }

        /** @var array{rates: array<string, array{rate: float, date: string}>, refresh_at: int}|null $known */
        $known = Cache::get(self::CACHE_KEY);

        if ($known === null || $known['refresh_at'] <= now()->getTimestamp()) {
            Cache::put(self::CACHE_KEY, ['rates' => $known['rates'] ?? [], 'refresh_at' => now()->addMinute()->getTimestamp()], now()->addWeek());
            try {
                $known = ['rates' => $this->fetch(), 'refresh_at' => now()->addDay()->getTimestamp()];
            } catch (Throwable $exception) {
                report($exception);
                $known = ['rates' => $known['rates'] ?? [], 'refresh_at' => now()->addHour()->getTimestamp()];
            }
            Cache::put(self::CACHE_KEY, $known, now()->addWeek());
        }

        $quote = $known['rates'][$currency] ?? null;

        return $quote !== null && $quote['date'] >= now('UTC')->subWeek()->toDateString() ? $quote['rate'] : null;
    }

    /**
     * @return array<string, array{rate: float, date: string}>
     */
    private function fetch(): array
    {
        $response = Http::acceptJson()->withoutRedirecting()->timeout(3)
            ->retry([250], when: static fn (Throwable $e): bool => $e instanceof ConnectionException
                || ($e instanceof RequestException && $e->response->serverError()), throw: false)
            ->get('https://api.frankfurter.dev/v2/rates', [
                'base' => 'USD',
                'quotes' => strtoupper(implode(',', [LocalPrices::BASE_CURRENCY, ...array_keys(config('billing.local_prices'))])),
            ]);

        if (! $response->ok()) {
            throw new RuntimeException('Frankfurter rejected the rates request: '.$response->status());
        }

        $rates = [];
        foreach ((array) $response->json() as $quote) {
            if (is_array($quote) && ($quote['base'] ?? null) === 'USD' && is_string($quote['quote'] ?? null) && is_string($quote['date'] ?? null)
                && $quote['date'] <= now('UTC')->addDay()->toDateString() && is_numeric($quote['rate'] ?? null)
                && $this->isPlausible(strtolower($quote['quote']), (float) $quote['rate'])) {
                $rates[strtolower($quote['quote'])] = ['rate' => (float) $quote['rate'], 'date' => $quote['date']];
            }
        }

        return isset($rates[LocalPrices::BASE_CURRENCY]) ? $rates : throw new RuntimeException('Invalid rates from Frankfurter.');
    }

    /**
     * Our plan costs about the same in every currency, so a rate that is not within half
     * and twice the ratio of its prices is wrong, such as one off by a factor of 100.
     */
    private function isPlausible(string $currency, float $rate): bool
    {
        $dollars = (float) config('billing.local_prices.usd.monthly');
        $price = $currency === LocalPrices::BASE_CURRENCY ? 9.0 : (float) config("billing.local_prices.{$currency}.monthly");

        return $rate > $price / $dollars / 2 && $rate < $price / $dollars * 2;
    }
}
