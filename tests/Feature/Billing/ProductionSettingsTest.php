<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    config([
        'app.env' => 'production', 'app.debug' => false, 'billing.enabled' => true,
        'cache.default' => 'database',
        'billing.starter_claim_key' => bin2hex(random_bytes(32)),
        'app.url' => 'https://api.example.org', 'app.frontend_url' => 'https://app.example.org',
        'queue.default' => 'database', 'mail.default' => 'smtp', 'mail.from.address' => 'mail@example.org',
        'cashier.secret' => 'rk_live_example', 'cashier.webhook.secret' => 'whsec_example', 'session.secure' => true,
        'billing.support_email' => 'support@example.org', 'billing.support_phone' => '+49 30 000000', 'billing.signups.notify_email' => 'operator@example.org',
    ]);
});

test('web checks require signed Stripe delivery but no provider secrets', function () {
    $this->artisan('billing:check-settings web')->assertSuccessful();
    config(['cashier.secret' => 'sk_test_example', 'cashier.webhook.secret' => null, 'mail.default' => 'log']);
    $this->artisan('billing:check-settings web')->assertFailed()->expectsOutputToContain('Stripe live secret')
        ->expectsOutputToContain('Stripe webhook signing secret')->doesntExpectOutputToContain('sk_test_example');
});

test('production rejects VAT-inclusive checkout prices', function (string $kind) {
    config(["billing.stripe.{$kind}_tax_behavior" => 'inclusive']);
    $this->artisan('billing:check-settings web')->assertFailed()->expectsOutputToContain('VAT added for plans and credits');
})->with(['plan', 'credit']);

test('local-only caches cannot serialize checkout across web instances', function (string $store) {
    config(['cache.default' => $store]);
    $this->artisan('billing:check-settings web')->assertFailed()->expectsOutputToContain('Shared cache driver for checkout locks');
})->with(['array', 'file', 'octane']);

test('worker checks require reconciliation', function () {
    config(['cashier.webhook.secret' => null, 'ai_usage.openai_admin_key' => null]);
    $this->artisan('billing:check-settings worker')->assertFailed()->expectsOutputToContain('OpenAI cost reconciliation');
    config(['ai_usage.openai_admin_key' => 'example', 'ai_usage.openai_project_id' => 'proj_example']);
    foreach (['openai', 'anthropic', 'gemini'] as $provider) {
        config(["prism.providers.{$provider}.api_key" => 'example']);
    }
    $this->artisan('billing:check-settings worker')->assertSuccessful();
});
