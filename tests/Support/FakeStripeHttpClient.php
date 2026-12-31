<?php

namespace Tests\Support;

use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

/**
 * Stands in for Stripe's API inside stripe-php, so live-mode code (Cashier included)
 * runs unchanged against scripted responses. Unscripted requests fail the test, except
 * the price catalog: GET /v1/prices has its own answers and never uses up a scripted one.
 */
class FakeStripeHttpClient implements ClientInterface
{
    /** @var list<array{method: string, path: string, params: array<string, mixed>, headers: list<string>}> */
    public array $requests = [];

    /** @var list<array{0: string, 1: int, 2: array<string, mixed>}> */
    private array $responses = [];

    /** @var list<array{0: string, 1: int, 2: array<string, mixed>}> */
    private array $catalogResponses = [];

    public static function install(): self
    {
        $client = new self;
        ApiRequestor::setHttpClient($client);

        return $client;
    }

    public static function uninstall(): void
    {
        ApiRequestor::setHttpClient(null);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    public function respond(int $status, array $body): self
    {
        $this->responses[] = self::response($status, $body);

        return $this;
    }

    public function respondWithError(int $status, string $message = 'Something went wrong.'): self
    {
        return $this->respond($status, ['error' => ['message' => $message, 'type' => $status >= 500 ? 'api_error' : 'invalid_request_error']]);
    }

    /** @param list<array<string, mixed>> $items */
    public function respondWithList(array $items = []): self
    {
        return $this->respond(200, ['object' => 'list', 'data' => $items, 'has_more' => false]);
    }

    /**
     * Answers every following catalog request with these prices instead of the valid catalog.
     *
     * @param  list<array<string, mixed>>  $prices
     */
    public function respondWithCatalog(array $prices): self
    {
        $this->catalogResponses = [self::response(200, self::priceList($prices))];

        return $this;
    }

    /**
     * Fails catalog requests with these statuses in turn; the last one repeats.
     */
    public function failCatalog(int ...$statuses): self
    {
        $this->catalogResponses = array_map(
            fn (int $status): array => self::response($status, ['error' => ['message' => 'Something went wrong.', 'type' => $status >= 500 ? 'api_error' : 'invalid_request_error']]),
            array_values($statuses),
        );

        return $this;
    }

    /**
     * The six prices the app sells, as GET /v1/prices returns them with data.product expanded.
     *
     * @param  array<string, array<string, mixed>>  $changes  Dotted attributes to replace, by lookup key.
     * @return list<array<string, mixed>>
     */
    public static function catalog(array $changes = []): array
    {
        $prices = [];
        foreach (['consumer', 'business'] as $buyer) {
            foreach (['monthly', 'yearly', 'credit'] as $item) {
                $key = "curlydots_{$buyer}_{$item}";
                $isCredit = $item === 'credit';
                $price = [
                    'id' => "price_{$buyer}_{$item}",
                    'object' => 'price',
                    'active' => true,
                    'currency' => 'eur',
                    'lookup_key' => $key,
                    'tax_behavior' => 'exclusive',
                    'type' => $isCredit ? 'one_time' : 'recurring',
                    'billing_scheme' => 'per_unit',
                    'transform_quantity' => null,
                    'unit_amount' => ['monthly' => 900, 'yearly' => 9000, 'credit' => null][$item],
                    'unit_amount_decimal' => ['monthly' => '900', 'yearly' => '9000', 'credit' => null][$item],
                    'custom_unit_amount' => $isCredit ? ['minimum' => 1000, 'maximum' => 100000, 'preset' => 2500] : null,
                    'recurring' => $isCredit ? null : [
                        'interval' => $item === 'monthly' ? 'month' : 'year',
                        'interval_count' => 1,
                        'usage_type' => 'licensed',
                        'trial_period_days' => null,
                    ],
                    'metadata' => $isCredit
                        ? ['de_vat_basis_points' => '1900', 'presets' => '1000,2500,5000,10000']
                        : ['de_gross_cents' => $item === 'monthly' ? '1071' : '10710'],
                    'product' => [
                        'id' => "prod_{$buyer}_{$item}",
                        'object' => 'product',
                        'active' => true,
                        'name' => $isCredit ? 'CurlyDots AI credit' : 'CurlyDots Cloud',
                        'description' => $isCredit
                            ? 'KI-Guthaben: Einmalzahlung, kein Abo. / AI credit: one-time payment, no subscription.'
                            : 'Unbegrenzte Nutzung der Cloud, KI separat. / Unlimited Cloud, AI separate.',
                        'tax_code' => config('billing.stripe.tax_codes.'.($isCredit ? 'credit' : 'plan')."_{$buyer}"),
                    ],
                ];
                foreach ($changes[$key] ?? [] as $attribute => $value) {
                    data_set($price, $attribute, $value);
                }
                $prices[] = $price;
            }
        }

        return $prices;
    }

    /**
     * @return array{method: string, path: string, params: array<string, mixed>}|null
     */
    public function lastRequestTo(string $path): ?array
    {
        $matches = array_values(array_filter($this->requests, fn (array $request): bool => $request['path'] === $path));

        return $matches === [] ? null : $matches[count($matches) - 1];
    }

    public function countRequestsTo(string $path): int
    {
        return count(array_filter($this->requests, fn (array $request): bool => $request['path'] === $path));
    }

    /**
     * The value of a header Stripe received with a request, such as Idempotency-Key.
     *
     * @param  array{headers: list<string>}  $request
     */
    public static function header(array $request, string $name): ?string
    {
        foreach ($request['headers'] as $header) {
            [$key, $value] = array_pad(explode(':', $header, 2), 2, '');
            if (strcasecmp(trim($key), $name) === 0) {
                return trim($value);
            }
        }

        return null;
    }

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null): array
    {
        $path = (string) parse_url($absUrl, PHP_URL_PATH);
        $this->requests[] = [
            'method' => $method,
            'path' => $path,
            'params' => $params,
            'headers' => array_values($headers),
        ];

        if ($method === 'get' && $path === '/v1/prices') {
            if ($this->catalogResponses === []) {
                return self::response(200, self::priceList(self::catalog()));
            }

            return count($this->catalogResponses) > 1 ? array_shift($this->catalogResponses) : $this->catalogResponses[0];
        }

        if ($this->responses === []) {
            throw new \RuntimeException("Unexpected Stripe request: {$method} {$absUrl}");
        }

        return array_shift($this->responses);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{0: string, 1: int, 2: array<string, mixed>}
     */
    private static function response(int $status, array $body): array
    {
        return [json_encode($body, JSON_THROW_ON_ERROR), $status, []];
    }

    /**
     * @param  list<array<string, mixed>>  $prices
     * @return array<string, mixed>
     */
    private static function priceList(array $prices): array
    {
        return ['object' => 'list', 'data' => $prices, 'has_more' => false, 'url' => '/v1/prices'];
    }
}
