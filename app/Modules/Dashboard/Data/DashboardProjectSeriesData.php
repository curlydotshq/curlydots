<?php

namespace App\Modules\Dashboard\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class DashboardProjectSeriesData extends Data
{
    /** @var list<int> */
    public array $values;

    /**
     * @param  list<int>  $values
     */
    public function __construct(
        public string $project_id,
        public string $project_name,
        public string $project_slug,
        public string $team_slug,
        array $values,
    ) {
        $this->values = $values;
    }
}
