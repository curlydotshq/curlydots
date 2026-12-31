<?php

namespace App\Modules\CliAuth\Data;

use Illuminate\Http\JsonResponse;
use Spatie\LaravelData\Resource;

class CliTokenStoreResponseData extends Resource
{
    public function __construct(
        public string $token,
        public string $token_id,
        public string $name,
        public CliTokenTeamData $team,
        public string $secret_suffix,
        public ?string $created_at,
    ) {}

    public function toResponse($request): JsonResponse
    {
        return response()->json($this->toArray(), 201);
    }
}
