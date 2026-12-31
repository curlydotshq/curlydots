<?php

namespace App\Modules\Translations\Resources;

use Illuminate\Http\JsonResponse;
use Spatie\LaravelData\Optional;
use Spatie\LaravelData\Resource;

class ExistingKeysResponseData extends Resource
{
    public function __construct(
        /** @var string[] */
        public array $keys,
        /** @var string[]|Optional */
        public array|Optional $sourceKeys,
        /** @var array<string, string>|Optional */
        public array|Optional $sourceValues,
    ) {}

    public function toResponse($request): JsonResponse
    {
        $data = $this->toArray();
        if (isset($data['sourceValues'])) {
            $data['sourceValues'] = (object) $data['sourceValues'];
        }

        return response()->json(['data' => $data]);
    }
}
