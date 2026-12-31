<?php

use App\Modules\AiCredentials\Services\AiWorkerWake;
use Illuminate\Bus\Batch;
use Illuminate\Bus\Events\BatchDispatched;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    if (! defined('CURLYDOTS_AI_WORKER_TESTING')) {
        define('CURLYDOTS_AI_WORKER_TESTING', true);
    }

    require_once base_path('deploy/ai-worker/index.php');

    app(AiWorkerWake::class)->resetCooldown();
});

test('standalone ai-worker entrypoint serves /up, loads .env fallback, and enforces HMAC auth on /wake', function () {
    $secret = str_repeat('a', 64);
    $now = 1_798_471_900;
    $wake = app(AiWorkerWake::class);
    $headers = $wake->signHeaders($now, $secret);

    expect(handleAiWorkerHttpRequest('GET', '/up', '', '', $secret, $now))->toBe(200)
        ->and(handleAiWorkerHttpRequest('GET', '/up?probe=1', '', '', '', $now))->toBe(200)
        ->and(handleAiWorkerHttpRequest('POST', '/wake', $headers['X-Wake-Timestamp'], $headers['X-Wake-Signature'], $secret, $now))->toBe(204)
        ->and(handleAiWorkerHttpRequest('POST', '/wake', $headers['X-Wake-Timestamp'], strtoupper($headers['X-Wake-Signature']), $secret, $now + 60))->toBe(204)
        ->and(handleAiWorkerHttpRequest('POST', '/wake', $headers['X-Wake-Timestamp'], $headers['X-Wake-Signature'], $secret, $now + 61))->toBe(404)
        ->and(handleAiWorkerHttpRequest('POST', '/wake', $headers['X-Wake-Timestamp'], $headers['X-Wake-Signature'], $secret, $now - 61))->toBe(404)
        ->and(handleAiWorkerHttpRequest('POST', '/wake', $headers['X-Wake-Timestamp'], str_repeat('0', 64), $secret, $now))->toBe(404)
        ->and(handleAiWorkerHttpRequest('POST', '/wake', $headers['X-Wake-Timestamp'], $headers['X-Wake-Signature'], 'short-secret', $now))->toBe(404)
        ->and(handleAiWorkerHttpRequest('GET', '/wake', $headers['X-Wake-Timestamp'], $headers['X-Wake-Signature'], $secret, $now))->toBe(404)
        ->and(handleAiWorkerHttpRequest('GET', '/', '', '', $secret, $now))->toBe(404);

    // Verify .env file fallback when process env vars are absent (Laravel Cloud PHP-FPM behavior)
    $tmpEnv = tempnam(sys_get_temp_dir(), 'ai-worker-env-');
    file_put_contents($tmpEnv, "# comment\nAPP_ENV=production\nAI_WORKER_WAKE_SECRET=\"{$secret}\"\n");

    try {
        expect(readAiWorkerWakeSecret($tmpEnv))->toBe($secret);
    } finally {
        @unlink($tmpEnv);
    }
});

test('AiWorkerWake requires exact 204, debounces both successes and failures, and allows forced wakes', function () {
    $secret = str_repeat('b', 64);
    config([
        'ai_credentials.worker.queue' => 'ai-vault',
        'ai_credentials.worker.wake_url' => 'https://worker.example.test/wake',
        'ai_credentials.worker.wake_secret' => $secret,
        'ai_credentials.worker.wake_cooldown_seconds' => 60,
    ]);

    Http::fakeSequence()
        ->push('', 200) // not 204 -> treated as failure and debounced
        ->push('', 204) // forced wake succeeds
        ->push('', 204); // forced wake succeeds again

    $wake = app(AiWorkerWake::class);

    expect($wake->wake())->toBeFalse()
        ->and($wake->wake())->toBeFalse() // debounced failure, does not re-hit HTTP
        ->and($wake->wake(force: true))->toBeTrue()
        ->and($wake->wake())->toBeTrue() // debounced success
        ->and($wake->wake(force: true))->toBeTrue();

    Http::assertSentCount(3);
    Http::assertSent(function (Request $request) use ($secret): bool {
        $timestamp = $request->header(AiWorkerWake::HEADER_TIMESTAMP)[0] ?? '';
        $signature = $request->header(AiWorkerWake::HEADER_SIGNATURE)[0] ?? '';

        return $request->method() === 'POST'
            && $request->url() === 'https://worker.example.test/wake'
            && handleAiWorkerHttpRequest('POST', '/wake', $timestamp, $signature, $secret) === 204;
    });
});

