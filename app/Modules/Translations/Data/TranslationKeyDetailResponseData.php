<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Resource;
use Symfony\Component\HttpFoundation\Response;

class TranslationKeyDetailResponseData extends Resource
{
    public function __construct(
        public TranslationKeyDetailData $data,
    ) {}

    public function toResponse($request): Response
    {
        $response = parent::toResponse($request);
        $response->setStatusCode(200);

        return $response;
    }
}
