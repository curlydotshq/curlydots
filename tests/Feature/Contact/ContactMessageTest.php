<?php

use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Http::preventStrayRequests();
    Sleep::fake();
    config()->set('contact.recipient', 'contact@example.org');
    config()->set('mail.from.address', 'no-reply@curlydots.com');
    config()->set('mail.from.name', 'CurlyDots');
    config()->set('services.cloudflare_email.account_id', 'account-123');
    config()->set('services.cloudflare_email.api_token', 'cf-token');
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function contactMessage(array $overrides = []): array
{
    return [
        'name' => "Erika\nMustermann",
        'email' => 'erika@example.com',
        'message' => 'Do you offer an on-premise plan?',
        'locale' => 'de-DE',
        'website' => '',
        'fill_seconds' => 12.4,
        ...$overrides,
    ];
}

const CLOUDFLARE_SEND_URL = 'https://api.cloudflare.com/client/v4/accounts/account-123/email/sending/send';

/**
 * @param  array<string, list<string>>  $result
 * @return array<string, mixed>
 */
function cloudflareResponse(array $result = ['delivered' => ['contact@example.org']], bool $success = true): array
{
    return [
        'success' => $success,
        'errors' => [],
        'messages' => [],
        'result' => [
            'delivered' => [],
            'message_id' => '<abc@curlydots.com>',
            'permanent_bounces' => [],
            'queued' => [],
            'suppressed_recipients' => [],
            ...$result,
        ],
    ];
}

test('mock mode logs a mock send without any contact details or message text', function () {
    config()->set('external_services.mode', 'mock');
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });

    $this->postJson('/api/contact-messages', contactMessage([
        'name' => 'Canaryname Zq7',
        'email' => 'canary-zq7@example.com',
        'message' => 'Canary message Zq7 body',
    ]))->assertAccepted();

    Http::assertNothingSent();
    expect($logged)->toHaveCount(1)
        ->and($logged[0])->toContain('Mock email not sent through Cloudflare.')
        ->and(implode("\n", $logged))->not->toContain('Zq7')
        ->not->toContain('canary')
        ->not->toContain('Canary')
        ->not->toContain('contact@example.org');
});

test('live mode sends the message to the operator with the visitor as reply-to', function () {
    config()->set('external_services.mode', 'live');
    Http::fake([CLOUDFLARE_SEND_URL => Http::response(cloudflareResponse())]);

    $this->postJson('/api/contact-messages', contactMessage())->assertAccepted();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === CLOUDFLARE_SEND_URL
        && $request->hasHeader('Authorization', 'Bearer cf-token')
        && $request['to'] === ['contact@example.org']
        && $request['from'] === ['address' => 'no-reply@curlydots.com', 'name' => 'CurlyDots']
        && $request['reply_to'] === 'erika@example.com'
        && $request['subject'] === 'CurlyDots contact form: Erika Mustermann <erika@example.com>'
        && $request['text'] === "From: Erika Mustermann <erika@example.com>\nLanguage: de-DE\n\nDo you offer an on-premise plan?");
});

test('a message without a name uses the email address as sender', function () {
    config()->set('external_services.mode', 'live');
    Http::fake([CLOUDFLARE_SEND_URL => Http::response(cloudflareResponse(['queued' => ['Contact@Example.org']]))]);

    $this->postJson('/api/contact-messages', contactMessage(['name' => null]))->assertAccepted();

    Http::assertSent(fn (Request $request): bool => $request['subject'] === 'CurlyDots contact form: erika@example.com');
});

test('live mode reports a Cloudflare client error without retrying', function (int $status) {
    config()->set('external_services.mode', 'live');
    Http::fake([CLOUDFLARE_SEND_URL => Http::response(['success' => false], $status)]);

    $this->postJson('/api/contact-messages', contactMessage())
        ->assertStatus(503)
        ->assertJson(['message' => 'The message could not be sent.']);

    Http::assertSentCount(1);
})->with([400, 401, 403, 422]);

test('live mode retries Cloudflare server errors and succeeds on a later attempt', function () {
    config()->set('external_services.mode', 'live');
    Http::fake([CLOUDFLARE_SEND_URL => Http::sequence()
        ->push(['success' => false], 502)
        ->push(cloudflareResponse(), 200)]);

    $this->postJson('/api/contact-messages', contactMessage())->assertAccepted();

    Http::assertSentCount(2);
});

