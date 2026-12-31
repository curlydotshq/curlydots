<?php

namespace App\Modules\AiCredentials\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TeamAiModelData extends Data
{
    /**
     * @param  bool  $has_price  whether the usage page can estimate what this model costs
     */
    public function __construct(
        public string $id,
        public string $label,
        public bool $has_price,
    ) {}
}
