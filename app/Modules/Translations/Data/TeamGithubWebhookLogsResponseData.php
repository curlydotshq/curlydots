<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TeamGithubWebhookLogsResponseData extends Data
{
    /** @var array<int, TeamGithubWebhookDeliveryData> */
    public array $records;

    /**
     * @param  array<int, TeamGithubWebhookDeliveryData>  $records
     */
    public function __construct(
        array $records,
        public int $page,
        public int $last_page,
        public int $total,
    ) {
        $this->records = $records;
    }
}
