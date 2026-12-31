<?php

namespace App\Modules\CliAuth\Controllers\Api;

use App\Enums\CliTokenActivityEvent;
use App\Http\Controllers\Controller;
use App\Modules\CliAuth\Models\CliToken;
use App\Modules\CliAuth\Services\CliTokenActivityService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CliAuthStatusController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $token = $request->attributes->get('cli_token');

        if (! $token instanceof CliToken) {
            return response()->json([
                'authenticated' => false,
                'expires_at' => null,
            ]);
        }

        CliTokenActivityService::log($request, $token, CliTokenActivityEvent::AuthStatus);

        return response()->json([
            'authenticated' => true,
            'expires_at' => $token->expires_at?->toIso8601String(),
        ]);
    }
}
