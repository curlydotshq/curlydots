<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Resource;

class TranslationSyncRunStoreResponseData extends Resource
{
    public function __construct(
        public TranslationSyncRunData $data,
    ) {}
}
