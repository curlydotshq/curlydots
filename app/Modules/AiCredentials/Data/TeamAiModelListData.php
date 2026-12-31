<?php

namespace App\Modules\AiCredentials\Data;

use Spatie\LaravelData\Resource;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TeamAiModelListData extends Resource
{
    /**
     * @param  string  $status  pending while a worker asks the provider, then ready or failed
     * @param  list<TeamAiModelData>  $models
     */
    public function __construct(
        public string $status,
        /** @var list<TeamAiModelData> */
        public array $models,
    ) {}
}
