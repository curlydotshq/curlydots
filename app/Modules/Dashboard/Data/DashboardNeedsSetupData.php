<?php

namespace App\Modules\Dashboard\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class DashboardNeedsSetupData extends Data
{
    /** @var array<int, DashboardNeedsSetupCardData> */
    public array $cards;

    /** @var array<int, DashboardNeedsSetupProjectData> */
    public array $projects;

    /**
     * @param  array<int, DashboardNeedsSetupCardData>  $cards
     * @param  array<int, DashboardNeedsSetupProjectData>  $projects
     */
    public function __construct(
        public int $projects_total,
        public int $projects_needing_setup,
        array $cards,
        array $projects,
    ) {
        $this->cards = $cards;
        $this->projects = $projects;
    }
}
