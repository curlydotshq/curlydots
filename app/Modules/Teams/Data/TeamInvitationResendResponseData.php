<?php

namespace App\Modules\Teams\Data;

use Spatie\LaravelData\Resource;
use Symfony\Component\HttpFoundation\Response;

class TeamInvitationResendResponseData extends Resource
{
    public function __construct(
        public TeamInvitationData $data,
        public string $message,
    ) {}

    public function toResponse($request): Response
    {
        $response = parent::toResponse($request);
        $response->setStatusCode(Response::HTTP_OK);

        return $response;
    }
}
