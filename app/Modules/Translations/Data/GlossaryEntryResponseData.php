<?php

namespace App\Modules\Translations\Data;

use Illuminate\Http\Request;
use Spatie\LaravelData\Resource;

class GlossaryEntryResponseData extends Resource
{
    public function __construct(
        public GlossaryEntryData $data,
    ) {}

    protected function calculateResponseStatus(Request $request): int
    {
        return $request->isMethod('POST') ? 201 : 200;
    }
}
