<?php

namespace App\Modules\AiCredentials\Data;

use App\Modules\AiCredentials\Models\TeamAiProviderKey;
use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

/**
 * What people may know about a stored key. The key itself and its ciphertext are
 * never part of any response.
 */
#[TypeScript]
class TeamAiProviderKeyData extends Data
{
    /**
     * @param  string|null  $model  the team's choice; null while it uses default_model
     */
    public function __construct(
        public string $provider,
        public string $provider_label,
        public ?string $model,
        public string $default_model,
        public string $key_hint,
        public string $status,
        public ?string $added_by,
        public string $added_at,
        public ?string $last_used_at,
        public ?string $rejected_at,
    ) {}

    public static function fromModel(TeamAiProviderKey $key): self
    {
        return new self(
            provider: $key->provider->value,
            provider_label: $key->provider->label(),
            model: $key->model,
            default_model: (string) config("ai_translation.models.{$key->provider->value}"),
            key_hint: $key->key_hint,
            status: $key->status->value,
            added_by: $key->createdBy?->name,
            added_at: $key->created_at->toIso8601String(),
            last_used_at: $key->last_used_at?->toIso8601String(),
            rejected_at: $key->rejected_at?->toIso8601String(),
        );
    }
}
