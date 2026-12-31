<?php

namespace App\Modules\AiUsage\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TeamAiUsageDailyData extends Data
{
    public function __construct(
        public string $date,
        public int $requests,
        public int $failed_requests,
        public int $team_key_requests,
        public int $input_tokens,
        public int $output_tokens,
        public int $list_price_usd_micros,
        public int $billed_usd_micros,
        public ?int $charged_usd_micros = null,
    ) {}
}
