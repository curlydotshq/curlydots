<?php

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Auth\Data\NoContentResponseData;
use Illuminate\Http\Request;

class ApiTwoFactorSetupController extends Controller
{
    /**
     * Discard a two-factor setup that was never confirmed. A confirmed one stays active.
     */
    public function destroy(Request $request): NoContentResponseData
    {
        User::query()
            ->whereKey($request->user()?->getAuthIdentifier())
            ->whereNull('two_factor_confirmed_at')
            ->update(['two_factor_secret' => null, 'two_factor_recovery_codes' => null]);

        return new NoContentResponseData;
    }
}
