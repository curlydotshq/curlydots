<?php

namespace App\Modules\AiUsage\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\AiUsage\Data\AiUsageReportData;
use App\Modules\AiUsage\Enums\AiUsageFeature;
use App\Modules\AiUsage\Services\AiUsageReport;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ApiAiUsageReportController extends Controller
{
    private const DEFAULT_DAYS = 30;

    private const MAX_DAYS = 366;

    public function show(Request $request, AiUsageReport $report): AiUsageReportData
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'feature' => ['nullable', Rule::enum(AiUsageFeature::class)],
        ]);

        $to = isset($validated['to']) ? Carbon::parse($validated['to']) : Carbon::today();
        $from = isset($validated['from']) ? Carbon::parse($validated['from']) : $to->copy()->subDays(self::DEFAULT_DAYS - 1);

        if ($from->gt($to)) {
            throw ValidationException::withMessages(['from' => 'The start date must not be after the end date.']);
        }

        if ($from->diffInDays($to) >= self::MAX_DAYS) {
            throw ValidationException::withMessages(['from' => sprintf('The period can span at most %d days.', self::MAX_DAYS)]);
        }

        return $report->build($from, $to, isset($validated['feature']) ? AiUsageFeature::from($validated['feature']) : null);
    }
}
