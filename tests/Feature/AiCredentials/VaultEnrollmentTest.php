<?php

use App\Models\Team;
use App\Models\User;
use App\Modules\AiCredentials\Contracts\TeamKeyEntitlement;
use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Exceptions\KeyVaultUnavailableException;
use App\Modules\AiCredentials\Jobs\ChangeVaultCredential;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiCredentials\Services\KeyDeployment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'external_services.mode' => 'mock',
        'queue.default' => 'redis',
        'ai_credentials.worker.queue' => 'vault-test',
        'ai_credentials.process_role' => 'worker',
        'ai_credentials.vault.enabled' => true,
        'ai_credentials.vault.url' => 'https://vault.test',
        'ai_credentials.vault.ca' => __FILE__,
        'ai_credentials.vault.cert' => __DIR__.'/TeamAiCredentialResolverTest.php',
        'ai_credentials.vault.key' => __DIR__.'/TeamKeyPipelineLeakTest.php',
    ]);
    Queue::fake();
    Http::preventStrayRequests();
    $deployment = $this->partialMock(KeyDeployment::class);
    $deployment->shouldReceive('canStoreKeys', 'canUseKeys')->andReturnTrue();
    $deployment->shouldReceive('requiresGuarantees')->andReturnFalse();
    $this->team = Team::factory()->create(['slug' => 'vault-test']);
    $this->owner = User::factory()->create();
    $this->team->users()->attach($this->owner, ['role' => 'owner']);
    $this->actingAs($this->owner);
    $this->path = '/api/teams/vault-test/ai-provider-key';
    $this->envelope = implode('.', array_map(fn (int $length) => str_repeat('a', $length), [46, 512, 16, 180, 22]));
});

test('the web tier rejects plaintext before queuing or contacting the vault', function () {
    $plain = 'synthetic-plaintext-provider-key';
    $this->putJson($this->path, ['provider' => 'openai', 'api_key' => $plain])
        ->assertUnprocessable()->assertJsonValidationErrors('api_key')->assertDontSee($plain);
    Queue::assertNothingPushed();
    Http::assertNothingSent();
    $this->assertDatabaseCount('team_vault_operations', 0);
});

test('enrollment queues only identifiers and saves only the confirmed vault reference', function () {
    Http::fakeSequence()->push(['status' => 'succeeded', 'hint' => 'a123'])->push(['status' => 'succeeded']);
    $id = $this->putJson($this->path, ['provider' => 'anthropic', 'api_key' => $this->envelope])
        ->assertOk()->assertJsonPath('data.vault_operation.status', 'pending')->assertDontSee($this->envelope)
        ->json('data.vault_operation.id');
    $this->deleteJson($this->path)->assertConflict();
    Queue::assertPushedOn('vault-test', ChangeVaultCredential::class);
    $job = Queue::pushed(ChangeVaultCredential::class)->sole();
    expect(serialize($job))->not->toContain($this->envelope)
        ->and($this->team->getConnection()->table('team_vault_operations')->value('encrypted_request'))->not->toContain($this->envelope);
    Http::assertNothingSent();
    app()->call([$job, 'handle']);
    $this->assertDatabaseHas('team_ai_provider_keys', ['version' => $id, 'encrypted_key' => null, 'key_hint' => 'a123', 'provider' => 'anthropic']);
    $this->assertDatabaseHas('team_vault_operations', ['operation_id' => $id, 'status' => 'succeeded', 'encrypted_request' => null]);
    $this->deleteJson($this->path)->assertOk();
    app()->call([$job, 'handle']);
    $job->failed(null);
    app()->call([Queue::pushed(ChangeVaultCredential::class)->last(), 'handle']);
    Http::assertSentCount(2);
    expect(Http::recorded()[1][0]->data())->toMatchArray(['action' => 'remove', 'previous' => $id, 'provider' => 'anthropic', 'replay_only' => false]);
    $this->assertDatabaseCount('team_ai_provider_keys', 0);
});

test('rejected replacement preserves the current credential', function () {
    $key = TeamAiProviderKey::factory()->for($this->team)->create(['encrypted_key' => null]);
    Http::fakeSequence()->push(['status' => 'rejected']);
    ChangeVaultCredential::enqueue($this->team, $this->owner, AiKeyProvider::Gemini, $this->envelope);
    app()->call([Queue::pushed(ChangeVaultCredential::class)->sole(), 'handle']);
    expect(ChangeVaultCredential::latest($this->team)['status'])->toBe('rejected');
    $this->assertModelExists($key);
});