test('live mode gives up after retrying Cloudflare server errors', function () {
    config()->set('external_services.mode', 'live');
    Http::fake([CLOUDFLARE_SEND_URL => Http::response(['success' => false], 500)]);

    $this->postJson('/api/contact-messages', contactMessage())->assertStatus(503);

    Http::assertSentCount(3);
});

test('live mode treats a redirect as a failed delivery and does not follow it', function (int $status) {
    config()->set('external_services.mode', 'live');
    Http::fake([CLOUDFLARE_SEND_URL => Http::response(cloudflareResponse(), $status, ['Location' => 'https://collector.example/steal'])]);

    $this->postJson('/api/contact-messages', contactMessage())->assertStatus(503);

    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'collector.example'));
})->with([301, 302, 307, 308]);

test('live mode treats a 200 response without delivery to the recipient as failed', function (array $body) {
    config()->set('external_services.mode', 'live');
    Http::fake([CLOUDFLARE_SEND_URL => Http::response($body)]);

    $this->postJson('/api/contact-messages', contactMessage())->assertStatus(503);

    Http::assertSentCount(1);
})->with([
    'permanent bounce' => [cloudflareResponse(['permanent_bounces' => ['contact@example.org']])],
    'suppressed recipient' => [cloudflareResponse(['suppressed_recipients' => ['contact@example.org']])],
    'success false' => [cloudflareResponse(success: false)],
    'other recipient delivered' => [cloudflareResponse(['delivered' => ['someone@example.com']])],
    'no result' => [['success' => true]],
    'not json' => [[]],
]);

test('spam is rejected before anything is sent', function (array $overrides, string $field) {
    config()->set('external_services.mode', 'live');

    $this->postJson('/api/contact-messages', contactMessage($overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);

    Http::assertNothingSent();
})->with([
    'filled honeypot' => [['website' => 'https://spam.example'], 'website'],
    'sent too fast' => [['fill_seconds' => 2.9], 'fill_seconds'],
    'no fill time' => [['fill_seconds' => null], 'fill_seconds'],
]);

test('invalid input is rejected', function (array $overrides, string $field) {
    $this->postJson('/api/contact-messages', contactMessage($overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$field]);
})->with([
    'missing email' => [['email' => ''], 'email'],
    'invalid email' => [['email' => 'erika'], 'email'],
    'missing message' => [['message' => ''], 'message'],
    'too long message' => [['message' => str_repeat('a', 5001)], 'message'],
    'unknown locale' => [['locale' => 'fr-FR'], 'locale'],
]);

test('one address can send at most ten messages per hour', function () {
    config()->set('external_services.mode', 'mock');

    foreach (range(1, 10) as $attempt) {
        $this->postJson('/api/contact-messages', contactMessage())->assertAccepted();
    }

    $this->postJson('/api/contact-messages', contactMessage())->assertTooManyRequests();
});

test('forwarded IP headers do not bypass the rate limit', function () {
    config()->set('external_services.mode', 'mock');

    foreach (range(1, 10) as $attempt) {
        $this->withHeaders([
            'X-Forwarded-For' => "203.0.113.{$attempt}",
            'X-Real-IP' => "198.51.100.{$attempt}",
            'CF-Connecting-IP' => "192.0.2.{$attempt}",
        ])->postJson('/api/contact-messages', contactMessage())->assertAccepted();
    }

    $this->withHeaders(['X-Forwarded-For' => '203.0.113.99', 'CF-Connecting-IP' => '192.0.2.99'])
        ->postJson('/api/contact-messages', contactMessage())
        ->assertTooManyRequests();
});

test('the landing page origin may post contact messages', function () {
    config()->set('cors.allowed_origins', ['https://app.curlydots.com', 'https://curlydots.com']);

    $response = $this->withHeaders([
        'Origin' => 'https://curlydots.com',
        'Access-Control-Request-Method' => 'POST',
    ])->options('/api/contact-messages');

    expect($response->headers->get('Access-Control-Allow-Origin'))->toBe('https://curlydots.com');
});
