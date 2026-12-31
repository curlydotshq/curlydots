<?php

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Auth\Data\NoContentResponseData;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;

class ApiPasswordSetupController extends Controller
{
    /**
     * Email the signed-in user a link to set a password. Fortify's own endpoint only
     * serves guests.
     */
    public function store(Request $request): NoContentResponseData
    {
        /** @var User $user */
        $user = $request->user();

        $status = Password::sendResetLink(['email' => $user->email]);

        abort_if($status === Password::RESET_THROTTLED, 429, __($status));

        return new NoContentResponseData;
    }
}
