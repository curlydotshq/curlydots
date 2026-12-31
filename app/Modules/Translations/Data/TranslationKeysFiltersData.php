<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Resource;

class TranslationKeysFiltersData extends Resource
{
    public function __construct(
        public ?string $search,
        public string $sort,
        public bool $missing_only,
        public ?string $qa,
    ) {}
}
