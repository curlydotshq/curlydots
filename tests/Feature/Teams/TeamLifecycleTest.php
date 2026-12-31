<?php

use App\Enums\CliTokenActivityEvent;
use App\Models\Project;
use App\Models\Team;
use App\Models\User;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiUsage\Models\AiUsageRecord;
use App\Modules\Billing\Enums\ContractDeclarationOutcome;
use App\Modules\Billing\Enums\ContractDeclarationType;
use App\Modules\Billing\Enums\CreditHoldStatus;
use App\Modules\Billing\Models\BillingContract;
use App\Modules\Billing\Models\BillingContractDeclaration;
use App\Modules\Billing\Models\BillingDispute;
use App\Modules\Billing\Models\BillingInvoicePayment;
use App\Modules\Billing\Models\CreditHold;
use App\Modules\Billing\Models\CreditTransaction;
use App\Modules\Billing\Services\BillingContracts;
use App\Modules\Billing\Services\TeamBilling;
use App\Modules\CliAuth\Models\CliPairingSession;
use App\Modules\CliAuth\Models\CliToken;
use App\Modules\CliAuth\Models\CliTokenActivity;
use App\Modules\Projects\Jobs\DeleteProjectCdnArtifactsJob;
use App\Modules\Teams\Models\TeamInvitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakeStripeHttpClient;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('billing.enabled', false);
    $this->team = Team::factory()->create(['name' => 'Acme Team', 'slug' => 'acme']);
    $this->owner = User::factory()->withTeam($this->team, 'owner')->create();
    $this->admin = User::factory()->withTeam($this->team, 'admin')->create();
    $this->member = User::factory()->withTeam($this->team, 'member')->create();

    $this->deleteTeam = fn (array $changes = []): TestResponse => $this->actingAs($this->owner, 'web')
        ->deleteJson('/api/teams/acme', [
            'expected_team_id' => $this->team->public_id,
            'confirm_name' => 'Acme Team',
            ...$changes,
        ]);
    $this->blockers = fn (): array => $this->actingAs($this->owner, 'web')
        ->getJson('/api/teams/acme/deletion-readiness')->assertOk()->json('blockers.*.code');
});

afterEach(fn () => FakeStripeHttpClient::uninstall());

test('the owner renames the team and its slug stays', function (): void {
    $this->actingAs($this->owner, 'web')
        ->patchJson('/api/teams/acme', ['name' => '  New Name  ', 'slug' => 'hijacked'])
        ->assertOk()
        ->assertJsonPath('data.id', $this->team->public_id)
        ->assertJsonPath('data.name', 'New Name')
        ->assertJsonPath('data.slug', 'acme')
        ->assertJsonPath('data.role', 'owner');

    expect($this->team->fresh())->name->toBe('New Name')->slug->toBe('acme');
});

test('renaming requires a name', function (mixed $name): void {
    $this->actingAs($this->owner, 'web')->patchJson('/api/teams/acme', ['name' => $name])
        ->assertUnprocessable()->assertJsonValidationErrors('name');
})->with([null, '   ', str_repeat('a', 256)]);

test('only the owner may rename, check or delete the team', function (string $role): void {
    $this->actingAs($this->{$role}, 'web');

    $this->patchJson('/api/teams/acme', ['name' => 'Nope'])->assertForbidden();
    $this->getJson('/api/teams/acme/deletion-readiness')->assertForbidden();
    $this->deleteJson('/api/teams/acme', ['expected_team_id' => $this->team->public_id, 'confirm_name' => 'Acme Team'])->assertForbidden();

    expect($this->team->fresh()->name)->toBe('Acme Team');
})->with(['admin', 'member']);

test('outsiders and guests reach none of it', function (): void {
    foreach ([['patch', ''], ['delete', ''], ['get', '/deletion-readiness'], ['post', '/leave']] as [$method, $path]) {
        $this->json($method, '/api/teams/acme'.$path)->assertUnauthorized();
    }

    $this->actingAs(User::factory()->create(), 'web');
    foreach ([['patch', ''], ['delete', ''], ['get', '/deletion-readiness'], ['post', '/leave']] as [$method, $path]) {
        $this->json($method, '/api/teams/acme'.$path)->assertForbidden();
    }
});

