<?php

namespace App\Modules\Auth\Data;

use Illuminate\Http\Response;
use Spatie\LaravelData\Resource;

class NoContentResponseData extends Resource
{
    public function toResponse($request): Response
    {
        return response()->noContent();
    }
}
