<?php

namespace App\Modules\Dashboard\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Dashboard\Data\DashboardShowResponseData;
use App\Modules\Dashboard\Services\DashboardService;
use Illuminate\Http\Request;

class ApiDashboardController extends Controller
{
    public function show(Request $request, DashboardService $dashboardService): DashboardShowResponseData
    {
        /** @var User $user */
        $user = $request->user();

        return $dashboardService->build($user);
    }
}
