<?php

namespace App\Modules\Auth\Enums;

use App\Enums\ExternalServiceMode;

enum SocialProvider: string
{
    case Google = 'google';
    case GitHub = 'github';

    /**
     * Mock sign-in gives every visitor the same account, so it is limited to local and
     * testing environments.
     */
    public function isAvailable(): bool
    {
        if (ExternalServiceMode::current()->usesMocks()) {
            return app()->environment(['local', 'testing']);
        }

        return filled(config("services.{$this->value}.client_id")) && filled(config("services.{$this->value}.client_secret"));
    }

    /**
     * @return list<self>
     */
    public static function available(): array
    {
        return array_values(array_filter(self::cases(), fn (self $provider): bool => $provider->isAvailable()));
    }
}
