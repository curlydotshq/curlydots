<?php

use App\Modules\Billing\Services\CreditExchangeRates;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['external_services.mode' => 'live']);
    $this->travelTo('2026-12-21 12:00:00');
    $this->quotes = fn (float $euro, string $date = '2026-12-21'): array => [
        ['date' => $date, 'base' => 'USD', 'quote' => 'EUR', 'rate' => $euro],
        ['date' => '2026-12-18', 'base' => 'USD', 'quote' => 'JPY', 'rate' => 161.97],
        ['date' => '2026-12-01', 'base' => 'USD', 'quote' => 'GBP', 'rate' => 0.78],
    ];
    Http::preventStrayRequests();
    Exceptions::fake();
});

test('rates are asked for once a day, retried on outages, and stale currencies have none', function () {
    Http::fake(['api.frankfurter.dev/v2/rates*' => Http::sequence()->pushStatus(502)->push(($this->quotes)(0.9))->push(($this->quotes)(0.8))]);
    $rates = app(CreditExchangeRates::class);

    expect($rates->perUsDollar('eur'))->toBe(0.9)
        ->and($rates->perUsDollar('jpy'))->toBe(161.97)
        ->and($rates->perUsDollar('gbp'))->toBeNull();
    Http::assertSentCount(2);
    Http::assertSent(fn ($request) => $request['base'] === 'USD' && str_starts_with($request['quotes'], 'EUR,'));

    $this->travel(25)->hours();
    expect($rates->perUsDollar('eur'))->toBe(0.8);
});

test('a failed request is reported, repeated after an hour and leaves the last rates in use for a week', function (int $status, array $body, int $requests) {
    Http::fake(['*' => Http::sequence([Http::response(($this->quotes)(0.9))])->whenEmpty(Http::response($body, $status))]);
    $rates = app(CreditExchangeRates::class);
    $rates->perUsDollar('eur');

    $this->travel(25)->hours();
    expect($rates->perUsDollar('eur'))->toBe(0.9)->and($rates->perUsDollar('eur'))->toBe(0.9);
    Http::assertSentCount(1 + $requests);
    Exceptions::assertReportedCount(1);

    $this->travel(61)->minutes();
    $rates->perUsDollar('eur');
    Http::assertSentCount(1 + 2 * $requests);

    $this->travel(5)->days();
    expect($rates->perUsDollar('eur'))->toBe(0.9)->and($rates->perUsDollar('jpy'))->toBeNull();
    $this->travel(2)->days();
    expect($rates->perUsDollar('eur'))->toBeNull();
})->with([
    'client error' => [429, [], 1],
    'outage' => [503, [], 2],
    'no euro rate' => [200, [], 1],
    'implausible euro rate' => [200, [['date' => '2026-12-22', 'base' => 'USD', 'quote' => 'EUR', 'rate' => 9.3]], 1],
]);

test('a rate from the future or far from our plan prices is not used', function (string $date, float $rate) {
    Http::fake(['*' => Http::response([($this->quotes)(0.9)[0], ['date' => $date, 'base' => 'USD', 'quote' => 'JPY', 'rate' => $rate]])]);

    expect(app(CreditExchangeRates::class))->perUsDollar('eur')->toBe(0.9)->perUsDollar('jpy')->toBeNull();
})->with(['future' => ['2027-12-21', 161.97], 'off by 100' => ['2026-12-21', 1.62]]);

test('mock mode asks nobody', function () {
    config(['external_services.mode' => 'mock']);
    expect(app(CreditExchangeRates::class)->perUsDollar('eur'))->toBe(0.93499);
    Http::assertNothingSent();
});
