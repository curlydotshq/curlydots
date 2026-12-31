<?php

namespace App\Modules\Translations\Resources;

use Illuminate\Http\JsonResponse;
use Spatie\LaravelData\Resource;

class TranslationKeyUploadResponseData extends Resource
{
    public function __construct(
        public int $accepted,
        public int $skipped,
        public int $duplicates,
    ) {}

    public function toResponse($request): JsonResponse
    {
        return response()->json([
            'data' => $this->toArray(),
        ]);
    }
}
