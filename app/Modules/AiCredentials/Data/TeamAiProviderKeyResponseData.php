<?php

namespace App\Modules\AiCredentials\Data;

use Spatie\LaravelData\Resource;

class TeamAiProviderKeyResponseData extends Resource
{
    public function __construct(
        public TeamAiProviderKeySettingsData $data,
        public ?string $message = null,
    ) {}
}
