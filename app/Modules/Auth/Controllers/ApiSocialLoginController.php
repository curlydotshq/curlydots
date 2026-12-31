<?php

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Auth\Data\SocialLoginStateData;
use App\Modules\Auth\Enums\SocialProvider;
use App\Modules\Auth\Services\SocialLoginService;
use Illuminate\Http\Request;

class ApiSocialLoginController extends Controller
{
    /**
     * The providers a visitor can use, and the account waiting for a password, if any.
     */
    public function show(Request $request, SocialLoginService $socialLogin): SocialLoginStateData
    {
        $pending = $request->hasSession() ? $socialLogin->pendingAccount($request->session()) : null;

        return new SocialLoginStateData(
            providers: array_column(SocialProvider::available(), 'value'),
            pending_provider: $pending['provider'] ?? null,
            pending_email: $pending === null ? null : User::query()->find($pending['user_id'])?->email,
        );
    }
}
