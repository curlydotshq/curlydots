<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Resource;

class PaginationMetaData extends Resource
{
    public function __construct(
        public int $current_page,
        public int $last_page,
        public int $per_page,
        public int $total,
    ) {}
}
