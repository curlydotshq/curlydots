<?php

namespace App\Modules\Auth\Data;

use App\Modules\Auth\Enums\SocialProvider;

/**
 * What a provider told us about the person who signed in. The email is null
 * unless the provider has verified it.
 */
final readonly class SocialIdentity
{
    public function __construct(
        public SocialProvider $provider,
        public string $id,
        public string $name,
        public ?string $email,
    ) {}
}