test('api tokens cannot delete or leave a team, and only full-access tokens rename it', function (): void {
    $this->withToken($this->owner->createToken('full', ['*'])->plainTextToken);
    $this->patchJson('/api/teams/acme', ['name' => 'By Token'])->assertOk();
    $this->deleteJson('/api/teams/acme', ['expected_team_id' => $this->team->public_id, 'confirm_name' => 'By Token'])->assertForbidden();
    $this->getJson('/api/teams/acme/deletion-readiness')->assertForbidden();
    $this->app['auth']->forgetGuards();

    $this->withToken($this->member->createToken('full', ['*'])->plainTextToken);
    $this->postJson('/api/teams/acme/leave')->assertForbidden();

    Sanctum::actingAs($this->owner, ['mcp:write']);
    $this->patchJson('/api/teams/acme', ['name' => 'Scoped'])->assertForbidden();
    expect($this->team->fresh())->name->toBe('By Token')
        ->and($this->team->hasMember($this->member))->toBeTrue();
});

test('members and admins leave and lose only their own tokens for this team', function (string $role): void {
    $user = $this->{$role};
    $project = Project::factory()->create(['team_id' => $this->team->id]);
    $elsewhere = Team::factory()->create();
    $own = [
        CliToken::factory()->create(['user_id' => $user->id, 'team_id' => $this->team->id]),
        CliToken::factory()->create(['user_id' => $user->id, 'project_id' => $project->id]),
    ];
    $kept = [
        CliToken::factory()->create(['user_id' => $user->id, 'team_id' => $elsewhere->id]),
        CliToken::factory()->create(['user_id' => $this->owner->id, 'team_id' => $this->team->id]),
    ];

    $this->actingAs($user, 'web')->postJson('/api/teams/acme/leave')
        ->assertOk()->assertJsonPath('message', 'You left the team.');

    expect($this->team->hasMember($user))->toBeFalse();
    foreach ($own as $token) {
        expect($token->fresh()->deactivated_at)->not->toBeNull()
            ->and($token->activities()->where('event', CliTokenActivityEvent::Deactivated->value)->count())->toBe(1);
    }
    foreach ($kept as $token) {
        expect($token->fresh()->deactivated_at)->toBeNull();
    }
    $this->getJson('/api/teams/acme/members')->assertForbidden();
})->with(['admin', 'member']);

test('the owner cannot leave', function (): void {
    $this->actingAs($this->owner, 'web')->postJson('/api/teams/acme/leave')->assertConflict();

    expect($this->team->isOwnedBy($this->owner))->toBeTrue();
});