test('JobQueued and BatchDispatched events defer wake until DB commit and skip rolled-back transactions', function () {
    $secret = str_repeat('c', 64);
    config([
        'ai_credentials.worker.queue' => 'ai-vault',
        'ai_credentials.worker.wake_url' => 'https://worker.example.test/wake',
        'ai_credentials.worker.wake_secret' => $secret,
        'ai_credentials.worker.wake_cooldown_seconds' => 0,
        'ai_credentials.worker.keep_awake_lookahead_seconds' => 90,
    ]);

    Http::fake([
        'https://worker.example.test/wake' => Http::response('', 204),
    ]);

    // Wrong queue and far-future delay -> no wake
    Event::dispatch(new JobQueued('database', 'default', '1', 'App\\Jobs\\Example', '{}', null));
    Event::dispatch(new JobQueued('database', 'ai-vault', '2', 'App\\Jobs\\Example', '{}', 300));
    Http::assertNothingSent();

    // Rolled-back transaction -> no wake
    try {
        DB::transaction(function (): void {
            Event::dispatch(new JobQueued('database', 'ai-vault', '3', 'App\\Jobs\\Example', '{}', 0));
            Http::assertNothingSent();
            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }
    Http::assertNothingSent();

    // Committed transaction -> wakes only after commit
    DB::transaction(function (): void {
        Event::dispatch(new JobQueued('database', 'ai-vault', '4', 'App\\Jobs\\Example', '{}', 60));
        Http::assertNothingSent();
    });
    Http::assertSentCount(1);

    // Batch dispatched on worker queue -> wakes
    $batch = Mockery::mock(Batch::class);
    $batch->options = ['queue' => 'ai-vault'];
    Event::dispatch(new BatchDispatched($batch));
    Http::assertSentCount(2);
});

test('ai-worker:keep-awake --once pings only when ai-vault has reserved or due jobs and returns failure on HTTP error', function () {
    $secret = str_repeat('d', 64);
    config([
        'ai_credentials.worker.queue' => 'ai-vault',
        'ai_credentials.worker.wake_url' => 'https://worker.example.test/wake',
        'ai_credentials.worker.wake_secret' => $secret,
        'ai_credentials.worker.keep_awake_lookahead_seconds' => 90,
    ]);

    Http::fakeSequence()
        ->push('', 204)
        ->push('', 204)
        ->push('', 500);

    // Empty queue -> no ping
    $this->artisan('ai-worker:keep-awake', ['--once' => true])->assertSuccessful();
    Http::assertNothingSent();

    // Job on another queue + far-future delayed job on ai-vault -> no ping
    DB::table('jobs')->insert([
        [
            'queue' => 'default',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time(),
            'created_at' => time(),
        ],
        [
            'queue' => 'ai-vault',
            'payload' => '{}',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => time() + 600,
            'created_at' => time(),
        ],
    ]);

    $this->artisan('ai-worker:keep-awake', ['--once' => true])->assertSuccessful();
    Http::assertNothingSent();

    // Reserved (in-flight) job on ai-vault -> pings even if available_at is in future
    DB::table('jobs')->insert([
        'queue' => 'ai-vault',
        'payload' => '{}',
        'attempts' => 1,
        'reserved_at' => time(),
        'available_at' => time() + 600,
        'created_at' => time(),
    ]);

    $this->artisan('ai-worker:keep-awake', ['--once' => true])->assertSuccessful();
    Http::assertSentCount(1);

    // Replace with due (unreserved) job on ai-vault -> pings
    DB::table('jobs')->where('queue', 'ai-vault')->delete();
    DB::table('jobs')->insert([
        'queue' => 'ai-vault',
        'payload' => '{}',
        'attempts' => 0,
        'reserved_at' => null,
        'available_at' => time() + 60,
        'created_at' => time(),
    ]);

    $this->artisan('ai-worker:keep-awake', ['--once' => true])->assertSuccessful();
    Http::assertSentCount(2);

    // Failed wake response -> exits non-zero
    $this->artisan('ai-worker:keep-awake', ['--once' => true])->assertFailed();
    Http::assertSentCount(3);
});
