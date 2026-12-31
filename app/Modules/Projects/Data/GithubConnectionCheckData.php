<?php

namespace App\Modules\Projects\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class GithubConnectionCheckData extends Data
{
    public function __construct(
        public string $key,
        public string $label,
        public string $status,
        public string $message,
    ) {}
}
