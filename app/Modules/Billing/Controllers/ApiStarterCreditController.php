<?php

namespace App\Modules\Billing\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Billing\Data\StarterCreditStatusData;
use App\Modules\Billing\Services\CreditLedger;
use Illuminate\Http\Request;

class ApiStarterCreditController extends Controller
{
    public function show(Request $request, CreditLedger $ledger): StarterCreditStatusData
    {
        /** @var User $user */
        $user = $request->user();

        return new StarterCreditStatusData(
            available: $ledger->canStillGetStarterCredit($user),
            email_verified: $user->hasVerifiedEmail(),
            team_slug: $ledger->starterCreditTeam($user)?->slug,
            amount_usd_micros: (int) config('billing.credits.starter_grant_usd_micros'),
            valid_days: (int) config('billing.credits.starter_grant_valid_days'),
        );
    }
}
