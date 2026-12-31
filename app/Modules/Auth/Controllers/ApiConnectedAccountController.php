<?php

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Auth\Data\ConnectedAccountsData;
use App\Modules\Auth\Data\NoContentResponseData;
use App\Modules\Auth\Enums\SocialProvider;
use App\Modules\Auth\Models\SocialAccount;
use Illuminate\Http\Request;

class ApiConnectedAccountController extends Controller
{
    public function index(Request $request): ConnectedAccountsData
    {
        /** @var User $user */
        $user = $request->user();

        return new ConnectedAccountsData(
            providers: array_values($user->socialAccounts->map(fn (SocialAccount $account): string => $account->provider->value)->all()),
        );
    }

    /**
     * Disconnect a provider. Only users with a password may do this, so they always keep
     * a way to sign in.
     */
    public function destroy(Request $request, SocialProvider $provider): NoContentResponseData
    {
        /** @var User $user */
        $user = $request->user();

        abort_if($user->password === null, 403, 'Set a password before you disconnect an account.');

        $user->socialAccounts()->where('provider', $provider)->delete();

        return new NoContentResponseData;
    }
}
