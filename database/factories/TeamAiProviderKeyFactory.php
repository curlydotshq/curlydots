<?php

namespace Database\Factories;

use App\Models\Team;
use App\Modules\AiCredentials\Enums\AiKeyProvider;
use App\Modules\AiCredentials\Enums\TeamAiProviderKeyStatus;
use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use App\Modules\AiCredentials\Services\TeamKeyCipher;
use App\Modules\AiCredentials\Support\SecretString;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Needs a configured master key (ai_credentials.master_key), because the stored key
 * is really encrypted.
 *
 * @extends Factory<TeamAiProviderKey>
 */
class TeamAiProviderKeyFactory extends Factory
{
    protected $model = TeamAiProviderKey::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'team_id' => Team::factory(),
            'provider' => AiKeyProvider::OpenAI,
            'encrypted_key' => '',
            'key_hint' => '',
            'status' => TeamAiProviderKeyStatus::Active,
            'verified_at' => now(),
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (TeamAiProviderKey $key): void {
            if ($key->encrypted_key === '') {
                $this->encryptInto($key, 'sk-proj-factory-'.fake()->regexify('[A-Za-z0-9]{40}'));
            }
        });
    }

    /**
     * Stores this exact key, for tests that follow one known key through the system.
     */
    public function withKey(string $plainKey): static
    {
        return $this->afterMaking(fn (TeamAiProviderKey $key) => $this->encryptInto($key, $plainKey));
    }

    public function forProvider(AiKeyProvider $provider): static
    {
        return $this->state(['provider' => $provider]);
    }

    public function rejected(): static
    {
        return $this->state([
            'status' => TeamAiProviderKeyStatus::Rejected,
            'rejected_at' => now(),
        ]);
    }

    private function encryptInto(TeamAiProviderKey $key, string $plainKey): void
    {
        $secret = new SecretString($plainKey);

        $key->encrypted_key = app(TeamKeyCipher::class)->encrypt($secret, $key->encryptionContext());
        $key->key_hint = $secret->hint();
    }
}
