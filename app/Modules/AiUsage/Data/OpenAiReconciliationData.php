<?php

namespace App\Modules\AiUsage\Data;

use Spatie\LaravelData\Resource;

class OpenAiReconciliationData extends Resource
{
    public function __construct(
        public int $days,
        public string $through,
        public int $reported_usd_micros,
        public int $estimated_usd_micros,
        public int $difference_usd_micros,
        public int $margin_usd_micros,
    ) {}
}
