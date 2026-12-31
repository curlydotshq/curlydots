<?php

/*
| Scratch check for the combined tree of PR #22 (team keys) and PR #19 (billing),
| with the real TeamBilling behind TeamKeyEntitlement. Not part of any branch.
*/

use App\Models\Team;
use App\Models\User;
use App\Modules\AiCredentials\Contracts\TeamKeyEntitlement;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiCredentials\Services\SelfHostedTeamKeyEntitlement;
use App\Modules\AiUsage\Contracts\AiCredentialResolver;
use App\Modules\AiUsage\Data\AiTokenUsage;
use App\Modules\AiUsage\Data\AiUsageContext;
use App\Modules\AiUsage\Enums\AiCredentialSource;
use App\Modules\AiUsage\Enums\AiProcessingMode;
use App\Modules\AiUsage\Enums\AiUsageStatus;
use App\Modules\AiUsage\Exceptions\AiCredentialsUnavailableException;
use App\Modules\AiUsage\Services\AiUsageRecorder;
use App\Modules\Billing\Services\CreditLedger;
use App\Modules\Billing\Services\PlanTeamKeyEntitlement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

const PLAN_KEY = 'canary_plan_Vb6Nc3Hd5Jf0Zx81Kq7Lm2Pw9Tr4QwEr';
const PLAN_PLATFORM_KEY = 'platform_key_a_team_without_the_plan_must_not_get';

beforeEach(function () {
    useAiCredentialKeys();
    config([
        'billing.enabled' => true,
        'external_services.mode' => 'live',
        'ai_translation.provider' => 'openai',
        'prism.providers.openai.api_key' => PLAN_PLATFORM_KEY,
    ]);
    Http::fake(['api.openai.com/*' => Http::response(['data' => []], 200)]);

    $this->team = Team::factory()->create(['slug' => 'acme']);
    $this->owner = User::factory()->create();
    $this->team->users()->attach($this->owner->id, ['role' => 'owner']);
});

function subscribeTeam(Team $team, string $status, ?string $notifiedAt = null): void
{
    $team->subscriptions()->delete();
    $team->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_'.$status, 'stripe_status' => $status])
        ->forceFill([
            'payment_failure_notified_at' => $notifiedAt,
            // Cashier marks a cancelled subscription by its end date, as its webhook handler does.
            'ends_at' => $status === 'canceled' ? now()->subDay() : null,
        ])->save();
    $team->unsetRelation('subscriptions');
}

function forTeamOutcome(Team $team): string
{
    try {
        return app(AiCredentialResolver::class)->forTeam($team->id)->source->value;
    } catch (AiCredentialsUnavailableException $exception) {
        return $exception->errorCode;
    }
}

test('the billing module binds the plan-aware entitlement', function () {
    expect(app(TeamKeyEntitlement::class))->toBeInstanceOf(PlanTeamKeyEntitlement::class);
});

test('only a Cloud team without a failed payment may store a key', function (?string $status, ?string $notifiedAt, int $expected) {
    if ($status !== null) {
        subscribeTeam($this->team, $status, $notifiedAt);
    }

    $response = $this->actingAs($this->owner)
        ->putJson('/api/teams/acme/ai-provider-key', ['provider' => 'openai', 'api_key' => PLAN_KEY])
        ->assertStatus($expected);

    expect($response->getContent())->not->toContain(PLAN_KEY)
        ->and(TeamAiProviderKey::query()->count())->toBe($expected === 200 ? 1 : 0);

    $this->actingAs($this->owner)->getJson('/api/teams/acme/ai-provider-key')->assertJsonPath('data.entitled', $expected === 200);
})->with([
    'free plan' => [null, null, 403],
    'Cloud, paid' => ['active', null, 200],
    'Cloud, trial' => ['trialing', null, 200],
    'renewal failed, notice not sent yet' => ['past_due', null, 403],
    'renewal failed, inside the grace period (plan is still Cloud)' => ['past_due', 'now', 403],
    'unpaid' => ['unpaid', 'now', 403],
    'cancelled and ended' => ['canceled', null, 403],
]);

test('a stored key follows the plan: used on Cloud, paused on a failed payment or downgrade, never replaced by the platform key, always removable', function () {
    subscribeTeam($this->team, 'active');
    TeamAiProviderKey::factory()->for($this->team)->withKey(PLAN_KEY)->create();

    expect(forTeamOutcome($this->team))->toBe('team');

    subscribeTeam($this->team, 'past_due', now()->toDateTimeString());
    expect(forTeamOutcome($this->team))->toBe('plan_required');

    subscribeTeam($this->team, 'active');
    expect(forTeamOutcome($this->team))->toBe('team');

    $this->team->subscriptions()->delete();
    $this->team->unsetRelation('subscriptions');
    expect(forTeamOutcome($this->team))->toBe('plan_required')
        ->and(TeamAiProviderKey::query()->count())->toBe(1);

    $this->actingAs($this->owner)->deleteJson('/api/teams/acme/ai-provider-key')->assertOk()->assertJsonPath('data.key', null);

    expect(TeamAiProviderKey::query()->count())->toBe(0)
        ->and(forTeamOutcome($this->team))->toBe('platform');
});

test('requests on a team key are not debited from the team\'s credit', function () {
    subscribeTeam($this->team, 'active');
    $before = app(CreditLedger::class)->balanceUsdMicros($this->team);

    $record = app(AiUsageRecorder::class)->record(
        new AiUsageContext($this->team->id), 'openai', (string) config('ai_translation.models.openai'),
        AiProcessingMode::Standard, AiCredentialSource::Team, AiUsageStatus::Succeeded, new AiTokenUsage(inputTokens: 100000, outputTokens: 50000),
    );

    expect($record->billed_usd_micros)->toBe(0)
        ->and($record->provider_cost_usd_micros)->toBe(0)
        ->and(app(CreditLedger::class)->balanceUsdMicros($this->team))->toBe($before);
});

test('self-hosted installations are unaffected', function () {
    config(['billing.enabled' => false]);
    TeamAiProviderKey::factory()->for($this->team)->withKey(PLAN_KEY)->create();

    expect(app(TeamKeyEntitlement::class)->allows($this->team))->toBeTrue()
        ->and(forTeamOutcome($this->team))->toBe('team');
});

test('without the billing binding, hosted team keys are off rather than free', function () {
    app()->bind(TeamKeyEntitlement::class, SelfHostedTeamKeyEntitlement::class);
    subscribeTeam($this->team, 'active');
    TeamAiProviderKey::factory()->for($this->team)->withKey(PLAN_KEY)->create();

    expect(forTeamOutcome($this->team))->toBe('plan_required');
});
