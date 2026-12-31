<?php

namespace App\Modules\CliAuth\Data;

use Spatie\LaravelData\Data;

class CliPairingStatusData extends Data
{
    /**
     * @param array{
     *     access_token: string,
     *     refresh_token: string,
     *     expires_at: string,
     *     scope: array<string>
     * }|null $token_payload
     */
    public function __construct(
        public string $status,
        public ?array $token_payload = null,
        public ?string $denied_reason = null,
        public ?string $updated_at = null,
    ) {}
}
