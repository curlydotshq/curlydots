<?php

namespace App\Modules\Teams\Data;

use Illuminate\Http\Request;
use Spatie\LaravelData\Resource;

class TeamMessageResponseData extends Resource
{
    public function __construct(
        public string $message,
    ) {}

    /**
     * Leaving or deleting a team creates nothing, whatever the request's method.
     */
    protected function calculateResponseStatus(Request $request): int
    {
        return 200;
    }
}