test('lost acknowledgements are reconciled without renewed authorization', function (string $change) {
    Http::fakeSequence()->push('', 503)->push(['status' => 'succeeded', 'hint' => '1234']);
    ChangeVaultCredential::enqueue($this->team, $this->owner, AiKeyProvider::OpenAI, $this->envelope);
    $job = Queue::pushed(ChangeVaultCredential::class)->sole();
    expect(fn () => app()->call([$job, 'handle']))->toThrow(KeyVaultUnavailableException::class);
    match ($change) {
        'ownership' => $this->team->users()->detach($this->owner),
        'deleted' => $this->owner->delete(),
        'entitlement' => $this->mock(TeamKeyEntitlement::class)->shouldReceive('allows')->andReturnFalse(),
    };
    app()->call([$job, 'handle']);
    $first = Http::recorded()[0][0]->data();
    expect($first['replay_only'])->toBeFalse()
        ->and(Http::recorded()[1][0]->data())->toBe([...$first, 'replay_only' => true]);
    $this->assertDatabaseHas('team_ai_provider_keys', ['version' => $first['id'], 'created_by_user_id' => $change === 'deleted' ? null : $this->owner->id]);
})->with(['ownership', 'deleted', 'entitlement']);

test('revoked, stale or exhausted jobs can only look up an earlier removal', function (string $cause) {
    $key = TeamAiProviderKey::factory()->for($this->team)->create(['encrypted_key' => null]);
    Http::fakeSequence()->push(['status' => 'forbidden']);
    ChangeVaultCredential::enqueue($this->team, $this->owner);
    match ($cause) {
        'revoked' => $this->team->users()->detach($this->owner),
        'stale' => $this->travel(16)->minutes(),
        'exhausted' => Queue::pushed(ChangeVaultCredential::class)->sole()->failed(null),
    };
    app()->call([Queue::pushed(ChangeVaultCredential::class)->last(), 'handle']);
    expect(Http::recorded()[0][0]->data()['replay_only'])->toBeTrue()
        ->and(ChangeVaultCredential::latest($this->team)['status'])->toBe('forbidden');
    $this->assertModelExists($key);
})->with(['revoked', 'stale', 'exhausted']);

test('owners can recover exhausted or abandoned operations without replacing an uncertain request', function (bool $exhausted) {
    Http::fakeSequence()->push('', 503)->push(['status' => 'succeeded', 'hint' => '1234']);
    ChangeVaultCredential::enqueue($this->team, $this->owner, AiKeyProvider::OpenAI, $this->envelope);
    $job = Queue::pushed(ChangeVaultCredential::class)->sole();
    expect(fn () => app()->call([$job, 'handle']))->toThrow(KeyVaultUnavailableException::class);
    if ($exhausted) {
        $job->failed(null);
        Queue::assertPushed(ChangeVaultCredential::class, 2);
        Queue::pushed(ChangeVaultCredential::class)->last()->failed(null);
        expect(ChangeVaultCredential::latest($this->team)['status'])->toBe('failed');
    } else {
        $this->travel(16)->minutes();
    }
    $this->deleteJson($this->path)->assertConflict();
    app()->call([$job, 'handle']);
    app()->call([Queue::pushed(ChangeVaultCredential::class)->last(), 'handle']);
    $first = Http::recorded()[0][0]->data();
    expect(Http::recorded()[1][0]->data())->toBe([...$first, 'replay_only' => true]);
    $this->assertDatabaseHas('team_ai_provider_keys', ['version' => $first['id']]);
    $this->deleteJson($this->path)->assertOk();
})->with([true, false]);

test('a queued removal cannot target a newer credential', function () {
    ChangeVaultCredential::enqueue($this->team, $this->owner);
    $key = TeamAiProviderKey::factory()->for($this->team)->create(['encrypted_key' => null]);
    app()->call([Queue::pushed(ChangeVaultCredential::class)->sole(), 'handle']);
    Http::assertNothingSent();
    $this->assertModelExists($key);
});
