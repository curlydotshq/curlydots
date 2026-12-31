<?php

namespace App\Modules\AiCredentials\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Team;
use App\Modules\AiCredentials\Contracts\TeamKeyEntitlement;
use App\Modules\AiCredentials\Data\TeamAiModelListData;
use App\Modules\AiCredentials\Data\TeamAiProviderKeyData;
use App\Modules\AiCredentials\Data\TeamAiProviderKeyResponseData;
use App\Modules\AiCredentials\Data\TeamAiProviderKeySettingsData;
use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Enums\KeyVerificationResult;
use App\Modules\AiCredentials\Jobs\ChangeVaultCredential;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiCredentials\Requests\StoreTeamAiProviderKeyRequest;
use App\Modules\AiCredentials\Requests\UpdateTeamAiModelRequest;
use App\Modules\AiCredentials\Services\InboundTransport;
use App\Modules\AiCredentials\Services\ProviderKeyVerifier;
use App\Modules\AiCredentials\Services\TeamAiKeyVault;
use App\Modules\AiCredentials\Services\TeamAiModelList;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ApiTeamAiProviderKeyController extends Controller
{
    public function __construct(
        private readonly TeamAiKeyVault $vault,
        private readonly InboundTransport $inboundTransport,
        private readonly TeamKeyEntitlement $entitlement,
    ) {}

    /**
     * Describe the team's own AI provider key. The key itself is never returned.
     */
    public function show(Request $request, Team $team): TeamAiProviderKeyResponseData
    {
        return $this->respond($request, $team);
    }

    /**
     * Verify the key with the provider, then store it encrypted, replacing any
     * earlier key.
     */
    public function store(StoreTeamAiProviderKeyRequest $request, Team $team, ProviderKeyVerifier $verifier): TeamAiProviderKeyResponseData
    {
        $provider = $request->provider();
        $key = $request->takeApiKey();

        if (! $this->vault->isAvailable()) {
            abort(503, 'This installation is not set up to store team AI provider keys.');
        }

        if (! $this->entitlement->allows($team)) {
            abort(403, "Your team's plan does not include using your own AI provider key, so the key was not stored.");
        }

        if (! $this->inboundTransport->isEncrypted($request)) {
            abort(403, 'This key was sent over a connection that was not encrypted, so it was not stored. Create a new key at the provider and revoke this one.');
        }

        if (! $this->inboundTransport->accepts($request)) {
            abort(403, 'This key was sent over a connection without post-quantum key exchange, so it was not stored. Update your browser, then create a new key at the provider and use that one.');
        }

        if (config('ai_credentials.vault.enabled')) {
            ChangeVaultCredential::enqueue($team, $request->user(), $provider, $key->reveal());

            return $this->respond($request, $team);
        }

        match ($verifier->verify($provider, $key)) {
            KeyVerificationResult::Valid => null,
            KeyVerificationResult::Rejected => throw ValidationException::withMessages([
                'api_key' => "{$provider->label()} does not accept this key. Check that you copied all of it and that it has not been revoked.",
            ]),
            KeyVerificationResult::InsufficientPermissions => throw ValidationException::withMessages([
                'api_key' => "{$provider->label()} knows this key but does not let it list models. Give the key access to models and to text generation, then try again.",
            ]),
            KeyVerificationResult::Unavailable => abort(503, "{$provider->label()} could not be reached to check the key. Nothing was stored; try again in a moment."),
        };

        $this->vault->store($team, $request->user(), $provider, $key);

        return $this->respond($request, $team, "Your team's AI requests now use this {$provider->label()} key.");
    }

    /**
     * Remove the team's key. The team's AI requests return to the platform's key.
     * Always possible, whatever the deployment or the team's plan allows.
     */
    public function destroy(Request $request, Team $team): TeamAiProviderKeyResponseData
    {
        if (config('ai_credentials.vault.enabled')) {
            ChangeVaultCredential::enqueue($team, $request->user());

            return $this->respond($request, $team);
        }
        abort_if($team->aiProviderKey()->whereNull('encrypted_key')->exists(), 503, 'Reconnect the vault before removing this key.');
        $removed = $this->vault->remove($team, $request->user());

        return $this->respond($request, $team, $removed ? 'The key was removed.' : 'There was no key to remove.');
    }

    /**
     * The models the team's provider offers for its key. The first request starts
     * the lookup and answers "pending"; ask again until it is "ready" or "failed".
     */
    public function models(Team $team, TeamAiModelList $models): TeamAiModelListData
    {
        return $models->forKey($this->keyInUse($team));
    }

    /**
     * Choose the model for all of the team's AI requests, or null for the default.
     */
    public function updateModel(UpdateTeamAiModelRequest $request, Team $team, TeamAiModelList $models): TeamAiProviderKeyResponseData
    {
        $key = $this->keyInUse($team);
        $model = $request->validated('model');

        if ($model !== null && ! $models->offers($key, $model)) {
            throw ValidationException::withMessages([
                'model' => "This model is not in {$key->provider->label()}'s current list. Reload the page and choose again.",
            ]);
        }

        $this->vault->chooseModel($key, $model, $request->user());

        return $this->respond($request, $team, 'New AI requests of your team use '.($model ?? 'the default model').'.');
    }

    private function keyInUse(Team $team): TeamAiProviderKey
    {
        $key = TeamAiProviderKey::query()->where('team_id', $team->id)->first();

        abort_if($key === null, 404, 'Your team has not added an AI provider key.');
        abort_unless($this->entitlement->allows($team), 403, "Your team's plan does not include using your own AI provider key.");
        abort_unless($key->isUsable(), 409, "{$key->provider->label()} rejected your team's key. Replace it before choosing a model.");

        return $key;
    }

    private function respond(Request $request, Team $team, ?string $message = null): TeamAiProviderKeyResponseData
    {
        $user = $request->user();
        $key = TeamAiProviderKey::query()->with('createdBy')->where('team_id', $team->id)->first();

        return new TeamAiProviderKeyResponseData(
            data: new TeamAiProviderKeySettingsData(
                available: $this->vault->isAvailable(),
                can_manage: $user !== null && $team->isOwnedBy($user),
                entitled: $this->entitlement->allows($team),
                encrypted_connection: $this->inboundTransport->isEncrypted($request),
                post_quantum_connection: $this->inboundTransport->usedPostQuantum($request),
                post_quantum_connection_required: $this->inboundTransport->requiresPostQuantum(),
                key: $key === null ? null : TeamAiProviderKeyData::fromModel($key),
                vault_public_key: config('ai_credentials.vault.enabled') ? (string) config('ai_credentials.vault.public_key') : null,
                vault_team_id: (string) $team->id,
                vault_operation: config('ai_credentials.vault.enabled') ? ChangeVaultCredential::latest($team) : null,
                providers: array_map(
                    static fn (AiKeyProvider $provider): array => ['id' => $provider->value, 'label' => $provider->label()],
                    AiKeyProvider::cases(),
                ),
            ),
            message: $message,
        );
    }
}
