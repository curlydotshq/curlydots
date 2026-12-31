<?php

namespace App\Modules\AiCredentials\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TeamAiProviderKeySettingsData extends Data
{
    /**
     * @param  bool  $available  whether this installation can store team keys
     * @param  bool  $can_manage  whether the current user may store or remove the key
     * @param  bool  $entitled  whether the team's plan includes using its own key; while false a stored key is kept, not used, and can still be removed
     * @param  bool  $encrypted_connection  whether this request arrived over HTTPS, which a key is only accepted over; always true where plain HTTP is allowed (local development)
     * @param  bool|null  $post_quantum_connection  whether this request arrived over a post-quantum key exchange; null when unknown
     * @param  bool  $post_quantum_connection_required  whether a key is only accepted over such a connection
     * @param  list<array{id: string, label: string}>  $providers
     */
    public function __construct(
        public bool $available,
        public bool $can_manage,
        public bool $entitled,
        public bool $encrypted_connection,
        public ?bool $post_quantum_connection,
        public bool $post_quantum_connection_required,
        public ?TeamAiProviderKeyData $key,
        /** @var list<array{id: string, label: string}> */
        public array $providers,
        public ?string $vault_public_key,
        public string $vault_team_id,
        /** @var array{id: string, status: string}|null */
        public ?array $vault_operation,
    ) {}
}
