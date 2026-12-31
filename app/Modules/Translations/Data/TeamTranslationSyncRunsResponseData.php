<?php

namespace App\Modules\Translations\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class TeamTranslationSyncRunsResponseData extends Data
{
    /** @var array<int, TeamTranslationSyncRunLogData> */
    public array $records;

    /**
     * @param  array<int, TeamTranslationSyncRunLogData>  $records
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
