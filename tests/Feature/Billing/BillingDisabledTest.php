<?php

use App\Models\User;
use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\AiUsage\Data\AiUsageContext;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Services\AiUsageRecorder;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule as Scheduler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schedule;

uses(RefreshDatabase::class);

beforeEach(function () {
    Http::preventStrayRequests();
    config(['billing.enabled' => false]);
});

test('every billing, contract and Stripe route requires billing', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => str_contains((string) $route->getActionName(), 'App\\Modules\\Billing\\'));

    expect($routes)->not->toBeEmpty();
    foreach ($routes as $route) {
        expect($route->gatherMiddleware())->toContain('billing.enabled');
    }

    $this->getJson('/api/contracts')->assertNotFound();
    $this->postJson('/api/stripe/webhook')->assertNotFound();
});

test('no billing command is scheduled', function (bool $hourly, bool $daily) {
    config()->set(['app.hourly_maintenance' => $hourly, 'app.daily_maintenance' => $daily]);
    Schedule::swap(new Scheduler('UTC'));
    require base_path('routes/console.php');

    $names = collect(Schedule::events())->map(fn (Event $event): string => $event->command.' '.$event->description)->implode("\n");
    expect($names)->toContain('model:prune')->not->toContain('billing:')->not->toContain('OpenAI costs')->not->toContain('SyncOpenAiCostsJob');
})->with(['default' => [false, false], 'hourly' => [true, false], 'daily' => [false, true]]);

test('a request on the installation key costs money but bills nothing', function () {
    config()->set('external_services.mode', 'live');
    config()->set('ai_usage.prices.openai.test-model', ['input' => 1.00, 'cached_input' => 0.10, 'output' => 2.00]);

    $record = app(AiUsageRecorder::class)->record(
        new AiUsageContext(teamId: null),
        'openai', 'test-model', AiProcessingMode::Standard, AiCredentialSource::Platform, AiUsageStatus::Succeeded,
        new AiTokenUsage(inputTokens: 1_000_000, outputTokens: 0),
    );

    expect($record->provider_cost_usd_micros)->toBe(1_000_000)->and($record->billed_usd_micros)->toBe(0);
});

test('support cannot carry out contract declarations', function () {
    $this->artisan('billing:approve-declaration 1 --by=me')->assertFailed()->expectsOutputToContain('Billing is disabled');
});

test('the contact form is off without a recipient', function () {
    config(['contact.recipient' => null]);
    $this->postJson('/api/contact-messages', [
        'name' => 'Erika', 'email' => 'erika@example.com', 'message' => 'Hello, is anyone there?', 'locale' => 'en-US', 'website' => '', 'fill_seconds' => 12,
    ])->assertNotFound();
});

test('only configured, verified addresses may open Horizon', function () {
    $user = User::factory()->create();
    expect(Gate::forUser($user)->allows('viewHorizon'))->toBeFalse();
    config(['horizon.admin_emails' => [$user->email]]);
    expect(Gate::forUser($user)->allows('viewHorizon'))->toBeTrue();
    $user->email_verified_at = null;
    expect(Gate::forUser($user)->allows('viewHorizon'))->toBeFalse();
});
