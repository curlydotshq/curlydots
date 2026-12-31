<?php

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Auth\Data\AuthenticatedUserData;
use Illuminate\Http\Request;

class ApiAuthenticatedUserController extends Controller
{
    public function show(Request $request): AuthenticatedUserData
    {
        $user = $request->user();

        if ($user === null) {
            abort(401);
        }

        return AuthenticatedUserData::fromModel($user);
    }
}