test('deleting a team removes everything it owns and keeps usage and contracts', function (): void {
    Queue::fake([DeleteProjectCdnArtifactsJob::class]);
    $projects = Project::factory()->count(2)->create(['team_id' => $this->team->id]);
    $otherTeam = Team::factory()->create();
    $otherProject = Project::factory()->create(['team_id' => $otherTeam->id]);
    $invitation = TeamInvitation::factory()->create(['team_id' => $this->team->id]);
    useAiCredentialKeys();
    $key = TeamAiProviderKey::factory()->for($this->team)->create();
    $usage = AiUsageRecord::factory()->create(['team_id' => $this->team->id]);
    $contract = BillingContract::factory()->create(['team_id' => $this->team->id]);

    $pairing = CliPairingSession::factory()->create(['team_id' => $this->team->id, 'project_id' => null]);
    $teamToken = CliToken::factory()->create(['team_id' => $this->team->id, 'issued_via_pairing_id' => $pairing->id]);
    $projectToken = CliToken::factory()->create(['project_id' => $projects[0]->id]);
    $otherToken = CliToken::factory()->create(['team_id' => $otherTeam->id]);

    ($this->deleteTeam)()->assertOk()->assertJsonPath('message', 'Team deleted successfully.');

    $this->assertModelMissing($this->team);
    foreach ([...$projects, $invitation, $key, $pairing, $teamToken, $projectToken] as $gone) {
        $this->assertModelMissing($gone);
    }
    foreach ([$this->owner, $this->member, $otherTeam, $otherProject, $otherToken] as $kept) {
        $this->assertModelExists($kept);
    }
    $this->assertDatabaseMissing('team_user', ['team_id' => $this->team->id]);
    expect($usage->fresh()->team_id)->toBeNull()
        ->and($contract->fresh()->team_id)->toBeNull()
        ->and(CliTokenActivity::query()->where('event', CliTokenActivityEvent::Deleted->value)->get()->pluck('context.reason')->all())
        ->toBe(['team_deleted', 'team_deleted']);

    Queue::assertPushed(DeleteProjectCdnArtifactsJob::class, 2);
    foreach ($projects as $project) {
        Queue::assertPushed(DeleteProjectCdnArtifactsJob::class, fn ($job): bool => $job->projectPublicId === $project->public_id);
    }
});

test('the database itself cascades cli credentials of a team', function (): void {
    $token = CliToken::factory()->create(['team_id' => $this->team->id]);
    $pairing = CliPairingSession::factory()->create(['team_id' => $this->team->id]);

    DB::table('teams')->where('id', $this->team->id)->delete();

    $this->assertModelMissing($token);
    $this->assertModelMissing($pairing);
});

test('deletion needs the right team and its exact name', function (): void {
    ($this->deleteTeam)(['confirm_name' => 'acme team'])->assertConflict();
    ($this->deleteTeam)(['expected_team_id' => (string) Str::uuid()])->assertConflict();
    ($this->deleteTeam)(['confirm_name' => ''])->assertUnprocessable();

    $this->assertModelExists($this->team);
});

test('a key in the vault, or an unconfirmed change of one, blocks deletion', function (bool $stored): void {
    useAiCredentialKeys();
    if ($stored) {
        TeamAiProviderKey::factory()->for($this->team)->create()->forceFill(['encrypted_key' => null])->saveQuietly();
    } else {
        DB::table('team_vault_operations')->insert([
            'team_id' => $this->team->id, 'operation_id' => (string) Str::ulid(), 'status' => 'failed',
            'encrypted_request' => 'pending', 'created_at' => now(),
        ]);
    }

    expect(($this->blockers)())->toBe(['vault_key']);
    ($this->deleteTeam)()->assertConflict();
    $this->assertModelExists($this->team);
})->with(['stored key' => true, 'pending change' => false]);

