<?php

namespace App\Modules\Dashboard\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class DashboardNeedsSetupCardData extends Data
{
    public function __construct(
        public string $key,
        public int $count,
    ) {}
}
