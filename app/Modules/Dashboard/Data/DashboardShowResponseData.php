<?php

namespace App\Modules\Dashboard\Data;

use Spatie\LaravelData\Resource;

class DashboardShowResponseData extends Resource
{
    /** @param list<DashboardProjectStatusData> $projects */
    public function __construct(
        public DashboardChartData $chart,
        public DashboardNeedsSetupData $needs_setup,
        /** @var DashboardProjectStatusData[] */
        public array $projects,
    ) {}
}
