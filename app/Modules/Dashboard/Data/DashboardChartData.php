<?php

namespace App\Modules\Dashboard\Data;

use Spatie\LaravelData\Data;
use Spatie\TypeScriptTransformer\Attributes\TypeScript;

#[TypeScript]
class DashboardChartData extends Data
{
    /** @var list<string> */
    public array $days;

    /** @var array<int, DashboardProjectSeriesData> */
    public array $series;

    /**
     * @param  list<string>  $days
     * @param  array<int, DashboardProjectSeriesData>  $series
     */
    public function __construct(array $days, array $series)
    {
        $this->days = $days;
        $this->series = $series;
    }
}
