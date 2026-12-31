<?php

namespace App\Modules\CliAuth\Data;

use Spatie\LaravelData\Data;

class CliPairingSessionData extends Data
{
    public function __construct(
        public string $code,
        public string $verification_url,
        public string $expires_at,
        public string $device_label,
        public string $poll_token,
    ) {}
}
