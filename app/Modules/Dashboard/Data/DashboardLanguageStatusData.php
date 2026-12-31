<?php

namespace App\Modules\Dashboard\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class DashboardLanguageStatusData extends Data
{
    public function __construct(
        public string $language,
        public int $translated_keys,
        public int $total_keys,
        public int $missing_keys,
        public bool $is_translating,
        public int $qa_errors,
        public int $qa_warnings,
    ) {}
}
