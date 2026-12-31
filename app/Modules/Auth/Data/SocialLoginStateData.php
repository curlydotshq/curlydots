<?php

namespace App\Modules\Auth\Data;

use Spatie\LaravelData\Resource;

class SocialLoginStateData extends Resource
{
    /**
     * @param  list<string>  $providers
     */
    public function __construct(
        /** @var string[] */
        public array $providers,
        public ?string $pending_provider,
        public ?string $pending_email,
    ) {}
}
