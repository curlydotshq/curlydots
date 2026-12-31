<?php

namespace App\Modules\Translations\Data;

use Illuminate\Http\Request;
use Spatie\LaravelData\Resource;

class TranslationQuestionResponseData extends Resource
{
    public function __construct(
        public TranslationQuestionData $data,
    ) {}

    protected function calculateResponseStatus(Request $request): int
    {
        return 200;
    }
}
