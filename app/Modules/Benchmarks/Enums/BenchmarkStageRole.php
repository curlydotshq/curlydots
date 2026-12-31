<?php

namespace App\Modules\Benchmarks\Enums;

enum BenchmarkStageRole: string
{
    case Translate = 'translate';
    case Review = 'review';
}
