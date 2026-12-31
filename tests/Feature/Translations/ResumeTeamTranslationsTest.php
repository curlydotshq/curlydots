<?php

use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\Billing\Models\BillingContract;
use App\Modules\Billing\Services\CreditLedger;
use App\Modules\Projects\Data\ProjectSettingsData;
use App\Modules\Projects\Services\ProjectSettingsService;
use App\Modules\Translations\Jobs\AutotranslateProjectJob;
use App\Modules\Translations\Models\TranslationKey;
use App\Modules\Translations\Models\TranslationValue;
use App\Modules\Translations\Services\AiSpendReservations;
use App\Modules\Translations\Services\AiTranslationBlockNotice;
use Illuminate\Auth\Events\Verified;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('billing.enabled', true);
    config()->set('cashier.webhook.secret', 'whsec_resume');
    config()->set('external_services.mode', 'mock');
    config()->set('ai_translation.database_locks', true);

    $this->team = Team::factory()->create();
    $this->team->forceFill(['stripe_id' => 'cus_team'])->save();
    $this->project = Project::factory()->for($this->team)->create();
    app(ProjectSettingsService::class)->saveForProject($this->project, new ProjectSettingsData(
        default_language: language_token('en'),
        translated_languages: [language_token('de'), language_token('fr')],
        target_language_rules: [],
        translation_rules: '',
        translation_context: '',
        cdn_output_format: 'json',
    ));
    foreach (['Hello', 'Goodbye'] as $source) {
        $key = TranslationKey::factory()->for($this->project)->create();
        TranslationValue::factory()->for($key)->create(['language_code' => language_token('en'), 'translation_value' => $source, 'version' => 0]);
    }
    $this->corrected = TranslationValue::factory()->for($key)->create([
        'language_code' => language_token('de'), 'translation_value' => 'Von Hand', 'version' => 0, 'is_ai_translation' => false,
    ]);
});

/**
 * @param  array<string, mixed>  $object
 */
function resumeStripeEvent(string $type, array $object): void
{
    $payload = json_encode(['id' => 'evt_'.uniqid(), 'type' => $type, 'data' => ['object' => ['customer' => 'cus_team'] + $object]], JSON_THROW_ON_ERROR);
    $timestamp = time();
    test()->call('POST', '/api/stripe/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$payload}", 'whsec_resume'),
    ], $payload)->assertOk();
}

function resumeCreditPaid(): void
{
    $contract = BillingContract::query()->where('stripe_checkout_session_id', 'cs_paid')->first()
        ?? BillingContract::factory()->create(['team_id' => test()->team->id, 'stripe_checkout_session_id' => 'cs_paid']);
    resumeStripeEvent('checkout.session.completed', [
        'id' => 'cs_paid', 'mode' => 'payment', 'payment_intent' => 'pi_1', 'payment_status' => 'paid', 'currency' => 'eur',
        'amount_subtotal' => 2500, 'amount_total' => 2975, 'total_details' => ['amount_tax' => 475], 'metadata' => ['contract' => $contract->number],
    ]);
}

function resumePlanStatus(string $status): void
{
    resumeStripeEvent('customer.subscription.updated', [
        'id' => 'sub_1', 'status' => $status, 'metadata' => ['type' => 'default'], 'cancel_at_period_end' => false,
        'items' => ['data' => [['id' => 'si_1', 'price' => ['id' => 'price_cloud', 'product' => 'prod_cloud'], 'quantity' => 1]]],
    ]);
}

function resumeAiValueCount(): int
{
    return TranslationValue::query()->where('is_ai_translation', true)->count();
}

/**
 * Why the dashboard and Billing call the team's AI paused.
 */
function resumePausedReason(): ?string
{
    return app(AiSpendReservations::class)->pausedReason(test()->team->id);
}

test('bought credit starts the missing translations of recent keys once, however often Stripe reports the payment', function (): void {
    AutotranslateProjectJob::dispatch($this->project->id, includeRecentKeys: true);
    expect(resumeAiValueCount())->toBe(0)
        ->and(resumePausedReason())->toBe('insufficient_credit');

    resumeCreditPaid();
    expect(resumeAiValueCount())->toBe(3)
        ->and(resumePausedReason())->toBeNull();

    resumeCreditPaid();
    expect(resumeAiValueCount())->toBe(3)
        ->and($this->corrected->translationKey->translationValues()->where('language_code', language_token('de'))->sole()->translation_value)->toBe('Von Hand');
});

test('the notice goes away with new credit even when nothing is left to translate', function (): void {
    TranslationKey::query()->delete();
    app(AiTranslationBlockNotice::class)->block($this->team->id, AiTranslationBlockNotice::WAITING);

    resumeCreditPaid();

    expect(app(AiTranslationBlockNotice::class)->reasons([$this->team->id]))->toBe([]);
});

test('the free starter credit starts the missing translations when the owner confirms their email', function (): void {
    $owner = User::factory()->unverified()->asTeamOwner($this->team)->create();
    AutotranslateProjectJob::dispatch($this->project->id, includeRecentKeys: true);
    expect(resumePausedReason())->toBe('insufficient_credit');

    $owner->markEmailAsVerified();
    event(new Verified($owner));

    expect(resumeAiValueCount())->toBe(3)
        ->and(resumePausedReason())->toBeNull();
});

test('credit starts nothing while a plan payment is overdue, and paying the plan does', function (): void {
    User::factory()->asTeamOwner($this->team)->create();
    resumePlanStatus('active');
    resumePlanStatus('past_due');
    AutotranslateProjectJob::dispatch($this->project->id, includeRecentKeys: true);

    resumeCreditPaid();
    expect(app(CreditLedger::class)->balanceUsdMicros($this->team))->toBeGreaterThan(0)
        ->and(resumeAiValueCount())->toBe(0)
        ->and(resumePausedReason())->toBe('payment_failed');

    resumePlanStatus('active');
    resumePlanStatus('active');
    expect(resumeAiValueCount())->toBe(3)
        ->and(resumePausedReason())->toBeNull();
});

test('paying an overdue plan without credit left tells the team it needs credit', function (): void {
    User::factory()->asTeamOwner($this->team)->create();
    resumePlanStatus('past_due');
    AutotranslateProjectJob::dispatch($this->project->id, includeRecentKeys: true);
    expect(resumePausedReason())->toBe('payment_failed');

    resumePlanStatus('active');

    expect(resumeAiValueCount())->toBe(0)
        ->and(resumePausedReason())->toBe('insufficient_credit');
});
