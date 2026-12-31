<?php

use App\Modules\AiUsage\Jobs\SyncOpenAiCostsJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    $this->travelTo(Carbon::parse('2026-12-22 00:30:00 +02:00'));
    config([
        'external_services.mode' => 'live',
        'ai_usage.openai_admin_key' => 'fake-admin-secret',
        'ai_usage.openai_project_id' => 'proj_curlydots',
    ]);
    $this->job = (new SyncOpenAiCostsJob)->withFakeQueueInteractions();
});

function openAiCostsPage(int $first, int $last, ?string $next = null): array
{
    $data = [];
    foreach (range($first, $last) as $day) {
        $start = Carbon::create(2026, 12, $day, 0, 0, 0, 'UTC');
        $data[] = [
            'object' => 'bucket',
            'start_time' => $start->timestamp,
            'end_time' => $start->copy()->addDay()->timestamp,
            'results' => [[
                'object' => 'organization.costs.result',
                'project_id' => 'proj_curlydots',
                'amount' => ['value' => 0.1234567, 'currency' => 'usd'],
            ]],
        ];
    }

    return ['object' => 'page', 'data' => $data, 'has_more' => $next !== null, 'next_page' => $next];
}

it('refreshes the last seven closed UTC days with project-scoped pagination and signed totals', function () {
    $adjusted = openAiCostsPage(14, 20);
    $adjusted['data'][0]['results'] = [];
    $credit = $adjusted['data'][6]['results'][0];
    $credit['amount']['value'] = -0.2000004;
    $adjusted['data'][6]['results'][] = $credit;
    Http::fakeSequence()->push(openAiCostsPage(14, 16, 'next+/='))->push(openAiCostsPage(17, 20))->push($adjusted);

    $this->job->handle();
    $this->assertDatabaseHas('open_ai_daily_costs', ['day' => '2026-12-14', 'cost_usd_micros' => 123457]);
    $this->job->handle();
    $this->job->assertNotFailed();

    Http::assertSentCount(3);
    foreach (Http::recorded() as $index => [$request]) {
        expect($request->method())->toBe('GET')
            ->and(strtok($request->url(), '?'))->toBe('https://api.openai.com/v1/organization/costs')
            ->and($request->hasHeader('Authorization', 'Bearer fake-admin-secret'))->toBeTrue()
            ->and($request->url())->not->toContain('fake-admin-secret');
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
        expect($query)->toMatchArray([
            'start_time' => (string) strtotime('2026-12-14 UTC'),
            'end_time' => (string) strtotime('2026-12-21 UTC'),
            'bucket_width' => '1d',
            'project_ids' => 'proj_curlydots',
            'group_by' => 'project_id',
        ])->and($query['page'] ?? null)->toBe($index === 1 ? 'next+/=' : null);
    }

    $this->assertDatabaseCount('open_ai_daily_costs', 7);
    $this->assertDatabaseHas('open_ai_daily_costs', ['day' => '2026-12-14', 'cost_usd_micros' => 0]);
    $this->assertDatabaseHas('open_ai_daily_costs', ['day' => '2026-12-20', 'project_id' => 'proj_curlydots', 'cost_usd_micros' => -76544]);
});

it('makes no requests or writes in mock mode', function () {
    config(['external_services.mode' => 'mock']);
    Http::fake();
    $this->job->handle();
    $this->job->assertNotFailed();
    Http::assertNothingSent();
    $this->assertDatabaseCount('open_ai_daily_costs', 0);
});

it('requires both credentials and project scope', function (string $field) {
    config(["ai_usage.$field" => ' ']);
    Http::fake();
    $this->job->handle();
    $this->job->assertFailed();
    Http::assertNothingSent();
})->with(['openai_admin_key', 'openai_project_id']);

it('fails permanent client errors without retrying or exposing the response', function (int $status) {
    Http::fakeSequence()->push(openAiCostsPage(14, 16, 'next'))->push('fake-admin-secret', $status);
    $this->job->handle();
    $this->job->assertFailedWith(new RuntimeException("OpenAI costs returned HTTP $status."));
    Http::assertSentCount(2);
    $this->assertDatabaseCount('open_ai_daily_costs', 0);
})->with([400, 401, 403, 404, 422]);

it('leaves transient failures to queue backoff and can retry the full sync', function (int $status) {
    Http::fakeSequence()->push(openAiCostsPage(14, 16, 'next'))->push('fake-admin-secret', $status)->push(openAiCostsPage(14, 20));
    expect(fn () => $this->job->handle())->toThrow(RuntimeException::class, "OpenAI costs returned HTTP $status.")
        ->and($this->job->tries)->toBe(3)
        ->and($this->job->backoff)->toBe([60, 300]);
    $this->job->assertNotFailed();
    $this->assertDatabaseCount('open_ai_daily_costs', 0);
    $this->job->handle();
    $this->assertDatabaseCount('open_ai_daily_costs', 7);
})->with([408, 429, 500, 503]);

it('discards transport errors containing secrets', function () {
    Http::fake(fn () => throw new RuntimeException('fake-admin-secret'));
    expect(fn () => $this->job->handle())->toThrow(function (RuntimeException $error) {
        expect($error->getMessage())->toBe('OpenAI costs request failed.')->and($error->getPrevious())->toBeNull();
    });
});

it('rejects invalid or incomplete pages before writing any days', function (string $path, mixed $value) {
    $page = openAiCostsPage(17, 20);
    data_set($page, $path, $value);
    Http::fakeSequence()->push(openAiCostsPage(14, 16, 'next'))->push($page);
    expect(fn () => $this->job->handle())->toThrow(UnexpectedValueException::class);
    $this->assertDatabaseCount('open_ai_daily_costs', 0);
})->with([
    ['data.0.results.0.project_id', 'proj_other'],
    ['data.0.results.0.project_id', null],
    ['data.0.results.0.amount.currency', 'eur'],
    ['data.0.results.0.amount.value', 'not a number'],
    ['data.0.results', null],
    ['data.0.end_time', 0],
    ['data.0', openAiCostsPage(21, 21)['data'][0]],
    ['data.0', openAiCostsPage(14, 14)['data'][0]],
    ['data', openAiCostsPage(17, 19)['data']],
    ['has_more', true],
    ['has_more', 'false'],
    ['next_page', 'unexpected'],
]);

it('stops on a repeated pagination cursor', function () {
    Http::fakeSequence()->push(openAiCostsPage(14, 16, 'next'))->push(openAiCostsPage(17, 18, 'next'));
    expect(fn () => $this->job->handle())->toThrow(UnexpectedValueException::class, 'Invalid OpenAI costs cursor.');
    $this->assertDatabaseCount('open_ai_daily_costs', 0);
});