test('billing blocks deletion until it is settled', function (Closure $given, array $expected): void {
    config()->set('billing.enabled', true);
    config()->set('external_services.mode', 'mock');
    $given($this->team);

    expect(($this->blockers)())->toBe($expected);

    $response = ($this->deleteTeam)();
    if ($expected === []) {
        $response->assertOk();
        $this->assertModelMissing($this->team);
    } else {
        $response->assertConflict();
        $this->assertModelExists($this->team);
    }
})->with([
    'nothing open' => [fn () => null, []],
    'free credit only' => [fn (Team $team) => CreditTransaction::factory()->create(['team_id' => $team->id]), []],
    'running plan' => [fn (Team $team) => $team->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_1', 'stripe_status' => 'active']), ['subscription']],
    'unpaid plan' => [fn (Team $team) => $team->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_1', 'stripe_status' => 'past_due']), ['subscription']],
    'cancelled plan in its paid period' => [fn (Team $team) => $team->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_1', 'stripe_status' => 'active', 'ends_at' => now()->addWeek()]), ['subscription']],
    'ended plan' => [fn (Team $team) => $team->subscriptions()->create(['type' => 'default', 'stripe_id' => 'sub_1', 'stripe_status' => 'canceled', 'ends_at' => now()->subDay()]), []],
    'running AI work' => [fn (Team $team) => CreditHold::query()->create(['team_id' => $team->id, 'key' => 'k', 'amount_usd_micros' => 1, 'status' => CreditHoldStatus::Held, 'expires_at' => now()->subHour()]), ['ai_work_running']],
    'finished AI work' => [fn (Team $team) => CreditHold::query()->create(['team_id' => $team->id, 'key' => 'k', 'amount_usd_micros' => 1, 'status' => CreditHoldStatus::Settled, 'expires_at' => now()]), []],
    'unused purchased credit' => [fn (Team $team) => CreditTransaction::factory()->purchase()->create(['team_id' => $team->id]), ['unused_credit']],
    'used up purchased credit' => [function (Team $team): void {
        CreditTransaction::factory()->purchase()->create(['team_id' => $team->id]);
        AiUsageRecord::factory()->create(['team_id' => $team->id, 'billed_usd_micros' => 10_000_000]);
    }, []],
    'less than a cent left of a cancelled top-up' => [function (Team $team): void {
        $purchase = CreditTransaction::factory()->purchase()->create(['team_id' => $team->id]);
        BillingContract::factory()->create(['team_id' => $team->id, 'stripe_checkout_session_id' => $purchase->stripe_checkout_session_id, 'concluded_at' => now()->subDay(), 'ends_at' => now()->subHour()]);
        AiUsageRecord::factory()->create(['team_id' => $team->id, 'billed_usd_micros' => 9_999_000]);
    }, []],
    'withdrawal waiting for its confirmation' => [fn (Team $team) => declarationFor($team, ContractDeclarationOutcome::AwaitingVerification), ['pending_declaration']],
    'refund on its way' => [fn (Team $team) => declarationFor($team, ContractDeclarationOutcome::RefundPending), ['pending_declaration']],
    'settled withdrawal' => [fn (Team $team) => declarationFor($team, ContractDeclarationOutcome::Processed), []],
    'disputed top-up' => [function (Team $team): void {
        BillingContract::factory()->create(['team_id' => $team->id, 'stripe_payment_intent_id' => 'pi_1']);
        BillingDispute::query()->create(['stripe_dispute_id' => 'dp_1', 'payment_intent' => 'pi_1', 'amount_cents' => 1, 'status' => 'needs_response']);
    }, ['open_dispute']],
    'disputed plan payment' => [function (Team $team): void {
        BillingContract::factory()->plan()->create(['team_id' => $team->id, 'stripe_subscription_id' => 'sub_1']);
        BillingInvoicePayment::remember('pi_1', 'sub_1', null);
        BillingDispute::query()->create(['stripe_dispute_id' => 'dp_1', 'payment_intent' => 'pi_1', 'amount_cents' => 1, 'status' => 'under_review']);
    }, ['open_dispute']],
    'lost dispute' => [function (Team $team): void {
        BillingContract::factory()->create(['team_id' => $team->id, 'stripe_payment_intent_id' => 'pi_1']);
        BillingDispute::query()->create(['stripe_dispute_id' => 'dp_1', 'payment_intent' => 'pi_1', 'amount_cents' => 1, 'status' => 'lost']);
    }, []],
    'dispute of another team' => [function (): void {
        BillingContract::factory()->create(['stripe_payment_intent_id' => 'pi_1']);
        BillingDispute::query()->create(['stripe_dispute_id' => 'dp_1', 'payment_intent' => 'pi_1', 'amount_cents' => 1, 'status' => 'needs_response']);
    }, []],
]);

test('stripe is asked for payments and plans we have not heard of yet', function (Closure $script, array $expected): void {
    config()->set('billing.enabled', true);
    config()->set('external_services.mode', 'live');
    config()->set('cashier.secret', 'sk_test_fake');
    $this->team->forceFill(['stripe_id' => 'cus_1'])->save();
    BillingContract::factory()->create(['team_id' => $this->team->id, 'stripe_checkout_session_id' => 'cs_1']);
    BillingContract::factory()->create(['team_id' => $this->team->id, 'stripe_checkout_session_id' => 'cs_abandoned', 'created_at' => now()->subDays(31)]);
    $script(FakeStripeHttpClient::install());

    expect(($this->blockers)())->toBe($expected);
})->with([
    'running plan' => [fn ($stripe) => $stripe->respondWithList([['id' => 'sub_1', 'object' => 'subscription', 'status' => 'active']]), ['subscription']],
    'open checkout' => [fn ($stripe) => $stripe->respondWithList()->respondWithList([['id' => 'cs_1', 'object' => 'checkout.session', 'status' => 'open']]), ['pending_checkout']],
    'paid, webhook on its way' => [fn ($stripe) => $stripe->respondWithList()->respondWithList()
        ->respond(200, ['id' => 'cs_1', 'object' => 'checkout.session', 'status' => 'complete', 'payment_status' => 'paid', 'mode' => 'payment']), ['pending_checkout']],
    'delayed payment processing' => [fn ($stripe) => $stripe->respondWithList()->respondWithList()
        ->respond(200, ['id' => 'cs_1', 'object' => 'checkout.session', 'status' => 'complete', 'payment_status' => 'unpaid', 'mode' => 'payment', 'payment_intent' => 'pi_1'])
        ->respond(200, ['id' => 'pi_1', 'object' => 'payment_intent', 'status' => 'processing']), ['pending_checkout']],
    'delayed payment failed' => [fn ($stripe) => $stripe->respondWithList()->respondWithList()
        ->respond(200, ['id' => 'cs_1', 'object' => 'checkout.session', 'status' => 'complete', 'payment_status' => 'unpaid', 'mode' => 'payment', 'payment_intent' => 'pi_1'])
        ->respond(200, ['id' => 'pi_1', 'object' => 'payment_intent', 'status' => 'requires_payment_method']), []],
    'expired checkout' => [fn ($stripe) => $stripe->respondWithList([['id' => 'sub_0', 'object' => 'subscription', 'status' => 'incomplete_expired']])->respondWithList()
        ->respond(200, ['id' => 'cs_1', 'object' => 'checkout.session', 'status' => 'expired']), []],
    'stripe refuses to answer' => [fn ($stripe) => $stripe->respondWithError(400), ['billing_unavailable']],
]);

test('deletion waits for a checkout that is starting and releases the lock when it fails', function (): void {
    config()->set('billing.enabled', true);
    config()->set('external_services.mode', 'mock');
    $lock = Cache::lock(TeamBilling::checkoutLockKey($this->team), 60);
    $lock->get();

    ($this->deleteTeam)()->assertConflict();
    $lock->release();
    ($this->deleteTeam)(['confirm_name' => 'Wrong'])->assertConflict();
    ($this->deleteTeam)()->assertOk();
});

test('a withdrawal confirmed after the team is gone goes to support', function (): void {
    config()->set('billing.enabled', true);
    config()->set('external_services.mode', 'mock');
    Mail::fake();
    $contract = BillingContract::factory()->create(['team_id' => $this->team->id, 'concluded_at' => now()]);
    ($this->deleteTeam)()->assertOk();

    $declaration = app(BillingContracts::class)->declare(
        ContractDeclarationType::Withdrawal, $contract->number, 'Buyer', $contract->buyer_email, null, authorizedBy: 'test',
    );

    expect($declaration->refresh()->outcome)->toBe(ContractDeclarationOutcome::NeedsReview);
});

function declarationFor(Team $team, ContractDeclarationOutcome $outcome): BillingContractDeclaration
{
    $contract = BillingContract::factory()->create(['team_id' => $team->id, 'concluded_at' => now()]);

    return BillingContractDeclaration::query()->create([
        'type' => ContractDeclarationType::Withdrawal,
        'billing_contract_id' => $contract->id,
        'name' => 'Buyer',
        'email' => $contract->buyer_email,
        'outcome' => $outcome,
    ]);
}
