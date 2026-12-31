<?php

namespace App\Modules\Dashboard\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class DashboardNeedsSetupProjectData extends Data
{
    /** @var list<string> */
    public array $issues;

    /**
     * @param  list<string>  $issues
     */
    public function __construct(
        public string $project_id,
        public string $project_name,
        public string $project_slug,
        public string $team_slug,
        array $issues,
    ) {
        $this->issues = $issues;
    }
}
